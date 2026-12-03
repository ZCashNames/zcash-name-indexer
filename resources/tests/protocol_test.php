<?php declare(strict_types=1);

// Protocol::parseCommand() and its helpers: every OP accepted against a state it is valid for and
// refused against the states it is not, the memo rules (signature, nonce, price, marker, target
// address), the scanner asked about a target address only once every other check has passed, the
// first-note rule of commandOutput(), prices, and the tree path check of a REG (pathTaken()).
// Needs the database of run.sh: a REG's full check reads `domains` (empty here).

require __DIR__ . '/bootstrap.php';

use Indexer\Database;

TestProtocol::init(new Database());

$A = signer('protocol test owner A');
$B = signer('protocol test owner B');
$t = 1780000000; // the block time; nonces are a little below it
$addr0 = address(0);
$addr1 = address(1);
$owned = static fn(array $k, int $price = 0, int $nonce = 1779990000, ?string $target = null): array => [
    'target_address' => $target ?? $addr1, 'owner_pubkey' => $k['pub'], 'nonce' => $nonce, 'price' => $price,
];

/** The full check of $memo against $state for its name (false: the name does not exist). */
$full = static function (string $memo, array|false $state, int $amount) use ($t): array {
    TestProtocol::seed([explode(':', $memo)[3] => $state]);

    return TestProtocol::parseCommand($memo, $amount, $t);
};

section('tree key: zns-core key_of() reference vectors');
check(bin2hex(TestProtocol::treeKey('alice.zcash')) === '616716ed142738115eb1f08c70be69bb', 'alice.zcash');
check(bin2hex(TestProtocol::treeKey('bob.zcash')) === 'ec17dac4ad70c1a094eb3caaee0d7073', 'bob.zcash');
check(strlen(TestProtocol::treeKey('x.zcash')) === TestProtocol::TREE_KEY_LEN && TestProtocol::TREE_KEY_LEN === 16,
    '16 bytes: 128 bits');

section('REG');
$name = 'abcdefg.zcash';
$price = TestProtocol::getDomainPrice($name, 'REG');
$reg = memo(['REG', $name, $addr0, $A['pub'], $t - 100], $A['sk']);
$cmd = $full($reg, false, $price);
check($cmd !== [] && $cmd['op'] === 'REG' && $cmd['domain_name'] === $name && $cmd['pubkey'] === $A['pub'] &&
    $cmd['target_address'] === $addr0 && $cmd['nonce'] === $t - 100 && $cmd['price'] === 0, 'a free name is taken');
check(TestProtocol::paymentAmountValid($cmd, $price) && !TestProtocol::paymentAmountValid($cmd, $price - 1),
    'paid exactly its price');
check($full($reg, $owned($B), $price) === [], 'a taken name is refused');
check(TestProtocol::parseCommand($reg, $price, $t, true) !== [], 'the pre-check does not look at the state');

section('REG: a name whose whole tree path another name holds (RP-SYS1)');
TestProtocol::seed([$name => false]);
TestProtocol::forgePath($name, 'zzzzzzz.zcash');
check(TestProtocol::pathTaken($name), 'pathTaken() sees the forged holder');
check(TestProtocol::parseCommand($reg, $price, $t) === [], 'its REG is refused');
check(TestProtocol::parseCommand($reg, $price, $t, true) !== [],
    'the pre-check still takes it: the registrar queues it, then refunds it at READY');
TestProtocol::seed([$name => false]);
TestProtocol::forgePath($name, $name);
check(!TestProtocol::pathTaken($name), 'a name is not in its own way');
TestProtocol::seed([$name => false]);
check(!TestProtocol::pathTaken($name), 'no holder, none in the database: free');

section('commitDomainState() records the path the name takes');
TestProtocol::seed([$name => false]);
check(TestProtocol::parseCommand($reg, $price, $t) !== [], 'REG taken');
TestProtocol::commitDomainState($name);
check((TestProtocol::pathHolders()[TestProtocol::treeKey($name)] ?? null) === $name, 'its key is held by it');
check(TestProtocol::domainExists($name), 'and the name exists for the next command');
$again = memo(['REG', $name, $addr1, $B['pub'], $t - 50], $B['sk']);
check(TestProtocol::parseCommand($again, $price, $t) === [], 'a second REG of it in the same run is refused');

section('UPD');
$upd = memo(['UPD', $name, $addr0, $A['pub'], $t - 10], $A['sk']);
$updPrice = TestProtocol::getDomainPrice($name, 'UPD');
check(($cmd = $full($upd, $owned($A), $updPrice)) !== [] && $cmd['target_address'] === $addr0 && $cmd['price'] === 0,
    'the owner moves the target');
check($full($upd, false, $updPrice) === [], 'refused: the name does not exist');
check($full($upd, $owned($B), $updPrice) === [], 'refused: not the owner');
check($full($upd, $owned($A, 0, 1779990000, $addr0), $updPrice) === [], 'refused: nothing to change');
check($full($upd, $owned($A, 5), $updPrice) === [], 'refused: the name is listed');
check($full($upd, $owned($A, 0, $t - 10), $updPrice) === [], 'refused: the nonce is not above the last one');

section('CHG');
$chg = memo(['CHG', $name, $B['pub'], $t - 10], $A['sk']);
check(($cmd = $full($chg, $owned($A), $updPrice)) !== [] && $cmd['pubkey'] === $B['pub'] && $cmd['target_address'] === $addr1,
    'the owner hands the name to B, the target stays');
check($full($chg, $owned($B), $updPrice) === [], 'refused: signed by A, owned by B (who is also the new owner)');
check($full(memo(['CHG', $name, $B['pub'], $t - 10], $B['sk']), $owned($A), $updPrice) === [],
    'refused: signed by B, not the owner');
check($full($chg, $owned($A, 5), $updPrice) === [], 'refused: the name is listed');
check(TestProtocol::parseCommand(substr($chg, 0, -1) . (str_ends_with($chg, '0') ? '1' : '0'), $updPrice, $t, true) !== [],
    'the pre-check does not verify a CHG signature (the owner is state)');

section('LST and ULT');
$lst = memo(['LST', $name, $A['pub'], '250000000', $t - 10], $A['sk']);
check(($cmd = $full($lst, $owned($A), $updPrice)) !== [] && $cmd['price'] === 250000000, 'the owner lists it, price exact');
check($full($lst, $owned($B), $updPrice) === [], 'refused: not the owner');
check($full(memo(['LST', $name, $A['pub'], '0250000000', $t - 10], $A['sk']), $owned($A), $updPrice) === [],
    'refused: a price with a leading zero');
check($full(memo(['LST', $name, $A['pub'], '0', $t - 10], $A['sk']), $owned($A), $updPrice) === [], 'refused: price 0');
$ult = memo(['ULT', $name, $A['pub'], $t - 10], $A['sk']);
check(($cmd = $full($ult, $owned($A, 250000000), $updPrice)) !== [] && $cmd['price'] === 0, 'the owner takes it off sale');
check($full($ult, $owned($A), $updPrice) === [], 'refused: not on sale');

section('BUY');
$buy = memo(['BUY', $name, $addr0, $B['pub'], $t - 10], $B['sk']);
check(($cmd = $full($buy, $owned($A, 250000000), 250000000)) !== [] && $cmd['pubkey'] === $B['pub'] && $cmd['price'] === 0,
    'B buys it at its price');
check(TestProtocol::paymentAmountValid($cmd, 250000000), 'the price is the payment');
check($full($buy, $owned($A, 250000000), 249999999) === [], 'refused: paid less than the price');
check($full($buy, $owned($A), 250000000) === [], 'refused: not on sale');
check($full($buy, $owned($B, 250000000), 250000000) === [], 'refused: buying from oneself');

section('memo rules');
TestProtocol::seed([$name => false]);
$sig = substr($reg, -128);
check(TestProtocol::parseCommand(substr($reg, 0, -128) . strtoupper($sig), $price, $t) === [], 'an upper-case signature');
check(TestProtocol::parseCommand(memo(['REG', $name, $addr0, $A['pub'], $t + 301], $A['sk']), $price, $t) === [],
    'a nonce more than NONCE_FUTURE_TOLERANCE past the block');
TestProtocol::seed([$name => false]);
check(TestProtocol::parseCommand(memo(['REG', $name, $addr0, $A['pub'], $t + 300], $A['sk']), $price, $t) !== [],
    'a nonce right at the tolerance');
check(TestProtocol::parseCommand(memo(['REG', $name, $addr0, $A['pub'], '0' . ($t - 100)], $A['sk']), $price, $t) === [],
    'a nonce with a leading zero');
check(TestProtocol::parseCommand(memo(['REG', 'Abcdefg.zcash', $addr0, $A['pub'], $t - 100], $A['sk']), $price, $t) === [],
    'an upper-case name');
check(TestProtocol::parseCommand(memo(['REG', 'abcdefg.com', $addr0, $A['pub'], $t - 100], $A['sk']), $price, $t) === [],
    'a zone that does not exist');
check(TestProtocol::parseCommand($reg . ':x', $price, $t) === [], 'a field too many');
$other = (COIN_NETWORK === 'testnet' ? 'zNS' : 'tzNS') . substr($reg, strlen(PROTOCOL_MARKER));
check(TestProtocol::parseCommand($other, $price, $t) === [], 'the other network\'s marker');
check(TestProtocol::parseCommand(memo(['REG', $name, address(0) . 'x', $A['pub'], $t - 100], $A['sk']), $price, $t) === [],
    'a target that is not an address of this network');
// Read as an option by the scanner once: -h printed its help, which failed the run, and every run
// after it, at that block.
check(TestProtocol::parseCommand(memo(['REG', $name, '-h', $A['pub'], $t - 100], $A['sk']), $price, $t) === [],
    'a target that is an option of the scanner\'s: refused, no error');
check(!TestProtocol::wellFormed('-h') && !TestProtocol::wellFormed('--help') && !TestProtocol::wellFormed('-') &&
    !TestProtocol::wellFormed($addr0 . ' ') && !TestProtocol::wellFormed($addr0 . "\n") && !TestProtocol::wellFormed('u1_x') &&
    TestProtocol::wellFormed($addr0) && TestProtocol::wellFormed('u1notachecksum'),
    'the pre-filter: lowercase letters and digits only, the rest refused before the scanner');
// A NUL byte in the target made escapeshellarg() throw a ValueError, which parseCommand() does not
// catch: the same failure at that block as -h. The pre-filter refuses it before the scanner.
check(!TestProtocol::wellFormed($addr0 . "\0") && !TestProtocol::wellFormed("\0" . $addr0) && !TestProtocol::wellFormed("\0"),
    'the pre-filter: a NUL byte refused');
check(TestProtocol::parseCommand(memo(['REG', $name, $addr0 . "\0", $A['pub'], $t - 100], $A['sk']), $price, $t) === [] &&
    TestProtocol::parseCommand(memo(['REG', $name, $addr0 . "\0", $A['pub'], $t - 100], $A['sk']), $price, $t, true) === [],
    'a target with a NUL byte: refused, no error (the full check and the pre-check)');

section('the scanner last: a memo refused for anything else starts no process');
// The full check of a target address runs the scanner. Run before the rest, it was started for any
// memo with a well-formed address in it - a signature no key made, a stale nonce - on the registrar
// and on every indexer. Each address below is well-formed and new to this process.
$fresh = static fn(string $tag): string => 'u1' . substr(hash('sha256', $tag), 0, 60);
$asked = static fn(string $address): bool => array_key_exists($address, TestProtocol::checkedAddresses());
$forged = static function (string $memo): string {
    return substr($memo, 0, -1) . (str_ends_with($memo, '0') ? '1' : '0');
};
TestProtocol::seed([$name => false]);
$badSig = $forged(memo(['REG', $name, $fresh('bad signature'), $A['pub'], $t - 100], $A['sk']));
check(TestProtocol::parseCommand($badSig, $price, $t) === [] && TestProtocol::parseCommand($badSig, $price, $t, true) === [] &&
    !$asked($fresh('bad signature')), 'a REG no key signed: refused by the full check and the pre-check, the scanner not asked');
check(TestProtocol::commandOutput([1 => ['amount' => $price, 'memo' => $badSig]], $t) === null && !$asked($fresh('bad signature')),
    'commandOutput() (the registrar\'s ingest): no command, the scanner not asked');
check($full(memo(['UPD', $name, $fresh('stale nonce'), $A['pub'], $t - 10], $A['sk']), $owned($A, 0, $t - 10), $updPrice) === [] &&
    !$asked($fresh('stale nonce')), 'an UPD by the owner with a stale nonce: refused, the scanner not asked');
check($full(memo(['BUY', $name, $fresh('not on sale'), $B['pub'], $t - 10], $B['sk']), $owned($A), 250000000) === [] &&
    !$asked($fresh('not on sale')), 'a BUY of a name not on sale: refused, the scanner not asked');
TestProtocol::seed([$name => false]);
check(TestProtocol::parseCommand(memo(['REG', $name, $fresh('asked'), $A['pub'], $t - 100], $A['sk']), $price, $t) === [] &&
    (TestProtocol::checkedAddresses()[$fresh('asked')] ?? null) === false,
    'a REG that passes the rest: the scanner asked, once, and its "not an address" refuses it');
TestProtocol::seed([$name => false]);
check(TestProtocol::parseCommand($reg, $price, $t) !== [] && (TestProtocol::checkedAddresses()[$addr0] ?? null) === true,
    'one with an address of this network: taken');

section('commandOutput(): the first note that passes the pre-check decides');
$note = static fn(?string $memo, mixed $amount = 1000): array => ['amount' => $amount, 'memo' => $memo];
$picked = TestProtocol::commandOutput([1 => $note('hello'), 2 => $note(null), 4 => $note($reg, 0), 5 => $note($reg, '1000'),
    7 => $note($upd, $updPrice), 9 => $note($reg, $price)], $t);
check(($picked['output'] ?? null) === 7, 'not text, no memo, not zero, not a string of digits: action 7');
check(TestProtocol::commandOutput([1 => $note('hello')], $t) === null, 'none: null');

section('prices');
check(TestProtocol::getDomainPrice('a.zcash', 'REG') === 550000000 &&
    TestProtocol::getDomainPrice('abcdefghij.zcash', 'REG') === 15000000 &&
    TestProtocol::getDomainPrice('a.zcash', 'UPD') === 600000 &&
    TestProtocol::getDomainPrice('abcdefghij.zcash', 'LST') === 25000, 'tiers by length, 7 and above alike');

section('zones');
foreach (['zcash', 'zec', 'private', 'secure', 'safe'] as $zone) {
    TestProtocol::seed(['abcdefg.' . $zone => false]);
    check(TestProtocol::parseCommand(memo(['REG', 'abcdefg.' . $zone, $addr0, $A['pub'], $t - 100], $A['sk']), $price, $t) !== [], $zone);
}

done();
