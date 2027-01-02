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
transient errors, five minutes for explicit denial, and 24 hours for an
explicit not-found response. Authorized imports are now durable and separate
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

## External provider protection

The Boomlings metadata client distinguishes HTTP 403, 429, 404, transient
errors, and protocol responses. A 403 creates a six-hour negative entry
and a provider-wide 45-minute cooldown; a 429 creates a 30-minute
negative entry and a 15-minute cooldown. A longer Retry-After is respected
up to one day. A database-backed short lease permits at most one in-flight
metadata request per provider, across PHP workers. Local catalog entries,
cached descriptive metadata and verified local music remain available
while the provider is blocked. No proxies, redirects, header spoofing,
Newgrounds scraping or remote audio downloads are used.
