<?php declare(strict_types=1);

namespace Indexer;

use SodiumException;
use RuntimeException;

class Protocol
{
    protected static Database $db;
    protected static array $domainsCache = [];
    protected static array $domainIntermediateState = [];

    /**
     * The names this process has carried a command of forward (commitDomainState()), by tree key
     * (treeKey()): a REG the indexer's database does not hold yet already takes its tree path.
     *
     * @var array<string, string> 16-byte tree key => name
     */
    protected static array $pathHolders = [];

    protected static array $commandArgsCountCache = [];

    /** Length in bytes of a name's tree key: zns-core's KEY_LEN (MAX_DEPTH 128 bits / 8). */
    public const int TREE_KEY_LEN = 16;

    /// Slack allowed between a command's nonce and its block timestamp, in seconds.
    /// Covers client clock skew without letting a nonce be pushed far into the future.
    public const int NONCE_FUTURE_TOLERANCE = 300;

    // available domain zones. Must equal zns-core's ALLOWED_ZONES.
    protected const array DOMAIN_ZONES = ['zcash', 'zec', 'private', 'secure', 'safe'];

    // OPs
    public const string OP_REG = 'REG';
    public const string OP_UPD = 'UPD';
    public const string OP_CHG = 'CHG';
    public const string OP_LST = 'LST';
    public const string OP_ULT = 'ULT';
    public const string OP_BUY = 'BUY';

    protected const array OP_LIST = [
        self::OP_REG,
        self::OP_UPD,
        self::OP_CHG,
        self::OP_LST,
        self::OP_ULT,
        self::OP_BUY
    ];

    // The protocol header
    protected const array PROTOCOL_HEADER = [
        'marker' => 0,
        'version' => 1,
        'op' => 2,
        'domain_name' => 3,
    ];

    // Several command format for various OPs
    protected const array COMMAND_TYPE_1 = [
        'target_address' => 4,
        'pubkey' => 5,
        'price' => null,
        'nonce' => 6,
        'signature' => 7
    ];
    protected const array COMMAND_TYPE_2 = [
        'target_address' => null,
        'pubkey' => 4,
        'price' => null,
        'nonce' => 5,
        'signature' => 6
    ];
    protected const array COMMAND_TYPE_3 = [
        'target_address' => null,
        'pubkey' => 4,
        'price' => 5,
        'nonce' => 6,
        'signature' => 7
    ];

    // Command formats to OPs mapping
    protected const array COMMAND_FORMAT = [
        self::OP_REG => self::COMMAND_TYPE_1,
        self::OP_UPD => self::COMMAND_TYPE_1,
        self::OP_BUY => self::COMMAND_TYPE_1,
        self::OP_CHG => self::COMMAND_TYPE_2,
        self::OP_ULT => self::COMMAND_TYPE_2,
        self::OP_LST => self::COMMAND_TYPE_3,
    ];

    public const array PRICES_REG = [
        1 => 550000000,
        2 => 400000000,
        3 => 245000000,
        4 => 120000000,
        5 =>  65000000,
        6 =>  35000000,
        7 =>  15000000,
    ];
    public const array PRICES_UPD = [
        1 => 600000,
        2 => 400000,
        3 => 200000,
        4 => 110000,
        5 =>  80000,
        6 =>  50000,
        7 =>  25000,
    ];

    public static function init(Database $db): void
    {
        self::$db = $db;
    }

    /**
     * @param string $command
     * @param int $txAmount
     * @param int $blockTime
     * @param bool $preCheck
     * @return array
     * @throws RuntimeException
     */
    public static function parseCommand(
        string $command,
        int $txAmount,
        int $blockTime,
        bool $preCheck = false
    ): array {
        $out = [];
        $parts = explode(':', $command);

        foreach (self::PROTOCOL_HEADER as $param => $index) {
            if (!isset($parts[$index]) ||
                match ($param) {
                    // PROTOCOL_MARKER: the wire marker carries the network prefix (tzNS on testnet).
                    'marker' => $parts[$index] === PROTOCOL_MARKER,
                    'version' => $parts[$index] === '1',
                    'op' => in_array($parts[$index], self::OP_LIST, true),
                    'domain_name' => self::isDomainNameValid($parts[$index]),
                } === false) {
                return [];
            }
            $out[$param] = $parts[$index];
        }

        if (($partsCount = count(self::PROTOCOL_HEADER) + self::commArgCount($out['op'])) !== count($parts)) {
            return [];
        }

        if ($preCheck === false) {
            $domainExists = self::domainExists($out['domain_name']);
            if ($out['op'] === self::OP_REG) {
                // If domain is registering, it should not exist, and no other name may hold its
                // whole tree path (pathTaken())
                if ($domainExists || self::pathTaken($out['domain_name'])) {
                    return [];
                }
            // if domain for update doesn't exist
            } elseif ($domainExists === false) {
                return [];
            }
        }

        try {
            foreach (self::COMMAND_FORMAT[$out['op']] as $param => $index) {
                if ($index === null) {
                    $out[$param] = match ($param) {
                        'target_address' => $preCheck ? '' : self::$domainsCache[$out['domain_name']]['target_address'],
                        'price' => ($preCheck || in_array($out['op'], [self::OP_REG, self::OP_BUY, self::OP_ULT], true)) ? 0 :
                            self::$domainsCache[$out['domain_name']]['price'],
                        default => throw new RuntimeException('Unknown default param: ' . $param),
                    };
                    continue;
                }
                if (!isset($parts[$index]) ||
                    match ($param) {
                        // Only its form here: the full check runs the scanner, so it comes last
                        // (see below).
                        'target_address' => self::isAddressWellFormed($parts[$index]),
                        'pubkey' => self::isValidEd25519Pubkey($parts[$index]),
                        // ctype_digit rejects whitespace, a leading '+' and any non-digit;
                        // FILTER_VALIDATE_INT additionally rejects leading zeros and values
                        // that overflow PHP_INT_MAX. Together they accept only the exact
                        // canonical decimal form, so one command has exactly one valid memo.
                        'nonce', 'price' => ctype_digit($parts[$index]) &&
                            filter_var($parts[$index], FILTER_VALIDATE_INT) !== false &&
                            is_int($parts[$index] = (int)$parts[$index]) && $parts[$index] > 0 &&
                            // Upper-bound the nonce against the block's own timestamp. A
                            // command is signed before it is broadcast, so its nonce cannot
                            // legitimately exceed the block that carries it.
                            // NONCE_FUTURE_TOLERANCE absorbs ordinary client clock skew;
                            // it is a constant, so it stays deterministic.
                            ($param === 'price' ||
                                ($param === 'nonce' &&
                                    $parts[$index] <= $blockTime + self::NONCE_FUTURE_TOLERANCE)),
                        // skip sign check if this is pre-check for OP_CHG
                        'signature' => ($preCheck && $out['op'] === self::OP_CHG) ||
                            (
                                strlen($parts[$index]) === 128 &&
                                ctype_xdigit($parts[$index]) &&
                                strtolower($parts[$index]) === $parts[$index] &&
                                sodium_crypto_sign_verify_detached(
                                    hex2bin($parts[$index]),
                                    implode(':', array_slice($parts, 0, $partsCount - 1)),
                                    // If we change the domain owner, we need to get old pubkey to check the signature
                                    hex2bin($out['op'] !== self::OP_CHG ? $out['pubkey'] :
                                        self::$domainsCache[$out['domain_name']]['owner_pubkey'])
                                )
                            )
                    } === false) {
                    return [];
                }
                $out[$param] = $parts[$index];
            }
        } catch (SodiumException) {
            return [];
        }

        if ($preCheck === false) {
            if ($out['op'] !== self::OP_REG) {
                if (
                    // if nonce in DB equal or more that came in the command
                    self::$domainsCache[$out['domain_name']]['nonce'] >= $out['nonce'] ||
                    // if OP_UPD and nothing to change
                    ($out['op'] === self::OP_UPD && self::$domainsCache[$out['domain_name']]['target_address'] === $out['target_address']) ||
                    // if OP_BUY and TX Amount not equal the selling price of the domain
                    ($out['op'] === self::OP_BUY && $txAmount !== self::$domainsCache[$out['domain_name']]['price']) ||
                    // owner hasn't changed via CHG / there's no point to BUY from yourself
                    (in_array($out['op'], [self::OP_CHG, self::OP_BUY], true) && self::$domainsCache[$out['domain_name']]['owner_pubkey'] === $out['pubkey']) ||
                    // if OP_UPD or OP_CHG called on the domain which is on sale
                    (in_array($out['op'], [self::OP_UPD, self::OP_CHG], true) && self::$domainsCache[$out['domain_name']]['price'] !== 0) ||
                    // if OP_ULT or OP_BUY called on the domain which is not on sale
                    (in_array($out['op'], [self::OP_ULT, self::OP_BUY], true) && self::$domainsCache[$out['domain_name']]['price'] === 0) ||
                    // on any update check that the operation is initiated by the domain owner
                    (in_array($out['op'], [self::OP_UPD, self::OP_LST, self::OP_ULT], true) && self::$domainsCache[$out['domain_name']]['owner_pubkey'] !== $out['pubkey'])
                ) {
                    return [];
                }
            }
        }

        // The full check of a target address the memo carries, last: it runs the scanner, a process
        // of its own, where every check above costs next to nothing. Run first, it started that
        // process for any memo with a well-formed address in it, a signature no key made or a stale
        // nonce included, on the registrar and on every indexer. Every check has to pass all the
        // same, so the commands taken are the same.
        if (self::COMMAND_FORMAT[$out['op']]['target_address'] !== null && !self::isAddressValid($out['target_address'])) {
            return [];
        }

        if ($preCheck === false) {
            self::$domainIntermediateState = [
                'target_address' => $out['target_address'],
                'owner_pubkey' => $out['pubkey'],
                'nonce' => $out['nonce'],
                'price' => $out['price'],
            ];
        }

        return $out;
    }

    /**
     * The note carrying a transaction's command, or null when it carries none.
     *
     * One command per transaction: the FIRST note this viewing key decrypts whose memo passes
     * parseCommand's pre-check - its format and, for every OP but CHG, its signature, nothing
     * that depends on domain state. The notes after it are never looked at, even when this
     * one is then refused by the full check or underpaid; the transaction simply carries no
     * valid command.
     *
     * The registrar and the indexer must pick the same note, or their trees diverge. Both see
     * a transaction's notes in the same order, by Ironwood action index (rust_tx_scanner keys
     * its `inputs` by it), but they judge them at different moments: the registrar at ingest,
     * before the domain state the command will meet is known, the indexer against that state.
     * A rule that skipped a note the full check refuses would therefore pick a different note
     * on each side - the indexer would apply a second command the registrar never queued, and
     * the two roots would part for good. The state-free pre-check is what both can agree on.
     *
     * @param array $notes rust_tx_scanner's `inputs` of one transaction: action index =>
     *                     ['amount' => zatoshi, 'memo' => text or null], in action order
     * @param int $blockTime the time of the block carrying the transaction
     * @return array{output: int, memo: string, amount: int, command: array}|null
     * @throws RuntimeException
     */
    public static function commandOutput(array $notes, int $blockTime): ?array
    {
        foreach ($notes as $actionIndex => $oneNote) {
            // The amount is the note's value in zatoshi, an integer straight from the
            // decrypted note: no float ever stands in for it.
            if (!isset($oneNote['memo']) || !is_int($amount = $oneNote['amount'] ?? null) || $amount <= 0) {
                continue;
            }
            if (($command = self::parseCommand($oneNote['memo'], $amount, $blockTime, true)) !== []) {
                return [
                    'output' => $actionIndex,
                    'memo' => $oneNote['memo'],
                    'amount' => $amount,
                    'command' => $command,
                ];
            }
        }

        return null;
    }

    /**
     * @param string $op
     * @return int
     */
    protected static function commArgCount(string $op): int
    {
        if (!isset(self::$commandArgsCountCache[$op])) {
            self::$commandArgsCountCache[$op] = 0;
            foreach (self::COMMAND_FORMAT[$op] as $index) {
                if ($index === null) {
                    continue;
                }
                self::$commandArgsCountCache[$op]++;
            }
        }
        return self::$commandArgsCountCache[$op];
    }

    /**
     * The zones a name can be registered in, in the order they are offered. Served by the APIs so
     * that clients follow the protocol instead of a copy of this list that can drift from it.
     *
     * @return string[]
     */
    public static function getZones(): array
    {
        return self::DOMAIN_ZONES;
    }

    /**
     * Every operation a command can carry (the `op` of a history row): what /v1.0/activity filters by.
     *
     * @return string[]
     */
    public static function getOps(): array
    {
        return self::OP_LIST;
    }

    /**
     * @param string $domainName
     * @return bool
     */
    public static function isDomainNameValid(string $domainName): bool
    {
        if ($domainName === '' || strlen($domainName) > 64 || substr_count($domainName, '.') !== 1 ||
            str_starts_with($domainName, '-') || str_contains($domainName, '--')) {
            return false;
        }
        $domainNameParts = explode('.', $domainName);
        if ($domainNameParts[0] === '' || str_ends_with($domainNameParts[0], '-') ||
            !in_array($domainNameParts[1], self::DOMAIN_ZONES, true)) {
            return false;
        }
        // The D modifier is REQUIRED: without it PCRE lets `$` match before a trailing
        // newline, so "test\n.zcash" would be accepted here while the SP1 circuit
        // rejects it — an unprovable batch that halts the checkpoint chain.
        if (!preg_match("/^[a-z0-9-]+$/D", $domainNameParts[0])) {
            return false;
        }

        return true;
    }

    /**
     * @param string $address
     * @return bool
     */
    /**
     * Cheap structural pre-filter, then the AUTHORITATIVE check.
     * The local checks are kept purely to avoid spawning a process for obvious junk.
     */
    protected static array $addressValidationCache = [];

    public static function isAddressValid(string $address): bool
    {
        return self::$addressValidationCache[$address] ?? (self::$addressValidationCache[$address] =
            (self::isAddressWellFormed($address) && Rpc::validateAddress($address)));
    }

    /**
     * Whether an address has the form of one: what passes may still be no address, which only
     * isAddressValid() tells, with a process of the scanner's.
     *
     * @param string $address
     * @return bool
     */
    public static function isAddressWellFormed(string $address): bool
    {
        // Enforce lowercase canonical formatting
        if ($address === '' || strtolower($address) !== $address || strlen($address) > 232) {
            return false;
        }

        // A Unified Address is Bech32m: its prefix ("u", "utest") and its data are lowercase letters
        // and digits, so nothing else passes the scanner's check either. The rest is refused here,
        // without a process for it - for an API request too (a reverse resolve, a balance) - and
        // never reaches the scanner's command line, where one starting with "-" was read as an option.
        return preg_match('/^[a-z0-9]+$/D', $address) === 1;
    }

    /**
     * @param string $pubkeyHex
     * @return bool
     */
    public static function isValidEd25519Pubkey(string $pubkeyHex): bool
    {
        // Basic length check (Must be exactly 32 bytes / 64 hex chars)
        // Enforce hexadecimal characters of length 64
        if (strlen($pubkeyHex) !== 64 || !ctype_xdigit($pubkeyHex) || strtolower($pubkeyHex) !== $pubkeyHex) {
            return false;
        }

        $pubkeyBytes = hex2bin($pubkeyHex);

        // The Curve Conversion Validation
        try {
            // This function enforces strict mathematical validation on the curve point.
            // It will throw a SodiumException if the point is invalid or part of a weak subgroup.
            sodium_crypto_sign_ed25519_pk_to_curve25519($pubkeyBytes);
            return true;
        } catch (SodiumException) {
            return false;
        }
    }

    /**
     * @param string $domain
     * @param bool $useCache
     * @return bool
     * @throws RuntimeException
     */
    public static function domainExists(string $domain, bool $useCache = true): bool
    {
        if ($useCache === false || !isset(self::$domainsCache[$domain])) {
            if (($qr = self::$db->doSelect(
                'domains_history',
                ['target_address', 'owner_pubkey', 'nonce', 'price'],
                ['domain_name' => $domain],
                'ORDER BY `domain_block_id` DESC, `nonce` DESC LIMIT 1'
            )) === false) {
                throw new RuntimeException(
                    'Failed to query domains for existence check',
                    INT_EXC_DB
                );
            }

            if ($useCache) {
                self::$domainsCache[$domain] = $qr->num_rows === 0 ? false : $qr->fetch_assoc();
            } else {
                return $qr->num_rows !== 0;
            }
        }

        return is_array(self::$domainsCache[$domain]);
    }

    /**
     * A name's tree key: the first 128 bits of SHA-256 of the name, as zns-core's key_of(). The
     * Sparse Merkle Tree keeps a name's leaf on the path these bits spell out.
     *
     * @param string $domain
     * @return string 16 raw bytes
     */
    public static function treeKey(string $domain): string
    {
        return substr(hash('sha256', $domain, true), 0, self::TREE_KEY_LEN);
    }

    /**
     * Whether another name already holds the whole tree path of $domain: the tree keys of both
     * (treeKey()) are equal. The tree holds one leaf per path, so it cannot take the second one -
     * rr-proxy refuses the update and the circuit cannot prove it - and a REG of such a name is
     * refused (and refunded) as a REG of a taken name is. By chance two names meet like this with
     * odds of about 2^-128 a pair; finding such a pair takes about 2^64 hashing, so it is only met
     * when made on purpose.
     *
     * Reads the names this process has carried a command of forward, then the indexer's `domains`
     * by its `domain_key` column (the same key, generated from `domain_name`).
     *
     * @param string $domain
     * @return bool
     * @throws RuntimeException
     */
    public static function pathTaken(string $domain): bool
    {
        $key = self::treeKey($domain);
        if ((self::$pathHolders[$key] ?? $domain) !== $domain) {
            return true;
        }

        if (($qr = self::$db->doPlainQuery(
            'SELECT 1 FROM `domains` WHERE `domain_key` = UNHEX({%key%}) AND `domain_name` <> {%name%} LIMIT 1',
            ['{%key%}' => bin2hex($key), '{%name%}' => $domain]
        )) === false) {
            throw new RuntimeException(
                'Failed to query domains for the tree path check',
                INT_EXC_DB
            );
        }

        return $qr->num_rows !== 0;
    }

    /**
     * @param array $command
     * @param int $amount
     * @return bool
     */
    public static function paymentAmountValid(array $command, int $amount): bool
    {
        // for BUY, the TX amount is the domain selling price
        return $command['op'] === self::OP_BUY ||
            $amount === self::getDomainPrice($command['domain_name'], $command['op']);
    }

    /**
     * @param string $domain
     * @param string $op
     * @return int
     */
    public static function getDomainPrice(string $domain, string $op): int
    {
        $len = strlen(explode('.', $domain)[0]);
        if ($op === self::OP_REG) {
            return self::PRICES_REG[min($len, 7)];
        }
        return self::PRICES_UPD[min($len, 7)];
    }

    /**
     * @param string $domain
     * @return void
     */
    public static function commitDomainState(string $domain): void
    {
        self::$domainsCache[$domain] = self::$domainIntermediateState;
        self::$pathHolders[self::treeKey($domain)] = $domain;
        self::clearDomainState();
    }

    /**
     * @return void
     */
    public static function clearDomainState(): void
    {
        self::$domainIntermediateState = [];
    }
}
