<?php declare(strict_types=1);

namespace Indexer;

use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;
use JsonException;
use Throwable;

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
     * Names under each of which every account has a name of its own, as under a top-level domain:
     * the operator of a node under one is the label before it (a.alice.ts.net and b.bob.ts.net are two
     * operators', see operator()). Those met among the list's nodes: ts.net, Tailscale's, one name
     * under it for each of its accounts. The second-level names of a country's domain (co.uk, com.au,
     * ...) operator() tells by their form.
     */
    private const array SHARED_SUFFIXES = ['ts.net'];

    /**
     * Whose node it is, as far as its name tells: its host's last two labels (zec.rocks, eu.zec.rocks
     * and na.zec.rocks are one operator's), or three under a name others have names under too
     * (SHARED_SUFFIXES, co.uk). Every address is one operator's, "[address]": an address tells nothing
     * of whose it is, and anybody can have many, so the nodes listed by their addresses count as one
     * operator's in a quorum (\Application\NodePool::others()).
     *
     * @param string $node host, host:port or a URL
     * @return string
     */
    public static function operator(string $node): string
    {
        $host = trim(preg_replace('~:\d+$~', '', self::hostPort($node)), '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return '[address]';
        }
        $labels = explode('.', $host);
        $suffix = implode('.', array_slice($labels, -2));
        $shared = in_array($suffix, self::SHARED_SUFFIXES, true) ||
            preg_match('/^(?:ac|co|com|edu|gov|ne|net|or|org)\.[a-z]{2}$/D', $suffix) === 1;

        return implode('.', array_slice($labels, $shared ? -3 : -2));
    }

    /**
     * The public lightwalletd/Zaino nodes of a network, from the node list service (NODE_LIST_URL,
     * Nodus), the most reliable first: by their uptime over the last 30 days counted from when the
     * list first saw them (`up_30d_c`), then by latency. Counted that way, a node the list has known
     * for a week ranks below one up for the whole month, rather than with it, as its own uptime
     * figures would have it: a node is not taken for reliable, nor for one of a quorum, as soon as
     * it is listed. Only nodes the scanner can be pointed at: gRPC (the list has P2P nodes too), no
     * .onion (the scanner has no Tor), a host name or IPv4 address and a port. With each, when the
     * list first saw it (`first_seen`; null when the list does not say): the registrar asks those
     * listed longest first (\Application\NodePool).
     *
     * The list as it was read last is kept (NODE_LIST_CACHE_FILE), for the indexer and the registrar
     * in its tree alike: not read again until it is $cacheSec old, and taken in its place while it is
     * younger than $fallbackSec when it cannot be read, which is logged (node-list.error). An outage of
     * the list stops no service for that long; the nodes it named are asked all the same.
     *
     * @param string $network the Zcash network the nodes must serve, in COIN_NETWORK's vocabulary.
     *                        A node of the other network answers too, with blocks the scanner
     *                        parses under the wrong consensus rules - see txScannerPath().
     * @param int $cacheSec how old the list kept may be to be taken without the list read (0: never)
     * @param int $fallbackSec how old it may be to be taken when the list cannot be read (0: never)
     * @return list<array{host: string, port: int, uptime: float, latency: float, first_seen: int|null}>
     * @throws GuzzleException|RuntimeException|JsonException
     */
    public static function publicNodes(
        string $network = COIN_NETWORK,
        int $cacheSec = NODE_LIST_CACHE_SEC,
        int $fallbackSec = NODE_LIST_FALLBACK_SEC
    ): array {
        // The list names networks as zcashd's chain names do.
        $chain = match ($network) {
            'mainnet' => 'main',
            'testnet' => 'test',
            default => throw new RuntimeException('RPC: no gRPC node list for network "' . $network . '"'),
        };
        $kept = self::keptLists()[$network] ?? null;
        $age = $kept === null ? null : time() - $kept['time'];
        if ($age !== null && $age < $cacheSec) {
            return self::listedNodes($kept['nodes']);
        }
        try {
            $answer = doHttpRequest(
                NODE_LIST_URL,
                [
                    'chain' => $chain,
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
        } catch (GuzzleException | RuntimeException | JsonException $e) {
            if ($age === null || $age >= $fallbackSec) {
                throw $e;
            }
            logEvent(
                'The node list could not be read (' . mb_substr($e->getMessage(), 0, 300) . '): the one read ' .
                intdiv($age, 60) . ' min ago is taken',
                'Node list',
                'node-list.error'
            );
            return self::listedNodes($kept['nodes']);
        }
        if ($cacheSec > 0 || $fallbackSec > 0) {
            self::keepList($network, $answer['nodes']);
        }

        return self::listedNodes($answer['nodes']);
    }

    /**
     * The nodes of the list's `nodes` the scanner can be pointed at, the most reliable first (see
     * publicNodes()).
     *
     * @param array $listed
     * @return list<array{host: string, port: int, uptime: float, latency: float, first_seen: int|null}>
     */
    private static function listedNodes(array $listed): array
    {
        $nodes = [];
        foreach ($listed as $node) {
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
            $nodes[] = [
                'host' => $host,
                'port' => $port,
                'uptime' => (float)$node['up_30d_c'],
                'latency' => (float)$node['latency'],
                'first_seen' => is_int($node['first_seen'] ?? null) ? $node['first_seen'] : null,
            ];
        }
        usort($nodes, static fn(array $a, array $b): int => [$b['uptime'], $a['latency']] <=> [$a['uptime'], $b['latency']]);

        return $nodes;
    }

    /**
     * The node lists kept (NODE_LIST_CACHE_FILE), by network: when each was read, and its `nodes` as
     * the list gave them. One not as keepList() writes it, or read later than now (a clock set back),
     * is left out.
     *
     * @return array<string, array{time: int, nodes: array}>
     */
    private static function keptLists(): array
    {
        $kept = json_decode((string)@file_get_contents(NODE_LIST_CACHE_FILE), true);
        $lists = [];
        foreach (is_array($kept) ? $kept : [] as $network => $list) {
            if (is_string($network) && is_int($list['time'] ?? null) && $list['time'] <= time() && is_array($list['nodes'] ?? null)) {
                $lists[$network] = ['time' => $list['time'], 'nodes' => $list['nodes']];
            }
        }

        return $lists;
    }

    /**
     * Keeps a network's list as it was read now (see publicNodes()), as far as it can: one that can't
     * be written is read again next time.
     *
     * @param string $network
     * @param array $nodes the list's `nodes`
     * @return void
     */
    private static function keepList(string $network, array $nodes): void
    {
        $lists = self::keptLists();
        $lists[$network] = ['time' => time(), 'nodes' => $nodes];
        // Written beside it, then renamed over it: a reader finds the lists before or after, whole.
        $tmp = NODE_LIST_CACHE_FILE . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (($json = json_encode($lists)) === false || @file_put_contents($tmp, $json) === false ||
            !@rename($tmp, NODE_LIST_CACHE_FILE)) {
            @unlink($tmp);
        }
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
        $nodes = self::listCandidates($this->avoidOperator, $network);
        if ($nodes === []) {
            throw new RuntimeException('RPC: the list provider has no ' . $network . ' gRPC node');
        }
        // The first of them: one of the five at random.
        return $nodes[0];
    }

    /**
     * The nodes of the list an indexer with no GRPC_NODE reads, in the order it tries them (pickNode()):
     * the five most reliable (publicNodes()), those of the operator $avoidOperator names left out while
     * the list has others, in a random order, so that the indexers do not all read the same node; and
     * one of each operator before the rest, so that a node that fails is followed by one of another
     * operator, which does not fail with it as like as not.
     *
     * @param int|null $avoidOperator crc32() of an operator (see avoid()), or null for none
     * @param string $network see publicNodes()
     * @return list<string> host:port each; none when the list has no node
     * @throws GuzzleException|RuntimeException|JsonException
     */
    public static function listCandidates(?int $avoidOperator = null, string $network = COIN_NETWORK): array
    {
        $nodes = self::publicNodes($network);
        if ($avoidOperator !== null) {
            $others = array_values(array_filter(
                $nodes,
                static fn(array $node): bool => crc32(self::operator($node['host'])) !== $avoidOperator
            ));
            $nodes = $others === [] ? $nodes : $others;
        }
        $nodes = array_slice($nodes, 0, 5);
        shuffle($nodes);
        $first = $rest = [];
        foreach ($nodes as $node) {
            $operator = self::operator($node['host']);
            if (isset($first[$operator])) {
                $rest[] = $node['host'] . ':' . $node['port'];
            } else {
                $first[$operator] = $node['host'] . ':' . $node['port'];
            }
        }

        return [...array_values($first), ...$rest];
    }

    /**
     * What the scanner says its version is ("rust_tx_scanner 0.1.3"), or null when it says something
     * else: for a message that tells the admin to update it (pickNode()).
     *
     * @return string|null
     */
    public static function scannerVersion(): ?string
    {
        try {
            $version = self::execRawCommand(self::TX_SCANNER_BIN . ' --version', 10);
        } catch (Throwable) {
            return null;
        }

        return preg_match('/^rust_tx_scanner \S+$/D', $version) === 1 ? $version : null;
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
     * The scanner's command line for a command to this Rpc's node.
     *
     * @param string $command
     * @return string
     * @throws GuzzleException|RuntimeException|JsonException
     */
    protected function commandLine(string $command): string
    {
        if (!isset($this->command)) {
            $this->setGRpcNode();
            $this->command = self::txScannerPath() . ' --grpc ' . escapeshellarg($this->gRpcNode);
        }

        return $this->command . ' ' . $command;
    }

    /**
     * @param string $command
     * @return string
     * @throws GuzzleException|RuntimeException|JsonException
     */
    protected function execCommand(string $command): string
    {
        return self::execRawCommand($this->commandLine($command), $this->timeoutSec);
    }

    /**
     * A command's answer, as $read takes it from what the scanner said: every command to the node goes
     * through here (\Application\Rpc is told of those that fail).
     *
     * @param string $command
     * @param callable(string): mixed $read
     * @return mixed
     * @throws GuzzleException|RuntimeException|JsonException
     */
    protected function call(string $command, callable $read): mixed
    {
        return $read($this->execCommand($command));
    }

    /**
     * A command's answer, as call() gives it (see callEach() for several nodes at once).
     *
     * @param string $command
     * @param callable(string): mixed $read
     * @return mixed
     * @throws GuzzleException|RuntimeException|JsonException
     */
    public function answer(string $command, callable $read): mixed
    {
        return $this->call($command, $read);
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
        $started = hrtime(true);
        exec(self::timeLimited($command, $timeoutSec), $output, $exitCode);

        return self::outcome($command, $timeoutSec, $exitCode, implode(PHP_EOL, $output), hrtime(true) - $started);
    }

    /**
     * A command of the scanner, with its time limit: the scanner puts none on its requests to the node,
     * so one whose connection died mid-answer held the run - and its lock - forever. It is told to stop
     * past $timeoutSec (SIGTERM, which ends it at once), and killed 10 s later if it has not.
     *
     * @param string $command
     * @param int $timeoutSec
     * @return string
     */
    protected static function timeLimited(string $command, int $timeoutSec): string
    {
        return '/usr/bin/timeout -k 10 ' . $timeoutSec . ' ' . $command . ' 2>&1';
    }

    /**
     * What a call of the scanner that ended with $exitCode gave: its output, or the error it is.
     *
     * @param string $command
     * @param int $timeoutSec its time limit (timeLimited())
     * @param int $exitCode
     * @param string $outputStr its output, the lines joined by PHP_EOL, each without the white space it ended with
     * @param int|float $tookNs how long it took
     * @return string
     * @throws RpcException
     */
    protected static function outcome(string $command, int $timeoutSec, int $exitCode, string $outputStr, int|float $tookNs): string
    {
        // 124: stopped by timeout. 137: killed, by timeout after those 10 s, or from outside (the
        // OOM killer) - which the time it took tells apart.
        if ($exitCode === 124 || ($exitCode === 137 && $tookNs >= $timeoutSec * 1e9)) {
            throw new RpcException(
                $command,
                'The scanner did not finish within ' . $timeoutSec . ' s and was stopped. The node did not ' .
                'answer, kept turning the requests away (the scanner sends a request turned away again for up ' .
                'to about 40 s), or cannot serve what it was asked in that time: at most a scan of ' .
                'COIN_SYNC_BLOCK_STEP blocks, which then has to be smaller.' . ($outputStr === '' ? '' : ' Output: ' . $outputStr),
                true
            );
        }
        if ($exitCode !== 0) {
            throw new RpcException($command, $outputStr);
        }

        return $outputStr;
    }

    /**
     * Commands to several nodes at once, each as call() would make it, within its Rpc's time limit:
     * what each answered, as its $read takes it, or what it failed with. Takes as long as the slowest,
     * rather than all of them one after another.
     *
     * @param array<array-key, array{0: Rpc, 1: string, 2: callable(string): mixed}> $calls the Rpc, the
     *        command and its $read, by a key of the caller's
     * @return array<array-key, mixed> by the same keys, in the same order: each answer, or a Throwable
     */
    public static function callEach(array $calls): array
    {
        $outcomes = $running = [];
        $started = hrtime(true);
        foreach ($calls as $key => [$rpc, $command]) {
            $outcomes[$key] = null;
            try {
                $line = $rpc->commandLine($command);
                $process = proc_open(self::timeLimited($line, $rpc->timeoutSec), [1 => ['pipe', 'w']], $pipes);
                if ($process === false) {
                    throw new RuntimeException('RPC: the scanner can\'t be started');
                }
            } catch (Throwable $e) {
                $outcomes[$key] = $e;
                continue;
            }
            stream_set_blocking($pipes[1], false);
            $running[$key] = ['process' => $process, 'pipe' => $pipes[1], 'line' => $line, 'output' => ''];
        }
        while ($running !== []) {
            $read = array_column($running, 'pipe');
            $write = $except = null;
            if (stream_select($read, $write, $except, 1) === false) {
                usleep(100000);
            }
            foreach ($running as $key => $one) {
                $running[$key]['output'] .= (string)stream_get_contents($one['pipe']);
                if (!feof($one['pipe'])) {
                    continue;
                }
                fclose($one['pipe']);
                $exitCode = proc_close($one['process']);
                // As exec() gives it to execRawCommand(): the lines without the white space each ended with.
                $lines = explode("\n", $running[$key]['output']);
                if (end($lines) === '') {
                    array_pop($lines);
                }
                [$rpc, , $read] = $calls[$key];
                try {
                    $outcomes[$key] = $read(self::outcome(
                        $one['line'],
                        $rpc->timeoutSec,
                        $exitCode,
                        implode(PHP_EOL, array_map(rtrim(...), $lines)),
                        hrtime(true) - $started
                    ));
                } catch (Throwable $e) {
                    $outcomes[$key] = $e;
                }
                unset($running[$key]);
            }
        }

        return $outcomes;
    }

    /**
     * The scanner's command for a scan (scanTXRange()).
     *
     * @param int $startBlock
     * @param int $blockCount
     * @param bool $all every block, not only those with a note to the registrar
     * @return string
     */
    public static function scanCommand(int $startBlock, int $blockCount, bool $all = false): string
    {
        return 'scan ' . $startBlock . ' ' . $blockCount . ($all ? ' 1' : '');
    }

    /**
     * The scanner's command for a block's hash (getBlockHash()).
     *
     * @param int $blockId
     * @return string
     */
    public static function blockHashCommand(int $blockId): string
    {
        return 'blockhash ' . $blockId;
    }

    /**
     * A scan as the scanner gives it (scanTXRange()).
     *
     * @param string $output
     * @return array
     * @throws RuntimeException|JsonException
     */
    public static function scanAnswer(string $output): array
    {
        $scan = json_decode($output, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($scan)) {
            throw new RuntimeException('RPC: Got wrong \'scan\' response: ' . json_encode($scan));
        }

        return $scan;
    }

    /**
     * A block's hash as the scanner gives it (getBlockHash()).
     *
     * @param string $output
     * @return string
     * @throws RuntimeException
     */
    public static function blockHashAnswer(string $output): string
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $output) !== 1) {
            throw new RuntimeException('RPC: Got wrong \'blockhash\' response: ' . json_encode($output));
        }

        return $output;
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
        return $this->call(self::scanCommand($startBlock, $blockCount, $all), self::scanAnswer(...));
    }

    /**
     * The height of the node's newest block, or null when the node gave something else.
     *
     * @return int|null
     * @throws GuzzleException|RuntimeException|JsonException
     */
    public function getBlockCount(): ?int
    {
        return $this->call(
            'blockcount',
            static fn(string $blockCount): ?int => is_numeric($blockCount) ? (int)$blockCount : null
        );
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
        return $this->call(self::blockHashCommand($blockId), self::blockHashAnswer(...));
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
        return $this->call('syncstatus', static function (string $output): array {
            $status = json_decode($output, true, 2, JSON_THROW_ON_ERROR);
            if (!is_array($status) || !is_int($status['block_height'] ?? null) ||
                !is_int($status['estimated_height'] ?? null) || !is_bool($status['is_synced'] ?? null)) {
                throw new RuntimeException('RPC: Something is wrong with syncstatus: ' . json_encode($status));
            }

            return $status;
        });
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
