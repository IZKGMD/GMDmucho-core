## v1.1.2 — PHP 8 client publication maintenance

- Provide a Windows ZIP with a launcher and verified runtime/plugin files when the owner configures a client pack. Publish a signed Android APK alongside it.
- Reuse the installation's completed pack in the web console. Download the ZIP using its manifest entry and offer a separate EXE only for legacy packs.
- Prepare configured packs for fresh 5v.pl web deployments, with the PHP 7 song catalog and a download link after owner setup.

This stable release targets PHP 8. The native PHP 7 web deployment still uses the separate 5v.pl preview. Client packs require the owner to supply supported original inputs and compatible plugins.

## v1.1.1 — PHP 8 stable maintenance

- Make VPS installation collect the first owner's credentials and preserve native News settings on reinstall.
- Add one terminal entry point to finish first-owner setup or recover an existing owner, with an explicit option for lost two-factor credentials.
- Fix Social moderation in the PHP 8 admin panel and keep edited player and level cards open after saving.
- Serve the native GD news feed and its revision without HTTP caching.
- Verify native GJP2 credentials before the plain-password fallback to reduce the cost of authenticated game requests.
- Reduce startup work for game requests, fetch top leaderboard rows before joining full profiles, and avoid write transactions on repeated downloads after the count limit is reached.
- Reuse successful credential checks briefly in the private Docker PHP-FPM pool when APCu is available. Account bans and credential changes still take effect immediately.

### Scope

This stable maintenance release targets **PHP 8.2+** on a VPS or compatible shared hosting. It includes the source archive, PHP 8 shared-hosting ZIP and SHA-256 checksums. PHP 7 and Go remain separate development tracks.

PHP 8 HTTP acceptance covers account setup and recovery, game login, level transfer, comments, social features, native News responses and song delivery. GD 2.209 endpoint forms are replayed in the HTTP suite. Full real-client certification across the endpoint inventory is ongoing. Multiplayer lobby comment upload remains unsupported. First login without cached credentials remains above the 75 ms p95 target on the one-vCPU test server.

## Unreleased — News images and native YouTube cards

- Add JPG/PNG uploads, image-only posts and YouTube cards to both admin interfaces, public web News and native GD 2.209 News. Decode/re-encode bounded uploads and serve content-hashed JPEG resources.
- Store media in the news database with cascading deletion, owner-only draft previews, published-only public access and atomic post/media/revision changes. Support automatic YouTube previews, manual preview uploads and retained editor text after validation failures.
- Match the original native image element, dimensions, Play overlay and video URL fields. Reload Caddy during updates and preserve retry checkpoints when route reload fails.
- Add GD image/URL tests, MariaDB media/privacy/rollback tests and updater reload recovery coverage.

## Unreleased — 1.1.0 release preparation and News reliability

- Fix news editing and publication with native PDO prepares; cover draft privacy, publication dates, native serialization, revision invalidation and transaction rollback on isolated MariaDB.
- Fix the native-News activation command so it writes an actual newline into `.env`.
- Show newer development sources separately from published stable releases; do not offer a downgrade as an update or claim an offline release check is current.
- Report the installed source version in `HealthService` instead of an obsolete database seed, and repair Composer integration-test commands.
- Build both release archives before creating a release draft, publish only after both uploads succeed, and build archive repairs from their exact release tag. Test failed uploads, safe retries and immutable tag targets without external GitHub writes.
- Expose a JSON endpoint-certification report and reject an uncertified 1.1.0 publication marker in Validate. Document the remaining release blockers rather than claiming 1.1.0 is already stable.

## Unreleased — MuchoGDPS product interface

- Rebuild the canonical homepage around the Mucho ecosystem, with Russian/English copy, real community data, working player/operator paths and a shared responsive dark/light interface across administration, deployment, downloads, recovery and player pages.
- Add RBAC-aware quick navigation, current-page table filters, a compact mobile admin shell and working logout/plugin navigation. Gate dashboard data, audit feeds and server operations by the existing permissions.
- Display MuchoClient avatars/covers in web profiles through a bounded, revalidated image endpoint. Exclude hidden levels and disabled accounts from the public overview and show explicit download/loading/failure states.
- Add administrator access, public visibility, image request and navigation regressions to Validate CI.

## Unreleased — core reliability

- Fence job completion/retry by worker and attempt, so stale workers cannot overwrite a new reservation or revive a completed job. Crashed leases stop retrying after five attempts.
- Use database UTC time for job availability and lease recovery; claim in due-time/index order, retry transient deadlocks with bounded jitter, and expose other reservation failures instead of reporting an empty queue.
- Preserve concurrent cache refreshes during expired-entry cleanup and treat invalidation prefixes literally in both database and Redis backends.
- Repair updater source rollback, fetch exact stable release tags (including annotated tags), and checkpoint incomplete deployments through migrations/admin synchronization. A subsequent update resumes at the same source SHA; `MUCHO_UPDATE_REPAIR=1` explicitly reapplies it.
- Keep tunnel Compose configuration on every deployment step. Add actual database/Redis concurrency regressions and isolated updater failure/recovery tests.

## MuchoClient v0.8.0 — avatars and profile covers

- Personal JPG/PNG uploads through the native Windows/Android file picker, with crop position, zoom, rotation, preview, save and removal.
- Public profile card and avatar/cover strip in regular Geometry Dash profiles; nickname/clan colors remain supported.
- Authenticated per-account writes, compact freshly encoded JPEGs, bounded input/pixel/output limits and versioned public downloads. Banned/inactive accounts are hidden.
- Database migration `20261011_001_profile_media.php` stores only the current avatar and cover; database backups preserve images and account deletion cascades them.
- Database backup INSERT batches are bounded by bytes as well as row count, avoiding oversized restore statements when profiles contain large images.
- Docker app image now provides PHP GD with JPEG/PNG support. Update the server from main and rebuild containers before using uploads; shared hosting needs PHP GD.

## MuchoClient v0.7.0 — clan quests and activity

- Authenticated clan quest API with seven-day stars/demons goals, officer permissions, contribution ranking and cancellation.
- Atomic score updates and quest progress under the clan lock; baseline snapshots for joining players and durable contributions after departure.
- Clan event journal and native Quests / Activity pages in the Windows and Android Geode client.
- New schema migration `20261010_002_clan_quests.php`; update the server before installing the new client.

## v1.1.0 — Control Plane & Deployment Platform

See the [published v1.1.0 release](https://github.com/IZKGMD/GMDmucho-core/releases/tag/v1.1.0).

### What's new — in plain language

- **A more usable Admin Panel.** Refreshed navigation and layouts, an optional CSS-free interface, and more direct tools for server management.
- **News with media.** Publish posts containing images and YouTube links, preview drafts and manage publication from the panel.
- **Geometry Dash 2.209 backend work.** New social, message-thread, invitation, notification, moderation and editor-audio routes, with better data handling and regression tests. **Full native-client compatibility is not yet certified.**
- **Simpler setup.** Clearer VPS/manual installation paths, guided browser deployment and Auto Patch 2.0 for client URLs and verified client packs.
- **More reliable operations.** Improved backups, migration foundations, updater recovery, background workers and cache concurrency.
- **Player features.** Profile avatars/covers and clan-quest backend support; separately built MuchoClient/launcher packages are not automatically part of this release.

For installation caveats, testing status and a Russian summary, see [the human-readable 1.1.0 release notes](docs/RELEASE_NOTES_1.1.0.md). Features still in open pull requests are not included.

### MuchoGDPS Web Platform

- added a new MuchoGDPS landing page at the canonical `/` route with a dedicated product presentation, platform overview, deployment flow and self-hosted VPS messaging;
- added visible **Deploy your GDPS** entry points directly from the homepage;
- added canonical `/index` → `/` routing so the root homepage remains the single landing-page URL;
- added the MuchoCore installation method selector at `/install/`;
- changed **Get MuchoCore** to open the installation selector instead of dropping users directly into the product page;
- added separate **Automatic deployment** and **Manual installation** paths;
- added a manual installation guide link and the official installer command to the installation selector.

### Web VPS Deployment Gateway

- added a browser-based deployment gateway at `/deploy/` for deploying MuchoCore onto a customer's own VPS;
- added live deployment output streamed from a background deployment worker and polled by the browser;
- added support for root SSH authentication with either a temporary password or a private key;
- added fixed, pinned installer execution so the browser cannot send arbitrary remote shell commands;
- added domain, VPS IPv4, SSH port, administrator username and administrator password configuration to the deployment flow;
- added deployment access-key protection, concurrent-job limits and per-client rate limiting;
- added validation that rejects private/local target IPv4 ranges before an automatic deployment is started;
- added per-job SSH host-key storage and temporary secret files with cleanup after deployment completion or failure;
- added Docker image support for the deployment worker by including the required OpenSSH client and `sshpass` tooling;
- added dedicated Caddy routing for the deployment UI and API, including canonical `/deploy` → `/deploy/` redirecting;
- added deployment environment settings to Compose and `.env.example`.

### Migration Architecture

- added the first formal migration adapter contract;
- added a Cvolton migration adapter behind the new adapter interface;
- added a migration adapter registry that selects an adapter from source schema inspection;
- updated the shared Migration Center and CLI to report and execute the selected adapter instead of hardcoding the Cvolton importer;
- added a CI regression contract for the migration adapter architecture.


### Client Distribution & Tenant Operations

- added a unified **MuchoGDPS Client Pack** containing patched Windows and Android clients plus a public checksum manifest;
- added verified ZIP generation with archive size and SHA-256 metadata, protected by per-job locking and server-URL-aware reuse;
- exposed the verified client pack from the deployment console with download metadata and integrity information;
- uploaded the generated client pack into each deployed tenant's `/storage/clients` directory alongside the individual clients;
- added tenant Admin Panel support for downloading and inspecting the deployed Client Pack;
- expanded deployment and Admin client-pack regression coverage across the generated archive, tenant storage and download flow;
- documented the unified client distribution flow.

### Auto Patch 2.0

- expanded Windows and Android patching to embedded Geometry Dash host fields in ASCII, UTF-16 and Base64 representations;
- added support for legacy Geometry Dash and deployment host variants beyond the primary Boomlings database URLs;
- repaired the legacy `databas/checkIfServerOnline.php` path during patching when the binary contains the known padded form;
- added persistent `sudo mucho client-patch` repatching for existing VPS installations;
- automatically repatch clients after operator domain changes and after core updates;
- added SHA-256 source/client integrity metadata and a versioned patch-engine marker to generated client manifests;
- added CI coverage for the Auto Patch 2.0 wiring and source integrity safeguards.

### Registration Anti-Spam

- added an independent device/UDID registration budget on top of the existing IP and network protections;
- limit new registrations to two attempts per device identifier within 24 hours while preserving the wider shared-NAT safeguards;
- document the registration anti-spam model and its limits, including the distinction between a client-provided UDID and a true hardware fingerprint.

### Foundation for the 1.1.0 Control Plane

- started the dedicated `release/1.1.0` branch and release tracking;
- added the v1.1.0 roadmap covering node management, Mucho Agent enrollment, deployment 2.0, backup/restore, API tokens, security hardening, observability, content operations, plugin management and operator UX;
- opened release tracking for the v1.1.0 milestone.

---

## v1.0.9 — One-Command Direct VPS Deployment

### Direct VPS Deployment & Installer DX

- made **direct VPS HTTPS the default transport**, so a normal public VPS no longer requires Cloudflare Tunnel or any third-party tunnel service;
- reduced a clean MuchoCore deployment to a single remote installer command, with deployment-specific domain and administrator-password prompts;
- added automatic Caddy exposure for both HTTP and HTTPS on ports 80/443 with managed TLS certificates;
- added DNS preflight checks, public-origin convergence diagnostics and automatic firewall rules for 80/443 when an existing UFW firewall is active;
- kept Cloudflare API credentials and Tunnel provisioning optional for NAT/CGNAT deployments or operators who explicitly choose Tunnel mode;
- validated the complete path on a brand-new VPS: containers healthy, migrations applied, HTTP /health = 1, HTTPS /health = 1, and sudo mucho doctor reports **No problems found**.

### Admin Content Tools

- added a dedicated **Gauntlet & Map Pack Maker** to the Admin Panel;
- create, edit, reorder, enable and delete Gauntlets with exactly five unique levels;
- create, edit, reorder, enable and delete Map Packs with exactly three unique levels;
- validate every selected level before a collection is published, rejecting missing, deleted and unlisted levels;
- added fine-grained RBAC permission `contentpacks.manage` for custom administrator roles;
- added persistent MariaDB schema migration for Gauntlets and Map Packs;
- kept the existing Geometry Dash discovery wire endpoints backed by the same stored collections;
- added audit events for collection creation, edits and deletion.

### Compatibility

- Gauntlets continue through the existing `getGJGauntlets` / `getGJGauntlets21` routes;
- Map Packs continue through the existing `getGJMapPacks` / `getGJMapPacks20` / `getGJMapPacks21` routes;
- no client-side protocol changes are required for the new admin maker.


### Installer & Operator DX

- reduced the normal VPS installation to the deployment-specific domain and admin-password prompts;
- made the `all` Geometry Dash compatibility profile the default, with `--advanced` for the interactive profile menu;
- added a stable-release remote installer bootstrap that resolves the published release before downloading its installer;
- added domain/DNS and port preflight diagnostics plus contextual installer failure messages;
- removed the integration-test tenant from the production Compose stack and moved it to `docker-compose.test.yml`;
- added operator-first `mucho` commands for status, logs, restart, repair, update, backup, migration and optional test-stack management;
- expanded `mucho doctor` to validate production service state and the Cloud Save secret;
- updated VPS onboarding and deployment documentation around the new quick-install path.
- added automatic Cloudflare provisioning: one API token can create/reuse the Tunnel, configure ingress, update DNS, obtain the runtime token and switch the deployment to Tunnel mode when the origin is unreachable.

---

## v1.0.84 — Worker & Updater Reliability

### Runtime Reliability

- separate worker startup from administrator password bootstrap so background workers no longer require an admin secret they do not use;
- add a regression contract covering worker secret isolation and admin-bearing service requirements.

### Updater Reliability

- fetch stable release tags without a shallow-history reset before ancestry validation, preventing false non-descendant failures on valid upgrades.

---

## v1.0.83 — Reliability, Migration & Deployment Hardening

### Migration Safety

- require a fresh, verified target database backup before migration writes;
- fail closed when the mandatory backup is unavailable, already running, too small, corrupt or has a checksum mismatch;
- prevent concurrent migration processes from operating on the same MuchoCore target;
- keep source database access read-only and reject incompatible source schemas before import;
- retain transactional rollback and deterministic source-to-target mappings for repeatable imports.

### Installer & Operator Fixes

- added an installer prompt to migrate an existing GDPS database immediately after MuchoCore installation;
- support explicit non-interactive migration mode through MUCHO_MIGRATION_ON_INSTALL;
- make installer Compose checks and diagnostics work correctly with Cloudflare Tunnel overrides;
- run Control Center database backups inside the application container where the required runtime tools and credentials exist;
- fix backup root resolution for direct script usage;
- show tunnel services in updater status output.

### Backup Runtime

- include the MariaDB client in the application image so verified database backups work from the running MuchoCore container;
- verify generated backup gzip integrity and SHA-256 immediately after creation;
- preserve the old database untouched throughout migration.

---
## v1.0.8 — Intelligence & Scale

### Level Intelligence

- added MuchoCore LevelValidator with structural, size, UTF-8 and payload integrity checks;
- added SHA-256 level payload fingerprints and non-fatal validation warnings;
- integrated validation into the level upload/update lifecycle without changing legacy protocol response encoding;
- added compressed level revision history with transactional restore support.

### Search & Performance

- added the derived mucho_level_search_index with normalized creator/name fields and MariaDB full-text support;
- kept the canonical level repository as the source of truth and retained the legacy SQL search fallback;
- added short-lived level response caching with database, optional Redis and disabled modes;
- invalidated level search caches after writes and removals;
- refreshed creator search index entries after administrator username changes.

### Background Operations

- added the MariaDB-backed mucho_jobs queue with transactional reservation, retries and stale-job recovery;
- added a dedicated Docker worker for level indexing, webhook delivery and maintenance cleanup;
- made background failures non-fatal to successful Geometry Dash protocol responses.

### Observability & Operations

- added signed operator webhooks with event filtering and HMAC-SHA256 signatures;
- unified healthcheck alert creation through AlertService;
- enriched safe client traces with request IDs, response length, response SHA-256 and latency;
- added mucho trace inspect and mucho trace diff;
- added mucho test for database/schema and optional read-only HTTP smoke checks;
- added mucho backup-verify with gzip, SQL-sample and SHA-256 checks plus verification history;
- added the Admin Intelligence & Scale dashboard;
- added interactive cache and webhook settings to sudo mucho.

### Deployment & Documentation

- added the v1.0.8 intelligence/scale migration;
- added Docker worker configuration and documented all new environment settings;
- expanded CI with v1.0.8 contracts and required-file checks;
- preserved the v1.0.7 audit hardening and v1.0.6 integrity/compatibility work underneath the new subsystems.

---

## v1.0.7 — Post-v1.0.6 Audit Hardening

### Migration Safety

- made the interactive Migration Center require a verified target database backup before schema preparation or imported-data writes;
- validate backup existence, minimum size and SHA-256 checksum before the migration can proceed;
- added regression coverage that enforces the backup-before-schema ordering.

### Plugin SDK Privacy

- lifecycle events now receive sanitized request snapshots with a strict non-secret protocol field allow-list;
- plugin lifecycle responses expose transport metadata only, not response bodies;
- plugin failure events expose the exception class name instead of the original exception object or message;
- documented the lifecycle event privacy contract and added regression coverage.

### Runtime Consistency

- v7.1 now prefers the canonical MuchoCore database connection before legacy adapter fallbacks;
- API v2 now uses the same canonical database runtime first, while retaining its existing advanced fallback path;
- removed a duplicate v7.1 canonical connection block introduced during hardening.

### Documentation & Release

- synchronized README and plugin/migration documentation with the actual v1.0.7 behavior;
- retained the v1.0.6 integrity and compatibility hardening underneath these fixes;
- validated the release changes with the full Validate, Windows patcher and MariaDB migration integration jobs.

---

## v1.0.6 — Deep Integrity & Compatibility Hardening

### Score Integrity & Concurrency

- serialized regular and Platformer score writes with database transactions and row locks;
- eliminated the select-then-insert race that could occur when the same player submitted concurrent results;
- kept the existing best-score semantics while making failed score writes roll back cleanly;
- regular score leaderboards now exclude inactive and banned accounts at the database query layer;
- Platformer score leaderboards now exclude inactive and banned accounts consistently.

### Social & Account Data Correctness

- corrected friend-request deletion, friend removal and unblock operations to report whether a real mutation occurred;
- kept friend-request read operations idempotent while still rejecting missing requests;
- fixed numeric player search counts so user-ID searches paginate against the correct total;
- kept creator leaderboards version-aware for both modern 2.x and legacy 1.x clients;
- top and creator leaderboards no longer publish inactive or banned accounts.

### Regression Coverage

- added dedicated v1.0.6 hardening contracts for score concurrency structure, leaderboard filtering, search counting and compatibility behavior;
- retained full validation, migration integration and Windows patcher gates for the release.

---

## v1.0.5 — Platform Hardening & Operator Center

### Security & Authorization

- unified MuchoAdminClient authorization with the canonical AdminRbac permission model;
- preserved legacy rank fields for compatibility while removing numeric-rank enforcement as the API authorization source of truth;
- protected owner-level game-role escalation behind canonical owner permissions;
- added configurable trusted proxy CIDRs for safer forwarded client IP handling.

### Score Integrity

- added a persisted quarantined score state behind the existing optional anti-cheat quarantine flag;
- suspicious regular and Platformer scores are stored as quarantined when the feature is enabled;
- leaderboards exclude suspicious and quarantined integrity records while quarantine is active;
- kept the soft-by-default behavior with no automatic account bans.

### Shared MuchoProtect Storage

- added backend interfaces plus MariaDB-backed rate-limit and penalty storage;
- kept file-backed storage as the default for simple single-instance installations;
- added migration and regression coverage for shared security state.

### Migration & Operator Center

- added the guided Migration Center with schema detection, read-only source access, dry-run preview and explicit MIGRATE confirmation;
- added the interactive VPS Control Center via `sudo mucho`;
- added database password rotation via `sudo muchodb-password`;
- added installer and updater integration for the operator tools.

### Release & Update Reliability

- made GitHub's explicit latest stable release the authoritative stable channel;
- replaced the semver-only downgrade guard with a Git ancestry check, so release numbering can change without allowing unrelated source rebases;
- refreshed stable configuration and release documentation for v1.0.5.

---

# Changelog

## v1.0.41 — Migration Safety & Backup Hardening

### Migration Safety

- made a verified MuchoCore target database backup mandatory before migration apply;
- verify the backup file, gzip integrity and SHA-256 checksum before destination writes begin;
- block migration completely when the target backup fails or cannot be verified;
- keep source database access read-only during import;
- harden source-schema preflight so incompatible required columns fail before destination changes;
- refuse implicit account merges when a source account conflicts with an existing target username/email;
- keep destination changes inside a transaction so failed imports roll back cleanly;
- preserve idempotent re-runs through persistent source-to-target ID mapping;
- added an end-to-end MariaDB migration test covering successful import, backup failure, idempotent re-run, account conflicts, rollback and incompatible source schema handling;

### Backup & Operator Reliability

- fixed backup credential loading for installations that store DB credentials in MuchoCore runtime environment files;
- made the backup lock path runtime-configurable and safe for non-root integration environments;
- kept backup options compatible with the normal application database privileges;
- clarified that a public GDPS hostname such as `ps.fhgdps.com` is not automatically a database endpoint; operators must provide the actual source MariaDB/MySQL connection details;

---
## v1.0.4 — MuchoCore Discovery & Tenant Isolation

### Product Page

- added the canonical MuchoCore product page at `/muchocore/`;
- added machine-readable SoftwareApplication and FAQ structured data;
- added explicit documentation for compatibility, architecture, Cvolton migration, plugins, security, deployment and administration;
- added a responsive layout and direct links to source, releases and setup documentation.

### Search & AI Discovery

- added `robots.txt` with crawler directives for OAI-SearchBot, GPTBot, Googlebot and Google-Extended;
- added `sitemap.xml` for the canonical MuchoCore web surface;
- added `llms.txt` with canonical sources and project facts;
- linked the canonical product page from the public project homepage and README.

### Tenant Isolation

- added `MUCHOCORE_SITE_HOST` as the explicit host allow-list for the public MuchoCore discovery surface;
- product/discovery paths return 404 on non-canonical GDPS hosts;
- fresh installations default `MUCHOCORE_SITE_HOST` to `disabled.invalid`, so tenant owners do not receive the MuchoCore product page automatically;
- removed the MuchoCore product-page link from normal GDPS tenant navigation;
- added the operator-friendly Migration Kit with read-only preflight, target backup, transactional apply, post-migration healthcheck and migration reports;
- added `docs/GETTING_STARTED.md` as the shortest installation and migration path;
- added `docs/MIGRATION_KIT.md` with migration commands, safety behavior, password handling and current scope;
- added automated Migration Kit contract checks to release validation.

---

## Unreleased

No pending release notes.

## v1.0.42 — MuchoProtect Hardening & Compatibility Reliability

### MuchoProtect

- added pre-auth identity protection for usernames and email addresses so login and registration abuse cannot be bypassed by simple IP rotation;
- added stable device/UDID identity throttling for legacy client flows;
- added explicit rate and burst policies for the complete Clan API surface;
- added secondary IPv4 /24 and IPv6 /64 endpoint budgets to contain distributed IP rotation without treating a shared network like one client;
- reused exponential temporary penalties for repeated network-level violations;
- unified API v2 request throttling with the central MuchoProtect engine;
- preserved the API v2 JSON 429 contract and the existing music-upload 5-per-15-minute account limit;
- added bounded stale-state cleanup for rate-limit and penalty storage, with lightweight automatic cleanup and explicit maintenance support.

### Clans & Compatibility

- expanded Clan System v2 with owner-only settings, ownership transfer and disbanding;
- added invitation revocation and persistent clan bans with transactional membership cleanup;
- hardened open-clan joins and invitation acceptance with row locking and server-side capacity checks;
- added clan management audit events and contract coverage;
- added first-class GD 1.1 compatibility profile and installer support;
- added first-class GD 1.5 compatibility profile with real build 13 verification;
- verified GD 1.6 build 16 on the shared early 1.x compatibility path;
- preserved legacy UDID-based score compatibility for early clients.

### Operator & Quality Fixes

- removed the obsolete v1.0.2 release marker from the tracked tree;
- fixed the installer summary and password prompt to display the configured administrator username instead of a hard-coded admin;
- updated account-recovery email copy to the project's English-language standard;
- refreshed release documentation and security regression coverage for the new protection layers.

---

## v1.0.3 — Persistent Plugins & Operations

MuchoCore v1.0.3 expands the custom extension layer and improves the operator experience around long-lived GDPS installations.

### Custom Plugins

- added a persistent `custom/plugins/` extension layer for GDPS-specific functionality;
- custom plugins are kept outside the tracked core source tree and are ignored by Git;
- core updates preserve installed custom plugins instead of treating them as core changes;
- documented plugin manifests, permissions, lifecycle events and installation workflow;
- added regression coverage for loading a custom plugin from the persistent plugin directory.

- added Plugin SDK API compatibility metadata;
- added optional minimum and maximum MuchoCore version guards for custom plugins;
- incompatible or disabled plugins are skipped instead of being executed;
- added read-only plugin diagnostics without executing `plugin.php`;
- added an Admin Panel **Custom Plugins** page with plugin status, versions, permissions and compatibility details;
- added the `plugins.view` RBAC permission;
- preserved compatibility with existing manifests that omit the new optional fields.

### Deployment & Reliability

- improved Docker PHP runtime setup so OPcache uses the packaged extension instead of recompiling it during every image build;
- fixed production update rollback handling so failed container builds and interrupted deployments do not leave the source tree on the new release;
- added runtime verification for both the primary application and the test GDPS tenant before an update is finalized;
- fixed test tenant database runtime configuration so `testgdps-app` connects to `testgdps-db` instead of the primary `db` service;
- added same-version release tag SHA verification so republished stable releases are detected and can be installed safely;
- fixed stable release changelog extraction so published release descriptions include the correct version section.
- fixed updater Compose argument expansion for normal and Cloudflare Tunnel deployments;
- fixed fresh installations so configured Caddy extra hostnames are included in the generated Caddy address;
- fixed the automatic updater systemd unit to write the real installation path instead of a literal shell variable.

### Validation & Reliability

- expanded plugin regression coverage for compatible and incompatible manifests;
- added release CI gates for the new plugin diagnostics module and migration;
- kept custom plugin files outside the tracked core source so stable core updates continue to preserve GDPS-specific extensions.

## v1.0.2 — Release-Based Updates & Admin RBAC

MuchoCore v1.0.2 introduces a release-driven production update pipeline, customizable administrator roles and permissions, and hardened Android client patching.

### Release-Based Updates

- production auto-updates now follow published stable GitHub Releases instead of the `main` branch;
- draft releases, prereleases and ordinary `main` commits are ignored by the production updater;
- `update.sh` remains the manual deployment engine and single source of update logic;
- added `auto-update.sh` as the systemd-compatible automatic update wrapper;
- added a systemd timer with a 15-minute default update interval;
- updates are fetched from the exact immutable release tag;
- added protection against unintended version downgrades;
- added protection against deploying over tracked local Git changes;
- `install.sh` now installs the latest published stable release;
- automatic update installation is configurable through `MUCHO_AUTO_UPDATE` and `MUCHO_AUTO_UPDATE_INTERVAL`.

### Admin Panel

- added the **Core Updates** page for release status and update information;
- added stable-release detection to the Admin Panel dashboard;
- added role-aware navigation and access checks for administration features;
- improved visibility of the currently installed and available core versions.

### Admin RBAC

- added customizable administrator roles;
- administrators with the required permission can create, edit and delete custom roles;
- added granular permission assignment for custom roles;
- added role-based access control for system and update management;
- preserved built-in administrator roles and their existing permission model;
- added RBAC database migration and regression coverage.

### Android Client Patching

- hardened APK patching and signing workflows;
- fixed APK alignment handling;
- switched generated Android signing keys to DER-encoded PKCS#8 format for reliable `apksigner` compatibility;
- added migration support for legacy signing key formats;
- added validation for generated signing keys;
- improved APK signature replacement and verification;
- added regression coverage for fresh signing and legacy signer migration;
- improved Android test fixtures to use a valid binary Android manifest.

### Deployment & CI

- improved Docker Android build-tool support;
- hardened production Android signer initialization and permissions;
- improved portability of the systemd auto-update installer by using the configured MuchoCore root;
- expanded CI coverage for release-based updates, Admin RBAC and Android client patching.

### Compatibility

- existing manual `update.sh` deployments remain supported;
- existing installations can migrate to the release-based automatic update flow;
- legacy Android signing keys are migrated automatically when they match a supported legacy format;
- Geometry Dash compatibility and protocol regression coverage remains active through the repository test suite.

## v1.0.1 — Admin Security & Operations Update

This release updates the Admin Panel authentication and administrator management flow.

### Included

- automatic VPS update checks via systemd timer;
- configurable automatic update interval with a safe disable switch;
- native WebAuthn/FIDO2 passkey sign-in and per-administrator passkey management;
- removal of the legacy Access Key authentication mode;
- separate administrator accounts with owner-controlled built-in roles;
- one-time administrator password setup links so invited admins create their own passwords;
- password setup links expire after 24 hours and are single-use;
- MFA recovery codes for TOTP-enabled administrators;
- live audit feed and hardened administrator security flows;
- updated deployment migrations and CI contracts.

### Compatibility verification

GD 2.2 verification remains backed by the committed real-client contract fixture:

~~~text
tests/client-fixtures/2.2/endpoints.json
~~~

Legacy 1.0, 1.9, 2.0 and 2.1 protocol behavior remains covered by the repository's compatibility and wire regression tests.

## v1.0.0 — Stable Release

MuchoCore v1.0.0 packages the current server core, deployment tooling, client patching tools and compatibility checks into a single stable release.

### Included

- Geometry Dash account, profile, level, social and moderation endpoints;
- version-aware Geometry Dash protocol handling with explicit 2.2 logic;
- GJP2-aware authentication for modern clients;
- cloud save;
- Secret Room / Wraith reward handling;
- player dashboard and administration panel;
- music upload infrastructure;
- Docker Compose deployment with MariaDB and Caddy;
- automated database migrations;
- automated PHP, shell, Python, Docker and Caddy validation;
- Windows client patching tools;
- built-in client tracing and version-aware contract generation.

### Compatibility verification

GD 2.2 verification is backed by a real Geometry Dash 2.2 client contract fixture captured from a live client trace and committed as:

~~~text
tests/client-fixtures/2.2/endpoints.json
~~~

The fixture records Geometry Dash client family 2.2, game version 22, binary version 47, and the observed endpoint contract. The 2.2 release gate validates its provenance and metadata on every CI run.

A synthetic or hand-written fixture does not satisfy the release gate.

### Release verification scope

The stable release gate is backed by the committed real-client GD 2.2 contract fixture. Legacy 1.9, 2.0 and 2.1 protocol behavior remains covered by automated protocol and wire regression tests; their separate real-client release gates activate automatically when corresponding real-client fixtures are committed.
