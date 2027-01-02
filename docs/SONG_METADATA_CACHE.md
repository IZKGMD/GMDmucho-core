# External Newgrounds metadata (PHP 8)

The native getGJSongInfo route continues to check verified local songs first.
Unverified local rows and unknown custom IDs (5,000,000 or higher) never
trigger external resolution. NCS and the existing playable music-library
operations are unchanged.

The official Boomlings metadata client is used only for external metadata
discovery. Its response is never persisted as raw wire data; no external
audio URL or audio bytes are stored in the metadata cache. An available
external metadata record returns -2 (not playable) from getGJSongInfo until
a permitted recording is provided through the existing local song workflow.
Upstream denial also returns -2; unavailable and invalid responses return -1.

The optional existing music-library API operation
`GET /api/v2/music-library.php?op=newgrounds_metadata&id=42`
returns local catalog or cached descriptive fields with `playable: false`, or 404
if neither exists. It never makes an outbound request.
This operation is distinct from the existing playable `newgrounds` lookup.

## Authorized import

When an operator has permission to use descriptive metadata, the operator
can import one JSON object with `song_id`, `name`, `author_name`,
optional `author_id` and optional `size_mb`:

```json
{"song_id":42,"name":"Example track","author_name":"Example artist","author_id":0,"size_mb":null}
```

```sh
php bin/mucho-import-song-metadata.php --authorized authorized-metadata.json
```

The flag is an operator attestation, not a rights verification engine.
This CLI never accepts audio URLs or grants playback permission. It reads
only the supplied file. No Newgrounds HTML scraper is enabled; no permitted
third-party live metadata feed has been established. HTTP 403 upstream is
not repaired by this change.

Cache expiry: six hours for successful official metadata, one minute for
unavailable results, five minutes for explicit denial. Authorized imports are now durable and separate
from the external cache. The migration preserves still-fresh authorized imports.
The cache contains no playable grant, so changing sources or data cannot
transfer permission to a new URL. Existing songs and level references are
not migrated or rewritten. Apply the normal schema migration before use.

## Independent metadata catalog API

No external service is contacted by the catalog API. Populate the catalog using
the authorized import command above; entries persist independently of cache expiry.

- `GET /api/v2/music-library.php?op=newgrounds_metadata&id=42`: lookup by ID.
- `GET /api/v2/music-library.php?op=newgrounds_search&q=Example&limit=25`: search title or author prefix, or exact numeric ID.
- Continue with `after=<next_after>`; null means no further results. Limits are 1 to 50. Omit q to list catalog records.

Search includes only explicitly imported metadata, not arbitrary external cache
records. It does not expose a download URL or imply licensing. The catalog does
not populate itself from Newgrounds or 1.9 GDPS. Permission to distribute a
recording is a separate matter. Native playable local song IDs and NCS are
unchanged.

## Explicit local-recording playback grant

A verified upload with a Newgrounds attribution is not itself a grant to
use the original song ID. After confirming the rights to redistribute
that exact uploaded recording, an operator may explicitly enable an alias:

```sh
php bin/mucho-newgrounds-grant.php --authorized 123456 5000000
php bin/mucho-newgrounds-grant.php --revoke 123456
```

The local song must be verified, attributed to that Newgrounds ID and
stored under the instance's trusted HTTPS music URL and local music
directory. The grant binds the URL and SHA-256 of the existing file;
a changed file, changed URL, unverified upload, revoked grant or occupied
original ID is rejected. No song is downloaded or copied, and neither
existing songs nor level IDs are rewritten. The alias is resolved in
native song lookups and level-list song metadata. This is separate from
the metadata-only catalog API. Test fixtures cover identity and protocol,
not real-client playback.
