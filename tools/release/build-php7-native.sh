#!/usr/bin/env bash
# Build the PHP7 shared runtime, compiled original domains and native owner UI.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
OUTPUT="$ROOT/MuchoCore-PHP7-5v-native-preview.zip"
if [[ -n "${OUTPUT_PATH:-}" ]]; then
  OUTPUT="$OUTPUT_PATH"
fi
if [[ "$OUTPUT" != /* ]]; then
  OUTPUT="$ROOT/$OUTPUT"
fi

STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
for path in compat/php7/runtime.php compat/php7/download.php \
  compat/php7/upload.php compat/php7/auth.php compat/php7/news.php \
  compat/php7/schema.php compat/php7/users.php compat/php7/config.example.php \
  compat/php7/features.php compat/php7/features.sql \
  compat/php7/interactions.php compat/php7/cloudsave.php compat/php7/profile.php \
  compat/php7/admin.php compat/php7/admin-view.php compat/php7/bootstrap.php compat/php7/readiness.php \
  compat/php7/social.php compat/php7/levels.php public/php7-admin.php \
  public/assets/php7-admin-base.css public/assets/php7-admin-host.js public/assets/muchocore-icon.png \
  public/php7.php public/php7-setup.php docs/PHP7_NATIVE_PHASE1.md; do
  if [[ ! -f "$ROOT/$path" ]]; then
    echo "Missing PHP7-native source: $path" >&2
    exit 1
  fi
done

mkdir -p "$STAGE/mc/compat" "$STAGE/mc/public" \
  "$STAGE/mc/config" "$STAGE/mc/docs"
cp "$ROOT/VERSION" "$STAGE/mc/"
cp -a "$ROOT/compat/php7" "$STAGE/mc/compat/"
legacy_songs="$ROOT/patchers/android/legacy-custom-songs/server/shared/mc"
cp "$legacy_songs/legacy-songs.php" "$STAGE/mc/"
cp "$legacy_songs/compat/php7/legacy-songs-library.php" "$STAGE/mc/compat/php7/"
rm -rf "$STAGE/mc/compat/php7/core/tests"
cp "$ROOT/public/php7.php" "$ROOT/public/php7-setup.php" "$STAGE/mc/public/"
cp "$ROOT/public/php7-admin.php" "$STAGE/mc/public/"
mkdir -p "$STAGE/mc/public/assets" "$STAGE/mc/public/recovery"
cp "$ROOT/public/recovery/recovery.css" "$STAGE/mc/public/recovery/"
cp "$ROOT/public/assets/muchocore-icon.png" "$ROOT/public/assets/muchocore-favicon-v4.png" "$STAGE/mc/public/assets/"
# Original VPS admin CSS, scripts and GD assets are copied byte-for-byte.
mkdir -p "$STAGE/mc/public/admin/assets"
for asset in admin-ui-v2.css admin-i18n.css admin-i18n.js admin-simple.css admin-simple.js admin-polish.css product-admin.css admin-workspace.css admin-motion.css admin-motion.js admin-navigation.css admin-navigation.js admin-mobile.css admin-tour.css admin-tour.js mucho-console-v3.css admin-unified.css admin-light.css admin-alignment.css silk.css; do
  cp "$ROOT/public/admin/$asset" "$STAGE/mc/public/admin/"
done
cp -a "$ROOT/public/admin/assets/gd" "$STAGE/mc/public/admin/assets/"
cp "$ROOT/public/admin/assets/qrcode.min.js" "$STAGE/mc/public/admin/assets/"
cp "$ROOT/public/muchocore-theme.css" "$ROOT/public/muchocore-theme.js" "$STAGE/mc/public/"
for asset in creator-events.css demonlist.css product-ui.css product-ui.js php7-admin-base.css php7-admin-login.css php7-admin-product.js php7-admin-dashboard.js php7-admin-host.js php7-shared-patcher.js php7-passkeys.js admin-file-recovery.js mucho-design-system.css php7-universe.js; do
  cp "$ROOT/public/assets/$asset" "$STAGE/mc/public/assets/"
done
printf '%s\n' '<?php require __DIR__ . "/public/php7-admin.php";' > "$STAGE/mc/admin.php"
# Existing installations pin an immutable core snapshot. Ship the reviewed
# code-only update alongside the mirrors so the owner can advance that pointer.
"${PHP_BIN:-php}" "$ROOT/tools/release/build-php7-core-pack.php" "$STAGE/mc/config"
cp "$ROOT/docs/PHP7_NATIVE_PHASE1.md" "$STAGE/mc/docs/"
cp "$ROOT/docs/GD_2209_NATIVE_ENDPOINT_AUDIT.md" "$STAGE/mc/docs/"
cp "$ROOT/patchers/shared-hosting/README.md" \
   "$STAGE/mc/docs/5V_APACHE_ROUTES.md"

# Private compiled code and runtime data must never be served directly.
cat > "$STAGE/mc/.htaccess" <<'APACHE'
Options -Indexes
DirectoryIndex admin.php
RewriteEngine On
RewriteRule ^(?:config|compat|docs|storage|plugins)(?:/|$) - [F,L,NC]
RewriteRule ^public/php7-mode\.on$ - [F,L,NC]
RewriteRule ^(?:\.env|\.git)(?:/|$) - [F,L,NC]
RewriteRule ^admin/?$ public/php7-admin.php [QSA,L]
RewriteCond %{REQUEST_FILENAME} -f [OR]
RewriteCond %{REQUEST_FILENAME} -d
RewriteRule ^ - [L]
RewriteRule ^ public/php7.php [QSA,L]
APACHE

cat > "$STAGE/mc/public/.htaccess" <<'APACHE'
Options -Indexes
DirectoryIndex php7-admin.php
RewriteEngine On
RewriteRule ^php7-mode\.on$ - [F,L,NC]
RewriteCond %{REQUEST_FILENAME} -f [OR]
RewriteCond %{REQUEST_FILENAME} -d
RewriteRule ^ - [L]
RewriteRule ^ php7.php [QSA,L]
APACHE

cat > "$STAGE/mc/config/.htaccess" <<'APACHE'
Options -Indexes
Require all denied
APACHE
cat > "$STAGE/mc/compat/.htaccess" <<'APACHE'
Options -Indexes
Require all denied
APACHE

cat > "$STAGE/5V_ROOT_REWRITE_RULES.txt" <<'APACHE'
# Add BELOW an existing RewriteEngine On and BEFORE catch-all rules
# in the main public WEBSITE ROOT .htaccess. Do not overwrite other rules.
RewriteRule ^gd-content/ mc/public/php7.php [QSA,L,NC]
RewriteRule ^api/api/accounts/lostusername\.php$ mc/public/php7.php [QSA,L,NC]
RewriteRule ^(?:api|a)/(?:api/)?(?:profile|clans|muchocore)/ mc/public/php7.php [QSA,L,NC]
RewriteRule ^(?:a|database|accounts|api)/(?:accounts/)?[A-Za-z0-9_-]+\.php$ mc/public/php7.php [QSA,L,NC]
RewriteRule ^(?:getAccountURL|getCustomContentURL|checkIfServerOnline)\.php$ mc/public/php7.php [QSA,L,NC]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteRule ^(?:[A-Za-z][A-Za-z0-9_-]*GJ[A-Za-z0-9_-]*|accountManagement|getLevelRateInfo|getSaveData|lostpassword|lostusername|openedRegister|requestUserAccess|uploadFriendRequest20|admin(?:ClearReportedContent|CloseCase|CommentBan|CommentUnban|DeleteUserComments|FreezeAccount|GetAbuseInfo|GetAccountReview|GetReportQueue|GetReportedContent|GetUserHistory|MessageBan|MessageUnban|NameLock|NameUnlock|QueueMute|QueueUnmute|ThreadAction|TrendingBan|TrendingUnban|UnfreezeAccount|Upload(?:Ban|Unban)))\.php$ mc/public/php7.php [QSA,L,NC]
RewriteRule ^gd-content/news/news_version\.txt$ mc/public/php7.php [QSA,L,NC]
RewriteRule ^gd-content/news/news\.dat$ mc/public/php7.php [QSA,L,NC]
RewriteRule ^news/news_version\.txt$ mc/public/php7.php [QSA,L,NC]
RewriteRule ^news/news\.dat$ mc/public/php7.php [QSA,L,NC]
RewriteRule ^(?:gd-content/)?news/mcnews_[a-f0-9]{64}\.jpg$ mc/public/php7.php [QSA,L,NC]
RewriteRule ^news/image\.php$ mc/public/php7.php [QSA,L,NC]
APACHE

cat > "$STAGE/START_HERE_SHARED.txt" <<'README'
MUCHOCORE SHARED — PHP 7.0+ / 5v.pl
===================================

This archive runs entirely on shared hosting without a VPS or Composer.
It includes the original core services compiled for PHP 7.0 and an English
administration interface. Coverage and acceptance status:
mc/docs/PHP7_NATIVE_PHASE1.md.

NEW INSTALLATION
----------------
1. Upload mc/ through FileZilla or your hosting file manager.
2. Copy mc/compat/php7/config.example.php to mc/config/php7-local.php.
   Enter the connection details for your EMPTY MySQL database. Keep this file
   private; it contains the database password.
3. Open https://YOUR-DOMAIN/mc/admin.php. Confirm the configured database
   password, choose the owner username/email/password and enter the HTTPS
   server origin without /mc. The feature checkbox enables game accounts,
   registration, writes, saves and social operations. The first player never
   automatically receives administrator access.
4. Add 5V_ROOT_REWRITE_RULES.txt below RewriteEngine On and before catch-all
   rules in the DOMAIN ROOT .htaccess. Preserve existing rules.
5. Open Server and complete the core migration. Check health, then test the
   actual game: registration/login, level upload/download, comments, friends
   and Cloud Save.

UPDATE AN EXISTING NATIVE INSTALLATION
-------------------------------------
1. Back up the current mc/ directory and database.
2. Upload the archive's mc/ files over the existing installation. Preserve
   config/php7-local.php, config/php7-news.json, public/php7-mode.on, private
   keys, backups and all existing data. This archive contains no live secrets.
3. Sign in with the existing owner account. If no owner was established yet,
   confirm the configured database password and your existing game account.
4. Use Update database if offered. The native schema upgrade preserves
   accounts, levels and saves. Do not rerun first-time setup on existing data.
5. Open Server, select Install uploaded build and wait for verification and
   installation. Use Complete migration if offered. Copying PHP files alone
   does not change an installation's pinned core snapshot.
6. Check the domain and feature switches in Settings and verify game routes.

EMERGENCY ADMINISTRATOR RECOVERY
--------------------------------
If recovery email is unavailable, open
https://YOUR-DOMAIN/mc/admin.php?emergency_recovery=1 .
Using your hosting provider's FTP file manager, read the SECOND LINE of
mc/config/php7-emergency-code.php (96 hex characters). The first line of
this private file rejects direct HTTP access. Never publish this secret.
Enter the code and a new owner password in the emergency form.
The existing owner is recovered; game data and other users are preserved.
Lost 2FA, passkeys, recovery codes and previous admin sessions are revoked.
The private emergency code rotates after every successful recovery.
Re-enable 2FA and save new recovery codes after signing in.
Always preserve this private file in backups, but NEVER distribute it with
a release archive or place it in the website root.

SHARED FEATURES
---------------
* Original Styled and Plain admin, ratings, moderation, native administrator
  identities, roles, audit, private SQL backups and restore verification.
* Accounts, profiles, character settings, levels, search, scores, comments,
  votes, social privacy, friends, blocks, messages and local Cloud Save.
* Original application modules, clans, collections, quests, threads, following,
  plugin diagnostics, Control v4, security and monitoring pages.
* News Board with drafts, pinned posts, images and YouTube previews.
* Authenticator/recovery codes and device passkeys. Passkey enrollment/revocation
  requires the current password and enabled 2FA. Private keys stay on the device.
* Resumable EXE/APK patcher with PHP-only JAR/v1 and APK-v2 signing, without
  Java, shell commands or an external patching server.
* Bounded local queue work, optional signed HTTPS webhooks, resumable search
  rebuilding and CLI cron with verified daily backups.
* Cvolton account/profile/level/score preview and import with a verified target
  backup. Other detected datasets are reported explicitly.

HOST CONFIGURATION AND ACCEPTANCE
---------------------------------
For 8 MiB levels/saves, use post_max_size >= 26M and memory_limit >= 128M.
The hosting provider's HTTP and storage limits also apply. OpenSSL and
mbstring are required for passkeys; HTTPS cURL is required for webhooks.
Configure the cron command shown on Server in the provider's scheduler if
unattended work is wanted. The ZIP does not create a provider cron job.

Preserve config/php7-apk-signer.json to sign future APK updates with the same
installation identity. This private key is generated on the host and is not
included in the archive or SQL backups.

PHP 7.0 is obsolete. Automated protocol/database/signature tests do not certify
real-device game operation or provider download behavior. Third-party plugins
need their own runtime compatibility review. See the coverage document for
current limits. Keep the original game files and test patched output separately.

README

# Bundle the local one-click installer and FTP-verified emergency owner recovery.
# The GUI EXE is self-contained; source launchers use Python 3.10+ on the operator's PC.
for item in INSTALL_5V.py RECOVER_ADMIN_5V.py mucho5v.py \
  PUBLISH_CLIENTS_5V.py muchoclients5v.py GUI_SETUP_5V.py \
  RECOVERY_HANDLER.php.tpl DATABASE_CHECK.php.tpl START_INSTALL_WINDOWS.cmd START_INSTALL_ADVANCED_WINDOWS.cmd START_GUI_WINDOWS.cmd START_RECOVERY_WINDOWS.cmd \
  START_INSTALL_LINUX.sh START_RECOVERY_LINUX.sh \
  START_CLIENTS_WINDOWS.cmd START_CLIENTS_LINUX.sh README_RU.txt; do
  test -f "$ROOT/tools/release/5v-installer/$item" || {
    echo "Missing 5v.pl easy-installer source: $item" >&2
    exit 1
  }
  cp "$ROOT/tools/release/5v-installer/$item" "$STAGE/$item"
done
# Use the same reviewed SHA-pinned Windows patcher as the PHP8/CI pipeline.
# Never include the copyrighted original game executable or Android package.
cp "$ROOT/tools/client/client-patch.py" "$STAGE/gd_windows_patcher.py"

# The web installer sends only the native PHP7 tenant and two root instructions.
# Local .py/.cmd launchers belong to the downloadable archive, never the
# publicly served FTP web root. Both modes retain the same safety checks.
case "${MUCHO_5V_WEB_DEPLOY:-0}" in
  0|1) ;;
  *) echo "Invalid MUCHO_5V_WEB_DEPLOY profile" >&2; exit 1 ;;
esac

# Prohibit secrets in distributed ZIP; installer-generated keys/configs
# are never copied into this stage.
mkdir -p "$(dirname "$OUTPUT")"
rm -f "$OUTPUT"
if [[ "${MUCHO_5V_WEB_DEPLOY:-0}" == "1" ]]; then
  (cd "$STAGE" && zip -qr "$OUTPUT" mc "5V_ROOT_REWRITE_RULES.txt" "START_HERE_SHARED.txt")
else
(cd "$STAGE" && zip -qr "$OUTPUT" mc \
 "5V_ROOT_REWRITE_RULES.txt" "START_HERE_SHARED.txt" \
 INSTALL_5V.py RECOVER_ADMIN_5V.py mucho5v.py RECOVERY_HANDLER.php.tpl DATABASE_CHECK.php.tpl \
 PUBLISH_CLIENTS_5V.py muchoclients5v.py gd_windows_patcher.py GUI_SETUP_5V.py \
 START_INSTALL_WINDOWS.cmd START_INSTALL_ADVANCED_WINDOWS.cmd START_GUI_WINDOWS.cmd START_RECOVERY_WINDOWS.cmd \
 START_INSTALL_LINUX.sh START_RECOVERY_LINUX.sh \
 START_CLIENTS_WINDOWS.cmd START_CLIENTS_LINUX.sh README_RU.txt)

fi

unzip -t "$OUTPUT" >/dev/null
LIST="$STAGE/zip-list.txt"
unzip -Z1 "$OUTPUT" > "$LIST"
for item in mc/admin.php mc/public/php7-admin.php mc/public/assets/php7-admin-base.css mc/public/assets/php7-admin-host.js \
  mc/public/php7.php mc/public/php7-setup.php \
  mc/compat/php7/users.php mc/compat/php7/runtime.php \
  mc/compat/php7/admin-file-recovery.php mc/compat/php7/admin-file-recovery-page.php \
  mc/public/assets/admin-file-recovery.js \
  mc/compat/php7/news.php mc/compat/php7/schema.php \
  mc/compat/php7/features.sql mc/compat/php7/interactions.php \
  mc/compat/php7/cloudsave.php mc/compat/php7/profile.php mc/compat/php7/readiness.php \
  mc/VERSION mc/.htaccess mc/public/.htaccess \
  5V_ROOT_REWRITE_RULES.txt START_HERE_SHARED.txt \
  INSTALL_5V.py RECOVER_ADMIN_5V.py mucho5v.py RECOVERY_HANDLER.php.tpl DATABASE_CHECK.php.tpl \
  PUBLISH_CLIENTS_5V.py muchoclients5v.py gd_windows_patcher.py GUI_SETUP_5V.py \
  START_INSTALL_WINDOWS.cmd START_INSTALL_ADVANCED_WINDOWS.cmd START_GUI_WINDOWS.cmd START_RECOVERY_WINDOWS.cmd \
  START_INSTALL_LINUX.sh START_RECOVERY_LINUX.sh \
  START_CLIENTS_WINDOWS.cmd START_CLIENTS_LINUX.sh README_RU.txt; do
  if [[ "${MUCHO_5V_WEB_DEPLOY:-0}" == "1" ]]; then
    case "$item" in
      mc/*|5V_ROOT_REWRITE_RULES.txt|START_HERE_SHARED.txt) ;;
      *) continue ;;
    esac
  fi
  grep -Fxq "$item" "$LIST" || {
    echo "Package incomplete: $item" >&2
    exit 1
  }
done
for forbidden in mc/config/php7-local.php mc/config/php7-news.json \
  mc/config/php7-setup-key.txt mc/config/php7-emergency-code.php mc/public/php7-mode.on \
  mc/vendor/autoload.php mc/src/Core/Application.php; do
  if grep -Fxq "$forbidden" "$LIST"; then
    echo "Forbidden private or PHP8-only package file: $forbidden" >&2
    exit 1
  fi
done
# Only reviewed patcher code belongs in the ZIP. Do not include EXE/APK binaries.
if [[ "${MUCHO_5V_WEB_DEPLOY:-0}" != "1" ]]; then
  if ! diff -q "$ROOT/tools/client/client-patch.py" <(unzip -p "$OUTPUT" gd_windows_patcher.py) >/dev/null; then
    echo "The bundled Windows patcher differs from the reviewed source." >&2
    exit 1
  fi
fi
if unzip -Z1 "$OUTPUT" | grep -Ei '\.(exe|apk)$' >/dev/null; then
  echo "Do not distribute proprietary Geometry Dash client binaries." >&2
  exit 1
fi
echo "MUCHOCORE_5V_CLIENT_PUBLISHER_BUNDLE_OK"
echo "PHP7_NATIVE_5V_ZIP_OK"
echo "OUTPUT=$OUTPUT"
