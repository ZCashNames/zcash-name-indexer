<?php declare(strict_types=1);

// Exercises Protocol::isAddressValid on both networks, against real checksum-valid
// Unified Addresses. Loaded without config.php so COIN_NETWORK can be forced per run.
// Then Rpc::validateAddress alone, past Protocol's pre-filter: an address starting with "-" is an
// address to the scanner, not one of its options. One with a NUL byte is refused by the pre-filter
// (escapeshellarg() would throw on it), so it is not given to Rpc::validateAddress alone.

require __DIR__ . '/bootstrap.php';

use Indexer\Protocol;
use Indexer\Rpc;

$MAIN   = 'u1jsxxsptkea0xczzym4vnmcejt7g5vwzzc36pchytv790fmtuymend9ml4h58p2geflvyxn7p66s455hf7zren59m6ccqpssdsv4dp30z';
$TEST   = 'utest1grxlajd84v4c7jhvhpe3yrskwwlqy86vpza37pyqjse7n7upfnf0ulaq2p9jujtj7pwhur4udhel5xap9yfs0dcnkgkkqjesauzs5nnx';
// The registrar's own address.
$WALLET = 'u1nlded5cat3n9r4m0tpxr5a7sy3emccvaun7n4x9w848qa7ncl4eg5v2zyat4kevaa4fwfq0unwj3vnczfax3s9rutma43dckgqss8qrg';

$net = COIN_NETWORK;
$ours   = $net === 'testnet' ? $TEST : $MAIN;
$theirs = $net === 'testnet' ? $MAIN : $TEST;

$cases = [
    'this network'                => [$ours, true],
    'other network'               => [$theirs, false],
    'uppercase of a valid one'    => [strtoupper($ours), false],
    'corrupted checksum'          => [substr($ours, 0, -1) . (substr($ours, -1) === 'q' ? 'p' : 'q'), false],
    'truncated'                   => [substr($ours, 0, -1), false],
    'empty'                       => ['', false],
    'not an address'              => ['not-an-address', false],
    'transparent'                 => ['t1KrG29yWzoi7Bs2pvsgXozZYPvGG4D3sGi', false],
    'legacy sapling'              => ['zs1z7rejlpsa98s2rrrfkwmaxu53e4ue0ulcrw0h4x5g8jl04tak0d3mm47vdtahatqrlkngh9sly', false],
    'a shell in the address'      => [$ours . '; echo true', false],
    'configured INCOME_WALLET'    => [$WALLET, $net === 'mainnet'],
    // Read as options of the scanner's once: -h printed its help with exit code 0.
    'an option: -h'               => ['-h', false],
    'an option: --help'           => ['--help', false],
    'an option: -V'               => ['-V', false],
    'an option: --network=...'    => ['--network=testnet', false],
    'an option, then a valid one' => ['-- ' . $ours, false],
    'a valid one, a space after'  => [$ours . ' ', false],
    'a valid one, a : after'      => [$ours . ':', false],
    'a valid one, a newline after' => [$ours . "\n", false],
    // escapeshellarg() throws a ValueError on a NUL byte: refused by the pre-filter, it never gets there.
    'a valid one, a NUL after'    => [$ours . "\0", false],
    'a NUL, then a valid one'     => ["\0" . $ours, false],
];

$pass = 0; $fail = 0;
echo "  --- COIN_NETWORK = $net (marker " . PROTOCOL_MARKER . ") ---\n";
foreach ($cases as $label => [$addr, $want]) {
    $got = Protocol::isAddressValid($addr);
    $ok = $got === $want;
    $ok ? $pass++ : $fail++;
    printf("  %-28s %-6s expected %-5s got %-5s\n", $label, $ok ? 'PASS' : 'FAIL',
        $want ? 'true' : 'false', $got ? 'true' : 'false');
}

// The scanner alone: `--` before the address (see Rpc::validateAddress()).
foreach (['-h', '--help', '-V', '--network=testnet', '--', '-'] as $addr) {
    try {
        $got = Rpc::validateAddress($addr);
    } catch (Throwable $e) {
        $got = get_class($e) . ': ' . $e->getMessage();
    }
    $ok = $got === false;
    $ok ? $pass++ : $fail++;
    printf("  %-28s %-6s expected false got %s\n", 'scanner: ' . $addr, $ok ? 'PASS' : 'FAIL', var_export($got, true));
}
$got = Rpc::validateAddress($ours);
$ok = $got === true;
$ok ? $pass++ : $fail++;
printf("  %-28s %-6s expected true  got %s\n", 'scanner: this network', $ok ? 'PASS' : 'FAIL', var_export($got, true));

echo "  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
