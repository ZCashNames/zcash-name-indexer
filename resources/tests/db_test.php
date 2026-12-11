<?php declare(strict_types=1);

// The schema (resources/schema.sql, loaded by run.sh) and what reads it: the tree key the database
// generates for each name against Protocol::treeKey(), the REG path check through `domains`
// (Protocol::pathTaken()), and BlockScanner skipping a REG whose path is taken while it carries out
// the commands around it, with a stub of the scanner; the steps the scanner is called in, and its
// stops for the pre-scan: at the first command, and at a time. And what a failed query leaves in the
// error log: no endpoint's key; with a log it cannot write, its false all the same. And Database's
// connection charset, and values that are not UTF-8, which its query builders keep byte for byte.
//
// Two names sharing a whole tree path are not known to exist, so the collision is forged: at the end
// `domain_key` is made a plain column and given another name's key. Run on a throwaway database
// only.

require __DIR__ . '/bootstrap.php';

use Indexer\BlockScanner;
use Indexer\Database;
use Indexer\Rpc;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$m = mysqli_init();
// Integers as integers, as the indexer reads them.
$m->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, true);
[$dbHost, $dbPort] = explode(':', DB_CONFIG['host']);
$m->real_connect($dbHost, DB_CONFIG['user'], DB_CONFIG['pass'], DB_CONFIG['db_name'], (int)$dbPort);
$q = static fn(string $sql): array => ($r = $m->query($sql)) instanceof mysqli_result ? $r->fetch_all(MYSQLI_ASSOC) : [];
TestProtocol::init(new Database());

/**
 * A scanner that answers from $chain: block height => ['time' => int, 'tx' => [txid => notes]], and
 * what to answer for a block instead of what it is ('answer'). The branch of a block is in its hash:
 * block $forkAt and those above it are of another branch from call number $forkCall on.
 */
final class StubScanner extends Rpc
{
    /** @var list<array{int, int, bool}> */
    public array $asked = [];

    public function __construct(private readonly array $chain, private readonly int $forkAt = PHP_INT_MAX,
        private readonly int $forkCall = PHP_INT_MAX, private readonly int $short = PHP_INT_MAX)
    {
    }

    public static function hash(int $height, string $branch = ''): string
    {
        return hash('sha256', 'block ' . $height . $branch);
    }

    public function scanTXRange(int $startBlock, int $blockCount, bool $all = false): array
    {
        $this->asked[] = [$startBlock, $blockCount, $all];
        $blocks = [];
        for ($h = $startBlock; $h < $startBlock + $blockCount; $h++) {
            if (count($this->asked) >= $this->short && $h === $startBlock + $blockCount - 1) {
                break;
            }
            $block = $this->chain[$h];
            $fork = count($this->asked) >= $this->forkCall && $h >= $this->forkAt;
            $blocks[$h] = ['hash' => self::hash($h, $fork ? ' of another branch' : ''), 'time' => $block['time']];
            if (($block['tx'] ?? []) !== []) {
                $index = 0;
                foreach ($block['tx'] as $txid => $notes) {
                    $blocks[$h]['tx'][++$index] = ['tx_hash' => $txid, 'inputs' => $notes];
                }
                $blocks[$h]['confirmations'] = 1;
            }
            if (array_key_exists('answer', $block)) {
                $blocks[$h] = $block['answer'];
            }
        }

        return $blocks;
    }
}

section('schema');
$col = $q("SELECT EXTRA, COLUMN_TYPE, IS_NULLABLE FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'domains' AND column_name = 'domain_key'")[0] ?? [];
check(($col['EXTRA'] ?? '') === 'STORED GENERATED' && ($col['COLUMN_TYPE'] ?? '') === 'binary(16)' &&
    ($col['IS_NULLABLE'] ?? '') === 'NO', 'domains.domain_key: binary(16), stored, generated');
$idx = static fn(string $table, string $name): array => $q("SELECT NON_UNIQUE, COLUMN_NAME FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = '$table' AND index_name = '$name'");
check(($idx('domains', 'domain_key')[0]['NON_UNIQUE'] ?? null) === 0, 'domains: a unique key on domain_key');
check($idx('domains_history', 'domain_block_id') === [], 'domains_history: no key of its own on domain_block_id');
check(($idx('checkpoints', 'smt_root')[0]['COLUMN_NAME'] ?? '') === 'smt_root', 'checkpoints: a key on smt_root');
// What /v1.0/activity and /v1.0/search read by (1.4.0).
$col = $q("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'domains_history' AND column_name = 'domain_block_hash'")[0] ?? [];
check($col === ['COLUMN_TYPE' => 'char(64)', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => '', 'COLLATION_NAME' => 'ascii_bin'],
    'domains_history.domain_block_hash: char(64), ascii_bin, not null, \'\' by default');
$keyColumns = static fn(string $name): array => array_column($q("SELECT COLUMN_NAME FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'domains_history' AND index_name = '$name' ORDER BY SEQ_IN_INDEX"), 'COLUMN_NAME');
check($keyColumns('block_nonce') === ['domain_block_id', 'nonce'] && $keyColumns('domain_block_hash') === ['domain_block_hash'] &&
    $keyColumns('domain_tx') === ['domain_tx'], 'domains_history: the keys block_nonce, domain_block_hash and domain_tx');

section('Database inserts: one row, many rows, their ON DUPLICATE KEY UPDATE');
$ins = new Database();
$market = static fn(): array => $q('SELECT domain_name, price, block_id, nonce FROM marketplace ORDER BY domain_name');
check($ins->doBulkInsert('marketplace', [
    ['domain_name' => "o'q.zcash", 'price' => 5, 'block_id' => 1, 'nonce' => 0],
    ['domain_name' => 'b\\s.zcash', 'price' => PHP_INT_MAX, 'block_id' => 2, 'nonce' => 1],
]) === true, 'two rows in one statement, a quote and a backslash in them');
check($ins->doBulkInsert('marketplace', [
    ['domain_name' => "o'q.zcash", 'price' => 6, 'block_id' => 3, 'nonce' => 9],
    ['domain_name' => 'c.zcash', 'price' => 7, 'block_id' => 4, 'nonce' => 2],
], false, ['price', 'block_id']) === true, 'two more, one of them there: updated');
check($ins->doBulkInsert('marketplace', [['domain_name' => 'c.zcash', 'price' => 1, 'block_id' => 1, 'nonce' => 1]], true) === true,
    'one there, IGNORE: left as it is');
check($ins->doInsert('marketplace', ['domain_name' => 'c.zcash', 'price' => 8, 'block_id' => 9, 'nonce' => 0], false, ['price'],
    '`nonce` = `marketplace`.`nonce` + 10') === true, 'one row there: updated by the list and the extra');
check($ins->doInsert('marketplace', ['domain_name' => 'c.zcash', 'price' => 1, 'block_id' => 1, 'nonce' => 1], false, [],
    '`block_id` = `sysdbins`.`block_id` + 100') === true, 'one row there: updated by the extra alone');
check($ins->doInsert('marketplace', ['domain_name' => 'd.zcash', 'price' => 0, 'block_id' => 0, 'nonce' => 0]) === true, 'one new row');
check($market() === [
    ['domain_name' => 'b\\s.zcash', 'price' => PHP_INT_MAX, 'block_id' => 2, 'nonce' => 1],
    ['domain_name' => 'c.zcash', 'price' => 8, 'block_id' => 101, 'nonce' => 12],
    ['domain_name' => 'd.zcash', 'price' => 0, 'block_id' => 0, 'nonce' => 0],
    ['domain_name' => "o'q.zcash", 'price' => 6, 'block_id' => 3, 'nonce' => 0],
], 'the rows are what those made of them');
// The history of a full sync goes in like this: 20000 rows built and sent in one statement.
$many = [];
for ($i = 0; $i < 20000; $i++) {
    $many[] = ['domain_name' => 'n' . $i . '.zcash', 'price' => $i, 'block_id' => $i, 'nonce' => $i];
}
$t = microtime(true);
check($ins->doBulkInsert('marketplace', $many) === true && $q('SELECT COUNT(*) AS n FROM marketplace')[0]['n'] === 20004,
    sprintf('20000 rows in one statement (%.2f s)', microtime(true) - $t));
$q('DELETE FROM marketplace');
$ins->free();

section('Database: utf8mb4 from mysqli_set_charset() alone, and values that are not UTF-8');
$raw = new Database();
$res = $raw->query('SELECT @@character_set_client AS client, @@character_set_connection AS connection, '
    . '@@character_set_results AS results, @@collation_connection AS collation');
$cs = $res instanceof mysqli_result ? $raw->fetchAssoc($res) : [];
check([$cs['client'] ?? '', $cs['connection'] ?? '', $cs['results'] ?? ''] === ['utf8mb4', 'utf8mb4', 'utf8mb4'] &&
    str_starts_with($cs['collation'] ?? '', 'utf8mb4_'), 'the connection is utf8mb4, with no SET NAMES of its own');
// Each byte that is not UTF-8 went through mb_substr() in doUpdate(), processWhere() and IN lists,
// which made it '?': a binary value no longer matched itself, and an update stored another one.
$a = "\xC3(a";    // a lead byte with no continuation byte after it
$b = "\xFF\xFEb"; // bytes UTF-8 never has
check($raw->query('CREATE TEMPORARY TABLE bytes_kept (id INT PRIMARY KEY, v VARBINARY(8) NOT NULL)') === true &&
    $raw->doBulkInsert('bytes_kept', [['id' => 1, 'v' => $a], ['id' => 2, 'v' => 'x']]) === true, 'two rows, one not UTF-8');
$ids = static fn(array $where): array => array_column(
    ($r = $raw->doSelect('bytes_kept', ['id'], $where, 'ORDER BY id')) instanceof mysqli_result ? $raw->fetchAssoc($r, true) : [],
    'id'
);
check($ids(['v' => $a]) === [1], 'found by its bytes (processWhere())');
check($ids(['v' => [$a, 'x']]) === [1, 2], 'found by its bytes in an IN list');
check($raw->doUpdate('bytes_kept', ['v' => $b], ['v' => $a, 'id' => 1]) === true && $raw->affectedRows() === 1,
    'updated where its bytes match (doUpdate())');
check($ids(['v' => $b]) === [1] && $ids(['v' => $a]) === [], 'the new bytes stored as they are');
$raw->free();

section('the key the database generates is Protocol::treeKey()');
$names = ['alice.zcash', 'bob.zcash', 'a.zcash', str_repeat('z', 59) . '.safe', 'x-y.private', '0.secure'];
for ($i = 0; $i < 200; $i++) {
    $names[] = 'n' . $i . '.zcash';
}
foreach ($names as $i => $n) {
    $m->query("INSERT INTO domains (domain_name, created_block_id, updated_block_id, created_ts, updated_ts, nonce)
        VALUES ('$n', 1, 1, 1, 1, $i + 1)");
}
$bad = 0;
foreach ($q('SELECT domain_name, HEX(domain_key) AS k FROM domains') as $r) {
    if (strtolower($r['k']) !== bin2hex(TestProtocol::treeKey($r['domain_name']))) {
        $bad++;
    }
}
check($bad === 0 && count($names) === $q('SELECT COUNT(*) AS c FROM domains')[0]['c'],
    count($names) . ' names, the same key on both sides');
check($q("SELECT HEX(domain_key) AS k FROM domains WHERE domain_name = 'alice.zcash'")[0]['k'] ===
    '616716ED142738115EB1F08C70BE69BB', 'alice.zcash: zns-core\'s key_of()');
check(!TestProtocol::pathTaken('n7.zcash') && !TestProtocol::pathTaken('free.zcash'),
    'pathTaken(): a name is not in its own way, and a free path is free');

section('a REG whose path another name holds in `domains` (forged)');
$m->query('ALTER TABLE domains MODIFY domain_key binary(16) NOT NULL');
$victim = 'victim.zcash';
$m->query("UPDATE domains SET domain_key = UNHEX('" . bin2hex(TestProtocol::treeKey($victim)) . "') WHERE domain_name = 'n1.zcash'");
try {
    $m->query("INSERT INTO domains (domain_name, created_block_id, updated_block_id, created_ts, updated_ts, nonce, domain_key)
        VALUES ('second.zcash', 1, 1, 1, 1, 1, UNHEX('" . bin2hex(TestProtocol::treeKey($victim)) . "'))");
    check(false, 'the unique key refuses a second name on a path');
} catch (mysqli_sql_exception $e) {
    check($e->getCode() === 1062, 'the unique key refuses a second name on a path');
}
TestProtocol::seed([]);
check(TestProtocol::pathTaken($victim), 'pathTaken() finds n1.zcash on its path');
$A = signer('db test owner A');
$t = 1780000000;
$regOf = static fn(string $n, int $nonce): string => memo(['REG', $n, address(0), $A['pub'], $nonce], $A['sk']);
$price = static fn(string $n): int => TestProtocol::getDomainPrice($n, 'REG');
check(TestProtocol::parseCommand($regOf($victim, $t - 100), $price($victim), $t) === [], 'its REG is refused');
check(!TestProtocol::pathTaken('n1.zcash'), 'n1.zcash is not in its own way');

section('BlockScanner: the REG is skipped, the commands around it carried out');
TestProtocol::seed([]);
// ccc.zcash's path is held by a name this run has carried out already, not in the database yet.
TestProtocol::forgePath('ccc.zcash', 'ddd.zcash');
$pay = static fn(string $memo, int $amount): array => [0 => ['amount' => $amount, 'memo' => $memo]];
$node = new StubScanner([
    100 => ['time' => $t, 'tx' => [
        'aa01' => $pay($regOf('aaa.zcash', $t - 100), $price('aaa.zcash')),
        'aa02' => $pay($regOf($victim, $t - 99), $price($victim)),
        'aa03' => $pay($regOf('bbb.zcash', $t - 98), $price('bbb.zcash')),
    ]],
    101 => ['time' => $t + 60, 'tx' => [
        'aa04' => $pay($regOf('ccc.zcash', $t - 97), $price('ccc.zcash')),
        'aa05' => $pay($regOf('aaa.zcash', $t - 96), $price('aaa.zcash')),
        'aa06' => $pay($regOf('eee.zcash', $t - 95), $price('eee.zcash')),
    ]],
]);
$seen = [];
$commands = BlockScanner::scan($node, 100, 101, static function (int $b, string $h, bool $none) use (&$seen): void {
    $seen[] = $b;
});
check(array_column($commands, 'tx_id') === ['aa01', 'aa03', 'aa06'],
    'carried out: aaa, bbb, eee; skipped: the forged two and aaa\'s second REG');
check($seen === [101] && $node->asked === [[100, 2, true]], 'both blocks scanned in one step');
check(TestProtocol::pathHolders()[TestProtocol::treeKey('eee.zcash')] === 'eee.zcash', 'eee.zcash holds its path now');
$row = BlockScanner::historyRow($commands[0]);
check($row['domain_name'] === 'aaa.zcash' && $row['op'] === 'REG' && $row['domain_block_id'] === 100 &&
    $row['domain_block_hash'] === StubScanner::hash(100) && $row['domain_tx'] === 'aa01', 'the history row of the first, with its block\'s hash');
check(array_column($commands, 'block_hash') === [StubScanner::hash(100), StubScanner::hash(100), StubScanner::hash(101)],
    'each command with the hash of its block, as the scanner gave it');

section('BlockScanner: the blocks read make one chain');
// $scan: the steps scanned to the end ([last block, its hash]), and the message scan() ended with
// ('' when it did not).
$scan = static function (StubScanner $node, ?string $after = null): array {
    $seen = [];
    try {
        BlockScanner::scan($node, 200, 204, static function (int $b, string $h, bool $none) use (&$seen): void {
            $seen[] = [$b, $h];
        }, $after);
        return [$seen, ''];
    } catch (RuntimeException $e) {
        return [$seen, $e->getMessage()];
    }
};
$empty = ['time' => $t, 'tx' => []];
$chain = array_fill(199, 6, $empty);
$steps = [[201, StubScanner::hash(201)], [203, StubScanner::hash(203)], [204, StubScanner::hash(204)]];
$node = new StubScanner($chain);
check($scan($node) === [$steps, ''], 'five blocks in three steps');
check($node->asked === [[200, 2, true], [201, 3, true], [203, 2, true]],
    'every step but the first reads the block before it again, every block is asked for');
$node = new StubScanner($chain);
check($scan($node, StubScanner::hash(199)) === [$steps, ''] && $node->asked[0] === [199, 3, true],
    'the first built on the hash given for the block before the range');
[$seen, $error] = $scan(new StubScanner($chain), StubScanner::hash(199, ' of another branch'));
check($seen === [] && str_contains($error, 'Block 199 is ' . StubScanner::hash(199) . ', not ') &&
    str_contains($error, 'reorganised during the scan'), 'the first built on another hash than the one given: nothing scanned');
[$seen, $error] = $scan(new StubScanner($chain, 201, 2));
check($seen === [$steps[0]] && str_contains($error, 'Block 201 is ') && str_contains($error, 'reorganised during the scan'),
    'another branch from the last block of a step on: the scan stops after that step');
[$seen, $error] = $scan(new StubScanner($chain, 203, 2));
check($error === '' && $seen[1] === [203, StubScanner::hash(203, ' of another branch')],
    'another branch above what was read: the range is of that branch alone');
[$seen, $error] = $scan(new StubScanner($chain, short: 2));
check($seen === [$steps[0]] && str_starts_with($error, 'Got 2 blocks from the scanner, not the 3 asked for from block 201'),
    'a block missing from an answer: refused');
foreach ([
    'no time' => ['hash' => StubScanner::hash(201)],
    'a time as text' => ['hash' => StubScanner::hash(201), 'time' => (string)$t],
    'no hash' => ['time' => $t],
    'an upper case hash' => ['hash' => strtoupper(StubScanner::hash(201)), 'time' => $t],
    'a hash and a newline' => ['hash' => StubScanner::hash(201) . "\n", 'time' => $t],
    '63 hex digits' => ['hash' => substr(StubScanner::hash(201), 1), 'time' => $t],
    'not a block' => 7,
] as $what => $answer) {
    [$seen, $error] = $scan(new StubScanner([201 => ['answer' => $answer] + $empty] + $chain));
    check($seen === [] && str_starts_with($error, 'Got wrong block 201 from the scanner: ' . json_encode($answer)),
        'a block with ' . $what . ': refused, as an error to retry');
}
section('BlockScanner: a command on the block read twice is carried out once');
TestProtocol::seed([]);
$node = new StubScanner([201 => ['time' => $t, 'tx' => ['bb01' => $pay($regOf('twice.zcash', $t - 90), $price('twice.zcash'))]]] + $chain);
$noneYet = [];
$commands = BlockScanner::scan($node, 200, 204, static function (int $b, string $h, bool $none) use (&$noneYet): void {
    $noneYet[] = $none;
});
check(array_column($commands, 'tx_id') === ['bb01'] && $noneYet === [false, false, false], 'its REG, once');

section('BlockScanner: up to the first command (the pre-scan)');
TestProtocol::seed([]);
// 21 blocks, read two at a time (COIN_SYNC_BLOCK_STEP): commands in blocks 1006 and 1013.
$long = array_fill(999, 21, $empty);
$long[1006]['tx'] = ['cc01' => $pay($regOf('fff.zcash', $t - 50), $price('fff.zcash'))];
$long[1013]['tx'] = ['cc02' => $pay($regOf('ggg.zcash', $t - 40), $price('ggg.zcash'))];
// $prescan: the steps scanned to the end ([last block, its hash, no command yet]) and the answer of
// a scan up to the first command.
$prescan = static function (StubScanner $node, int $from, ?string $after, ?int $stopAt = null): array {
    $seen = [];
    $first = BlockScanner::scan($node, $from, 1019, static function (int $b, string $h, bool $none) use (&$seen): void {
        $seen[] = [$b, $h, $none];
    }, $after, true, $stopAt);
    return [$seen, $first];
};
$node = new StubScanner($long);
[$seen, $first] = $prescan($node, 1000, StubScanner::hash(999));
check(array_column($first, 'tx_id') === ['cc01'] && $first[0]['block_id'] === 1006,
    'the first command alone, with its block');
check($node->asked === [[999, 2, true], [1000, 3, true], [1002, 3, true], [1004, 3, true]],
    'block 1000 alone first (with the block before it), then two at a time, up to the step of the command');
check($seen === [[1000, StubScanner::hash(1000), true], [1002, StubScanner::hash(1002), true],
    [1004, StubScanner::hash(1004), true], [1005, StubScanner::hash(1005), true]],
    'each step scanned to the end given; then block 1005, the block before the command, in the same step: not the command\'s own');
check(!isset(TestProtocol::pathHolders()[TestProtocol::treeKey('fff.zcash')]), 'not carried out: fff.zcash holds no path');
check(array_column(BlockScanner::scan(new StubScanner($long), 1006, 1019, null, StubScanner::hash(1005)), 'tx_id') ===
    ['cc01', 'cc02'], 'the state left as it was: a scan from its block carries it out, and the next');
TestProtocol::seed([]);
$node = new StubScanner($long);
[$seen, $first] = $prescan($node, 1003, StubScanner::hash(1002));
check(array_column($first, 'tx_id') === ['cc01'] && $seen === [[1003, StubScanner::hash(1003), true], [1005, StubScanner::hash(1005), true]],
    'the command first in a step: the block before it given once, by the step before');
$node = new StubScanner($long);
[$seen, $first] = $prescan($node, 1006, StubScanner::hash(1005));
check(array_column($first, 'tx_id') === ['cc01'] && $seen === [] && $node->asked === [[1005, 2, true]],
    'held before the command: its block read alone again, with the block before it for its hash');
$node = new StubScanner($long);
check($prescan($node, 1014, null) === [[[1014, StubScanner::hash(1014), true], [1016, StubScanner::hash(1016), true],
    [1018, StubScanner::hash(1018), true], [1019, StubScanner::hash(1019), true]], []], 'no command in the range: none, every step given');

section('BlockScanner: a time to stop at (the pre-scan)');
TestProtocol::seed([]);
$node = new StubScanner($long);
check($prescan($node, 1000, null, time()) === [[[1000, StubScanner::hash(1000), true]], []] && $node->asked === [[1000, 1, true]],
    'a time already come: the first step (one block), and nothing more asked');
$node = new StubScanner($long);
$seen = [];
check(BlockScanner::scan($node, 1000, 1019, static function (int $b) use (&$seen): void {
    $seen[] = $b;
}, null, false, time()) === [] && $seen === [1001] && $node->asked === [[1000, 2, true]],
    'not up to a command: the first step is a whole one');
$seen = [];
check(array_column(BlockScanner::scan(new StubScanner($long), 1000, 1019, static function (int $b) use (&$seen): void {
    $seen[] = $b;
}, null, false, time() + 3600), 'tx_id') === ['cc01', 'cc02'] && end($seen) === 1019 && count($seen) === 10,
    'a time far off: the whole range');

section('a failed query: the error log keeps no endpoint key');
// A query on `rpc_list` names an EVM endpoint by its URL (Evm::setRpcUrl()), and Database logs a
// failed query whole, with the string arguments of the stack.
$log = WORKLOGS_PATH . '/error_db.log';
clearstatcache();
$size = is_file($log) ? filesize($log) : 0;
$key = 'S3cretKey0123';
check((new Database())->doUpdate(
    'rpc_list',
    ['no_such_column' => 1],
    ['rpc_url' => 'https://login:' . $key . '@bsc.example.org/v1/' . $key . '?apikey=' . $key, 'chain_id' => 56]
) === false, 'the query fails');
$written = (string)file_get_contents($log, false, null, $size);
check(str_contains($written, 'no_such_column') && str_contains($written, "'https://bsc.example.org'"),
    'logged: the error and the endpoint\'s host');
check(!str_contains($written, $key) && !str_contains($written, 'login'), 'not logged: the key and the login');
// Cut back: run.sh shows what is left in the log as what no test meant to write.
$fp = fopen($log, 'r+b');
ftruncate($fp, $size);
fclose($fp);

section('a failed query, with an error log that cannot be written');
// fopen() handed its false to fwrite() then: a TypeError in place of the false the caller checks,
// which also skipped connect()'s retry. A directory where the log goes: not writable, even by root.
clearstatcache();
$aside = is_file($log) ? $log . '.aside' : null;
if ($aside !== null) {
    rename($log, $aside);
}
mkdir($log);
$warnings = [];
set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
    $warnings[] = $msg;
    return true;
});
try {
    $answer = (new Database())->doUpdate('rpc_list', ['no_such_column' => 1], ['chain_id' => 56]);
} catch (Throwable $e) {
    $answer = $e::class . ': ' . $e->getMessage();
}
restore_error_handler();
rmdir($log);
if ($aside !== null) {
    rename($aside, $log);
}
check($answer === false, 'the query gives false, as with a log');
// PHP 8.6 leaves the path out of the message: "file_put_contents(): Failed to open stream: ...".
check(count($warnings) === 1 && str_starts_with($warnings[0], 'file_put_contents('), 'the log not written: one warning');

done();
