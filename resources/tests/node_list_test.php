<?php declare(strict_types=1);

// Rpc::publicNodes() and the node an indexer with no GRPC_NODE reads (Rpc::setGRpcNode()), against a
// stand-in for the node list service (NODE_LIST_URL, Nodus) served by php -S: the request made for
// each network; the nodes kept - gRPC, a host name or IPv4 address and a port, no .onion, an uptime
// and a latency that are numbers - and their order, by uptime over 30 days counted from when the list
// first saw them, then by latency; one of the first five taken, GRPC_NODE when it is set without the
// list asked; when the list first saw each, null when it does not say; whose node one is
// (Rpc::operator(): every address one operator's, three labels under ts.net or co.uk), and the nodes of
// an operator left out of the pick (Rpc::avoid()) while the list has others; a list that fails, answers
// no list, or has no gRPC node; the list kept (NODE_LIST_CACHE_FILE): not read again while it is young,
// taken while the list cannot be read and it is not too old, and logged then, one for each network.
// The order an indexer tries the list's nodes in (Rpc::listCandidates()): the first five, at random,
// one of each operator first, none of an operator avoided while the list has others.

const PORT_LIST = 18617;
const NODE_LIST_URL = 'http://127.0.0.1:' . PORT_LIST . '/api/v1.0/nodes';
const RELEASE_TYPE = 'test';
// The list taken in place of one that cannot be read is logged (logEvent()).
const DEBUG = true;
require __DIR__ . '/bootstrap.php';
require BASE . '/include/functions.php';

use Indexer\Rpc;

$dir = getenv('TEST_TMP') . '/node-list';
@mkdir($dir);
// What the list answers: its status and body, from $dir/answer.json; each request's body appended to
// $dir/requests.
file_put_contents($dir . '/list.php', <<<'PHP'
<?php
$dir = getenv('LIST_DIR');
file_put_contents($dir . '/requests', file_get_contents('php://input') . "\n", FILE_APPEND);
$answer = json_decode(file_get_contents($dir . '/answer.json'), true);
http_response_code($answer['status']);
header('Content-Type: application/json');
echo $answer['body'];
PHP);
$answer = static fn(int $status, string $body): int => file_put_contents($dir . '/answer.json', json_encode(['status' => $status, 'body' => $body]));
$requests = static fn(): array => array_map(
    static fn(string $line): mixed => json_decode($line, true),
    array_values(array_filter(explode("\n", (string)@file_get_contents($dir . '/requests'))))
);
$list = static fn(array $nodes): int => $answer(200, json_encode(['nodes' => $nodes]));
$grpc = static fn(string $host, int $port, float|int $uptime, float|int $latency): array =>
    ['host' => $host, 'port' => $port, 'type' => 'indexer', 'protocol' => 'grpc', 'online' => 1, 'latency' => $latency,
        'chain_name' => 'main', 'block_height' => 3600000, 'up_30d_c' => $uptime];
$thrown = static function (callable $f): ?Throwable {
    try {
        $f();
    } catch (Throwable $e) {
        return $e;
    }
    return null;
};

$answer(200, '{}');
$server = spawn(['php', '-S', '127.0.0.1:' . PORT_LIST, $dir . '/list.php'], ['LIST_DIR' => $dir]);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', PORT_LIST) === false; $i++) {
    usleep(100000);
}
try {
    section('the nodes kept, the most reliable first');
    $list([
        $grpc('a.example.com', 443, 99.5, 50),
        $grpc('b.example.com', 443, 99.5, 20.5),
        ['first_seen' => 1767850767] + $grpc('c.example.org', 9067, 100, 300),
        ['first_seen' => '1767850767'] + $grpc('f.example.org', 9067, 10, 300),
        $grpc('203.0.113.5', 443, 90, 10),
        $grpc('UPPER.Example.COM', 443, 95, 30),
        $grpc('d.example.net', 443, 50, 5),
        $grpc('e.example.net', 443, 40.25, 5),
        // Not kept: P2P, Tor, what is no host name, no port, no number.
        ['protocol' => 'p2p'] + $grpc('p2p.example.com', 8233, 100, 1),
        $grpc('abcdefghijklmnop.onion', 443, 100, 1),
        $grpc("evil.example.com;touch /tmp/x", 443, 100, 1),
        $grpc('evil.example.com --ivk x', 443, 100, 1),
        $grpc('-x.example.com', 443, 100, 1),
        $grpc('2001:db8::1', 443, 100, 1),
        $grpc('port0.example.com', 0, 100, 1),
        $grpc('port70000.example.com', 70000, 100, 1),
        ['port' => '443'] + $grpc('portstring.example.com', 443, 100, 1),
        ['up_30d_c' => null] + $grpc('nouptime.example.com', 443, 100, 1),
        ['latency' => '1'] + $grpc('latencystring.example.com', 443, 100, 1),
        ['host' => null] + $grpc('x', 443, 100, 1),
        'not a node',
    ]);
    $nodes = Rpc::publicNodes();
    check(array_map(static fn(array $n): string => $n['host'] . ':' . $n['port'], $nodes) === [
        'c.example.org:9067', 'b.example.com:443', 'a.example.com:443', 'upper.example.com:443', '203.0.113.5:443',
        'd.example.net:443', 'e.example.net:443', 'f.example.org:9067',
    ], 'by uptime, then latency; host names lowercased; the others left out: ' . json_encode($nodes));
    check($nodes[0] === ['host' => 'c.example.org', 'port' => 9067, 'uptime' => 100.0, 'latency' => 300.0, 'first_seen' => 1767850767] &&
        $nodes[6]['uptime'] === 40.25, 'uptime and latency as numbers, when the list first saw it: ' . json_encode($nodes[0]));
    check($nodes[1]['first_seen'] === null && $nodes[7]['first_seen'] === null, 'first_seen not given, or not a number: null');
    check($requests() === [['chain' => 'main', 'include_data' => true, 'count' => 200]],
        'one request, for mainnet, with the data up_30d_c is in: ' . json_encode($requests()));

    section('the network asked for');
    Rpc::publicNodes('testnet');
    check(($requests()[1]['chain'] ?? null) === 'test', 'testnet: the list\'s "test"');
    $e = $thrown(static fn() => Rpc::publicNodes('regtest'));
    check($e instanceof RuntimeException && str_contains($e->getMessage(), 'no gRPC node list for network "regtest"') &&
        count($requests()) === 2, 'another: refused, the list not asked: ' . ($e?->getMessage() ?? 'nothing thrown'));

    section('no GRPC_NODE: one of the first five');
    $top5 = ['c.example.org:9067', 'b.example.com:443', 'a.example.com:443', 'upper.example.com:443', '203.0.113.5:443'];
    $taken = [];
    for ($i = 0; $i < 40; $i++) {
        $taken[(new Rpc(''))->getGRpcNode()] = true;
    }
    check(array_diff(array_keys($taken), $top5) === [] && count($taken) > 1,
        'each one of the five, not always the same: ' . json_encode(array_keys($taken)));
    $before = count($requests());
    $rpc = new Rpc('');
    $first = $rpc->getGRpcNode();
    check($rpc->getGRpcNode() === $first && count($requests()) === $before + 1, 'taken once for the Rpc, the list asked once');
    check((new Rpc('node.example.com:9067'))->getGRpcNode() === 'node.example.com:9067' && count($requests()) === $before + 1,
        'GRPC_NODE set: that node, the list not asked');

    section('the nodes an indexer tries, in order: the first five at random, one of each operator first');
    // The first five are of three operators: example.org, example.com (three) and an address.
    $orders = [];
    $firstOk = true;
    for ($i = 0; $i < 40; $i++) {
        $order = Rpc::listCandidates();
        $orders[json_encode($order)] = true;
        $sorted = $order;
        sort($sorted);
        $top5Sorted = $top5;
        sort($top5Sorted);
        $ops = array_map(static fn(string $node): string => Rpc::operator($node), $order);
        $firstOk = $firstOk && $sorted === $top5Sorted && count(array_unique(array_slice($ops, 0, 3))) === 3 &&
            array_slice($ops, 3) === ['example.com', 'example.com'];
    }
    check($firstOk, 'each time the five, the first three of three operators, the two left of example.com\'s after them');
    check(count($orders) > 3, 'not always in the same order: ' . count($orders) . ' orders in 40');
    $order = Rpc::listCandidates(crc32('example.com'));
    $ops = array_map(static fn(string $node): string => Rpc::operator($node), $order);
    check(count($order) === 5 && !in_array('example.com', $ops, true) && count(array_unique(array_slice($ops, 0, 3))) === 3,
        'example.com avoided: the five of the others, one of each of their three operators first: ' . json_encode($order));

    section('whose node it is: its host\'s last two labels, three under ts.net or co.uk; every address one operator\'s');
    foreach ([
        'eu.zec.rocks:443' => 'zec.rocks', 'https://Na.Zec.Rocks:443/' => 'zec.rocks', 'zec.rocks' => 'zec.rocks',
        '203.0.113.5:443' => '[address]', '198.51.100.7' => '[address]', '[2001:db8::1]:443' => '[address]',
        'localhost:9067' => 'localhost', 'zazser.magpie-forel.ts.net:443' => 'magpie-forel.ts.net',
        'a.b.alice.ts.net' => 'alice.ts.net', 'ts.net' => 'ts.net', 'lwd.example.co.uk:443' => 'example.co.uk',
        'example.co.uk' => 'example.co.uk', 'a.node.com.au' => 'node.com.au', 'node.co' => 'node.co', 'x.example.net' => 'example.net',
    ] as $node => $operator) {
        check(Rpc::operator($node) === $operator, $node . ': ' . $operator . ', got ' . Rpc::operator($node));
    }
    check(Rpc::hostPort('https://Zec.Rocks:443/') === 'zec.rocks:443' && Rpc::hostPort('zec.rocks:443') === 'zec.rocks:443',
        'host:port, lowercased, without a scheme');

    section('an operator avoided: one of the first five of the others, while the list has others');
    $taken = [];
    for ($i = 0; $i < 40; $i++) {
        $rpc = new Rpc('');
        $rpc->avoid(crc32('example.com'));
        $taken[$rpc->getGRpcNode()] = true;
    }
    check(array_diff(array_keys($taken), ['c.example.org:9067', '203.0.113.5:443', 'd.example.net:443', 'e.example.net:443',
            'f.example.org:9067']) === [] && count($taken) > 1,
        'none of example.com\'s, one of the five others: ' . json_encode(array_keys($taken)));
    $rpc = new Rpc('');
    $rpc->avoid(null);
    check(in_array($rpc->getGRpcNode(), $top5, true), 'none avoided: one of the first five, as before');
    $list([$grpc('a.example.com', 443, 99, 5), $grpc('b.example.com', 443, 98, 5)]);
    $rpc = new Rpc('');
    $rpc->avoid(crc32('example.com'));
    check(in_array($rpc->getGRpcNode(), ['a.example.com:443', 'b.example.com:443'], true), 'the list has no other: one of it all the same');
    $rpc = new Rpc('node.example.com:9067');
    $rpc->avoid(crc32('example.com'));
    check($rpc->getGRpcNode() === 'node.example.com:9067', 'GRPC_NODE set: that node, whoever\'s it is');

    section('a list that fails, answers no list, or has no gRPC node');
    $answer(500, '');
    $e = $thrown(static fn() => Rpc::publicNodes());
    check($e instanceof RuntimeException && $e->getMessage() === 'RPC: Can\'t get the node list from ' . NODE_LIST_URL,
        'an error: ' . ($e?->getMessage() ?? 'nothing thrown'));
    $answer(200, '{"error": "busy"}');
    $e = $thrown(static fn() => Rpc::publicNodes());
    check($e instanceof RuntimeException && str_contains($e->getMessage(), 'Can\'t get the node list'), 'no `nodes`: the same');
    $answer(200, '{"nodes": "none"}');
    $e = $thrown(static fn() => Rpc::publicNodes());
    check($e instanceof RuntimeException && str_contains($e->getMessage(), 'Can\'t get the node list'), '`nodes` not a list: the same');
    $answer(200, 'not json');
    check($thrown(static fn() => Rpc::publicNodes()) !== null, 'not JSON: an error');
    $list([['protocol' => 'p2p'] + $grpc('p2p.example.com', 8233, 100, 1), $grpc('abcdefghijklmnop.onion', 443, 100, 1)]);
    check(Rpc::publicNodes() === [], 'no gRPC node: none');
    $e = $thrown(static fn() => (new Rpc(''))->getGRpcNode());
    check($e instanceof RuntimeException && $e->getMessage() === 'RPC: the list provider has no mainnet gRPC node',
        'and none to read: ' . ($e?->getMessage() ?? 'nothing thrown'));
    check(!is_file(NODE_LIST_CACHE_FILE), 'NODE_LIST_CACHE_SEC and NODE_LIST_FALLBACK_SEC 0: nothing kept');

    section('the list kept: not read again while young, taken while the list cannot be read and it is not too old');
    $hosts = static fn(array $nodes): array => array_map(static fn(array $n): string => $n['host'] . ':' . $n['port'], $nodes);
    $errorLog = WORKLOGS_PATH . '/' . PROJECT_NAME . '-node-list.error.log';
    @unlink($errorLog);
    $list([$grpc('k1.example.com', 443, 99, 5)]);
    $before = count($requests());
    check($hosts(Rpc::publicNodes('mainnet', 600, 3600)) === ['k1.example.com:443'] && count($requests()) === $before + 1 &&
        is_file(NODE_LIST_CACHE_FILE), 'read, and kept');
    $list([$grpc('k2.example.com', 443, 99, 5)]);
    check($hosts(Rpc::publicNodes('mainnet', 600, 3600)) === ['k1.example.com:443'] && count($requests()) === $before + 1,
        'younger than $cacheSec: the one kept, the list not read');
    check($hosts(Rpc::publicNodes('mainnet', 0, 3600)) === ['k2.example.com:443'] && count($requests()) === $before + 2,
        'older: the list read, and kept');
    $answer(500, '');
    check($hosts(Rpc::publicNodes('mainnet', 0, 3600)) === ['k2.example.com:443'] && count($requests()) === $before + 3,
        'the list failing: the one kept, read the list first');
    check(str_contains((string)@file_get_contents($errorLog), 'Node list: The node list could not be read (RPC: Can\'t get the node list from ' .
        NODE_LIST_URL . '): the one read 0 min ago is taken'), 'and logged: ' . trim((string)@file_get_contents($errorLog)));
    $e = $thrown(static fn() => Rpc::publicNodes('mainnet', 0, 0));
    check($e instanceof RuntimeException && str_contains($e->getMessage(), 'Can\'t get the node list'), '$fallbackSec 0: the error');
    $kept = json_decode((string)file_get_contents(NODE_LIST_CACHE_FILE), true);
    $kept['mainnet']['time'] = time() - 3600;
    file_put_contents(NODE_LIST_CACHE_FILE, json_encode($kept));
    $e = $thrown(static fn() => Rpc::publicNodes('mainnet', 0, 3600));
    check($e instanceof RuntimeException && str_contains($e->getMessage(), 'Can\'t get the node list'), 'kept too long ago: the error');
    $kept['mainnet']['time'] = time() + 60;
    file_put_contents(NODE_LIST_CACHE_FILE, json_encode($kept));
    $e = $thrown(static fn() => Rpc::publicNodes('mainnet', 600, 3600));
    check($e instanceof RuntimeException, 'kept "later than now" (a clock set back): not taken');
    $list([$grpc('t1.example.com', 443, 99, 5)]);
    check($hosts(Rpc::publicNodes('testnet', 600, 3600)) === ['t1.example.com:443'] && (array_slice($requests(), -1)[0]['chain'] ?? null) === 'test',
        'testnet: a list of its own, read');
    $list([$grpc('k3.example.com', 443, 99, 5)]);
    check($hosts(Rpc::publicNodes('mainnet', 600, 3600)) === ['k3.example.com:443'] &&
        $hosts(Rpc::publicNodes('testnet', 600, 3600)) === ['t1.example.com:443'], 'kept apart, each by its network');
    file_put_contents(NODE_LIST_CACHE_FILE, 'not json');
    check($hosts(Rpc::publicNodes('mainnet', 600, 3600)) === ['k3.example.com:443'], 'a file that is not as written: the list read');
    @unlink(NODE_LIST_CACHE_FILE);
} finally {
    stopProcess($server);
}

done();
