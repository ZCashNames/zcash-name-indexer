<?php declare(strict_types=1);

// The pre-scan (PreScan) of `indexer.php sync`: a copy of the indexer with a test config, on the
// database of run.sh, against a fake scanner (fake_scanner.php), a fake anchor endpoint
// (fake_anchor.php) and a fake rr-proxy (fake_rrproxy.php) whose root the test moves on with the
// checkpoints it anchors. The node's chain carries two REGs, in blocks 1150 and 1190; the anchor's
// checkpoints are at block 1100 (idx 1, before both) and at block 1200 (idx 2, after both), and
// later ones at the blocks of the commands the test adds. The copy scans 100 blocks a step
// (COIN_SYNC_BLOCK_STEP), and the scanner's call log shows the steps each run reads.
//
// The pre-scan reads on from the last checkpoint and holds before the first command, reading only
// that block again while it holds, with the block before it for its hash; a checkpoint that comes
// then is synced from the place it reached, not from the checkpoint before, and one at or before the
// place leaves nothing to scan; it keeps COIN_MAX_REORG_DEPTH behind the node's tip; a wrong answer
// of the node leaves the place as it was, a place past the node's tip is not used, and a place the
// node no longer has is dropped, and told; a run that breaks off keeps the steps it scanned;
// PRESCAN_MAX_SEC ends a run's pre-scan, the first step - of one block - always scanned. A root
// check that fails on a range begun past the place rolls the range back and drops the place, and
// the next run scans the range whole: only then is it a FATAL error; read from a node of the node list
// (GRPC_NODE empty), not even then, and the next run reads a node of another operator, FATAL when that
// gives a wrong root too (PARAM_ROOT_MISMATCH_OPERATOR), the operator kept for a day
// (ROOT_MISMATCH_AVOID_SEC) though a root is right, and dropped by the first root right after that. A
// new epoch drops the place.
// The progress lines of a range begun past the place count from there. Two checkpoints synced in one
// run, the place between them: the first leaves nothing to scan, the second is scanned from the
// place on. A node that does not follow the chain gets no pre-scan. PreScan::run() itself refuses a
// database without its last processed block. The history rows the sync writes carry their block's
// hash, as the scanner gave it, and those of a node set up before 1.4.0 get it filled in by the next
// run, COIN_MAX_REORG_DEPTH below the node's tip (fillBlockHashes()), all of a run's blocks or none
// of them.

require __DIR__ . '/bootstrap.php';

const EXPECTED = 2;
const PORT_ANCHOR = 18621;
const PORT_LIST = 18622;

$tmp = getenv('TEST_TMP');
$logs = $tmp . '/prescan-logs';
$sock = $tmp . '/prescan-rr.sock';
$anchorDir = $tmp . '/prescan-anchor';
$rootFile = $tmp . '/prescan-rr.root';
@mkdir($anchorDir);
$idx = indexerCopy($tmp . '/prescan', 'unix://' . $sock, $logs, EXPECTED);
$config = $idx . '/config/test.inc.php';

// The REGs, signed as the front signs them, and paid as their price asks: the `tx` of a block, as
// the scanner prints it.
$A = signer('prescan test owner A');
$reg = static fn(string $name, string $txid): array => [1 => ['tx_hash' => $txid, 'inputs' => [[
    'amount' => TestProtocol::getDomainPrice($name, 'REG'),
    'memo' => memo(['REG', $name, address(0), $A['pub'], 1780000000], $A['sk']),
]]]];
$txAaa = hash('sha256', 'tx aaa');
$txBbb = hash('sha256', 'tx bbb');
$node = ['tip' => 1500, 'tx' => [1150 => $reg('aaa.zcash', $txAaa), 1190 => $reg('bbb.zcash', $txBbb)]];
$setNode = static function (array $change) use (&$node, $idx): void {
    $node = $change + $node;
    fakeNode($idx, $node);
};
$setNode([]);
// The anchor's tip, with any other change to its state, and the root the fake rr-proxy gives: that
// of the checkpoint the sync reaches, unless another is given.
$anchorState = ['tip' => 0, 'epoch' => EXPECTED];
$anchor = static function (int $tip, array $change = [], ?string $root = null) use (&$anchorState, $anchorDir, $rootFile): void {
    $anchorState = ['tip' => $tip] + $change + $anchorState;
    file_put_contents($anchorDir . '/state.json', json_encode($anchorState));
    file_put_contents($rootFile, $root ?? ($tip === 0 ? str_repeat('0', 64) : hash('sha256', 'root' . $tip)));
};
$anchor(0);

$procs = [spawn(['php', __DIR__ . '/fake_rrproxy.php', $sock, $tmp . '/prescan-rr.ops', str_repeat('0', 64), $rootFile])];
$procs[] = spawn(['php', '-S', '127.0.0.1:' . PORT_ANCHOR, __DIR__ . '/fake_anchor.php'], ['FANCHOR_DIR' => $anchorDir,
    'FANCHOR_VENDOR' => $idx . '/vendor', 'FANCHOR_ABI' => $idx . '/resources/evm-anchor.abi']);
usleep(800000);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = mysqli_init();
$db->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, true);
[$dbHost, $dbPort] = explode(':', DB_CONFIG['host']);
$db->real_connect($dbHost, DB_CONFIG['user'], DB_CONFIG['pass'], DB_CONFIG['db_name'], (int)$dbPort);
exec('php ' . escapeshellarg($idx . '/indexer.php') . ' clean confirm 2>&1', $out, $rc);
$db->query('DELETE FROM rpc_list');
$db->query("INSERT INTO rpc_list (chain_id, rpc_url, issue_ts) VALUES (56, 'http://127.0.0.1:" . PORT_ANCHOR . "/', 1)");

// The calls of the scanner in the last run, and the steps it scanned - [first block, count] of each
// `scan` - but the newest block nodeLag() reads first, after `syncstatus`.
$calls = [];
$steps = [];
/** One sync run: what it wrote to the error log, then to the debug log. */
$run = static function () use ($idx, $logs, &$calls, &$steps): string {
    $files = [$logs . '/zNS-indexer.error.log', $logs . '/zNS-indexer.debug.log'];
    clearstatcache();
    $from = array_map(static fn(string $f): int => is_file($f) ? filesize($f) : 0, $files);
    @unlink($idx . '/resources/fake_scanner.calls');
    exec('timeout 120 php ' . escapeshellarg($idx . '/indexer.php') . ' sync 2>&1');
    clearstatcache();
    $out = '';
    foreach ($files as $i => $f) {
        $out .= is_file($f) ? (string)file_get_contents($f, false, null, $from[$i]) : '';
    }
    $calls = is_file($idx . '/resources/fake_scanner.calls')
        ? file($idx . '/resources/fake_scanner.calls', FILE_IGNORE_NEW_LINES) : [];
    $steps = [];
    foreach ($calls as $i => $line) {
        if (preg_match('/^scan (\d+) (\d+) 1$/D', $line, $m) === 1 && ($calls[$i - 1] ?? '') !== 'syncstatus') {
            $steps[] = [(int)$m[1], (int)$m[2]];
        }
    }

    return $out;
};
/** The blocks the steps read, each once, in order. */
$blocks = static fn(array $steps): array => array_values(array_unique(array_merge(
    ...array_map(static fn(array $s): array => range($s[0], $s[0] + $s[1] - 1), $steps)
)));
/** Whether each step but the first reads the last block of the one before it again, for its hash. */
$joined = static function (array $steps): bool {
    for ($i = 1, $n = count($steps); $i < $n; $i++) {
        if ($steps[$i][0] !== $steps[$i - 1][0] + $steps[$i - 1][1] - 1 || $steps[$i][1] > 101) {
            return false;
        }
    }
    return true;
};
$param = static fn(string $p): ?int => $db->query("SELECT value FROM params WHERE param = '$p'")->fetch_row()[0] ?? null;
$place = static fn(): array => [$param('prescan_block'), $param('prescan_base'), $param('prescan_hash32')];
$hash32 = static fn(string $block): int => (int)hexdec(substr(hash('sha256', 'block ' . $block), -8));
$noError = static fn(string $log): bool => !str_contains($log, 'Error') && !str_contains($log, 'Exception');
$domains = static fn(): array => array_column($db->query('SELECT domain_name FROM domains ORDER BY domain_name')->fetch_all(), 0);

try {
    section('from the last checkpoint up to the first command');
    $log = $run();
    check($noError($log), 'the run ends without an error');
    check($place() === [1149, 1, $hash32('1149')] && $param('last_processed_coin_block') === 1,
        'the place: block 1149 (and its hash), reached from block 1; the last processed block not moved');
    check(str_contains($log, 'Holding at block 1149: block 1150 carries a command (REG aaa.zcash, tx ' . $txAaa . ')'),
        'held before block 1150, its command named');
    check($steps[0] === [2, 1] && $joined($steps) && $blocks($steps) === range(2, 1202),
        'from block 2: one block first, then steps of 100, each with the last block of the one before; up to the step of block 1150');
    check($db->query('SELECT COUNT(*) FROM domains')->fetch_row()[0] === 0, 'nothing carried out');

    section('a run with nothing new: the place holds');
    $log = $run();
    check($noError($log) && $place() === [1149, 1, $hash32('1149')], 'the same place');
    check(in_array('blockhash 1149', $calls, true) && $steps === [[1149, 2]],
        'its hash asked; only the block with the command read again, with block 1149 for its hash');
    check(array_count_values($calls)['blockcount'] === 1, 'the node\'s tip asked once: the pre-scan takes the one the run read');

    section('the place at the end of the pre-scan: nothing read');
    $setNode(['tip' => 1249]);
    $log = $run();
    check($noError($log) && $steps === [] && $place() === [1149, 1, $hash32('1149')], 'no block read, the same place');
    $setNode(['tip' => 1500]);

    section('a wrong answer of the node: the place as it was');
    foreach ([
        ['blockhash 1149', '7', 'Got wrong \'blockhash\' response: "7"'],
        ['blockhash 1149', strtoupper(hash('sha256', 'block 1149')), 'Got wrong \'blockhash\' response: "' . strtoupper(hash('sha256', 'block 1149')) . '"'],
        ['blockcount', 'x', 'Got wrong \'blockcount\' response'],
    ] as [$call, $answer, $message]) {
        $setNode(['bad' => [$call => $answer]]);
        $log = $run();
        check(str_contains($log, $message) && $steps === [] && $place() === [1149, 1, $hash32('1149')],
            $call . ' answered ' . json_encode($answer) . ': refused, nothing read, the same place');
    }
    $setNode(['bad' => []]);

    section('a place past the node\'s tip: not used');
    $setNode(['tip' => 1120]);
    $log = $run();
    check($noError($log) && !in_array('blockhash 1149', $calls, true), 'its hash not asked');
    check($steps[0] === [2, 1] && $joined($steps) && $blocks($steps) === range(2, 1020) && $place() === [1020, 1, $hash32('1020')],
        'pre-scanned again from block 2, up to COIN_MAX_REORG_DEPTH below the tip the node has');
    $setNode(['tip' => 1500]);
    $log = $run();
    check($noError($log) && $steps[0] === [1020, 2] && $place() === [1149, 1, $hash32('1149')],
        'then on from there, up to the command once the node has it again');

    section('a checkpoint before the place: nothing to scan');
    $anchor(1);
    $log = $run();
    check($noError($log), 'the run ends without an error');
    check($param('last_processed_coin_block') === 1100 && $place() === [1149, 1100, $hash32('1149')],
        'checkpoint 1100 synced; the place holds on top of it');
    check(str_contains($log, 'No block to scan up to the checkpoint at block 1100: the pre-scan found no command in blocks 2 to 1149') &&
        str_contains($log, 'New SMT root validated: ' . hash('sha256', 'root1')), 'nothing scanned, the root as anchored');
    check($steps === [[1149, 2]], 'no block up to the place read again');

    section('a checkpoint past the place: the rest of its range scanned');
    $anchor(2);
    $log = $run();
    check($noError($log), 'the run ends without an error');
    check(str_contains($log, 'Scanning from block 1150: the pre-scan found no command in blocks 1101 to 1149') &&
        str_contains($log, 'New SMT root validated: ' . hash('sha256', 'root2')), 'scanned from block 1150');
    check($db->query('SELECT domain_name, created_block_id FROM domains ORDER BY domain_name')->fetch_all() ===
        [['aaa.zcash', 1150], ['bbb.zcash', 1190]] && $param('last_processed_coin_block') === 1200,
        'both REGs carried out; checkpoint 1200 synced');
    check($place() === [1400, 1200, $hash32('1400')], 'then pre-scanned from 1200 to 1400, COIN_MAX_REORG_DEPTH below the tip');
    check($steps === [[1149, 52], [1201, 1], [1201, 101], [1301, 100]],
        'blocks 1150 to 1200 in one step, then 1201 to 1400; none past the pre-scan\'s end');

    section('the block hashes of the history rows (fillBlockHashes())');
    $hashes = static fn(): array => $db->query('SELECT domain_name, domain_block_id, domain_block_hash FROM domains_history
        ORDER BY domain_block_id')->fetch_all();
    check($hashes() === [['aaa.zcash', 1150, hash('sha256', 'block 1150')], ['bbb.zcash', 1190, hash('sha256', 'block 1190')]],
        'the sync writes each row with the hash of its block');
    // The rows of a node set up before 1.4.0: no hash. And one fewer than COIN_MAX_REORG_DEPTH blocks
    // below the node's tip, whose block may yet be reorganised away.
    $db->query("UPDATE domains_history SET domain_block_hash = ''");
    $db->query("INSERT INTO domains_history (domain_name, domain_block_id, domain_ts, target_address, owner_pubkey, domain_tx, op,
        nonce, price) VALUES ('young.zcash', 1450, 1, '" . address(0) . "', '" . $A['pub'] . "', '" . hash('sha256', 'tx young') . "',
        'REG', 1, 0)");
    $setNode(['bad' => ['blockhash 1190' => '7']]);
    $log = $run();
    check(str_contains($log, 'Got wrong \'blockhash\' response: "7"') && $hashes() === [['aaa.zcash', 1150, ''], ['bbb.zcash', 1190, ''],
        ['young.zcash', 1450, '']], 'a wrong hash of the scanner for one block: refused, and none filled in');
    $setNode(['bad' => []]);
    $log = $run();
    check($noError($log) && str_contains($log, 'The block hash of 2 block(s) filled in'), 'filled in by the next run, and told');
    check($hashes() === [['aaa.zcash', 1150, hash('sha256', 'block 1150')], ['bbb.zcash', 1190, hash('sha256', 'block 1190')],
        ['young.zcash', 1450, '']], 'blocks 1150 and 1190; not block 1450, less than COIN_MAX_REORG_DEPTH below the tip');
    check(in_array('blockhash 1150', $calls, true) && in_array('blockhash 1190', $calls, true) &&
        !in_array('blockhash 1450', $calls, true), 'each hash asked of the scanner, none for block 1450');
    $log = $run();
    check($noError($log) && !str_contains($log, 'block(s) filled in'), 'the run after it: nothing to fill in yet');
    // More blocks than are asked at once (FILL_BLOCK_HASHES_AT_ONCE, 5): in rounds, those of a round
    // at once, and still all of them or none.
    foreach (range(1151, 1157) as $i => $block) {
        $db->query("INSERT INTO domains_history (domain_name, domain_block_id, domain_ts, target_address, owner_pubkey, domain_tx, op,
            nonce, price) VALUES ('many.zcash', " . $block . ", 1, '" . address(0) . "', '" . $A['pub'] . "', '" .
            hash('sha256', 'tx many ' . $block) . "', 'REG', " . ($i + 1) . ", 0)");
    }
    $many = static fn(): array => $db->query("SELECT domain_block_id, domain_block_hash FROM domains_history
        WHERE domain_name = 'many.zcash' ORDER BY domain_block_id")->fetch_all();
    $times = $idx . '/resources/fake_scanner.times';
    $setNode(['bad' => ['blockhash 1157' => '7'], 'slow' => 0.5]);
    $log = $run();
    check(str_contains($log, 'Got wrong \'blockhash\' response: "7"') && array_column($many(), 1) === array_fill(0, 7, ''),
        'a wrong hash in the second round: none filled in, those of the first round neither');
    $setNode(['bad' => []]);
    @unlink($times);
    $log = $run();
    check($noError($log) && str_contains($log, 'The block hash of 7 block(s) filled in') &&
        $many() === array_map(static fn(int $b): array => [$b, hash('sha256', 'block ' . $b)], range(1151, 1157)),
        'all seven filled in by the next run');
    // The backfill's only: the run asks the hash of the pre-scan's place too.
    $ran = [];
    foreach (is_file($times) ? file($times, FILE_IGNORE_NEW_LINES) : [] as $line) {
        [$block, $start, $end] = explode(' ', $line);
        if ((int)$block >= 1151 && (int)$block <= 1157) {
            $ran[] = [(float)$start, (float)$end];
        }
    }
    $most = 0;
    foreach ($ran as [$start]) {
        $most = max($most, count(array_filter($ran, static fn(array $r): bool => $r[0] <= $start && $start < $r[1])));
    }
    check(count($ran) === 7 && $most === 5, 'asked five at a time, in two rounds (' . count($ran) . ' asked, ' . $most . ' at most at once)');
    $setNode(['slow' => 0]);
    @unlink($times);
    $db->query("DELETE FROM domains_history WHERE domain_name = 'many.zcash'");
    $db->query("DELETE FROM domains_history WHERE domain_name = 'young.zcash'");
    check($place() === [1400, 1200, $hash32('1400')] && $param('last_processed_coin_block') === 1200, 'the sync as it was');

    section('the node reorganised below the place (deeper than COIN_MAX_REORG_DEPTH)');
    $setNode(['fork' => 1350, 'branch' => 'b']);
    $log = $run();
    check(str_contains($log, 'The node has another block 1400 than the one the pre-scan reached (' . hash('sha256', 'block 1400 b') .
        ' now)') && str_contains($log, 'The pre-scan starts again from block 1201.'), 'told');
    check($place() === [1400, 1200, $hash32('1400 b')] && $steps[0] === [1201, 1], 'pre-scanned again from 1201, on the new branch');

    section('a run that breaks off: the steps before it kept');
    $setNode(['tip' => 1700, 'unreadable' => [1550, 1550]]);
    $log = $run();
    check(str_contains($log, 'invalid consensus branch id 0x77190ad9') && $steps === [[1400, 2], [1401, 101], [1501, 100]] &&
        $place() === [1501, 1200, $hash32('1501 b')], 'the scanner\'s error told; the place at block 1501, the end of the last step scanned');
    $setNode(['unreadable' => [1, 0]]);
    $log = $run();
    check($noError($log) && $steps === [[1501, 2], [1502, 99]] && $place() === [1600, 1200, $hash32('1600 b')],
        'the next run goes on from block 1502');

    section('PRESCAN_MAX_SEC = 0: one step a run');
    file_put_contents($config, "const PRESCAN_MAX_SEC = 0;\n", FILE_APPEND);
    $setNode(['tip' => 3700]);
    $places = [];
    $runSteps = [];
    for ($i = 0; $i < 3; $i++) {
        $log = $run();
        $places[] = $param('prescan_block');
        $runSteps[] = $steps;
    }
    check($noError($log) && $places === [1601, 1602, 1603] && $runSteps === [[[1600, 2]], [[1601, 2]], [[1602, 2]]],
        'a block a run: the first step of a scan reads one, with the block before it');
    file_put_contents($config, str_replace("const PRESCAN_MAX_SEC = 0;\n", '', (string)file_get_contents($config)));
    $log = $run();
    check($noError($log) && $steps[0] === [1603, 2] && $joined($steps) && $blocks($steps) === range(1603, 3600) &&
        $place() === [3600, 1200, $hash32('3600 b')], 'without it, the rest up to block 3600 in one run');

    section('a root check that fails on a range begun past the place');
    // ccc.zcash lies below the place - as if the pre-scan had refused it, or not seen it - and
    // ddd.zcash past it, at the block of the checkpoint. The fake rr-proxy keeps root2 for now.
    $setNode(['tx' => $node['tx'] + [3450 => $reg('ccc.zcash', hash('sha256', 'tx ccc')),
        3650 => $reg('ddd.zcash', hash('sha256', 'tx ddd'))]]);
    $root3 = hash('sha256', 'root3');
    $mismatch = 'SMT root verification failed. Expected: ' . $root3 . ', got: ' . hash('sha256', 'root2');
    $anchor(3, ['heights' => [3 => 3650]], hash('sha256', 'root2'));
    $log = $run();
    check(str_contains($log, $mismatch . '. The range was scanned from block 3601, not from its checkpoint at block 1200: ' .
        'the next run scans it whole') && !str_contains($log, 'FATAL') && $steps === [[3600, 51]],
        'an error, not a FATAL one: the range was scanned from block 3601');
    check(str_contains($log, 'domain_name: ddd.zcash') && $domains() === ['aaa.zcash', 'bbb.zcash'],
        'ddd.zcash was carried out, and rolled back with the range');
    check($place() === [null, null, null] && $param('last_processed_coin_block') === 1200,
        'the place dropped; the last processed block at the checkpoint');
    $log = $run();
    check($steps[0] === [1201, 100] && $joined($steps) && $blocks($steps) === range(1201, 3650) &&
        str_contains($log, 'FATAL Error') && str_contains($log, $mismatch) && !str_contains($log, 'not from its checkpoint'),
        'the next run scans the range whole: then the error is FATAL');
    check($domains() === ['aaa.zcash', 'bbb.zcash'] && $param('last_processed_coin_block') === 1200 && $place() === [null, null, null],
        'nothing carried out, the last processed block as it was');

    section('the same, read from a node of the node list: the next run reads one of another operator, FATAL when it gives a wrong root too');
    // Two nodes, of two operators (alpha.test, beta.test), served as the node list serves them.
    @mkdir($tmp . '/prescan-list');
    file_put_contents($tmp . '/prescan-list/list.php', <<<'PHP'
<?php
$node = static fn(string $host, int $uptime): array => ['host' => $host, 'port' => 443, 'type' => 'indexer', 'protocol' => 'grpc',
    'online' => 1, 'latency' => 10, 'chain_name' => 'main', 'block_height' => 3650, 'up_30d_c' => $uptime];
header('Content-Type: application/json');
echo json_encode(['nodes' => [$node('n1.alpha.test', 100), $node('n2.beta.test', 99)]]);
PHP);
    $procs[] = spawn(['php', '-S', '127.0.0.1:' . PORT_LIST, $tmp . '/prescan-list/list.php']);
    usleep(500000);
    $asConfigured = (string)file_get_contents($config);
    file_put_contents($config, str_replace("const GRPC_NODE = '127.0.0.1:1';", "const GRPC_NODE = '';", $asConfigured) .
        "const NODE_LIST_URL = 'http://127.0.0.1:" . PORT_LIST . "/api/v1.0/nodes';\n");
    $log = $run();
    $read = preg_match('/' . preg_quote($mismatch, '/') . ', reading (n1\.(alpha)\.test:443|n2\.(beta)\.test:443) of the node list: ' .
        'the next run reads one of another operator/', $log, $m) === 1 ? $m[1] : '';
    check($read !== '' && !str_contains($log, 'FATAL') && $blocks($steps) === range(1201, 3650),
        'scanned whole from a node of the list: an error, not a FATAL one: ' . ($read !== '' ? $read : substr(trim($log), 0, 300)));
    $operator = $read === 'n1.alpha.test:443' ? 'alpha.test' : 'beta.test';
    check($param('root_mismatch_operator') === crc32($operator), 'its operator, ' . $operator . ', kept');
    $other = $read === 'n1.alpha.test:443' ? 'n2.beta.test:443' : 'n1.alpha.test:443';
    $log = $run();
    check(str_contains($log, 'FATAL Error') && str_contains($log, $mismatch . ', reading ' . $other . ' of the node list, as a node ' .
        'of another operator did before'), 'the next run on ' . $other . ': a wrong root there too, FATAL: ' . substr(trim($log), 0, 300));
    check($domains() === ['aaa.zcash', 'bbb.zcash'] && $param('last_processed_coin_block') === 1200 &&
        $param('root_mismatch_operator') === crc32($operator), 'nothing carried out, the operator kept');
    file_put_contents($config, $asConfigured);

    file_put_contents($rootFile, $root3);
    $log = $run();
    check($noError($log) && str_contains($log, 'New SMT root validated: ' . $root3) &&
        $domains() === ['aaa.zcash', 'bbb.zcash', 'ccc.zcash', 'ddd.zcash'] && $param('last_processed_coin_block') === 3650,
        'once the root is right, the range synced with both REGs');
    check($param('root_mismatch_operator') === crc32($operator) && $param('root_mismatch_ts') !== null,
        'the operator that gave a wrong root kept for a day (ROOT_MISMATCH_AVOID_SEC), though a root is right');
    // As a day later.
    $db->query("UPDATE params SET value = value - 86401 WHERE param = 'root_mismatch_ts'");

    section('a new epoch: the place dropped');
    $setNode(['tip' => 3850]);
    $log = $run();
    check($noError($log) && $place() === [3750, 3650, $hash32('3750 b')], 'pre-scanned to block 3750');
    file_put_contents($config, str_replace("'expected_epoch' => " . EXPECTED, "'expected_epoch' => " . (EXPECTED + 1),
        (string)file_get_contents($config)));
    $anchor(3, ['epoch' => EXPECTED + 1]);
    $log = $run();
    check($noError($log) && $param('state_epoch') === EXPECTED + 1 && $steps === [[3651, 1], [3651, 100]] &&
        $place() === [3750, 3650, $hash32('3750 b')], 'the blocks past the checkpoint pre-scanned again, by the new epoch');

    section('the progress lines of a range begun past the place');
    file_put_contents($config, "const SYNC_PROGRESS_SAVE_SEC = 0;\nconst SYNC_PROGRESS_LOG_SEC = 0;\n", FILE_APPEND);
    $setNode(['tip' => 3950, 'tx' => $node['tx'] + [3800 => $reg('eee.zcash', hash('sha256', 'tx eee')),
        3810 => $reg('fff.zcash', hash('sha256', 'tx fff'))]]);
    $log = $run();
    check($noError($log) && $place() === [3799, 3650, $hash32('3799 b')] &&
        str_contains($log, 'Pre-scanned through block 3751 of 3850 ('), 'pre-scanned to block 3799, the lines logged');
    $anchor(4, ['heights' => [3 => 3650, 4 => 3810]]);
    $log = $run();
    check($noError($log) && str_contains($log, 'Scanning from block 3800: the pre-scan found no command in blocks 3651 to 3799') &&
        $domains() === ['aaa.zcash', 'bbb.zcash', 'ccc.zcash', 'ddd.zcash', 'eee.zcash', 'fff.zcash'], 'synced from block 3800');
    check($param('root_mismatch_operator') === null && $param('root_mismatch_ts') === null,
        'a day after the wrong root, the operator dropped by the root validated');
    check(preg_match('~Scanned through block 3810 of 3810 \(([0-9.]+) blocks/s\)~', $log, $m) === 1 && (float)$m[1] <= 11.0,
        'the line counts the 11 blocks this run scanned, not the blocks the pre-scan read');

    section('two checkpoints synced in one run, the place between them');
    $setNode(['tip' => 4100, 'tx' => $node['tx'] + [3900 => $reg('ggg.zcash', hash('sha256', 'tx ggg'))]]);
    $log = $run();
    check($noError($log) && $place() === [3899, 3810, $hash32('3899 b')], 'pre-scanned to block 3899, before ggg.zcash');
    // Checkpoint 5 at block 3860, before the place, and checkpoint 6 at block 3900, past it. The fake
    // rr-proxy gives the root of each in turn: as for checkpoint 1100 above, the range of the first
    // carries no command here.
    $anchor(6, ['heights' => [3 => 3650, 4 => 3810, 5 => 3860, 6 => 3900]],
        hash('sha256', 'root5') . "\n" . hash('sha256', 'root6'));
    $log = $run();
    check($noError($log) &&
        str_contains($log, 'No block to scan up to the checkpoint at block 3860: the pre-scan found no command in blocks 3811 to 3899') &&
        str_contains($log, 'Scanning from block 3900: the pre-scan found no command in blocks 3861 to 3899'),
        'checkpoint 3860: nothing to scan; then checkpoint 3900 scanned from block 3900, the place held on top of 3860');
    check(str_contains($log, 'New SMT root validated: ' . hash('sha256', 'root5')) &&
        str_contains($log, 'New SMT root validated: ' . hash('sha256', 'root6')) && $param('last_processed_coin_block') === 3900 &&
        $domains() === ['aaa.zcash', 'bbb.zcash', 'ccc.zcash', 'ddd.zcash', 'eee.zcash', 'fff.zcash', 'ggg.zcash'],
        'both checkpoints synced, ggg.zcash carried out');
    check($steps === [[3899, 2], [3901, 1], [3901, 100]] && $place() === [4000, 3900, $hash32('4000 b')],
        'block 3900 read once, by the sync; then pre-scanned on to block 4000');

    section('a node that does not follow the chain: no pre-scan');
    $before = $place();
    $setNode(['tip' => 4200, 'age' => 3000]);
    $log = $run();
    check(str_contains($log, 'The node is behind') && $calls === ['syncstatus', 'scan 4200 1 1'] && $before[0] === 4000 &&
        $place() === $before, 'its newest block read, nothing more; the place as it was');
    $setNode(['age' => 0]);

    section('PreScan::run() without the last processed block: refused');
    $db->query("DELETE FROM params WHERE param = 'last_processed_coin_block'");
    file_put_contents($tmp . '/prescan-run.php', '<?php declare(strict_types=1);' . "\n" .
        'require $argv[1] . \'/vendor/autoload.php\'; require $argv[1] . \'/config.php\'; require $argv[1] . \'/include/functions.php\';' . "\n" .
        'try { Indexer\\PreScan::run(new Indexer\\Rpc(GRPC_NODE), new Indexer\\Database(), $argv[1] . \'/resources/sync.lock\'); echo "no error"; }' . "\n" .
        'catch (RuntimeException $e) { echo $e->getCode(), \' \', $e->getMessage(); }' . "\n");
    $out = [];
    @unlink($idx . '/resources/fake_scanner.calls');
    exec('php ' . escapeshellarg($tmp . '/prescan-run.php') . ' ' . escapeshellarg($idx) . ' 2>&1', $out);
    check(implode("\n", $out) === INT_EXC_FATAL . ' The last processed block is absent in "params" table' &&
        !is_file($idx . '/resources/fake_scanner.calls'), 'a FATAL error, before the scanner is called');
    $db->query("INSERT INTO params (param, value) VALUES ('last_processed_coin_block', 3900)");
} finally {
    foreach ($procs as $p) {
        stopProcess($p);
    }
}

done();
