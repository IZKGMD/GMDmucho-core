# MuchoCore

Open-source Geometry Dash private server. Manage players, levels, music, Demonlist and Cloud Save from your own server.

[**Download MuchoCore**](https://github.com/IZKGMD/GMDmucho-core/releases) · [**Начать на русском**](START_HERE.md) · [Website](https://muchogdps.space/muchocore/) · [Documentation](docs/README.md)

## 1. Install

Pick your hosting. You do not need to understand the source code.

| Hosting | Start here |
| --- | --- |
| Linux VPS | [VPS installation](docs/VPS_INSTALL_QUICK.md) |
| PHP 8.2+ shared hosting | [Download the shared-hosting ZIP](https://github.com/IZKGMD/GMDmucho-core/releases) · [Installation](docs/SHARED_HOSTING.md) |
| PHP 7 / 5v.pl | [Separate experimental PHP 7 build](docs/PHP7_NATIVE_PHASE1.md) |

On a new VPS, point your domain to its IP and run:

```bash
curl -fsSL https://raw.githubusercontent.com/IZKGMD/GMDmucho-core/main/install-remote.sh | sudo bash
```

The installer selects a published stable release and asks you to create an administrator. Direct VPS HTTPS remains the default. No Cloudflare API token, Global API Key, Cloudflare Tunnel or Cloudflare Proxy is required for this path.

On shared hosting, use the **release shared-hosting ZIP**, not GitHub's source-code ZIP. Create an empty database, upload the contents of `muchocore/`, then open `/install.php`.

## 2. Connect your game

1. Open `https://YOUR-DOMAIN/admin/` and sign in.
2. Open **More tools > Clients & extensions > Web Client Patcher**.
3. Patch a copy of your own game file, launch it and create a separate player account.
4. Test login, level upload/download and Cloud Save.

[Client setup](docs/CLIENT_SETUP.md) · [Local patchers](patchers/README.md) · [Compatibility status](docs/CLIENT_COMPATIBILITY.md)

## 3. Manage your server

Use the web admin panel for everyday management. On a VPS, the operator CLI is:

```bash
sudo mucho status
sudo mucho doctor
sudo mucho backup
sudo mucho update
```

Before updating, retain the database backup, private configuration and original Cloud Save key. Do not reinstall over a live server. [Shared hosting updates](docs/SHARED_HOSTING.md) · [Administrator recovery](docs/ADMIN_FIRST_RUN.md) · [Migrate an existing GDPS](docs/MIGRATION_CENTER.md) · [Demonlist](docs/DEMONLIST_V2.md)

## Repository structure

| Folder | What belongs there |
| --- | --- |
| [src/](src/README.md) | Main PHP 8 server features, organized by domain |
| [public/](public/) | HTTP entry points, web admin, player portal and API |
| [database/](database/) | Schema and migrations |
| [config/](config/) | Configuration templates; local secrets are kept private |
| [bin/](bin/README.md) | Operator commands; use `mucho` instead of individual scripts |
| [docs/](docs/README.md) | Installation, administrator and developer guides |
| [compat/php7/](compat/php7/README.md) | Separate PHP 7 compatibility runtime |
| [patchers/](patchers/README.md), [tools/](tools/README.md) | Client patchers and development tools |
| [tests/](tests/README.md) | Verification suites |

Start in `src/` for backend development, or `public/` for the web interface. [Developer architecture map](src/README.md)

GD 2.209 native support is still being verified; PHP 7 remains a preview. The [VERSION](VERSION) file identifies the source. A source version is not proof of a published stable release. Use [published releases](https://github.com/IZKGMD/GMDmucho-core/releases) for installation.

[Changelog](CHANGELOG.md) · [Report a problem](https://github.com/IZKGMD/GMDmucho-core/issues) · [MIT License](LICENSE)

MuchoCore and MuchoProtect are developed by IZK. Geometry Dash and its assets belong to their respective owners. [Website terms](https://muchogdps.space/legal/terms/) do not override the source-code license.
