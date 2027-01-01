# Level search modes (PHP 8)

Compatibility work based on the search behavior of [MegaSa1nt/GMDprivateServer](https://github.com/MegaSa1nt/GMDprivateServer/blob/master/incl/levels/getGJLevels.php), implemented in MuchoCore's existing repository and wire encoder. This documents server contracts, not native-client certification.

| Request type | Behavior |
| --- | --- |
| 25 | A single server level-list ID. Missing or invalid lists return no results; the ID is never interpreted as a level ID. |
| 26 | A comma-separated sequence of up to 100 local level IDs. Single IDs stay local. Order and unique IDs are preserved. Direct-ID visibility remains unchanged: deleted, friends-only/unlisted2, and unsupported-version levels are excluded. |
| 29 | Platformer bonus levels (length 5). |
| 32 / 33 / 34 | Completed Daily / Weekly / Event rotations, deduplicated by level. Disabled, future, ongoing, deleted, hidden and incompatible levels are excluded. If the current rotation repeats a historical level, that level is excluded. Modern 2.209 responses include wire field 65 with the same timely ID offsets as the rotation endpoint. |

Search with onlyCompleted=1 and no valid completed IDs returns no results. Empty uncompleted filters retain all otherwise eligible levels. Unknown search modes do not silently return recent levels. Existing moderation-sent modes 8 and 27 remain authenticated. Reported/hyped searches 24 and 31 are not implemented here.

The MariaDB level-list performance fixture covers PHP 8 search behavior, pagination, visibility, malformed input, and timely wire identity. The separately pinned PHP 7 runtime is unchanged; native game verification remains required before declaring these new modes certified.
