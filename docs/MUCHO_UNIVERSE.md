# MuchoUniverse: federation preview (PHP 8)

MuchoUniverse connects independent GDPS servers with a signed, read-only catalog.
No client mod, database sharing or changes to Geometry Dash are required.

## Directory and MuchoCore publisher

1. Open the MuchoUniverse page in the owner admin account and enable it.
2. On the publisher, generate a signing key. Send only the public key and HTTPS origin to the directory owner.
3. On the directory, approve the server by entering its name, origin and public key.
4. On the publisher, enter the directory HTTPS origin, prepare a signed catalog, then click Publish. The browser sends the signed metadata directly to the directory API in a new tab; the directory returns JSON.
5. The directory admin can also paste a signed catalog in Import signed catalog instead.
6. Open /universe.php to search the connected servers. Remove an approved server to revoke its listing.

The default persistent location is /var/lib/muchocore/universe on Docker, or storage/universe on a standard installation. MUCHO_UNIVERSE_DIR can override this with writable private storage. Keep it outside all public document roots, or in the protected MuchoCore storage tree. Back up the signing key privately. The directory remains inactive until peers.json is initialized.

## MegaSa1nt publisher

Supported schema: the upstream MegaSa1nt database.sql with levelID, levelName,
gameVersion, levelLength, starStars, isDeleted, unlisted and unlisted2.
The adapter requires PHP 8.2+, PDO MySQL and sodium. It uses the existing
dashboard auth cookie and requires an active isAdmin account; role-only
moderators cannot publish. Older or modified installations without these
columns fail closed.

Install the following files from this repository into your own MegaSa1nt dashboard:

| Source | Destination in MegaSa1nt |
| --- | --- |
| tools/mucho-universe/megasa1nt/universe.php | dashboard/universe.php |
| tools/mucho-universe/megasa1nt/admin.css | dashboard/universe-lib/admin.css |
| src/Universe/Snapshot.php | dashboard/universe-lib/Snapshot.php |
| src/Universe/Publisher.php | dashboard/universe-lib/Publisher.php |

Create a private persistent directory outside the GDPS and web document roots,
owned by the PHP worker (mode 0700). Set MUCHO_UNIVERSE_PUBLISHER_DIR for the
PHP process to this absolute path. Use HTTPS for the dashboard. Add a link to
dashboard/universe.php in the existing admin navigation if desired.
Sign in normally and open dashboard/universe.php. Generate and register the
key, then prepare and publish exactly like MuchoCore. The adapter does not
write to the game database or send any credentials to the directory.

## Refreshing catalogs

The admin workflow currently publishes on demand. A snapshot expires 30 minutes
after signing. For unattended MuchoCore publishers the existing CLI may be
scheduled; MegaSa1nt scheduled publishing is not yet implemented.

    php bin/mucho-universe.php snapshot /private/path/universe.key > /private/path/universe.json
    curl --fail-with-body --request POST \
      --header 'Content-Type: application/json' \
      --data-binary @/private/path/universe.json \
      https://directory.example.org/api/v2/universe.php

First generate a CLI key with php bin/mucho-universe.php keygen /private/path/universe.key, and register it. Schedule the two commands together every 5 minutes, generating a fresh snapshot first. Run the upload only when snapshot generation succeeds. For example, use a shell with set -e. Ensure creators are informed before enabling external publication. Stop publishing to opt out; remove the peer entry for immediate revocation.

## Search

Open /universe.php on the directory node for the browser catalog, or query the JSON interface:

    GET /api/v2/universe.php?q=example&page=0

The JSON response lists active servers and matching level metadata. Every level has a composite global_id (peer fingerprint + local level ID) so independent databases cannot collide. The server origin and local level ID are enough for a future client integration. Pagination uses 25 entries; order is by stars, then global ID.

## Protocol and limits

- Ed25519 detached signatures cover the exact UTF-8 snapshot bytes; the directory pins each peer's public key.
- Each peer can publish up to 200 latest public levels. Deleted, unlisted and friends-only levels are excluded. The exported fields are level ID, name, game version, length and stars; no account identifiers, passwords, cloud saves, level payloads or private messages.
- A successfully verified snapshot atomically replaces the previous snapshot, including removals. Older/equal timestamps are rejected. Expiry is 30 minutes; clock skew allowance is 60 seconds in the future.
- The pilot directory supports a maximum of 32 approved peers; no outbound HTTP, shared passwords, central game accounts or database migrations are required.
- The roster and snapshots are local persistent state and should never be publicly served or committed. Changing a signing key requires registering the new key and removing the old one.
- The directory cannot independently verify a publisher's claims about its content. Ratings are descriptive metadata, not trusted global scores.

## Current scope

This preview is a web-based directory and manual publication flow.
There is no Geode integration, in-game cross-server download or shared account
system. PHP 7 is unchanged. Live MegaSa1nt and MuchoCore deployments still need
end-to-end testing.

## Cross-publisher regression

Run `node --test tests/application/php7-universe-signing.test.cjs` with Node.js, PHP 8, PDO SQLite and sodium available. The integration test exports from the PHP7 publisher, signs using the browser's WebCrypto Ed25519 implementation, and imports into the PHP8 directory alongside PHP8 and MegaSa1nt schema publishers. It checks private/deleted and malformed metadata filtering, distinct global IDs, replay and tamper rejection, and expiration. This is a local protocol test, not a live 5v.pl or MegaSa1nt installation test.
