# PHP 8 server

This is the main application source. It is not a set of standalone PHP endpoints: incoming URLs are normalized and dispatched to feature modules.

## Follow a request

```text
public/index.php
    -> Request / MuchoProtect / Router
    -> Core/Application.php
    -> ControllerFactory
    -> feature Controller
    -> feature Service
    -> Repository / Database
    -> Protocol encoder / Response
```

The full and optional fast route graphs reserve core routes before plugins are loaded. Keep routing, authorization and wire formatting separate.

| Looking for | Start in |
| --- | --- |
| Route registration and application boot | [Core/Application.php](Core/Application.php), [Core/ControllerFactory.php](Core/ControllerFactory.php), [Routing/](Routing/) |
| Request parsing and response objects | [Http/](Http/), [Protocol/](Protocol/), [Compatibility/](Compatibility/) |
| Accounts, login, registration and recovery | [Account/](Account/), [User/](User/) |
| Levels, transfer, lists, discovery and scores | [Level/](Level/), [LevelList/](LevelList/), [Search/](Search/), [Score/](Score/) |
| Comments, likes, rewards and moderation | [Interaction/](Interaction/), [Comment/](Comment/), [Moderation/](Moderation/) |
| Music and artists | [Music/](Music/), [Artist/](Artist/) |
| Social, clans, ranking and creator events | [Social/](Social/), [Clan/](Clan/), [Demonlist/](Demonlist/), [Community/](Community/), [CreatorEvents/](CreatorEvents/) |
| Player appearance, site identity and news | [Appearance/](Appearance/), [Branding/](Branding/), [News/](News/) |
| Protection, backups and cloud saves | [Security/](Security/), [Backup/](Backup/), [CloudSave/](CloudSave/) |
| Database, cache, migration and jobs | [Database/](Database/), [Cache/](Cache/), [Migration/](Migration/), [Job/](Job/) |
| Admin, clients and extensions | [Admin/](Admin/), [Client/](Client/), [Plugin/](Plugin/), [Integration/](Integration/), [Url/](Url/) |
| Deployment, health, tracing and releases | [Deployment/](Deployment/), [Monitoring/](Monitoring/), [Diagnostics/](Diagnostics/), [Release/](Release/) |
| Older compatibility application | [V71/](V71/) |

## Example: change level downloads

1. Find the route in [Application.php](Core/Application.php).
2. Follow the factory to [Level/](Level/).
3. Make the smallest change in the controller, service or repository that owns the behavior.
4. Add a focused [test](../tests/README.md), verify the wire contract and check the separately compiled [PHP 7 runtime](../compat/php7/README.md) if the change affects it.

Do not create a second router or a second source of truth for game endpoints. Do not edit the database schema manually on an existing server; use [migrations](../database/migrations/). The [endpoint policy](../docs/TEST_FIRST_ENDPOINT_POLICY.md) defines what counts as verified.
