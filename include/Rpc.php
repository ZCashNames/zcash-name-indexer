<?php declare(strict_types=1);

namespace Indexer;

use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;
use JsonException;

class Rpc
{
    protected string $command;

    public const string TX_SCANNER_BIN = __DIR__ . '/../resources/rust_tx_scanner';

    /**
     * The scanner invocation, with the viewing key and the network both supplied.
     *
     * --network is passed explicitly rather than relying on the scanner's default: the
     * network selects the consensus branch id used to parse transactions, and getting it
     * wrong does not fail loudly - it makes every scan return nothing, which is
     * indistinguishable from "no payments arrived". A testnet viewing key against the
     * default mainnet scanner is the exact mismatch this prevents.
     *
     * COIN_NETWORK's values ('mainnet' / 'testnet') are the same vocabulary the scanner's
     * parse_network() accepts, so the constant is passed through unchanged.
     */
    public static function txScannerPath(): string
    {
        return self::TX_SCANNER_BIN .
            ' --ivk ' . escapeshellarg(INCOME_WALLET_VIEW_KEY) .
            ' --network ' . escapeshellarg(COIN_NETWORK);
    }

    /**
     * @param string $gRpcNode Explicit node, e.g. "host:port". Defaults to the configured
     *                         GRPC_NODE; only when that is blank does the public node-list
     *                         service get consulted.
     * @param int $timeoutSec how long one call of the scanner may take (see execRawCommand()):
     *                        SCANNER_TIMEOUT_SEC, which a scan of COIN_SYNC_BLOCK_STEP blocks needs,
     *                        unless the caller asks for less
     */
    public function __construct(
        protected string $gRpcNode = '',
        protected int $timeoutSec = SCANNER_TIMEOUT_SEC
    ) {
    }

    /**
     * The operator (operator()) whose nodes the node taken from the list leaves out, while the list has
     * nodes of another (see getPublicGRPCNode()): as crc32() of it, the way the indexer keeps it
     * (PARAM_ROOT_MISMATCH_OPERATOR). Null: none.
     */
    protected ?int $avoidOperator = null;

    /**
     * Leaves the nodes of an operator out of the pick from the list (see getPublicGRPCNode()): one
     * whose blocks gave the indexer a root the chain has not anchored.
     *
     * @param int|null $operatorCrc crc32() of the operator (operator()), or null for none
     * @return void
     */
    public function avoid(?int $operatorCrc): void
    {
        $this->avoidOperator = $operatorCrc;
    }

    /**
     * A node as host:port, lowercased, without the scheme it may be written with (as GRPC_NODE may
     * have one).
     *
     * @param string $node host:port or a URL
     * @return string
     */
    public static function hostPort(string $node): string
    {
        return rtrim(strtolower(preg_replace('~^[a-z][a-z0-9+.-]*://~i', '', $node)), '/');
    }

    /**
     * Whose node it is, as far as its name tells: its host's last two labels (zec.rocks, eu.zec.rocks
     * and na.zec.rocks are one operator's), or its address.
     *
     * @param string $node host, host:port or a URL
     * @return string
     */
    public static function operator(string $node): string
    {
        $host = trim(preg_replace('~:\d+$~', '', self::hostPort($node)), '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }

        return implode('.', array_slice(explode('.', $host), -2));
    }

    /**
     * The public lightwalletd/Zaino nodes of a network, from the node list service (NODE_LIST_URL,
     * Nodus), the most reliable first: by their uptime over the last 30 days counted from when the
     * list first saw them (`up_30d_c`), then by latency. Counted that way, a node the list has known
     * for a week ranks below one up for the whole month, rather than with it, as its own uptime
     * figures would have it: a node is not taken for reliable, nor for one of a quorum, as soon as
     * it is listed. Only nodes the scanner can be pointed at: gRPC (the list has P2P nodes too), no
     * .onion (the scanner has no Tor), a host name or IPv4 address and a port.
     *
     * @param string $network the Zcash network the nodes must serve, in COIN_NETWORK's vocabulary.
     *                        A node of the other network answers too, with blocks the scanner
     *                        parses under the wrong consensus rules - see txScannerPath().
     * @return list<array{host: string, port: int, uptime: float, latency: float}>
     * @throws GuzzleException|RuntimeException|JsonException
     */
    public static function publicNodes(string $network = COIN_NETWORK): array
    {
        $answer = doHttpRequest(
            NODE_LIST_URL,
            [
                // The list names networks as zcashd's chain names do.
                'chain' => match ($network) {
                    'mainnet' => 'main',
                    'testnet' => 'test',
                    default => throw new RuntimeException('RPC: no gRPC node list for network "' . $network . '"'),
                },
                // The online nodes only (the list's default), with all their data: `up_30d_c` is
                // only there.
                'include_data' => true,
                'count' => 200,
            ],
            'JSON'
        );
        if (!is_array($answer['nodes'] ?? null)) {
            throw new RuntimeException('RPC: Can\'t get the node list from ' . NODE_LIST_URL);
        }
        $nodes = [];
        foreach ($answer['nodes'] as $node) {
            // What the list says goes into the scanner's command line (quoted there): a node of
            // it that is not plainly a host and a port is left out.
            if (!is_array($node) || ($node['protocol'] ?? null) !== 'grpc' ||
                !is_string($host = $node['host'] ?? null) || !is_int($port = $node['port'] ?? null) ||
                $port < 1 || $port > 65535 ||
                !(is_int($node['up_30d_c'] ?? null) || is_float($node['up_30d_c'] ?? null)) ||
                !(is_int($node['latency'] ?? null) || is_float($node['latency'] ?? null))) {
                continue;
            }
            $host = strtolower($host);
            if ((preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host) !== 1 &&
                    filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) ||
                str_ends_with($host, '.onion')) {
                continue;
            }
            $nodes[] = ['host' => $host, 'port' => $port, 'uptime' => (float)$node['up_30d_c'], 'latency' => (float)$node['latency']];
        }
        usort($nodes, static fn(array $a, array $b): int => [$b['uptime'], $a['latency']] <=> [$a['uptime'], $b['latency']]);

        return $nodes;
    }

    /**
     * A lightwalletd node from the public node list, for when no GRPC_NODE is configured: one of
     * the five most reliable (publicNodes()), picked at random, so that the indexers which take
     * one do not all read the same node. Of another operator than the one avoid() names, while the
     * list has one.
     *
     * @param string $network see publicNodes()
     * @return string
     * @throws GuzzleException|RuntimeException|JsonException
     */
    protected function getPublicGRPCNode(string $network = COIN_NETWORK): string
    {
        $nodes = self::publicNodes($network);
        if ($this->avoidOperator !== null) {
            $others = array_values(array_filter(
                $nodes,
                fn(array $node): bool => crc32(self::operator($node['host'])) !== $this->avoidOperator
            ));
            $nodes = $others === [] ? $nodes : $others;
        }
        $nodes = array_slice($nodes, 0, 5);
        if ($nodes === []) {
            throw new RuntimeException('RPC: the list provider has no ' . $network . ' gRPC node');
        }
        $node = $nodes[array_rand($nodes)];
        return $node['host'] . ':' . $node['port'];
    }

    /**
     * @return void
     * @throws GuzzleException|RuntimeException|JsonException
     */
    public function setGRpcNode(): void
    {
        // Select the GRPC node to fetch data from, get the most reliable from Nodus if default node is not configured
        if ($this->gRpcNode === '') {
            $this->gRpcNode = $this->getPublicGRPCNode();
        }
    }

    /**
     * @return string
     * @throws GuzzleException|RuntimeException|JsonException
     */
    public function getGRpcNode(): string
    {
        $this->setGRpcNode();
        return $this->gRpcNode;
    }

    /**
     * @param string $command
     * @return string
     * @throws GuzzleException|RuntimeException|JsonException
     */
    protected function execCommand(string $command): string
    {
        if (!isset($this->command)) {
            $this->setGRpcNode();
            $this->command = self::txScannerPath() . ' --grpc ' . escapeshellarg($this->gRpcNode);
        }

        return self::execRawCommand($this->command . ' ' . $command, $this->timeoutSec);
    }

    /**
     * @param string $command
     * @param int $timeoutSec how long the scanner may take
     * @return string
     * @throws RuntimeException
     */
    protected static function execRawCommand(string $command, int $timeoutSec = SCANNER_TIMEOUT_SEC): string
    {
        $exitCode = 0;
        $output = [];
        // The scanner puts no time limit on its requests to the node, so one whose connection died
        // mid-answer held the run - and its lock - forever. It is told to stop past $timeoutSec
        // (SIGTERM, which ends it at once), and killed 10 s later if it has not.
        $started = hrtime(true);
        exec('/usr/bin/timeout -k 10 ' . $timeoutSec . ' ' . $command . ' 2>&1', $output, $exitCode);

        $outputStr = implode(PHP_EOL, $output);
        // 124: stopped by timeout. 137: killed, by timeout after those 10 s, or from outside (the
        // OOM killer) - which the time it took tells apart.
        if ($exitCode === 124 || ($exitCode === 137 && hrtime(true) - $started >= $timeoutSec * 1e9)) {
            throw new RpcException(
                $command,
                'The scanner did not finish within ' . $timeoutSec . ' s and was stopped. Either the ' .
                'node did not answer, or it cannot serve what it was asked in that time: at most a scan of ' .
                'COIN_SYNC_BLOCK_STEP blocks, which then has to be smaller.' . ($outputStr === '' ? '' : ' Output: ' . $outputStr)
            );
        }
        if ($exitCode !== 0) {
            throw new RpcException($command, $outputStr);
        }

        return $outputStr;
    }

    /**
     * @param int $startBlock
     * @param int $blockCount
     * @param bool $all
     * @return array
     * @throws GuzzleException|RuntimeException|JsonException
     */
    public function scanTXRange(int $startBlock, int $blockCount, bool $all = false): array
    {
        return json_decode(
            $this->execCommand('scan ' . $startBlock . ' ' . $blockCount . ($all ? ' 1' : '')),
            true,
            8,
            JSON_THROW_ON_ERROR
        );
    }

    /**
     * The height of the node's newest block, or null when the node gave something else.
     *
     * @return int|null
     * @throws GuzzleException|RuntimeException|JsonException
     */
    public function getBlockCount(): ?int
    {
        $blockCount = $this->execCommand(
            'blockcount',
        );
        if (!is_numeric($blockCount)) {
            return null;
        }
        return (int)$blockCount;
    }

    /**
     * The hash of the node's block at a height, as block explorers write it.
     *
     * @param int $blockId
     * @return string 64 hex digits
     * @throws GuzzleException|RuntimeException|JsonException
     */
    public function getBlockHash(int $blockId): string
    {
        $blockHash = $this->execCommand(
            'blockhash ' . $blockId,
        );
        if (preg_match('/^[0-9a-f]{64}$/D', $blockHash) !== 1) {
            throw new RuntimeException('RPC: Got wrong \'blockhash\' response: ' . json_encode($blockHash));
        }
        return $blockHash;
    }

    /**
     * Where the node stands: the height of its newest block, the height it takes the chain to have
     * reached, and whether the two are close enough to call it synced.
     *
     * @return array{block_height: int, estimated_height: int, is_synced: bool}
     * @throws GuzzleException|RuntimeException|JsonException
     */
    public function getSyncStatus(): array
    {
        $status = json_decode($this->execCommand('syncstatus'), true, 2, JSON_THROW_ON_ERROR);
        if (!is_array($status) || !is_int($status['block_height'] ?? null) ||
            !is_int($status['estimated_height'] ?? null) || !is_bool($status['is_synced'] ?? null)) {
            throw new RuntimeException('RPC: Something is wrong with syncstatus: ' . json_encode($status));
        }

        return $status;
    }

    /**
     * @param string $address
     * @return bool
     * @throws RuntimeException
     */
    public static function validateAddress(string $address): bool
    {
        // --network is REQUIRED here, not optional: `validateaddress` compares the address's
        // own network against it, so without it the scanner falls back to mainnet and a
        // testnet deployment rejects every valid testnet address. The viewing key is not
        // passed - this subcommand does not decrypt anything, it only parses the address.
        //
        // escapeshellarg is MANDATORY here: $address arrives from a decrypted memo, i.e.
        // fully attacker-controlled chain data, and execRawCommand hands the string to a
        // shell. Interpolating it raw would be remote command execution.
        //
        // `--` is MANDATORY as well: it ends the scanner's options, and without it an address
        // starting with "-" is read as one. `-h` printed the help with exit code 0, which the
        // match below throws on, so one cheap payment carrying it failed every sync run - of the
        // registrar and of every indexer - at the same block, for good.
        return match ($result = self::execRawCommand(
            self::TX_SCANNER_BIN .
            ' --network ' . escapeshellarg(COIN_NETWORK) .
            ' validateaddress -- ' . escapeshellarg($address)
        )) {
            'true' => true,
            'false' => false,
            default => throw new RuntimeException('RPC ValidateAddress: ' . $result),
        };
    }
}
