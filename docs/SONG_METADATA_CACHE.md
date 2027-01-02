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
returns cached descriptive fields with `playable: false`, or 404
if no fresh cached record exists. It never makes an outbound request.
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
unavailable results, five minutes for explicit denial, seven days for
authorized imports. Imported and upstream rows have distinct source keys.
The cache contains no playable grant, so changing sources or data cannot
transfer permission to a new URL. Existing songs and level references are
not migrated or rewritten. Apply the normal schema migration before use.
