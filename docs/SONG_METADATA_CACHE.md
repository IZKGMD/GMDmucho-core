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
only the supplied file. No Newgrounds HTML scraper is enabled. HTTP 403 from Boomlings is not
repaired by the import workflow.

Cache expiry: six hours for successful official or fallback metadata, one minute for
unavailable results, five minutes for explicit denial, seven days for
authorized imports. Imported and upstream rows have distinct source keys.
The cache contains no playable grant, so changing sources or data cannot
transfer permission to a new URL. Existing songs and level references are
not migrated or rewritten. Apply the normal schema migration before use.

## Optional 1.9 GDPS metadata fallback

The documented catalog endpoint is `https://19gdps.com/gdapi/v2/songs/{id}`.
See [Developer Guidelines](https://19gdps.com/faq/developer), including their
request to contact staff before using the web API. It is not a complete Newgrounds
catalog and a missing song cannot be resolved by this source.

After obtaining approval for the intended deployment, explicitly set
`MUCHO_19GDPS_METADATA=1` in the PHP process environment (or in the
Docker Compose .env file and recreate the app service). By default
the fallback is disabled. The resolver uses the existing per-ID cache,
identifies MuchoCore with its User-Agent, and only consults this API when
Boomlings is unavailable. It never follows redirects and only reads bounded
JSON. It accepts matching IDs with the catalog's artist_approved flag set
and ingame_song_source equal to 0; these filters are not proof of audio rights.
The response's audio link is discarded. Cached records remain metadata-only
and expire after six hours. The feature does not download, serve or proxy music
and does not turn a third-party response into a playable native song.

This is a metadata provider, not a Newgrounds playback fix.
