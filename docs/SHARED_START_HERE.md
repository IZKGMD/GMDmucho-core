# MuchoCore for shared hosting

This package is the installable PHP 8 shared-hosting distribution. You do not need Docker, SSH, Composer or a VPS.

## Install in four steps

1. In the hosting panel, select PHP 8.2 or newer and create an empty MySQL/MariaDB database and database user.
2. Upload the **contents** of the `muchocore/` directory to your site's web root. Include the hidden `.htaccess` file. Do not upload the entire ZIP as a file.
3. Open `https://YOUR-DOMAIN/install.php`. The installer checks the hosting environment before creating anything. Enter database details and create an administrator through HTTPS.
4. Sign in at `https://YOUR-DOMAIN/admin/`. Use the web client patcher and test login in the actual game before inviting players.

No manual PHP edits are required. If the installer reports incompatible PHP or extensions, fix the hosting configuration first.

## Important

- PHP 7 / 5v.pl requires the separate PHP 7 native preview, not this installer.
- Keep installed secrets and the original Cloud Save key private. Back up the database and settings before updating; do not reinstall over a working server.
- Preserve the folder layout. `public/` contains the web interface, `src/` the server, `database/` migrations, and `vendor/` dependencies.
- The release contains server software, not the commercial game.

Русская инструкция: откройте `docs/SHARED_INSTALL_RU.txt` внутри архива. В админке создаётся отдельный аккаунт владельца, а в игре нужно зарегистрировать игровой аккаунт.

Detailed guides: [Shared hosting](https://github.com/IZKGMD/GMDmucho-core/blob/main/docs/SHARED_HOSTING.md) · [Client setup](https://github.com/IZKGMD/GMDmucho-core/blob/main/docs/CLIENT_SETUP.md) · [Releases](https://github.com/IZKGMD/GMDmucho-core/releases).
