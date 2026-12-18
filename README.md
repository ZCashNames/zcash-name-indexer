# ZCash Name Indexer

The **ZCash Name Indexer** is a core back-end component of the **ZCash Name Service (zNS)** ecosystem. It reconstructs the entire domain-name state by scanning shielded ZCash transactions, maintains that state in a Sparse Merkle Tree, and cross-checks its own tree against the roots anchored on an EVM contract.

Anyone can run it. That is the point: zNS is secured by *public, deterministic replication*, and this daemon is the thing that replicates.

---

## 📖 Documentation
Detailed installation guides, architecture overview, and API references are available at the official documentation portal:
* **[docs.zcashnames.co](https://docs.zcashnames.co)**

---

## 🔐 Trust Model — read this first

zNS is **not** secured by its ZK proof alone, and it is **not** a trusted-sequencer system.

**How commands reach the protocol.** A user sends a shielded ZCash note to the registrar's protocol address. The **amount is the payment** and the **ZIP-302 memo is the signed command** — both in the same note, so intent and payment are atomically bound with no separate reference needed. Block height, index within the block, and input index give every command a deterministic total order.

**Why anyone can check the registrar.** The registrar publishes the protocol address *and its viewing key* — this indexer serves both from `/v1.0/info` (see below). Any third party can therefore:

1. scan the chain with that key and recover every command and payment from genesis, in canonical order;
2. replay them through this open-source indexer, which implements the same protocol;
3. compute the SMT root independently;
4. compare it against the root anchored on-chain.

A registrar that censors a paid command, invents a transfer, mis-credits, or reorders produces a root that **every** independent indexer contradicts. Deviation is publicly detectable by anyone, without permission or special access.

**What the ZK proof is actually for.** It lets the EVM anchor contract accept a state root without scanning ZCash. It proves the transition rules were followed given the supplied inputs. It does **not** prove the inputs were the real chain command stream — replication does that job, and does it better, because an indexer sees the decrypted amount and memo while a circuit would only see a note commitment.

**Property: fraud-evident, not fraud-preventing.** A bad batch can land on-chain and be contradicted afterwards; recovery is social, not automatic.

---

## 🚀 Key Features

* **Dual-State Synchronizer**: Parses ZCash transactions alongside the checkpoints read from the anchor contract's own state, and refuses to advance when the two disagree. Checkpoints come from `eth_call` against the contract's `tipIndex` and `rootAt`, never from event logs — public RPC endpoints refuse `eth_getLogs` outright, and a log stream would still report a rolled-back root as current.
* **Compact Sparse Merkle Tree**: A 128-level keyspace in which each leaf floats up to the shallowest depth where its key prefix is unique — so a tree holding *n* domains stores roughly *n* nodes, not 128 per key. Backed by RocksDB through the [`rr-proxy`](https://github.com/ZCashNames/zcash-name-rr-proxy) daemon.
* **Database Consistency**: MySQL two-phase commit (XA) with automatic crash recovery, so MySQL and RocksDB cannot drift apart after a failed commit.
* **Domain Resolution APIs**: Forward resolution, reverse resolution, owner lookup, checkpoint registry, per-domain history, and Merkle proofs for any of them.
* **Self-Verification**: `/v1.0/info` reports `indexer_synced` — whether this node's own computed root matches the last root anchored on-chain.
* **Pre-scan between checkpoints**: The blocks past the last checkpoint are read while the chain makes them, up to the first block that carries a command, so a checkpoint that comes weeks after the one before leaves only the last stretch of its range to scan.

---

## 🌳 The Compact Sparse Merkle Tree

Two properties surprise people coming from a dense SMT, and both are deliberate:

* **An empty subtree is 32 zero bytes at every height.** There is no ladder of precomputed empty-node hashes. Consequently **the root of an empty tree is all zeros** — a freshly started `rr-proxy` reporting `0000…0000` from `/v1.0/getRoot` is correct, not broken.
* **Domain-separation tags are load-bearing.** Leaves are `SHA256(0x00 ‖ …)` and internal nodes `SHA256(0x01 ‖ L ‖ R)`. In a dense tree these were defence in depth; in the compact tree, where a leaf can appear at any depth, they are what prevents leaf/node confusion.

A proof therefore carries a `depth`, the sibling list, and a `terminal` describing what was found at the end of the path: `Occupied` (the key is present), `Vacant` (the subtree is empty), or `Blocked` (a *different* key already occupies that slot — the proof then includes that key's full record, which is required for soundness).

The full specification lives in the prover repository at `docs/compact-smt.md`, together with an independent Python implementation used to generate golden vectors. This indexer, the `rr-proxy` daemon, and the SP1 circuit must all agree byte-for-byte with it.

---

## 📡 Protocol Summary

Commands are ZIP-302 memos of the form:

```
zNS:1:<OP>:<domain>:<args…>:<nonce>:<ed25519-signature>
```

**One command per transaction.** It is carried by the *first* note this viewing key decrypts
whose memo is a well-formed command — its format and, for every OP but `CHG`, its signature.
The notes after it are never looked at, even when that command is then refused or underpaid.
The registrar decides at ingest, before it knows the domain state the command will meet, so
this is the only rule it and every indexer can apply alike.

| OP | Meaning | Signed by |
|:---|:---|:---|
| `REG` | Register a new domain | registrant |
| `UPD` | Update the target address | current owner |
| `CHG` | Transfer the domain to a new owning pubkey | current owner |
| `LST` | List on the marketplace at a price, or change the price of a listing | owner — this signature *is* the standing offer to sell |
| `ULT` | Delist: withdraw a listing, resetting the price to zero | owner |
| `BUY` | Purchase a listed domain | buyer — the seller's `LST` supplies the other half of the agreement |

There is no separate seller signature on a sale: `LST` pins the price into the tree, and the circuit binds a `BUY` to it by asserting the listed price is non-zero and unchanged. Symmetrically, `ULT` is only valid on a domain that *is* listed.

Supported zones: `.zcash`, `.zec`, `.private`, `.secure`, `.safe`.

Prices are length-tiered (1-character labels cost the most) and defined as protocol constants in `include/Protocol.php`; the registrar serves them from its `/v1.0/prices` endpoint.

---

## 🌐 HTTP API

All endpoints live under `/v1.0/` and answer `{"response": …}` or `{"error":{"error_message": …}}`. `GET` returns defaults; `POST` with a JSON body selects options.

### `GET /v1.0/info`
Node status. `POST {"extended": true}` additionally returns the registrar address and viewing key — what anyone needs to replicate independently.

```json
{"response":{
  "last_processed_coin_block": 3422048,
  "last_checkpoint": {"idx": 42, "block_id": 3422048, "smt_root": "b4c9dacf…"},
  "indexer_smt_root": "b4c9dacf…",
  "anchored_smt_root": "b4c9dacf…",
  "indexer_synced": true,
  "checkpoints_behind": false,
  "anchored_epoch": 1,
  "sync_stopped": false,
  "domains_count": 0,
  "zones": ["zcash", "zec", "private", "secure", "safe"],
  "registrar_address": "u146xylzx0…",
  "registrar_viewing_key": "uview…"
}}
```

`indexer_synced` is the value to watch: `false` means this node's computed root does not match the last anchored checkpoint — either it is still catching up, or it disagrees with the registrar. `sync_stopped` is `true` while the node waits for its operator (see [Epoch changes and rollbacks](#epoch-changes-and-rollbacks) below); it keeps serving the state it has, but no longer follows the chain. `zones` lists the zones a name can be registered in, the same list the registrar serves from `/v1.0/getPaymentAddress`.

`anchored_epoch` is the anchor epoch this node is configured for (`EVM_NETWORK['expected_epoch']`), not a reading of the chain. A node updated ahead of a rules change already reports the new epoch while the contract's timelock runs, and serves the state made under the one before until the change comes into force. To compare with the chain, read the contract's `anchoredState()` (root and epoch together).

### `GET /v1.0/getRoot`
The current SMT root as hex. All zeros means the tree is empty.

### `GET /v1.0/resolve/{domain}`
Forward resolution, with the Merkle proof for the answer.

* `GET /v1.0/resolve/reverse/{address}` — every domain pointing at an address.
* `GET /v1.0/resolve/owner/{pubkey}` — every domain held by an Ed25519 pubkey.
* `POST {"extended": true}` adds creation/update block IDs and the originating transaction.
* `POST {"with_checkpoint": true}` adds `checkpoint`, the anchored checkpoint whose root the proof was built against, so a client can verify the proof against a value that exists on-chain. It is `null` while a sync is being committed. `smt_root` is in every answer either way.
* The names are read from MySQL and their proofs from rr-proxy. A sync commits the tree first and MySQL right after it, so a lookup landing between the two would pair the fields of one state with a proof of the next. Such a lookup is made again twice, 0.1 s apart, and if the two still differ (a sync that broke off between its two commits, until its next run repairs that), the answer is the error `The names are being updated, repeat the request`.
* The reverse and owner lookups answer in name order, at most 500 names at a time. `POST {"count": n}` asks for fewer, and `POST {"after": "<name>"}` for the names after that one: pass the last name of a full page to read the next. A page past the last name is an empty list.

Responses carry `merkle_proof`, `proof_depth`, and `proof_terminal`, which are exactly what a client needs to verify inclusion without trusting this server.

### `GET /v1.0/checkpoints`
Anchored checkpoints, newest first. `POST` accepts `order`, `count`, `from_block`.

### `GET /v1.0/history/{domain}`
Every recorded state change for a domain, in block and nonce order, at most 500 at a time. `POST` accepts `order`, `count`, `from_block_id` and `from_nonce`.

* To read it page by page, send the last row of a page back as the cursor: its `domain_block_id` as `from_block_id` and its `nonce` as `from_nonce`. One block can hold several changes of a name, and a page can end among them: with `from_block_id` alone, the next page starts at the next block and skips the rest of that one.
* `from_nonce` without `from_block_id`, or one that is not a non-negative integer, is the error `One or several params provided have wrong value`.
* Each row has `domain_block_hash`, the hash of the block the change was carried out in (since 1.4.0; `null` until the sync fills it in, see `/v1.0/activity` below).

### `GET /v1.0/activity`
Every change of every name, newest first: what an explorer lists. Each row is a history row (the state the change left the name in) with the owner, address and price of the name before the change: `prev_owner_pubkey`, `prev_target_address` and `prev_price` (`null` for a `REG`). A `BUY` row's own `price` is 0, as the name is no longer for sale after it; the price paid is its `prev_price`.

* `GET /v1.0/activity/name/{domain}`: the changes of a name.
* `GET /v1.0/activity/owner/{pubkey}`: the changes that left a name with this key, and the `CHG` or `BUY` that took one from it.
* `GET /v1.0/activity/address/{address}`: the changes that pointed a name at this address, and those that pointed one away from it.
* `GET /v1.0/activity/block/{height or hash}`: the changes carried out in a block.
* `GET /v1.0/activity/tx/{txid}`: the change a transaction carried out.
* The rows come by block, then nonce, then name, all newest first, at most 100 at a time (50 by default). `POST` accepts `count`, `op` (a list of operations, such as `["REG", "BUY"]`) and a cursor. To read the next page, send the last row of a page back: its `domain_block_id`, `nonce` and `domain_name` as `from_block_id`, `from_nonce` and `from_name`. With `from_block_id` alone, the page starts at the block below it.
* `domain_block_hash` is `null` in a row whose hash the sync has not filled in yet. A node updated from a release before 1.4.0 fills them in over its next sync runs, `FILL_BLOCK_HASHES_MAX` blocks a run. Until then, its older blocks are found by their height only.

### `GET /v1.0/search/{text}`
What a search box's text stands for. The answer is a list of matches, each a `type` and a `value`:

* digits: `block`, with `block_id` and `operations`, the number of changes it carried out (0 too);
* 64 hex digits: a block hash, a transaction and an owner key all look like that, so each one found is listed: `block`, `tx` (with its `domain_name`) and `owner`;
* an address: `address`, with `exists` (whether a name ever pointed at it);
* a name: `name`, with `exists`, then the registered names the text begins, in name order, up to `API_SEARCH_MAX_NAMES` (10) in all.

The text is lowercased first. Text that matches nothing gets an empty list.

Sample requests for every endpoint are kept as `.http` files in [`api/dev/`](api/dev/).

---

## 🛠️ System Requirements

* **PHP**: 8.6 or newer (8.6 is pinned in the Docker image and used in production) with `mysqli`, `sodium`, `bcmath`
  and `ctype`. The code uses partial function application and `mysqli_quote_string()` (the registrar `clamp()` too),
  so 8.5 and older can't run it.
  `sodium` is compiled into the PHP binary on Debian/Sury (from 8.5 on), so there is no separate `php8.6-sodium` package to install.
* **Database**: **MySQL 8.0+** (9.7 LTS in the Docker image), with the `XA_RECOVER_ADMIN` privilege — the indexer inspects and resolves prepared XA transactions on startup.
  **MariaDB will not work.** The schema uses the `utf8mb4_0900_ai_ci` collation, which MariaDB does not implement, and `XA_RECOVER_ADMIN` is a MySQL privilege with no MariaDB equivalent. This is a hard incompatibility, not a preference.
* **Key-Value Store**: RocksDB accessed via the [**rr-proxy**](https://github.com/ZCashNames/zcash-name-rr-proxy) socket daemon, which owns the compact SMT implementation.
* **Transaction scanner**: `resources/rust_tx_scanner`, which decrypts shielded notes with the configured viewing key.
  It is a build artifact of [rust_tx_scanner](https://github.com/ZCashNames/rust_tx_scanner) and is **not** in this repository — the Docker image fetches the pinned release during the build. For a manual install, download it from that project's releases into `resources/` and `chmod +x` it.
* **Nodes**:
  * Light wallet node: Lightwalletd / Zainod (gRPC).
  * EVM RPC node for the chain the anchor contract is deployed on (any Ethereum-compatible JSON-RPC).

---

## ⚙️ Configuration

Runtime configuration lives in `config/<RELEASE_TYPE>.inc.php`; start from [`config/release.inc.php.sample`](config/release.inc.php.sample). Values that matter most:

| Constant | Notes |
|:---|:---|
| `DB_CONFIG` | MySQL connection. |
| `DB_CONFIG_API` | Optional: the MySQL connection of the API (`api.php`), which only reads, so it can have a user of its own with `GRANT SELECT` on the database alone. Unset, the API uses `DB_CONFIG`. |
| `GRPC_NODE` | `host:port` of the lightwalletd/Zaino node; set, it is the only node the indexer reads. Left empty, the node is taken from the node list (`NODE_LIST_URL`), and neither part needs a node of its own. An indexer tries up to three (`INDEXER_NODE_TRIES`) of the five most reliable, in a random order and one of each operator first, and reads the first that follows the chain (see *When the node stops following the chain* below); what it reads is checked against the anchored root: a node whose blocks give another root is not read for a day, and the next run reads one of another operator (FATAL only when that gives a wrong root too). The registrar takes no node at its word, set here or listed (`registrar/include/NodePool.php`): it reads from a node of those the node list has had longest, listed for 90 days at least (`GRPC_QUORUM_MIN_AGE_DAYS`), that is synced, has the blocks it stored and a newest block 20 minutes old at most (`GRPC_NODE_STALE_SEC`), and stores blocks only as two nodes scan them alike (`GRPC_SCAN_QUORUM`), so that a node can neither leave a payment out nor show one that never was; a payment is accepted, refunded or dropped as orphaned, and a payout counted as mined, only as a quorum of nodes of other operators shows it (`GRPC_QUORUM`); its payout wallet sends through that node only once it is shown to follow the chain the others do. A node whose word differs, that does not answer within its time, or that a command fails on is put last for an hour. The list takes anybody's node: nodes added to it to sway the registrar come after all those listed before them, and `GRPC_QUORUM_NODES`, nodes of operators you know, keeps the list out of it. Set here, the node is only the one tried first. A node on another machine is read over TLS. One on the same machine without TLS is given with its scheme, `http://127.0.0.1:9067`: the scanner and the registrar's payout wallet both take a scheme given here, and without one the payout wallet uses TLS (the scanner tries plaintext first for a node on this machine). |
| `EVM_NETWORK` | Chain ID, anchor contract address and ABI path. |
| `INDEXER_ROCKSDB_PROXY_SOCKET_PATH` | Unix socket of the `rr-proxy` daemon. |
| `SMT_GENESIS_ROOT` | **Must equal the genesis root the anchor contract was deployed with.** For a chain anchored from the registrar wallet's birthday this is all zeros — the empty tree. |
| `COIN_GENESIS_BLOCK` | The wallet birthday: the block before which no service transaction can exist. |
| `EVM_THROTTLING` | Microseconds to sleep after each `eth_call` (after each batch request in the checkpoint walk). `0` suits most endpoints; raise it only if one starts answering *limit exceeded*. |
| `EVM_BATCH_SIZE` | Checkpoints fetched and persisted per database transaction, bounding how much an interrupted sync loses. Each such chunk is read in two JSON-RPC batch requests; an endpoint that does not answer batches is read one checkpoint at a time. |
| `INCOME_WALLET` / `INCOME_WALLET_VIEW_KEY` | The published protocol address and its viewing key. |
| `PRESCAN_MAX_SEC` | Optional: how long one sync run may pre-scan (240 s by default; see *Periodic Execution* below). A run catching up on a long stretch then hands the lock back, and the next one takes a new checkpoint within minutes. |
| `NODE_LIST_URL` | Optional: the node list service ([Nodus](https://nodus.alexxiy.top/), `https://nodus.alexxiy.top/api/v1.0/nodes` by default), read when `GRPC_NODE` is empty, and by the registrar for the nodes it checks its node against. Its gRPC nodes are ranked by their uptime over the last 30 days counted from when the list first saw them, so that a node listed a week ago ranks below one up for the whole month, then by latency; `.onion` nodes are left out (the scanner has no Tor). The list is kept in `resources/node_list_cache.json` and read from there for 10 minutes (`NODE_LIST_CACHE_SEC`), and for up to a week (`NODE_LIST_FALLBACK_SEC`) while the service cannot be reached, which is logged (`node-list.error`). |
| `SCANNER_TIMEOUT_SEC` | Optional: how long one call of `rust_tx_scanner` may take before it is stopped (480 s by default). The scanner sets no time limit on its requests to the node, so a connection that died mid-answer held the run, and its lock, for good. A node that keeps turning requests away holds a call as well: the scanner sends each such request again for up to about 40 s. The longest call is the scan of one step of `COIN_SYNC_BLOCK_STEP` blocks: a node that cannot serve one in this time needs a smaller step, which the error says. Needs `/usr/bin/timeout` (GNU coreutils). |
| `DEBUG` | `true` keeps the debug logs (`*.debug.log` in `WORKLOGS_PATH`) beside the error logs: endpoint rotations, node lag, roots validated, payouts sent. `false` writes the error logs only. A config without it keeps them. |
| `NOTIFY_*` | Telegram alerting for fatal conditions, and for a ZCash node that stops following the chain (see *Periodic Execution* below). |

> ⚠️ The viewing key and the scanner must target the same network. A testnet key with the scanner defaulting to mainnet fails with *“Viewing key is for network Test but scanner is running with --network Main”*.

Database schema: [`resources/schema.sql`](resources/schema.sql) (tables `checkpoints`, `domains`, `domains_history`, `marketplace`, `params`, `rpc_list`).

At least one row in `rpc_list` for the configured chain is required; the indexer refuses to start without one.

Give each row a **distinct `issue_ts`** (0, 1, 2, …). The indexer selects the endpoint with the lowest value and has no tiebreaker, so equal values leave the choice to the database and make endpoint-specific problems unreproducible. A failing endpoint is stamped with the current unix time, which sorts far behind these seeds — so healthy endpoints are always preferred, and once every endpoint has failed at some point they are tried least-recently-failed first. The Docker entrypoint seeds them this way automatically.

---

## 🖥️ Command Line

```bash
php indexer.php sync       # one synchronization iteration (what the timer runs)
php indexer.php watchdog   # stalled-lock check, never takes the lock (what the watchdog timer runs)
php indexer.php clean confirm   # DESTRUCTIVE: truncate all tables, clear RocksDB, reseed genesis
```

`clean` resets the node for a from-scratch resynchronization and requires the literal word `confirm`.

### Epoch changes and rollbacks

The anchor contract's epoch moves on every rules change and every rollback. A node configured for an older one (`EVM_NETWORK['expected_epoch']`) stops following the chain instead of failing — and alerting — on every run: it sends one alert, `/v1.0/info` reports `sync_stopped: true`, and it keeps serving the state it has. Review what changed (the contract's `RulesChanged` and `RootRolledBack` events), then deploy the reviewed `expected_epoch` — a new release, or `EXPECTED_EPOCH` in Docker. The next run resumes by itself:

* **After a rules change** the node simply carries on.
* **After a rollback** the next run finds checkpoints it synced that the contract no longer attests to. The chain confirmed its state under the older epoch, so this is the rollback that was reviewed: the node empties its tables and its SMT, sends one alert, and resyncs from genesis — what `php indexer.php clean confirm` does by hand. Nothing is lost; it all comes from the chains again.

A node updated before the change it was made for comes into force finds the chain at an older epoch than its own. That change is still to come, so the node waits for it instead of stopping: it sends one alert, takes no new checkpoints (so `indexer_synced` turns `false` once the chain anchors a newer one), and carries on by itself once the chain reaches its epoch.

A checkpoint mismatch under the same epoch the chain confirmed the node's state in cannot be a rollback, since a rollback moves the epoch. It is taken for a bad read and retried from another RPC endpoint. The stop, the wait, and the epoch the state was confirmed under are kept in the `params` table, so they outlive a restart or a recreated container.

---

## ⏫ Upgrading from 1.0.x

This release follows the redeployed anchor contract (`EVM_NETWORK` in [`config/release.inc.php.sample`](config/release.inc.php.sample)), and records block times in two tables: `created_ts` and `updated_ts` in `domains`, `domain_ts` in `domains_history`. A 1.0.x database has none of them, and the times of the names it already holds can only come from replaying the chain, so an upgraded node **adds the columns and resyncs from genesis**. Nothing is lost: it all comes from the chains again.

Until it does, the first sync that records a name fails with *Unknown column 'created_ts'*, and so does every one after it. A node left on 1.0.x is no better off: it follows the old contract, which no longer moves, and reports itself synced while the registry has moved on.

### Docker

The image creates its schema only on its first start, on an empty volume, so a container upgraded in place keeps the 1.0.x tables. The update cron in [Keeping the image up to date](#-keeping-the-image-up-to-date) pulls this release by itself, so a node on it needs one of these steps too.

* **Start over** — the simplest. It removes the volumes (database, SMT and logs) and builds them again from genesis. `rpc_list` is seeded from `EVM_RPC_URL` again, so endpoints added to the table by hand must be added again, and a generated `DB_PASSWORD` is generated anew:
  ```bash
  docker compose down -v
  docker compose pull
  docker compose up -d
  ```
* **Keep the volumes** — update the image, then add the columns and reset the node in one command:
  ```bash
  docker compose pull
  docker compose up -d
  docker exec zcash-name-indexer flock -n /opt/zcash-name-indexer/resources/sync.lock sh -c 'mysql --protocol=socket -u root "$DB_NAME" -e "ALTER TABLE domains ADD created_ts int unsigned NOT NULL AFTER updated_block_id, ADD updated_ts int unsigned NOT NULL AFTER created_ts; ALTER TABLE domains_history ADD domain_ts int unsigned NOT NULL AFTER domain_block_id" && /usr/local/bin/indexer clean confirm'
  ```
  It ends with *The database has been successfully cleaned.* `flock` holds the indexer's own sync lock meanwhile, so the cron sync cannot run between the two steps. If a sync holds the lock at that moment, the command exits with status 1 and does nothing — run it again.

### From source (systemd or cron)

Stop the sync (with cron, comment its line out), update the code and the configuration (`EVM_NETWORK` as in the sample), add the columns, reset the node — it ends with *The database has been successfully cleaned.* — and start the sync again:

```bash
sudo systemctl stop zcash-name-indexer.timer
mysql -u <user> -p <database> -e "ALTER TABLE domains ADD created_ts int unsigned NOT NULL AFTER updated_block_id, ADD updated_ts int unsigned NOT NULL AFTER created_ts; ALTER TABLE domains_history ADD domain_ts int unsigned NOT NULL AFTER domain_block_id"
php indexer.php clean confirm
sudo systemctl start zcash-name-indexer.timer
```

Do not import `resources/schema.sql` again instead: it drops and recreates every table, `rpc_list` included, and with it anything else that shares the database.

---

## 🐳 Docker Deployment

The indexer can be deployed easily as a Docker container. There are two ways to spin up the container: **from the GitHub Container Registry (GHCR) image** (recommended for production) or **built from local source files**.

A single self-contained image: MySQL 9.7, the `rr-proxy` SMT daemon, PHP-FPM 8.6, nginx
and cron. That is deliberately not one-process-per-container — the value of an independent
indexer comes from how many people actually run one, and a single `docker compose up`
reaches far more of them than a multi-service topology would.

The usual objection is handled rather than waved away: the entrypoint supervises every
service and **stops the container if any one of them dies**, so it never sits "up" with a
dead indexer inside. Combined with `restart: unless-stopped`, a crashed service becomes a
restart rather than a silent outage.

| Component | Version |
|:---|:---|
| Base | Debian 13 (trixie) slim |
| MySQL | 9.7 LTS |
| PHP | 8.6 (FPM + CLI) |
| nginx | 1.30 stable (pinned; Debian trixie ships 1.26) |
| Scheduler | cron (no init system in the image) |
| Logs | logrotate, covering indexer, rr-proxy, nginx and MySQL |

State lives in three named volumes — `mysql_data`, `rr_proxy_db`, `indexer_logs` — so
replacing the container keeps the synced chain state.

The first start creates the database, its user and tables, seeds the EVM endpoints and
initialises the indexer. Whether that is done is read from the database on every start, so a
first start cut short is finished by the next one. The API connects as a user of its own that
may only read (`GRANT SELECT`), set up on every start, a volume made before it included, so a
fault in the API can change nothing in the database. MySQL's `root` logs in only as the
container's root user (`auth_socket`), never from PHP, and the logs show an EVM endpoint by its
scheme and host only, so a paid endpoint's API key stays out of them.

### Prerequisites
Make sure you have [Docker](https://docs.docker.com/get-docker/) and [Docker Compose](https://docs.docker.com/compose/install/) installed on your server.

---

### Method A: Spin up from GitHub Docker Image (Recommended)

To run the indexer using the official pre-built image from GitHub Packages without cloning the full repository:

1. Download the `docker-compose.yml` and `env.sample` files from the repository's `resources/docker/` directory:
   ```bash
   curl -L -o docker-compose.yml https://raw.githubusercontent.com/ZCashNames/zcash-name-indexer/main/resources/docker/docker-compose.yml
   curl -L -o env.sample https://raw.githubusercontent.com/ZCashNames/zcash-name-indexer/main/resources/docker/env.sample
   ```
2. Copy `env.sample` to `.env`:
   ```bash
   cp env.sample .env
   ```
3. Open `.env` and fill in your gRPC and EVM RPC settings:
   ```bash
   nano .env
   ```
4. Start the container in detached mode:
   ```bash
   docker compose up -d
   ```

---

### Method B: Spin up from Local Docker Files

To build the Docker image yourself from the source code:

1. Clone this repository and navigate to the root directory:
   ```bash
   git clone https://github.com/ZCashNames/zcash-name-indexer.git
   cd zcash-name-indexer
   ```
2. Build the Docker image locally:
   ```bash
   docker build -t ghcr.io/zcashnames/zcash-name-indexer:latest -f resources/docker/Dockerfile .
   ```
3. Navigate to the `resources/docker` directory:
   ```bash
   cd resources/docker
   ```
4. Copy `env.sample` to `.env` and configure your settings:
   ```bash
   cp env.sample .env
   nano .env
   ```
5. Start the container:
   ```bash
   docker compose up -d
   ```

---

### 🕹️ Start, Stop, and Management Commands

Use these standard commands from the directory containing your `docker-compose.yml` file:

* **Stop the container**:
  ```bash
  docker compose stop
  ```
* **Start the stopped container**:
  ```bash
  docker compose start
  ```
* **Stop and remove container + network resources**:
  ```bash
  docker compose down
  ```
* **Stop and remove container, network, and ALL persistent volumes (destructive)**:
  ```bash
  docker compose down -v
  ```
* **View container logs**:
  ```bash
  docker compose logs -f
  ```
* **Query indexer status / verify API (from the host machine)**:
  ```bash
  curl -i http://localhost:8080/v1.0/info
  ```
* **Rebuild the node from genesis by hand** (destructive; after a reviewed rollback the node does this by itself — see [Epoch changes and rollbacks](#epoch-changes-and-rollbacks)):
  ```bash
  docker exec zcash-name-indexer indexer clean confirm
  ```

---

### 🌐 Serving it to others

`docker-compose.yml` publishes the API on `127.0.0.1:8080` only, as plain HTTP. To let wallets use your node, put a TLS reverse proxy (nginx, Caddy, …) in front of it and forward to that port: browsers refuse a plain-HTTP API from an HTTPS page. To serve it straight to the network anyway, drop the `127.0.0.1:` from `ports`.

What the image already does, so the proxy does not need to:
- **CORS**: every `/v1.0/*` answer carries `Access-Control-Allow-Origin: *`, and a preflight `OPTIONS` gets `204`, so a web wallet on any site can read it.
- **List lookups**: `resolve/reverse` and `resolve/owner` (up to 500 names with proofs each), `activity/owner` and `activity/address` (which read every change of every name a key or an address ever had), and a `search` for text of 65 letters and digits or more (which may be a Unified Address, checked by a scanner process when no name pointed at it), share one bucket for the whole node, 20 requests a second with bursts of 40; above that the answer is `429`. Name lookups are not limited.

Behind a proxy every request reaches the container from the proxy's address, so a per-client limit belongs in the proxy.

---

### 🔁 Keeping the image up to date

Each release carries the anchor epoch its publisher has reviewed. When the epoch moves — a rules change or a rollback — a node stops following the chain until it runs a release made for the new one, and then carries on by itself (see [Epoch changes and rollbacks](#epoch-changes-and-rollbacks)). Docker does not pull a new `latest` on its own, so without an update step a node stays stopped. A host crontab entry is enough:

```bash
*/30 * * * * cd /path/to/zcash-name-indexer/resources/docker && docker compose pull -q && docker compose up -d
```

`docker compose up -d` recreates the container only when the image changed, and the data volumes are kept, so the node resumes where it was. A release that changes the database schema says so in [Upgrading](#-upgrading-from-10x), with the step it needs.

To follow a rules change or rollback you have reviewed yourself before a release is out, set `EXPECTED_EPOCH` in `.env` to the new epoch and run `docker compose up -d`. Set before the change comes into force, the node waits for it. Clear it again once you run a release made for that epoch, or later epoch changes will stop the node until you update it by hand.

**What auto-updating hands over.** A node that pulls `latest` every 30 minutes runs whatever the image's publisher releases, within half an hour, and follows every rules change and rollback the publisher has accepted: the epoch gate then guards against the endpoints, not against the publisher. That suits a node that is there to serve wallets. A node that is there to check the registrar independently should not delegate this:
- run a version tag (`ghcr.io/zcashnames/zcash-name-indexer:1.2.3` in `docker-compose.yml`) instead of `latest`, and no update cron;
- read what a release changes (and, for a new epoch, the change itself) before moving to it;
- check that the image was built by this repository's release workflow, from the commit it names, before running it. Each release image carries a signed build provenance:
  ```bash
  gh attestation verify oci://ghcr.io/zcashnames/zcash-name-indexer:1.2.3 --repo ZCashNames/zcash-name-indexer
  ```
  Or build the image yourself from the release's source: `docker build -f resources/docker/Dockerfile -t zcash-name-indexer .`

---

### ⚠️ `EVM_CHAIN_ID` must match the anchor contract's chain

`rpc_list` is queried **by chain id**. Endpoints filed under the wrong one are invisible to
the indexer, so it never syncs a checkpoint — and this produces no error, because "no
endpoints for this chain" is indistinguishable from "nothing to do". `EVM_CHAIN_ID`
(default `56`, BNB Smart Chain) must equal `EVM_NETWORK.chain_id` in the configuration.

Endpoints are seeded from `EVM_RPC_URL` on **first start only**; afterwards, edit the
`rpc_list` table directly.

### 🔄 Server Autostart / Restart Policy

The container is configured with the `restart: unless-stopped` policy inside `docker-compose.yml`.

This ensures that:
- The container starts automatically when the host system boots (assuming the Docker daemon starts).
- The container restarts automatically if it crashes or if the Docker daemon restarts.
- If you manually stop the container (using `docker compose stop`), it will not start automatically on boot until you manually start it again.

No additional systemd service configuration is required on the host system, as Docker handles the lifecycle management natively.

---

## ⏱️ Periodic Execution (`resources/contrib/`)

The [`resources/contrib/`](resources/contrib/) directory provides production-ready templates for scheduled synchronization.

### Systemd (recommended)

| Unit | Runs | Cadence |
|:---|:---|:---|
| [`zcash-name-indexer.service`](resources/contrib/zcash-name-indexer.service) + [`.timer`](resources/contrib/zcash-name-indexer.timer) | `php indexer.php sync` | 2 min after boot, then every minute |
| [`zcash-name-indexer-watchdog.service`](resources/contrib/zcash-name-indexer-watchdog.service) + [`.timer`](resources/contrib/zcash-name-indexer-watchdog.timer) | `php indexer.php watchdog` | 5 min after boot, then every 5 minutes |

**Enable the `.timer`, not the `.service`.** Each service sets `RefuseManualStart=yes` and deliberately has **no `[Install]` section** — with one, `systemctl enable` would pull the service into `multi-user.target` and run it once at boot, outside the timer's control and before its boot delay.

```bash
sudo cp resources/contrib/zcash-name-indexer*.{service,timer} /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now zcash-name-indexer.timer zcash-name-indexer-watchdog.timer
```

**Why a separate watchdog exists.** Systemd never starts a second instance of a unit while the first is still running — concurrent activations are coalesced into one pending job. That is the right behaviour here (overlapping runs would mutate the same tables and the same tree), but it means a sync run can never observe *its own* stalled lock, so the in-run alert can never fire. The watchdog restores that alert from a separate unit. Its check inspects the lock file's age without ever acquiring it, so it cannot make a sync run skip a cycle, and it never deletes a lock it does not own; the only file it writes is `resources/sync.lock.reported`, the record of the alert it last sent. A running sync moves the lock file's mtime forward each time it gets further, so the age is the time since the run last made progress, and a long but healthy sync - an initial one over a slow link - is not taken for a stalled one. A run that has shown no progress for `SYNC_LOCK_STALE_SEC` (600s by default) is reported once, then again every `SYNC_STALL_REMIND_SEC` (6h) for as long as the stall lasts.

**When the node stops following the chain.** A node left behind goes on answering with the blocks it has, and after a network upgrade it does not know, the scanner cannot read new blocks at all. Every sync run therefore checks that the lightwalletd node answers and says it is synced, that the scanner can read its newest block, that this block is no older than `INDEXER_NODE_STALE_SEC` (20 min, read against this server's clock, so keep NTP on), and that the node has reached the block of the newest checkpoint the chain has anchored. With `GRPC_NODE` empty, a node of the node list that fails a check is followed by another one, of another operator first, up to three a run (`INDEXER_NODE_TRIES`), each check call given 60 s (`INDEXER_NODE_CHECK_TIMEOUT_SEC`); the first that passes is read, and those tried before it are only logged (`indexer.debug`). If no node tried passes, or the blocks to sync cannot be read, for `INDEXER_NODE_ALERT_SEC` (15 min), the admin gets a Telegram alert (`NOTIFY_*`), with why for each node tried. When the scanner cannot parse the newest block of any of them, the alert says so, with the scanner's version: every node gives the same blocks, so it is the scanner that has to be updated (a network upgrade it does not know, as at NU8), not the node that has to be changed. The alert repeats every `SYNC_STALL_REMIND_SEC` while the problem lasts, and one more message is sent once the node follows the chain again. Each run also logs the reason to `indexer.error`. When none of the nodes tried answers, the run ends there; otherwise the first that answered is read all the same. A lagging node never makes the served state wrong: a range is committed only at an anchored checkpoint whose root it reproduces. So the sync carries on with the blocks it can read. `/v1.0/info` keeps reporting `indexer_synced: true` until the chain anchors a checkpoint the node hasn't reached; from then on it reports `false`.

**Between checkpoints: the pre-scan.** The registrar anchors a checkpoint at the block of the last command of a batch, so with few commands the next one can come weeks after the last. The sync scans a range only once its checkpoint has come, so it used to scan all of those weeks at once, while the new names waited for it. Now each sync run that ends with the node following the chain reads on past the last checkpoint, for up to `PRESCAN_MAX_SEC`, and stops before the first block that carries a command. Up to there nothing changes the state, so all it keeps is the block it has reached (`prescan_*` in the `params` table). Once the checkpoint comes, the sync starts its range after that block. The range is still committed only at the anchored checkpoint, and only if its root is reproduced. The pre-scan keeps 100 blocks (`COIN_MAX_REORG_DEPTH`) behind the node's tip, deeper than zcashd reorganises the chain. A node that replaced a block there all the same (Zebra can roll back up to 1000 blocks, by a policy of its own) shows it in that block's hash. The block reached is then dropped, the reason is logged to `indexer.error`, and the pre-scan starts again from the last checkpoint. `params` keeps only the last 32 bits of that hash. If such a reorganisation slips past them, the checkpoint's root check fails. A range that began past the block reached is then rolled back, the block reached is dropped, and the next run scans the whole range from its checkpoint: only if the root fails there too does the sync stop with a FATAL error rather than serving a wrong state. A new epoch, with rules of its own, drops the block reached at once. The pre-scan reads the blocks as the sync does, `COIN_SYNC_BLOCK_STEP` at a time (100 in the config sample since 1.4.2: the public nodes limit the requests from one address, and a step that hits the limit is read again whole), one call of the scanner each, and stops after the first such step that ends past `PRESCAN_MAX_SEC`. Its first step is one block, so a run that holds before a command reads only that block again, with the one before it for its hash.

### Cron

[`resources/contrib/crontab`](resources/contrib/crontab) provides 1-minute interval rules. Cron *does* start overlapping runs, so the guard inside the run reports stalled locks by itself and the watchdog units above are unnecessary.

---

## 🧩 Related Components

| Component                                                                     | Role |
|:------------------------------------------------------------------------------|:---|
| [`rr-proxy`](https://github.com/ZCashNames/zcash-name-rr-proxy)               | RocksDB socket daemon that owns the compact SMT and issues Merkle proofs. |
| [`zcash-name-prover`](https://github.com/ZCashNames/zcash-name-prover)        | SP1 zkVM circuit and host runner producing Groth16 proofs of batch state transitions. |
| [`zcash-name-evm-anchor`](https://github.com/ZCashNames/zcash-name-evm-anchor)| The EVM contract storing anchored roots and verifying proofs. |
| [`rust_tx_scanner`](https://github.com/ZCashNames/rust_tx_scanner)            | Shielded-note scanner; decrypts commands and payments with the published viewing key. |

---

## 📄 License

This project is licensed under the terms of the **GNU Affero General Public License v3.0 (AGPL-3.0)**.

Please refer to the [LICENSE](LICENSE) file in the root of this repository for the full text of the license.
