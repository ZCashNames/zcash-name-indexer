#!/usr/bin/env php
<?php declare(strict_types=1);

// A stand-in for rust_tx_scanner, put at resources/rust_tx_scanner of a copy of the indexer
// (indexerCopy()): the commands a sync run uses, answered from fake_scanner.json beside it (written
// by fakeNode()):
//   tip (int)              the newest block; a scan past it fails
//   age (int, 0)           how long ago the newest block was made, in seconds; 25 s a block before it
//   synced (bool, true)    what syncstatus says
//   down (bool, false)     no node answers: every command but validateaddress fails
//   unreadable ([a, b])    a scan that touches a block of this range fails, as one does on blocks of a
//                          network upgrade the scanner does not know
//   tx ({height: {...}})   the `tx` of a block, as rust_tx_scanner prints it
//   fork (int), branch     blocks from `fork` on are of another branch: their hashes are those of
//                          "block <height> <branch>", where the others' are of "block <height>"
//   bad ({call: text})     what to print for a call instead of its answer, the call as it is logged
//   slow (float, 0)        how long a blockhash takes, in seconds; each then logs when it ran, as
//                          "<block> <start> <end>", to fake_scanner.times (the rounds of fillBlockHashes())
//   nodes ({host:port: {...}})  what a node given with --grpc says otherwise: its keys over the others
// Every call is logged to fake_scanner.calls, one line each, without the options, and to
// fake_scanner.nodes with the node it was made to before it. `--version` answers as the scanner does.

if (($argv[1] ?? null) === '--version') {
    echo "rust_tx_scanner 0.0.0-fake\n";
    exit;
}
$state = json_decode((string)file_get_contents(__DIR__ . '/fake_scanner.json'), true, 16, JSON_THROW_ON_ERROR);
$args = array_slice($argv, 1);
$node = '';
while (isset($args[0]) && str_starts_with($args[0], '--')) {
    if ($args[0] === '--grpc') {
        $node = $args[1] ?? '';
    }
    array_splice($args, 0, 2);
}
$state = array_replace($state, $state['nodes'][$node] ?? []);
// `--` after the command ends the options, as it does for the scanner: what follows is an argument
// even when it starts with "-" (see Rpc::validateAddress()).
if (($args[1] ?? null) === '--') {
    array_splice($args, 1, 1);
}
file_put_contents(__DIR__ . '/fake_scanner.calls', implode(' ', $args) . "\n", FILE_APPEND);
file_put_contents(__DIR__ . '/fake_scanner.nodes', $node . ' ' . implode(' ', $args) . "\n", FILE_APPEND);

$fail = static function (string $message): never {
    fwrite(STDERR, 'Error: ' . $message . "\n");
    exit(1);
};
$command = $args[0] ?? '';
if ($command === 'validateaddress') {
    echo str_starts_with($args[1], 'u1') ? "true\n" : "false\n";
    exit;
}
if ($state['down'] ?? false) {
    $fail("Failed to connect to gRPC server.\nDetails:\nconnection refused");
}
$tip = $state['tip'];
if (array_key_exists(implode(' ', $args), $state['bad'] ?? [])) {
    echo $state['bad'][implode(' ', $args)] . "\n";
    exit;
}
$hash = static fn(int $h): string =>
    hash('sha256', 'block ' . $h . ($h >= ($state['fork'] ?? PHP_INT_MAX) ? ' ' . $state['branch'] : ''));
switch ($command) {
    case 'blockcount':
        echo $tip . "\n";
        break;
    case 'syncstatus':
        $synced = $state['synced'] ?? true;
        echo json_encode(['block_height' => $tip, 'estimated_height' => $synced ? $tip : $tip + 500, 'is_synced' => $synced]) . "\n";
        break;
    case 'blockhash':
        if ((int)$args[1] > $tip) {
            $fail('block ' . $args[1] . ' is past the tip ' . $tip);
        }
        if (($state['slow'] ?? 0) > 0) {
            $start = microtime(true);
            usleep((int)($state['slow'] * 1e6));
            file_put_contents(__DIR__ . '/fake_scanner.times', $args[1] . ' ' . $start . ' ' . microtime(true) . "\n", FILE_APPEND);
        }
        echo $hash((int)$args[1]) . "\n";
        break;
    case 'scan':
        $from = (int)$args[1];
        $to = $from + (int)$args[2] - 1;
        if ($to > $tip) {
            $fail('block ' . $to . ' is past the tip ' . $tip);
        }
        [$a, $b] = $state['unreadable'] ?? [1, 0];
        if ($a <= $to && $b >= $from) {
            $fail('Failed to parse transaction ' . hash('sha256', 'tx') . ': invalid consensus branch id 0x77190ad9');
        }
        $blocks = [];
        for ($h = $from; $h <= $to; $h++) {
            $blocks[$h] = ['hash' => $hash($h), 'time' => time() - ($state['age'] ?? 0) - ($tip - $h) * 25];
            if (isset($state['tx'][$h])) {
                $blocks[$h] += ['confirmations' => $tip - $h + 1, 'tx' => $state['tx'][$h]];
            } elseif (($args[3] ?? '') !== '1') {
                unset($blocks[$h]);
            }
        }
        echo json_encode((object)$blocks) . "\n";
        break;
    default:
        $fail('unknown command ' . $command);
}
