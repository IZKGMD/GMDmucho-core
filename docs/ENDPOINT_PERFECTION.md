# Endpoint Perfection — MuchoCore 1.1

MuchoCore 1.1 treats Geometry Dash endpoint compatibility as a release-quality contract, not as a best-effort routing layer.

## Definition of a perfect endpoint

An endpoint is release-perfect only when all applicable dimensions are green:

1. **Request contract** — accepted fields, defaults, version-specific aliases and malformed-input behavior are defined.
2. **Wire contract** — exact response framing, key order where protocol-significant, delimiters, hashes, XOR/Base64 behavior and failure sentinel are covered.
3. **Authentication contract** — required credential type, legacy fallback boundaries and account isolation are explicit.
4. **Negative cases** — bad credentials, missing objects, invalid pages, malformed payloads and duplicate operations have regression coverage.
5. **Database integrity** — write endpoints prove the resulting database state, not only the returned text.
6. **Concurrency** — write endpoints that can race are exercised under duplicate/parallel requests.
7. **Performance budget** — the endpoint has a p95 target on the reference dataset.
8. **Real-client evidence** — at least one captured client request is linked for each supported family before final certification.

The machine-readable registry lives in `tests/protocol/endpoint-contracts.json`.

## Complete route inventory (release work)

At the 2026-10-19 verification checkpoint, the registry inventories **160
canonical application game routes** (excluding `/health`). The original six
P0 contracts still have incomplete quality evidence. The other **154** routes
are explicitly `inventory_only: true` and **not certified**. Re-run
`php tests/protocol/endpoint-perfection.php` for current counts; the inventory
grows as core routes are added.

Inventory-only entries have `priority: "untriaged"`, `method: "ANY"`
(the actual router registration type), `families: ["unverified"]`, and
`pending` quality dimensions. No real-client coverage or p95 performance is
claimed. A null `p95_ms` means no performance budget has yet been agreed.
Do not convert these entries to `covered` or `release_gate: true` until
version-specific request/response, authorization, negative, DB, concurrency,
performance and real-client evidence actually exists.

The CI gate compares **every static core game route** with this inventory in
both directions. New routes cannot silently bypass certification tracking;
unregistered/stale contracts also fail validation. Dynamic third-party plugin
routes are deliberately outside this application-route inventory.

Before certifying one entry, replace `ANY` with the verified HTTP method,
replace `unverified` with observed client versions, set a defensible p95
budget, attach real executable evidence, and clear `inventory_only`.

## CI gate

`tests/protocol/endpoint-perfection.php` verifies that:

- contract IDs and aliases are unique;
- every alias resolves to the declared canonical route;
- every required quality dimension is present;
- every `covered` claim links to repository evidence;
- performance budgets must be explicit before a contract is certified;
- every committed real-client fixture endpoint is represented in the perfection registry;
- every statically registered core game route appears in the registry exactly once;
- an endpoint cannot set `release_gate: true` while any required dimension is still `partial` or `pending`.

This means new real-client traces cannot silently expand the protocol surface without also expanding the endpoint quality registry.

## Rollout

The first P0 cohort is:

- account login;
- level search;
- level upload;
- level download;
- leaderboard lookup;
- level comment reads.

The remaining inventory now includes score submission, profile/update-score flows, comment writes, likes, social, cloud save, rewards, songs, map packs, gauntlets, and level lists. Each must move from unverified inventory to independently tested certification before the stable release.

## Certification rule for 1.1

The target state for the stable 1.1 release is:

> Every supported Geometry Dash endpoint is registered, version-aware and backed by protocol evidence. Release-gated endpoints have no pending quality dimension.

The registry is intentionally stricter than the existing protocol-area matrix. The matrix says whether a feature exists; Endpoint Perfection says whether its behavior is proven.

## MegaSa1nt compatibility checkpoint

Pinned reference: [MegaSa1nt/GMDprivateServer@bc126348](https://github.com/MegaSa1nt/GMDprivateServer/tree/bc1263488c9e8c30c6ea248717c9d453b92db5f5).
The 127 root/account PHP paths are tracked in `tests/protocol/megasa1nt-route-reference.json`.
127 map to registered MuchoCore routes; this measures path presence, not wire parity.

- `restoreGJItems`: authenticated, owner-only opaque snapshot read, with SHA-256 integrity verification and native failure sentinel.
- `getGJSongUsage`: consistent grouped statistics, rated feature/epic tiers, optional authenticated visibility with owner/friend checks.
- `rateGJLevel`: moderator-authorized difficulty-only persistence; preserves stars and features. Explicit selector mapping (0/−1 N/A, 1–5 normal difficulties, 6/−2 demon, 7/−3 auto) is a MuchoCore compatibility contract until a native legacy client fixture establishes wire parity. The pinned reference's mapping helper is undefined.
- `accounts/activate.php`: expiring, single-use, email-delivered activation token. GET displays confirmation only; POST consumes the token. Email-address-only activation is rejected. Registration remains preactivated by default; for an inactive account, an authorized operator can send the link with `php bin/mucho-account-activation.php ACCOUNT_ID` after applying migrations and configuring SMTP. No token is printed by the command.

The three user-info/song-usage contracts have partial server-side evidence only. Their 200 ms p95 values are proposed budgets, not measured results; native client, concurrency and performance certification remain pending.

## Ecosystem API: public rating activity (PHP 8)

Inspired by the reference dashboard's rate polling feature, MuchoCore exposes its own bounded read-only JSON feed: `GET /api/v2/ratings.php?limit=20`. A bot stores `next_after_id` and polls with `after_id`; an empty poll preserves the cursor. When `has_more` is true, fetch the next page before waiting. A first request omitting the cursor returns the most recent 20 events, and `snapshot_truncated` indicates older history was omitted.

The feed uses committed game rating audit actions, not the level's generic update timestamp. Level metadata is current, not a reconstruction of past award state. It excludes private/unlisted/deleted/unrated levels and inactive or banned creators, never exposes moderator IDs or audit details, and uses the existing API rate limiter. Direct dashboard changes that do not create a game rating audit record are not included. PHP 7 and real-client certification do not follow from this PHP 8 API.
