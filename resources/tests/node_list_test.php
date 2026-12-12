<?php declare(strict_types=1);

// Rpc::publicNodes() and the node an indexer with no GRPC_NODE reads (Rpc::setGRpcNode()), against a
// stand-in for the node list service (NODE_LIST_URL, Nodus) served by php -S: the request made for
// each network; the nodes kept - gRPC, a host name or IPv4 address and a port, no .onion, an uptime
// and a latency that are numbers - and their order, by uptime over 30 days counted from when the list
// first saw them, then by latency; one of the first five taken, GRPC_NODE when it is set without the
// list asked; whose node one is (Rpc::operator()), and the nodes of an operator left out of the pick
// (Rpc::avoid()) while the list has others; a list that fails, answers no list, or has no gRPC node.

const PORT_LIST = 18617;
const NODE_LIST_URL = 'http://127.0.0.1:' . PORT_LIST . '/api/v1.0/nodes';
const RELEASE_TYPE = 'test';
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
        $grpc('c.example.org', 9067, 100, 300),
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
        'd.example.net:443', 'e.example.net:443',
    ], 'by uptime, then latency; host names lowercased; the others left out: ' . json_encode($nodes));
    check($nodes[0] === ['host' => 'c.example.org', 'port' => 9067, 'uptime' => 100.0, 'latency' => 300.0] &&
        $nodes[6]['uptime'] === 40.25, 'uptime and latency as numbers: ' . json_encode($nodes[0]));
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

    section('whose node it is: its host\'s last two labels, or its address');
    foreach ([
        'eu.zec.rocks:443' => 'zec.rocks', 'https://Na.Zec.Rocks:443/' => 'zec.rocks', 'zec.rocks' => 'zec.rocks',
        '203.0.113.5:443' => '203.0.113.5', '[2001:db8::1]:443' => '2001:db8::1', 'localhost:9067' => 'localhost',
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
    check(array_diff(array_keys($taken), ['c.example.org:9067', '203.0.113.5:443', 'd.example.net:443', 'e.example.net:443']) === [] &&
        count($taken) > 1, 'none of example.com\'s, one of the four others: ' . json_encode(array_keys($taken)));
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
} finally {
    stopProcess($server);
}

done();
