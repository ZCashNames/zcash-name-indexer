<?php declare(strict_types=1);

namespace Indexer;

use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;
use JsonException;

class Rpc
{
    protected array|null $gRpcList;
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
     */
    public function __construct(
        protected string $gRpcNode = ''
    ) {
    }

    /**
     * A lightwalletd node from the public node list, for when no GRPC_NODE is configured: one of
     * the five with the best uptime over 7 days, then latency, picked at random.
     *
     * @param string $network the Zcash network the node must serve, in COIN_NETWORK's vocabulary.
     *                        A node of the other network answers too, with blocks the scanner
     *                        parses under the wrong consensus rules - see txScannerPath().
     * @return string
     * @throws GuzzleException|RuntimeException|JsonException
     */
    protected function getPublicGRPCNode(string $network = COIN_NETWORK): string
    {
        $this->gRpcList = doHttpRequest(
            'https://nodus.alexxiy.top/api/v1.0/nodes',
            [
                // The list names networks as zcashd's chain names do.
                'chain' => match ($network) {
                    'mainnet' => 'main',
                    'testnet' => 'test',
                    default => throw new RuntimeException('RPC: no gRPC node list for network "' . $network . '"'),
                },
                // More than the five kept below: the list holds P2P nodes as well, which the
                // scanner cannot talk to.
                'count' => 20,
                'order_uptime' => '7d',
                'order_latency' => true,
            ],
            'JSON'
        );
        if ($this->gRpcList === null) {
            throw new RuntimeException('RPC: Can\'t get gRPC node list from list provider');
        }
        $this->gRpcList = array_slice(
            array_values(array_filter(
                $this->gRpcList['nodes'] ?? [],
                static fn(mixed $node): bool => ($node['protocol'] ?? null) === 'grpc'
            )),
            0,
            5
        );
        if ($this->gRpcList === []) {
            throw new RuntimeException('RPC: the list provider has no ' . $network . ' gRPC node');
        }
        $gRPCRandomNode = $this->gRpcList[array_rand($this->gRpcList)];
        return $gRPCRandomNode['host'] . ':' . $gRPCRandomNode['port'];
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

        return self::execRawCommand($this->command . ' ' . $command);
    }

    /**
     * @param string $command
     * @return string
     * @throws RuntimeException
     */
    protected static function execRawCommand(string $command): string
    {
        $exitCode = 0;
        $output = [];
        // The scanner puts no time limit on its requests to the node, so one whose connection died
        // mid-answer held the run - and its lock - forever. It is told to stop past
        // SCANNER_TIMEOUT_SEC (SIGTERM, which ends it at once), and killed 10 s later if it has not.
        $started = hrtime(true);
        exec('/usr/bin/timeout -k 10 ' . SCANNER_TIMEOUT_SEC . ' ' . $command . ' 2>&1', $output, $exitCode);

        $outputStr = implode(PHP_EOL, $output);
        // 124: stopped by timeout. 137: killed, by timeout after those 10 s, or from outside (the
        // OOM killer) - which the time it took tells apart.
        if ($exitCode === 124 || ($exitCode === 137 && hrtime(true) - $started >= SCANNER_TIMEOUT_SEC * 1e9)) {
            throw new RpcException(
                $command,
                'The scanner did not finish within ' . SCANNER_TIMEOUT_SEC . ' s and was stopped. Either the ' .
                'node did not answer, or it cannot serve a scan of COIN_SYNC_BLOCK_STEP blocks in that time, ' .
                'which then has to be smaller.' . ($outputStr === '' ? '' : ' Output: ' . $outputStr)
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
