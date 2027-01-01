# Operator commands

For ordinary VPS management, use the single public entry point:

```bash
sudo mucho
sudo mucho status
sudo mucho doctor
sudo mucho backup
sudo mucho update
```

The command list is available without starting services: `mucho --help` or `bash bin/mucho --help` from the repository root. Shared-hosting installations use their web admin panel instead.

## Implementation

- [mucho](mucho): entry point, menus, help and command dispatch.
- [lib/operator-runtime.sh](lib/operator-runtime.sh): Docker Compose, environment access, status and operational commands.
- [lib/operator-settings.sh](lib/operator-settings.sh): configuration and administrator account actions.
- [lib/operator-doctor.sh](lib/operator-doctor.sh): server health diagnostics.

The individual PHP and shell scripts in this directory are internal command implementations or maintenance tools. Existing paths are retained for automation compatibility. The operator library files are sourced by `mucho`; do not run them directly.

Do not put passwords, tokens or recovery links into command arguments, screenshots or issue logs. Use the private prompt or the web admin panel where available.

[Installation and maintenance documentation](../docs/README.md).
