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

## Independent catalog endpoint and bulk import

The dedicated public endpoint does not load the legacy song library or make
outbound requests:

- `GET /api/v2/song-catalog.php?id=1546430`
- `GET /api/v2/song-catalog.php?q=Example&limit=25`
- `GET /api/v2/song-catalog.php?after=1546430&limit=25`

It queries the durable metadata catalog only. Existing music-library
operations remain compatible. Unknown IDs return HTTP 404.

For a dataset the operator has permission to use, prepare UTF-8 JSON Lines
(one object per line, with the same fields as the single-record import):

```json
{"song_id":42,"name":"Example track","author_name":"Example artist","author_id":0,"size_mb":null}
```

```sh
php bin/mucho-import-song-catalog.php --authorized-jsonl export.jsonl --dry-run
php bin/mucho-import-song-catalog.php --authorized-jsonl export.jsonl
```

Each file is bounded to 50,000 records, 64 MiB total and 8 KiB per line.
Larger exports can be split into files. Duplicate IDs within a file,
unknown fields, reserved IDs, malformed JSON and invalid metadata roll
back the entire file. Reimporting a valid file updates its existing IDs
instead of duplicating them. Dry run validates without writing. Audio
URLs and playback permissions are never accepted. This importer does not
obtain a dataset from another service and does not grant audio rights.
