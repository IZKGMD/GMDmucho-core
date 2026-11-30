# MuchoNewgrounds Direct 2.0
A separate PHP 8.2+ service that queries the public Newgrounds Audio Portal directly by numeric ID. No database, MuchoCore, GDPS feed, or manual metadata index is required.

Requirements: PHP curl and DOM extensions. Run locally from the SDK checkout:

```sh
php server/mucho-newgrounds/direct/tests/run.php
php -S 127.0.0.1:8080 -t server/mucho-newgrounds/direct/public
curl 'http://127.0.0.1:8080/?id=500476'
```

GET ?op=health checks the local service. GET ?id=500476 performs a direct metadata lookup. A valid result contains original ID, title, artist, canonical source page and whether an explicit public download action was detected. This is not proof of external API or game-use permission: playable remains false. It does not expose hidden media URLs, relay music, or circumvent restrictions. Requests stop at upstream refusals; bounded cache and a global request interval reduce traffic. Use an operator-controlled writable private cache directory (MUCHO_NG_DIRECT_CACHE_DIR) outside the web document root. The PHP built-in server is for local development only.

Reference inspected: [Cobalt Newgrounds service, pinned revision](https://github.com/imputnet/cobalt/blob/a636575b09de1fc55d9b8cd98cac88f5f2f16b42/api/src/processing/services/newgrounds.js) and its [test manifest](https://github.com/imputnet/cobalt/blob/a636575b09de1fc55d9b8cd98cac88f5f2f16b42/api/src/util/tests/newgrounds.json). Independently written code; no AGPL code copied. Cobalt's audio path reads page player metadata; its video endpoint is unrelated. The test manifest covers ID 500476 but does not prove current availability. The SDK fixtures exercise parsing and failures without contacting Newgrounds. See [Newgrounds audio policy](https://www.newgrounds.com/wiki/help-information/content-submission/audio). The previous VPS HTTP 403 remains a real connectivity blocker unless the origin permits requests.
