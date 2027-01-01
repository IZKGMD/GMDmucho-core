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

The user-info and song-usage routes still require native evidence. The following measurements apply to the three new routes in PR 393.

### PR 393 shared HTTP measurements

The [shared HTTP runner](../tests/compat/shared-p0-http.py) exercised three PHP 8.3.38 workers on loopback with MariaDB 10.11.20. The [route checks](../tests/compat/shared_endpoint_contracts.py) measured 30 requests per route with a 200 ms p95 budget. The fixture uses inexpensive test password hashes and isolates protocol races from the separate MuchoProtect quota checks.

| Route | Local p95 | Checked outcome |
| --- | ---: | --- |
| restoreGJItems | 7.710 ms | Every authenticated read returned the same bytes and left the stored digest intact. |
| rateGJLevel | 70.802 ms | All 30 updates were audited. The last rating matched the level and preserved stars and features. |
| activate | 14.397 ms | Each of ten groups of three concurrent submissions consumed exactly one token. |

The [native integration run](https://github.com/IZKGMD/GMDmucho-core/actions/runs/52934990965) measured p95 values of 6.601 ms, 31.688 ms and 7.891 ms on PHP 7.0, and 10.392 ms, 19.441 ms and 11.002 ms on PHP 8.3, in the order shown above.

#### Browser evidence for account activation

Chrome 159.0.8154.113 opened the shared front controller on loopback using Playwright. The disposable account started inactive with one token issued by AccountActivationService. The browser followed the HTML form and submitted the same form again after reopening the link.

| Browser action | HTTP response | Active | Tokens left |
| --- | --- | ---: | ---: |
| GET /database/accounts/activate.php with token | 200 HTML confirmation, private, no-store, no-referrer | 0 | 1 |
| Click Activate account | 200 Account was successfully activated! | 1 | 0 |
| Reopen link and click again | 200 -1 | 1 | 0 |

#### Windows client coverage

The Windows GD 2.209 build dated 19 October 2026 (Steam build 26002420) had SHA-256 `4eee06d5c2e2213b4ba2b1f6233dd426bbdd0e9b29d7c375e499516b6f8f69d5`. The client patcher rewrote 114 URLs to the loopback HTTPS server. The game sent a POST to `/database/getCustomContentURL.php` with gameVersion 22 and binaryVersion 51. With native news enabled it fetched `/gd-content/news/news_version.txt` and `/gd-content/news/news.dat` and saved the feed locally. The 112-byte HTTP response and the saved file both had SHA-256 `5f4d003fb9a10d7a94c8d57a0acd74f916b1eb3327866f0edaa03317b8c2cb68`. A desktop capture showed the main menu behind the first-run terms notice. The notice requires user confirmation before testing account and level flows. Both restoreGJItems and rateGJLevel still require a captured request from a compatible game build.

#### Pending native capture preparation

Neither pending route appears among the direct URLs in the pinned 2.209 Windows static inventory. This does not prove that the game never generates one dynamically. Do not assign a client family from static strings alone. Use legally obtained local client copies and an isolated test server. In PowerShell, from the repository root:

```powershell
python tools/client/pending-route-evidence.py inspect "E:\SteamLibrary\steamapps\common\Geometry Dash\GeometryDash.exe"
python tools/client/pending-route-evidence.py trace --input client-trace.ndjson --route restoregjitems --game-version 22 --binary-version 51
```

For rateGJLevel, select a compatible legacy executable, then pass the actual observed gameVersion and binaryVersion to the trace command (`0` is possible for a versionless legacy binary). ClientTrace may infer the 1.0 protocol floor from an unsuffixed route; this alone does not establish the installed build. The tool records the executable hash and static string observations, and separately summarizes exact-version POST requests and response categories. It never outputs raw request/response data or certifies acceptance. An absent request returns exit status 1. A successful response must still be confirmed in the actual game UI, with the corresponding isolated DB state and negative cases, before changing the registry. A trace generated by curl, replay, or a synthetic test is not native evidence. The growth gate remains unchanged.

## Ecosystem API: public rating activity (PHP 8)

Inspired by the reference dashboard's rate polling feature, MuchoCore exposes its own bounded read-only JSON feed: `GET /api/v2/ratings.php?limit=20`. A bot stores `next_after_id` and polls with `after_id`; an empty poll preserves the cursor. When `has_more` is true, fetch the next page before waiting. A first request omitting the cursor returns the most recent 20 events, and `snapshot_truncated` indicates older history was omitted.

The feed uses committed game rating audit actions, not the level's generic update timestamp. Level metadata is current, not a reconstruction of past award state. It excludes private/unlisted/deleted/unrated levels and inactive or banned creators, never exposes moderator IDs or audit details, and uses the existing API rate limiter. Direct dashboard changes that do not create a game rating audit record are not included. PHP 7 and real-client certification do not follow from this PHP 8 API.
