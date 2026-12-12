<?php declare(strict_types=1);

namespace Indexer;

use RuntimeException;

/**
 * A call of the transaction scanner (rust_tx_scanner) that ended with an error: the lightwalletd
 * node does not answer, does not have what was asked for, or gave something the scanner cannot
 * read. The run ends and the next one tries again; nothing is committed from a failed scan.
 *
 * The message holds the whole command, for the log. What the scanner said alone is in $output: the
 * command line carries the viewing key, which has no place in a message to the admin. $timedOut: the
 * scanner was stopped at its time limit (Rpc::execRawCommand()), the node holding it rather than
 * answering.
 */
class RpcException extends RuntimeException
{
    public function __construct(string $command, public readonly string $output, public readonly bool $timedOut = false)
    {
        parent::__construct('RPC: Command: ' . $command . ', Output: ' . $output);
    }
}
