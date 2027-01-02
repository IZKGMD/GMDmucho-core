# MuchoUniverse: federation preview (PHP 8)

MuchoUniverse lets independent GDPS operators publish a signed, read-only catalog of public levels to a trusted directory. Clients can search across the connected servers without sharing their account or save data.

## Start a directory node

1. Install MuchoCore with PHP 8.2+ and the sodium extension.
2. Create a persistent private directory (outside all web roots, or in the protected project storage tree). The PHP worker needs permission to write snapshot files there. Set MUCHO_UNIVERSE_DIR in the directory node's local .env. The feature is off if this variable is empty.
3. Create peers.json inside that directory, initially containing []. Add trusted operators only after confirming control of their advertised HTTPS origin and receiving their public key.

Example peers.json entry (replace the values):

    [
      {
        "name": "Example GDPS",
        "origin": "https://gdps.example.org",
        "public_key": "BASE64_PUBLIC_KEY_FROM_KEYGEN"
      }
    ]

On Docker/VPS use a persistent directory such as /var/lib/muchocore/universe inside the app container, create it with the PHP worker's ownership, and set MUCHO_UNIVERSE_DIR in the Compose .env. Recreate the app container to pass the setting. Run publisher CLI commands inside the app container using docker compose exec -T app php bin/mucho-universe.php rather than the host PHP runtime.

The origin is operator-approved metadata, never fetched by the directory. Removing an entry immediately removes its catalog from search. There is no public self-enrollment.

## Connect a publisher

The following commands run from the MuchoCore checkout on the publisher's own server. Choose a private persistent directory, owned by the operator. Do not copy the signing key to the directory node.

    php bin/mucho-universe.php keygen /private/path/universe.key

Send the printed public key to the directory operator. When approved, publish:

    php bin/mucho-universe.php snapshot /private/path/universe.key > /private/path/universe.json
    curl --fail-with-body --request POST \
      --header 'Content-Type: application/json' \
      --data-binary @/private/path/universe.json \
      https://directory.example.org/api/v2/universe.php

Schedule the two commands together every 5 minutes, generating a fresh snapshot first. Run the upload only when snapshot generation succeeds. For example, use a shell with set -e. Ensure creators are informed before enabling external publication. Stop publishing to opt out; remove the peer entry for immediate revocation.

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

This is a read-only API and operator-driven pilot, not a finished in-game federation. It does not patch existing Geometry Dash clients, transfer level data or merge game statistics. A Geode client interface, full catalog synchronization, ownership consent UI, and end-to-end live-server validation are separate stages. PHP 7 is unchanged.
