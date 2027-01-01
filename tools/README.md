# Development tools

Server owners normally use the web admin or [mucho](../bin/README.md). These folders contain lower-level developer and release tooling.

| Directory | Purpose |
| --- | --- |
| [client/](client/) | Client patching, inventories and trace preparation |
| [compat/](compat/) | Compatibility tooling |
| [deploy/](deploy/), [hosting/](hosting/) | Deployment and hosting helpers |
| [migration/](migration/) | Server/database import tooling |
| [release/](release/) | Build and validate distributions |
| [diagnostics/](diagnostics/), [performance/](performance/) | Diagnostics, profiling and load tests |
| [mobile/](mobile/), [visual-audit/](visual-audit/) | Mobile and UI checks |
| [bridge/](bridge/) | Explicitly configured development bridges |

Use the [local patcher hub](../patchers/README.md) for ordinary Windows/Android patching. Do not run deployment, migration or load-test tools against an unidentified live database.
