<?php declare(strict_types=1);

// What `indexer.php sync` makes of a node that does not follow the chain (nodeLag(),
// watchNodeLag()): a node that does not answer, says it is not synced, has an old newest block or
// one the scanner cannot read (a network upgrade it does not know), has not reached the newest
// checkpoint, and blocks to sync that cannot be read while the newest one can. Each is recorded on
// the first run, told once it has lasted INDEXER_NODE_ALERT_SEC, again every SYNC_STALL_REMIND_SEC,
// and cleared by a run that reads what there is to read. A scanner that does not end, stopped at
// SCANNER_TIMEOUT_SEC, killed when it does not stop, taken for a node that cannot be read. The
// anchored root /v1.0/info caches dropped by a run that stores checkpoints, and only by one.
// Runs a copy of the indexer with a test config under TEST_TMP, on the database of run.sh, with a
// fake rr-proxy, a fake anchor endpoint and a fake scanner (fake_scanner.php).

require __DIR__ . '/bootstrap.php';

const PORT_ANCHOR = 18616;

$tmp = getenv('TEST_TMP');
$logs = $tmp . '/watch-logs';
$sock = $tmp . '/watch-rr.sock';
$idx = indexerCopy($tmp . '/watch', 'unix://' . $sock, $logs, 2);
// Short, for the scanner that does not end below.
file_put_contents($idx . '/config/test.inc.php', "const SCANNER_TIMEOUT_SEC = 5;\n", FILE_APPEND);
@mkdir($tmp . '/fanchor-watch');
$rrProxy = static fn(string $root): mixed =>
    spawn(['php', __DIR__ . '/fake_rrproxy.php', $sock, $tmp . '/watch-rr.ops', $root]);
$procs = [
    'rr' => $rrProxy(str_repeat('0', 64)),
    'anchor' => spawn(['php', '-S', '127.0.0.1:' . PORT_ANCHOR, __DIR__ . '/fake_anchor.php'], ['FANCHOR_DIR' => $tmp . '/fanchor-watch',
        'FANCHOR_VENDOR' => $idx . '/vendor', 'FANCHOR_ABI' => $idx . '/resources/evm-anchor.abi']),
];
usleep(800000);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = mysqli_init();
$db->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, true);
[$dbHost, $dbPort] = explode(':', DB_CONFIG['host']);
$db->real_connect($dbHost, DB_CONFIG['user'], DB_CONFIG['pass'], DB_CONFIG['db_name'], (int)$dbPort);

$param = static fn(string $p): ?int => $db->query("SELECT value FROM params WHERE param = '$p'")->fetch_row()[0] ?? null;
$clean = static function () use ($db, $idx): void {
    exec('php ' . escapeshellarg($idx . '/indexer.php') . ' clean confirm 2>&1', $out, $rc);
    if ($rc !== 0) {
        throw new RuntimeException('clean: ' . implode("\n", $out));
    }
    $db->query('DELETE FROM rpc_list');
    $db->query("INSERT INTO rpc_list (chain_id, rpc_url, issue_ts) VALUES (56, 'http://127.0.0.1:" . PORT_ANCHOR . "/', 1)");
    $db->query("DELETE FROM params WHERE param IN ('node_lag_since', 'node_lag_told')");
};
/** The anchor's tip. Checkpoint 1 is at block 1100 (see fake_anchor.php). */
$anchor = static fn(int $tip): mixed => file_put_contents($tmp . '/fanchor-watch/state.json',
    json_encode(['tip' => $tip, 'epoch' => 2]));
/** One sync run against a node in this state: what it wrote to the error log. */
$run = static function (array $node) use ($idx, $logs): string {
    fakeNode($idx, $node);
    @unlink($idx . '/resources/fake_scanner.calls');
    $log = $logs . '/zNS-indexer.error.log';
    clearstatcache();
    $from = is_file($log) ? filesize($log) : 0;
    exec('timeout 60 php ' . escapeshellarg($idx . '/indexer.php') . ' sync 2>&1');
    clearstatcache();

    return is_file($log) ? (string)file_get_contents($log, false, null, $from) : '';
};
$calls = static fn(): array => is_file($idx . '/resources/fake_scanner.calls')
    ? file($idx . '/resources/fake_scanner.calls', FILE_IGNORE_NEW_LINES) : [];
$unreadable = 'invalid consensus branch id 0x77190ad9';

try {
    $anchor(0);
    $clean();

    section('a node that follows the chain, nothing to sync');
    check($run([]) === '' && $param('node_lag_since') === null, 'no error, nothing recorded');
    check(array_slice($calls(), 0, 3) === ['syncstatus', 'scan 1000 1 1', 'blockcount'], 'its newest block was read');
    // Then the pre-scan (see prescan_test.php): from block 2 up to COIN_MAX_REORG_DEPTH below the tip,
    // the one the run has read (the blockcount above).
    check(array_slice($calls(), 3, 1) === ['scan 2 1 1'] && $param('prescan_block') === 900,
        'then the pre-scan read on from block 2, up to block 900');
    check(array_count_values($calls())['blockcount'] === 1, 'the node\'s tip asked once');

    foreach ([
        'does not answer' => [['down' => true], 'The node cannot be read: Error: Failed to connect to gRPC server.'],
        'says it is not synced' => [['synced' => false], 'The node is still syncing (block 1000 of 1500)'],
        'has an old newest block' => [['age' => 1300], 'The node is behind: its newest block, #1000, is from'],
        'gives blocks the scanner cannot read' => [['unreadable' => [900, 2000]], 'The node cannot be read: Error: Failed to parse transaction'],
    ] as $what => [$node, $message]) {
        section('a node that ' . $what);
        $db->query("DELETE FROM params WHERE param IN ('node_lag_since', 'node_lag_told')");
        $log = $run($node);
        check(str_contains($log, $message), 'logged: ' . $message);
        check(abs($param('node_lag_since') - time()) < 30 && $param('node_lag_told') === null, 'recorded, not told yet');
        check(!str_contains($log, 'FATAL'), 'not FATAL: the next run tries again');
        $db->query("UPDATE params SET value = value - 900 WHERE param = 'node_lag_since'");
        $run($node);
        $told = $param('node_lag_told');
        check($told !== null, 'told once it has lasted INDEXER_NODE_ALERT_SEC');
        $db->query("UPDATE params SET value = value - 100 WHERE param = 'node_lag_told'");
        $run($node);
        check($param('node_lag_told') === $told - 100, 'not told again before SYNC_STALL_REMIND_SEC');
        $db->query("UPDATE params SET value = value - 21600 WHERE param = 'node_lag_told'");
        $run($node);
        check($param('node_lag_told') >= $told, 'told again after it');
        $log = $run([]);
        check($log === '' && $param('node_lag_since') === null && $param('node_lag_told') === null, 'over: cleared');
    }
    check($run(['age' => 1100]) === '' && $param('node_lag_since') === null, 'a newest block 18 min old is recent enough');

    // A scanner that does not end, as one does on a connection to the node that died mid-answer: it
    // sets no time limit on its requests. One that ends on SIGTERM, then one that does not.
    $scanner = $idx . '/resources/rust_tx_scanner';
    foreach ([
        'stopped at SCANNER_TIMEOUT_SEC' => ['', 5, 15],
        'that ignores SIGTERM: killed 10 s later' => ["trap '' TERM\n", 15, 25],
    ] as $what => [$trap, $from, $to]) {
        section('a scanner that does not end, ' . $what);
        $db->query("DELETE FROM params WHERE param IN ('node_lag_since', 'node_lag_told')");
        file_put_contents($scanner, "#!/bin/sh\n" . $trap . 'echo $$ > ' . escapeshellarg($tmp . '/watch-hang.pid') . "\nsleep 60\necho done\n");
        $t = microtime(true);
        $log = $run([]);
        $took = microtime(true) - $t;
        check($took >= $from && $took < $to, 'the run ended ' . $from . ' s on, not when the scanner would have: ' . round($took, 1) . ' s');
        check(str_contains($log, 'The node cannot be read: The scanner did not finish within 5 s and was stopped.'),
            'logged as a node that cannot be read, with the time limit');
        check(abs($param('node_lag_since') - time()) < 60 && !str_contains($log, 'FATAL'), 'recorded, not FATAL: the next run tries again');
        $pid = trim((string)@file_get_contents($tmp . '/watch-hang.pid'));
        check($pid !== '' && !file_exists('/proc/' . $pid), 'the scanner is gone');
    }
    copy(__DIR__ . '/fake_scanner.php', $scanner);
    check($run([]) === '' && $param('node_lag_since') === null, 'a scanner that ends again: no error, cleared');

    section('the newest checkpoint is above the node');
    $anchor(1);
    // The anchored root /v1.0/info cached before checkpoint 1 came: a root it would set the state the
    // sync moves to against, for up to ANCHOR_CACHE_TTL_SEC.
    $rootCache = $idx . '/resources/api_anchored_root_cache.txt';
    file_put_contents($rootCache, str_repeat('0', 64));
    $log = $run(['tip' => 950]);
    check(!file_exists($rootCache), 'checkpoint 1 stored: the anchored root /v1.0/info cached dropped');
    check(str_contains($log, 'The node is at block 950, below block 1100 of the newest checkpoint the chain has anchored.') &&
        $param('node_lag_since') !== null, 'recorded');
    check(str_contains($log, 'The node is at block 950, below the checkpoint at block 1100. The sync carries on once the node has it.') &&
        $param('last_processed_coin_block') === 1, 'the run ends before the scan');

    section('blocks to sync that cannot be read, while the newest one can');
    $db->query("DELETE FROM params WHERE param IN ('node_lag_since', 'node_lag_told')");
    // Past block 900, the place the pre-scan reached while the node was at block 1000: the sync reads
    // on from there.
    file_put_contents($rootCache, str_repeat('0', 64));
    $log = $run(['tip' => 2000, 'unreadable' => [950, 1000]]);
    check(str_contains($log, 'The blocks up to 1100 cannot be read: Error: Failed to parse transaction') &&
        str_contains($log, $unreadable), 'logged');
    check(file_exists($rootCache), 'no checkpoint stored: the root /v1.0/info cached kept');
    $since = $param('node_lag_since');
    check($since !== null, 'recorded, although the node follows the chain');
    $db->query("UPDATE params SET value = value - 900 WHERE param = 'node_lag_since'");
    $run(['tip' => 2000, 'unreadable' => [950, 1000]]);
    check($param('node_lag_since') === $since - 900 && $param('node_lag_told') !== null,
        'the next run does not take the node for one that follows the chain before the scan: told');
    check($param('last_processed_coin_block') < 1100, 'nothing is committed past the blocks read');

    section('they can be read again');
    // The tree at checkpoint 1's root, as it is once the commands of the range are in it.
    stopProcess($procs['rr']);
    $procs['rr'] = $rrProxy(hash('sha256', 'root1'));
    usleep(500000);
    $log = $run(['tip' => 2000]);
    check($log === '' && $param('last_processed_coin_block') === 1100, 'synced to the checkpoint, no error');
    check($param('node_lag_since') === null && $param('node_lag_told') === null, 'cleared');
    check(!str_contains(implode("\n", $calls()), 'uview'), 'the calls hold the commands alone');
    check(preg_match('/^scan \d+ \d+ 1$/m', implode("\n", $calls())) === 1, 'the blocks are asked for with their hashes');

    section('the viewing key is in no message to the admin');
    $all = '';
    foreach (glob($logs . '/zNS-indexer.*.log') as $file) {
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
            if (str_contains($line, 'cannot be read:')) {
                $all .= $line . "\n";
            }
        }
    }
    check($all !== '' && !str_contains($all, 'uview1test') && !str_contains($all, '--ivk'), 'what the scanner said alone');
} finally {
    foreach ($procs as $p) {
        stopProcess($p);
    }
}

done();
