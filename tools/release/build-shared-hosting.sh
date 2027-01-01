#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
VERSION="${VERSION:-$(tr -d '[:space:]' < "$ROOT/VERSION")}"
OUTPUT="${OUTPUT:-$ROOT/MuchoCore-v${VERSION}-shared-hosting.zip}"
if [[ "$OUTPUT" != /* ]]; then
  OUTPUT="$ROOT/${OUTPUT#./}"
fi
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] ||
  { echo "Invalid VERSION: $VERSION" >&2; exit 1; }

required=(
  ".htaccess"
  "public"
  "src"
  "database"
  "config"
  "vendor"
  "composer.json"
  "composer.lock"
  "VERSION"
  "docs/SHARED_START_HERE.md"
  "config/cloudsave.key.example"
  "config/mucho_v71.php"
  "docs/SHARED_HOSTING.md"
  "docs/CLIENT_SETUP.md"
  "public/install.php"
  "public/php7.php"
  "compat/php7/runtime.php"
  "compat/php7/download.php"
  "compat/php7/auth.php"
  "compat/php7/upload.php"
  "compat/php7/schema.php"
  "compat/php7/news.php"
  "compat/php7/users.php"
  "compat/php7/news.example.json"
  "public/php7-setup.php"
  "compat/php7/config.example.php"
  "docs/PHP7_NATIVE_PHASE1.md"
  "docs/SHARED_INSTALL_RU.txt"
)

for path in "${required[@]}"; do
  [[ -e "$ROOT/$path" ]] || {
    echo "Missing shared-hosting package input: $path" >&2
    exit 1
  }
done

mkdir -p "$STAGE/muchocore/config"

cp -a "$ROOT/.htaccess" "$STAGE/muchocore/"
cp -a "$ROOT/public" "$STAGE/muchocore/"
cp -a "$ROOT/compat" "$STAGE/muchocore/"
cp -a "$ROOT/src" "$STAGE/muchocore/"
cp -a "$ROOT/database" "$STAGE/muchocore/"
# Ship only the two source configuration templates, never installation state.
for config_file in cloudsave.key.example mucho_v71.php; do
  [[ -f "$ROOT/config/$config_file" && ! -L "$ROOT/config/$config_file" ]] ||
    { echo "Invalid shared-hosting template: $config_file" >&2; exit 1; }
  cp -a "$ROOT/config/$config_file" "$STAGE/muchocore/config/"
done
cp -a "$ROOT/vendor" "$STAGE/muchocore/"
cp -a "$ROOT/composer.json" "$ROOT/composer.lock" "$ROOT/VERSION" "$STAGE/muchocore/"
cp -a "$ROOT/docs/SHARED_START_HERE.md" "$STAGE/muchocore/START_HERE.md"
cat > "$STAGE/muchocore/README.md" <<'GUIDE'
# MuchoCore shared hosting

Read [START_HERE.md](START_HERE.md) before uploading this package.
Russian instructions: [docs/SHARED_INSTALL_RU.txt](docs/SHARED_INSTALL_RU.txt).
GUIDE
mkdir -p "$STAGE/muchocore/docs"
cp -a "$ROOT/docs/SHARED_HOSTING.md" "$ROOT/docs/CLIENT_SETUP.md" "$ROOT/docs/PHP7_NATIVE_PHASE1.md" "$ROOT/docs/SHARED_INSTALL_RU.txt" "$STAGE/muchocore/docs/"


# The shared-hosting runtime must not receive the MuchoGDPS control-plane
# installer/deployment UI. Those routes belong only to muchogdps.space.
rm -rf "$STAGE/muchocore/public/install" "$STAGE/muchocore/public/deploy"
rm -f "$STAGE/muchocore/public/deploy.php" "$STAGE/muchocore/public/index.html"

rm -rf "$STAGE/muchocore/storage" "$STAGE/muchocore/.secrets" "$STAGE/muchocore/.git"

ARCHIVE="$STAGE/shared-hosting.zip"
(
  cd "$STAGE"
  zip -qr "$ARCHIVE" muchocore
)

unzip -t "$ARCHIVE" >/dev/null

# Do not pipe unzip directly into grep under pipefail: grep -q exits as soon
# as it finds a match, which sends SIGPIPE (141) to unzip and can falsely make
# an otherwise valid archive look like a failed build.
ZIP_LIST="$STAGE/zip-list.txt"
unzip -Z1 "$ARCHIVE" > "$ZIP_LIST"

grep -Fxq 'muchocore/public/php7.php' "$ZIP_LIST"
grep -Fxq 'muchocore/compat/php7/runtime.php' "$ZIP_LIST"
grep -Fxq 'muchocore/compat/php7/download.php' "$ZIP_LIST"
grep -Fxq 'muchocore/compat/php7/auth.php' "$ZIP_LIST"
grep -Fxq 'muchocore/compat/php7/upload.php' "$ZIP_LIST"
grep -Fxq 'muchocore/compat/php7/schema.php' "$ZIP_LIST"
grep -Fxq 'muchocore/compat/php7/news.php' "$ZIP_LIST"
grep -Fxq 'muchocore/compat/php7/users.php' "$ZIP_LIST"
grep -Fxq 'muchocore/compat/php7/news.example.json' "$ZIP_LIST"
grep -Fxq 'muchocore/public/php7-setup.php' "$ZIP_LIST"
grep -Fxq 'muchocore/compat/php7/config.example.php' "$ZIP_LIST"
grep -Fxq 'muchocore/docs/PHP7_NATIVE_PHASE1.md' "$ZIP_LIST"
grep -Fxq 'muchocore/public/install.php' "$ZIP_LIST"
grep -Fxq 'muchocore/public/shared-install.php' "$ZIP_LIST"
grep -Fxq 'muchocore/public/ftp-install.php' "$ZIP_LIST"
grep -Fxq 'muchocore/vendor/autoload.php' "$ZIP_LIST"
grep -Fxq 'muchocore/docs/SHARED_HOSTING.md' "$ZIP_LIST"
grep -Fxq 'muchocore/docs/SHARED_INSTALL_RU.txt' "$ZIP_LIST"
grep -Fxq 'muchocore/START_HERE.md' "$ZIP_LIST"
grep -Fxq 'muchocore/README.md' "$ZIP_LIST"
grep -Fxq 'muchocore/config/cloudsave.key.example' "$ZIP_LIST"
grep -Fxq 'muchocore/config/mucho_v71.php' "$ZIP_LIST"

if grep -E '^muchocore/config/.+' "$ZIP_LIST" | grep -Ev '^muchocore/config/(cloudsave\.key\.example|mucho_v71\.php)$' >/dev/null; then
  echo "Unexpected configuration file in shared-hosting archive" >&2
  exit 1
fi
if grep -Eq '(^|/)\.env($|\.)|(^|/)(\.secrets|storage)/|(^|/)config/cloudsave\.key$|(^|/)\.git/|^muchocore/public/php7-mode\.on$' "$ZIP_LIST"; then
  echo "Unexpected runtime or private file in shared-hosting archive" >&2
  exit 1
fi

# Publish only after all archive checks pass.
mkdir -p "$(dirname "$OUTPUT")"
mv -f "$ARCHIVE" "$OUTPUT"
echo "SHARED_HOSTING_ARCHIVE_OK"
echo "OUTPUT=$OUTPUT"
