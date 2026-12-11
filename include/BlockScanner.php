<?php declare(strict_types=1);

namespace Indexer;

use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use RuntimeException;

/**
 * Reads a range of blocks and finds the commands the protocol carries out in them: the sync of the
 * indexer, and whatever else has to judge the chain by exactly the same rules.
 *
 * The state each command meets is Protocol's: what Protocol::domainExists() reads, and the domain
 * state it keeps. Every command carried out moves that state on (Protocol::commitDomainState()), so
 * a range is scanned on top of the state as of the block before it, and leaves Protocol holding the
 * state as of its last block. Nothing is written anywhere: what becomes of the commands is the
 * caller's.
 *
 * The blocks are read in steps of up to COIN_SYNC_BLOCK_STEP, one call of the scanner each: the
 * scanner downloads every transaction of a block to find the notes INCOME_WALLET's viewing key
 * decrypts, so a step costs about its blocks' transactions, and the call itself - a process and a
 * connection to the node - about as much as a few blocks. The blocks are still judged one at a
 * time, in the order of the chain.
 */
final class BlockScanner
{
    /**
     * @param Rpc $gRpc the scanner, with INCOME_WALLET's viewing key
     * @param int $from the first block to scan
     * @param int $to the last block to scan
     * @param callable(int, string, bool): void|null $scanned called once each step of up to
     *        COIN_SYNC_BLOCK_STEP blocks is fully scanned, with its last block, the hash of that block,
     *        and whether the range has given no command up to it
     * @param string|null $after the hash of block $from - 1, when the caller has it: block $from has to
     *        be built on it
     * @param bool $untilCommand stop at the first command, before carrying it out: it is returned
     *        alone, Protocol's state is left as it was, and its block is not given to $scanned - the
     *        block before it is, when it is in the same step. The first step then reads block $from
     *        alone: the pre-scan (PreScan) holding before a command reads only that block again,
     *        run after run, until the checkpoint that carries it comes
     * @param int|null $stopAt a time() to stop at: once a step is scanned at or past it, the scan
     *        returns, and the rest of the range is left unscanned. The first step is always scanned.
     *        Only for a caller that goes by what $scanned was given (the pre-scan): the answer does
     *        not tell how far the scan got
     * @return array the commands carried out, in the order the chain holds them: parseCommand()'s
     *         answer with `tx_id`, `block_id`, `block_hash` and `block_time`
     * @throws GuzzleException|RuntimeException|JsonException
     */
    public static function scan(
        Rpc $gRpc,
        int $from,
        int $to,
        ?callable $scanned = null,
        ?string $after = null,
        bool $untilCommand = false,
        ?int $stopAt = null
    ): array {
        $newData = [];
        // The hash the next step has to be built on. Each call of the scanner checks that the blocks
        // it read make one chain, but the steps are read one after another, so a reorganisation
        // between two of them would otherwise give a range made of two branches. The block before a
        // step is read again with it: the same hash there means the same branch.
        $prevHash = $after;
        for ($block = $from; $block <= $to; $block += $blockLimit) {
            $blockLimit = min($untilCommand && $block === $from ? 1 : COIN_SYNC_BLOCK_STEP, $to - $block + 1);
            $overlap = $prevHash === null ? 0 : 1;
            $scanResult = $gRpc->scanTXRange($block - $overlap, $blockLimit + $overlap, true);
            if (count($scanResult) !== $blockLimit + $overlap) {
                throw new RuntimeException(
                    'Got ' . count($scanResult) . ' blocks from the scanner, not the ' . ($blockLimit + $overlap) .
                    ' asked for from block ' . ($block - $overlap)
                );
            }

            for ($scanBlockID = $block - $overlap; $scanBlockID < $block + $blockLimit; $scanBlockID++) {
                $scanBlockData = $scanResult[$scanBlockID] ?? null;
                if (!is_array($scanBlockData) || !is_int($scanBlockData['time'] ?? null) ||
                    !is_string($scanBlockData['hash'] ?? null) ||
                    preg_match('/^[0-9a-f]{64}$/D', $scanBlockData['hash']) !== 1) {
                    throw new RuntimeException(
                        'Got wrong block ' . $scanBlockID . ' from the scanner: ' . json_encode($scanBlockData)
                    );
                }
                // Not an error to stop for: the next run reads the range again, from the chain as it
                // is then.
                if ($scanBlockID < $block) {
                    if ($scanBlockData['hash'] !== $prevHash) {
                        throw new RuntimeException(
                            'Block ' . $scanBlockID . ' is ' . $scanBlockData['hash'] . ', not ' . $prevHash .
                            ' read before: the chain was reorganised during the scan'
                        );
                    }
                    continue;
                }
                // The block before this one: the last one fully scanned, when it is in this step
                $hashBefore = $prevHash;
                $prevHash = $scanBlockData['hash'];

                foreach ($scanBlockData['tx'] ?? [] as $scanTXData) {
                    // there can't be more than one command in the same tx: the first note
                    // carrying a well-formed one decides it, exactly as on the registrar
                    // (see Protocol::commandOutput)
                    if (($commandOutput = Protocol::commandOutput($scanTXData['inputs'], $scanBlockData['time'])) === null) {
                        continue;
                    }
                    $txValue = $commandOutput['amount'];

                    // The full check, against the domain state this command meets. A refusal
                    // here does not send us on to the next note - see commandOutput().
                    if (($commandData = Protocol::parseCommand(
                        $commandOutput['memo'],
                        $txValue,
                        $scanBlockData['time']
                    )) === []) {
                        continue;
                    }

                    // ignore TX with wrong coin amount
                    if (Protocol::paymentAmountValid($commandData, $txValue) === false) {
                        Protocol::clearDomainState();
                        continue;
                    }

                    $commandData['tx_id'] = $scanTXData['tx_hash'];
                    $commandData['block_id'] = $scanBlockID;
                    $commandData['block_hash'] = $scanBlockData['hash'];
                    $commandData['block_time'] = $scanBlockData['time'];

                    if ($untilCommand) {
                        // Not carried out: the state stays as of the block before this one, which
                        // is scanned to the end - given to $scanned here when this step holds it.
                        Protocol::clearDomainState();
                        if ($scanned !== null && $scanBlockID > $block) {
                            $scanned($scanBlockID - 1, $hashBefore, true);
                        }
                        return [$commandData];
                    }

                    Protocol::commitDomainState($commandData['domain_name']);
                    $newData[] = $commandData;
                }
            }

            if ($scanned !== null) {
                $scanned($block + $blockLimit - 1, $prevHash, $newData === []);
            }
            if ($stopAt !== null && time() >= $stopAt) {
                break;
            }
        }

        return $newData;
    }

    /**
     * The `domains_history` row of a command scan() found carried out: the domain state it leaves,
     * and where it was carried out.
     *
     * @param array $command one of scan()'s answer
     * @return array{domain_name: string, domain_block_id: int, domain_block_hash: string, domain_ts: int,
     *     target_address: string, owner_pubkey: string, domain_tx: string, op: string, nonce: int, price: int}
     */
    public static function historyRow(array $command): array
    {
        return [
            'domain_name' => $command['domain_name'],
            'domain_block_id' => $command['block_id'],
            'domain_block_hash' => $command['block_hash'],
            'domain_ts' => $command['block_time'],
            'target_address' => $command['target_address'],
            'owner_pubkey' => $command['pubkey'],
            'domain_tx' => $command['tx_id'],
            'op' => $command['op'],
            'nonce' => $command['nonce'],
            'price' => $command['price'],
        ];
    }
}
