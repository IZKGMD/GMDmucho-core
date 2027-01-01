#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
if ((EUID != 0)); then
    echo "Run this test as root to exercise the real mucho CLI entry point." >&2
    exit 1
fi

fixture="$(mktemp -d)"
trap 'rm -rf "$fixture"' EXIT
mkdir -p "$fixture"/{bin,stubs,.secrets}
cp "$ROOT/bin/mucho" "$fixture/bin/"
cp -a "$ROOT/bin/lib" "$fixture/bin/"
printf '1.1.2\n' > "$fixture/VERSION"
printf 'DOMAIN=gdps.example.com\n' > "$fixture/.env"
for secret in db_password db_root_password cloudsave_key; do
    printf 'fixture\n' > "$fixture/.secrets/$secret"
done

cat > "$fixture/stubs/docker" <<'EOF'
#!/usr/bin/env bash
set -eu
case "$1" in
    info) [[ "${SCENARIO:-}" != unavailable ]] ;;
    inspect)
        case "${SCENARIO:-}:$4" in
            degraded:db) echo 'running/unhealthy' ;;
            degraded:worker) echo 'exited' ;;
            *) echo 'running' ;;
        esac
        ;;
    compose)
        shift
        case "$1" in
            config) exit 0 ;;
            up) exit 42 ;;
            ps)
                if [[ "$*" == 'ps --all -q '* ]]; then
                    echo "$4"
                else
                    [[ "${SCENARIO:-}" != unavailable ]] || exit 42
                    echo 'db app worker caddy'
                fi
                ;;
            exec)
                case "$5" in
                    -r) printf '8.4.24' ;;
                    bin/php-runtime-security.php) echo 'PHP runtime is supported' ;;
                    bin/mucho-admin-readiness.php) echo 'MUCHO_ADMIN_STATE=ready' ;;
                    bin/migrate.php)
                        [[ "${6:-}" == status ]] || exit 43
                        if [[ "${SCENARIO:-}" == degraded ]]; then
                            echo '[PENDING] 001_initial'
                        else
                            echo '[APPLIED]  001_initial'
                        fi
                        ;;
                    *) exit 98 ;;
                esac
                ;;
            *) exit 97 ;;
        esac
        ;;
    *) exit 96 ;;
esac
EOF
cat > "$fixture/stubs/curl" <<'EOF'
#!/usr/bin/env bash
printf '1\n'
[[ "${SCENARIO:-}" != partial-health ]]
EOF
printf '#!/usr/bin/env bash\nexit 0\n' > "$fixture/stubs/getent"
chmod +x "$fixture"/stubs/*
export PATH="$fixture/stubs:$PATH"
unset TERM

mucho="$fixture/bin/mucho"
help="$("$mucho" --help)"
for heading in "Start here:" "Keep your server running:" "Maintenance:" "Developer and diagnostic commands:"; do
    grep -Fq "$heading" <<< "$help"
done
report="$("$mucho" doctor)"
grep -Fq 'database migrations up to date' <<< "$report"
grep -Fq 'No problems found.' <<< "$report"

if report="$(SCENARIO=degraded "$mucho" doctor)"; then
    echo 'Doctor passed with failed services and pending migrations.' >&2
    exit 1
fi
grep -Fq 'service db (running/unhealthy); check: sudo mucho logs db' <<< "$report"
grep -Fq 'service worker (exited); check: sudo mucho logs worker' <<< "$report"
grep -Fq 'pending database migrations. Run: sudo mucho migrate' <<< "$report"

if report="$(SCENARIO=partial-health "$mucho" doctor)"; then
    echo 'Doctor accepted a health response from a failed HTTP request.' >&2
    exit 1
fi
grep -Fq '✗ /health (local HTTPS origin)' <<< "$report"
grep -Fq '✗ /health (public HTTPS)' <<< "$report"

# A failed status command must still allow the operator to run Doctor.
report="$(printf '1\n\n8\n\n0\n' | SCENARIO=unavailable "$mucho" 2>&1)"
grep -Fq 'Action failed (exit 42)' <<< "$report"
grep -Fq 'Docker unavailable' <<< "$report"

# Restart failure must abort the action without aborting the menu.
report="$(printf '6\n\n1\n\n10\n\n0\n' | "$mucho" 2>&1)"
grep -Fq 'Action failed (exit 42)' <<< "$report"
grep -Fq 'https://gdps.example.com/admin/' <<< "$report"
grep -Fq 'https://gdps.example.com/dashboard/' <<< "$report"
grep -Fq 'sudo mucho admin recover' <<< "$report"

# A nested action failing or reaching EOF must return control to the caller.
report="$(printf '3\n2\n\n0\n0\n' | "$mucho" 2>&1)"
grep -Fq 'Action failed (exit 43)' <<< "$report"
printf '2\n' | "$mucho" >/dev/null

echo 'mucho-operator: OK'
