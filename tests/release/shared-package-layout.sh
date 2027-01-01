#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
fixture="$(mktemp -d)"
trap 'rm -rf "$fixture"' EXIT

# This is a package-layout fixture only, not a PHP installer or database test.
mkdir -p "$fixture"/{tools/release,public/install,public/deploy,compat/php7,src,database,config,vendor,docs}
cp "$ROOT/tools/release/build-shared-hosting.sh" "$fixture/tools/release/"
cp "$ROOT/docs/SHARED_START_HERE.md" "$fixture/docs/"
printf '1.2.3\n' > "$fixture/VERSION"
for path in \
    .htaccess composer.json composer.lock \
    public/install.php public/shared-install.php public/ftp-install.php \
    public/php7.php public/php7-setup.php \
    compat/php7/runtime.php compat/php7/download.php compat/php7/auth.php \
    compat/php7/upload.php compat/php7/schema.php compat/php7/news.php \
    compat/php7/users.php compat/php7/news.example.json compat/php7/config.example.php \
    vendor/autoload.php docs/SHARED_HOSTING.md docs/CLIENT_SETUP.md \
    docs/PHP7_NATIVE_PHASE1.md docs/SHARED_INSTALL_RU.txt \
    config/cloudsave.key.example config/mucho_v71.php; do
    printf 'fixture\n' > "$fixture/$path"
done

# Deliberately plant fake local runtime state in the source config directory.
# The built archive must contain only the shipped config templates.
for path in cloudsave.key protect-audit.key php7-local.php php7-setup-key.txt \
    php7-installed.lock php7-news.json unrelated-local-config.php; do
    printf 'private test data\n' > "$fixture/config/$path"
done
mkdir -p "$fixture/config/local-state"
printf 'private test data\n' > "$fixture/config/local-state/keep.txt"

OUTPUT="$fixture/shared.zip" bash "$fixture/tools/release/build-shared-hosting.sh"
unzip -Z1 "$fixture/shared.zip" > "$fixture/list"
cmp "$fixture/docs/SHARED_START_HERE.md" <(unzip -p "$fixture/shared.zip" muchocore/START_HERE.md)
unzip -p "$fixture/shared.zip" muchocore/README.md > "$fixture/readme"
grep -Fq 'START_HERE.md' "$fixture/readme"
grep -Fxq 'muchocore/config/cloudsave.key.example' "$fixture/list"
grep -Fxq 'muchocore/config/mucho_v71.php' "$fixture/list"
[[ "$(grep -c '^muchocore/config/.' "$fixture/list")" == 2 ]]
if grep -Eq '^muchocore/(public/(deploy|install)/|bin/|tools/|tests/)' "$fixture/list"; then
    echo 'Developer-only files were included in the shared package.' >&2
    exit 1
fi
# Verify the original local state was not modified.
grep -Fxq 'private test data' "$fixture/config/protect-audit.key"
grep -Fxq 'private test data' "$fixture/config/local-state/keep.txt"

# A runtime marker in a source checkout must fail packaging without publishing.
touch "$fixture/public/php7-mode.on"
if OUTPUT="$fixture/invalid.zip" bash "$fixture/tools/release/build-shared-hosting.sh"; then
    echo 'Builder accepted a runtime installation marker.' >&2
    exit 1
fi
[[ ! -e "$fixture/invalid.zip" ]]

echo 'SHARED_PACKAGE_LAYOUT_OK'
