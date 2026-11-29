# MuchoCore Client Setup

## The simple idea

Your GDPS has two parts:

```text
Geometry Dash client
       |
       v
MuchoCore server
       |
       v
https://YOUR-DOMAIN/
```

Installing MuchoCore does not automatically change the game client. The client must be patched to use your server.

## MuchoClient: optional Geode companion for extra content

The MuchoClient Geode project in clients/geode/muchoclient adds a single
in-game menu for MuchoCore extension modules. Its server-side discovery
protocol is described in docs/MUCHOCLIENT.md. It is currently source-only,
not included in the Windows/Android patched client pack.

MuchoClient is intended for supported modern Geometry Dash + Geode builds;
older GD 1.x/2.0/2.1 clients still use the normal patched-client protocol.
Do not treat MuchoClient presence as an account authentication mechanism.

## Windows: one-click method

### 1. Get the patcher

Download this repository and open:

```text
tools/client/client-patch.bat
```

For the batch-file patcher, install **Python 3** (the batch file calls the\nPython script directly). The web patcher in the admin panel does **not**\nrequire Python. For exact GD 2.209, both now use a matching build-aware\nfull-URL replacement rather than blindly shortening the embedded host.

### 2. Choose your game

The patcher opens a small window.

Click:

```text
Browse...
```

and select your original:

```text
GeometryDash.exe
```

### 3. Check the server address

The patcher does not contain a fixed server address.

Enter the address of **your own GDPS**, for example:

```text
https://gdps.example.com
```

Do not add `/database`. The patcher builds the client-compatible path automatically.

### 4. Run the batch script (or click **Upload & Patch Client** in the web panel)

The patcher:

- checks the executable;
- finds supported Geometry Dash server URLs;
- handles the fixed-size URLs used by different client generations;
- handles the Base64 form used by some older clients;
- creates a new executable;
- never overwrites the original file.

The output will look like:

```text
GeometryDash-MuchoCore.exe
```

Start that new file.

### Why the generated URL can look unusual

Some Geometry Dash Windows builds store the server URL in a fixed-size field. The standard 2.2 database URL is:

```text
https://www.boomlings.com/database
```

The patcher keeps the same byte length, so it may generate a compatibility path such as:

```text
https://gdps.example.com/a/database
```

MuchoCore removes the compatibility prefixes before routing the Geometry Dash endpoint. You do not need to understand or change this path manually.

## Test the connection

Test in this order:

1. Log in or create an account.
2. Open the level browser.
3. Download a level.
4. Upload a small test level.
5. Post a comment.
6. Submit a test score.
7. Test cloud save.

Start with login. If login does not work, stop there and check the server trace/logs.

## If the client does not connect

First open:

```text
https://YOUR-DOMAIN/health
```

It should return:

```text
1
```

Then check the server logs:

```bash
cd /opt/mucho-core
sudo docker compose logs --tail=100
```

Make sure you patched the correct Geometry Dash client version.

## Supported automatic Windows formats

The one-click patcher currently knows these common server URL forms:

- HTTPS database URL used by GD 2.2;
- legacy HTTP database URL;
- common HTTPS/HTTP root URL variants;
- Base64-encoded variants of those URLs;
- the legacy bare `www.boomlings.com/database` form when a same-length replacement is possible.

Real client compatibility is still verified by testing the actual client build. The patcher reporting `PATCH COMPLETE` only means that a known URL string was replaced safely.

## Automatic deployment client pack

The automatic VPS and shared-hosting deployment consoles can prepare both a Windows and an Android client for the newly installed GDPS.

The control-plane server uses:

- `GeometryDash.exe` from the repository root as the Windows source client.
- An Android APK from `patched/apk/` as the default source, or the path configured by `MUCHO_ANDROID_BASE_APK`.

Keep the Android source APK out of Git. The `patched/apk/*.apk` path is intentionally ignored by Git so the source client can remain on the control-plane server across repository updates.

For example, place the source APK at:

```text
patched/apk/GeometryDash_2.2.13_MuchoGDPS_Unique_v2.apk
```

After deployment completes, MuchoGDPS generates:

```text
GeometryDash-MuchoGDPS.exe
GeometryDash-MuchoGDPS.apk
```

Both files are patched for the deployment domain and are served through one-time deployment download links. The installation page also attempts to start both downloads automatically; browsers may still require permission for multiple downloads.

## Web patcher in the admin panel

GDPS owners can also patch a Windows client directly from the MuchoCore admin panel.

Open:

~~~text
/admin/?page=clientpatcher
~~~

Then:

1. Enter the public GDPS server root, for example `https://gdps.example.com`.
2. Upload the original `GeometryDash.exe`.
3. Click **Upload & Patch Client**.
4. Wait for the upload and patch to finish.
5. Download `GeometryDash-MuchoCore.exe`.

The web patcher uploads the executable in small chunks and performs a streaming PHP patch. It does not require Python, Docker, SSH, `exec()`, or a server-side native patching binary, which makes it suitable for many shared-hosting environments.

The web patcher accepts the server root only. Do not append `/database`; the patcher generates the client-compatible URL layout automatically.

The hosting account needs enough free disk space for the temporary upload and patched output. Temporary patch files expire automatically.

> ⚠️ Modifying an executable invalidates its original code-signing state. Keep the original client untouched and use the generated file as a separate copy.

## Android, macOS and iOS

These are advanced because the server URL is usually inside native binaries or packaged application files.

The existing Python helper can still be used:

```bash
python3 tools/client/client-patch.py
```

For Android 2.2, common native libraries are:

```text
arm64-v8a/libcocos2dcpp.so
armeabi-v7a/libcocos2dcpp.so
```

You must rebuild/sign the application after patching.

## What the patcher changes

The patcher changes only known Geometry Dash server URL strings.

It does not change player data, levels, passwords or the MuchoCore database.

It always writes a new output file and leaves the original file untouched.

## Experimental 5v.pl PHP 7 frontend

5v.pl currently advertises PHP 7, while MuchoCore requires PHP 8.2+.\nThe complete core therefore cannot run directly there. See\n[the 5v.pl edge proof of concept](HOSTING_5V_EDGE.md) for a test-only\nPHP 7 HTTP bridge to your own PHP 8.2+ VPS. This is not native hosting.\n
## Patch clients for any GDPS owner domain (not just muchogdps.space)

The Windows `tools/client/client-patch.bat` now asks for **your HTTPS
GDPS root domain** (or accepts `MUCHO_GDPS_URL` for scripted builds).
Examples: `https://piskabobra.5v.pl` and
`https://linasgdpsprivatese.5v.pl`. Each player/deployer must enter
their own hostname; do not append `/database/` or `/a/`.

The SHA-pinned GD 2.209 patcher attempts the full `/database/` URL,
then shorter `/a/`, then the root `/` GD route, always preserving the
exact original PE URL-byte allocation. An extremely long hostname that
still does not fit is rejected with instructions to choose a shorter
domain; no dangerous offset edits, truncated URLs or made-up success.
This checks binary integrity only — a working in-game GDPS also needs
correct server endpoints, HTTPS and native client acceptance tests.

### Require all client files before publishing

Keep the original Windows client files in
`storage/client-sources/windows-runtime/`. Use the files for the exact build
of the original EXE. Include its runtime DLLs, Resources, compatible plugin
loader and all required Windows plugins. Set the original Android APK through
`MUCHO_ANDROID_BASE_APK`.

Create `storage/client-sources/required-client-files.json`:

```json
{
  "version": 1,
  "windows": [
    "libcocos2d.dll",
    "libfmod.dll",
    "Resources/game-sheet.png",
    "plugins/example.dll"
  ],
  "android_builder": "standard",
  "android_plugins": {
    "lib/arm64-v8a/libexample.so": "<64 lowercase hexadecimal SHA-256 characters>"
  }
}
```

Replace each example with a required file from your compatible plugin package.
Use `legacy-cocos-x86` with the GD 1.81 x86 Cocos2d builder when installed.
That mode builds from the original APK and embeds
`storage/client-sources/android/libmuchocore_songs.so`. Set its expected hash
under `lib/x86/libmuchocore_songs.so` in the profile. The builder requires
Python 3, Java, and a persistent private directory for its signing key and tools.

The install worker uses the normal client pack generation path. A configured
profile with incomplete inputs fails client publication. The Windows ZIP includes
`START-MuchoCore.cmd`. It checks every listed file before starting the EXE.
On the download page, verified releases offer the complete Windows ZIP and the
signed Android APK. The profile describes compatible Windows plugins supplied by
the owner and the APK entries present in the output.

For a fresh 5v.pl installation through the web installer, configure the profile
and original inputs on the MuchoCore control server. The worker stages the
signed APK and Windows ZIP inside the new installation. Complete the owner
setup and apply the supplied website-root rewrite rules to use the downloads at
`/mc/clients`. The GD 1.81 Cocos2d build uses those root rules for the game API
and `/mc/legacy-songs.php` for the MuchoCore song catalog. Its Windows runtime
and APK inputs still need to match their respective supported builds.

To prepare downloads for an existing 5v.pl installation, run
`php bin/mucho-client-patch.php --stage-5v=/empty/local/folder` on the control
server with the same client profile and `MUCHO_ACCOUNT_URL` set to the HTTPS
site root. Merge the generated `mc/` files into the installed site's web root
over FTP, transferring `mc/storage/clients/manifest.json` last. This targets
the existing download page instead of the first-owner installer.
