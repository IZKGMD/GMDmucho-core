#!/usr/bin/env bash

require_root() {
    [[ $EUID -eq 0 ]] || {
        echo "Run: sudo mucho" >&2
        exit 1
    }
}

env_get() {
    local key="$1"
    [[ -f "$ENV_FILE" ]] || return 0
    sed -n "s/^${key}=//p" "$ENV_FILE" | head -n1 | sed -E 's/^"(.*)"$/\1/'
}

env_set() {
    local key="$1"
    local value="$2"
    local tmp
    tmp="$(mktemp)"
    awk -v key="$key" -v value="$value" '
        BEGIN { found=0 }
        $0 ~ ("^" key "=") {
            print key "=" value
            found=1
            next
        }
        { print }
        END {
            if (!found) print key "=" value
        }
    ' "$ENV_FILE" > "$tmp"
    chmod 600 "$tmp"
    mv "$tmp" "$ENV_FILE"
}

validate_domain() {
    [[ "$1" =~ ^[A-Za-z0-9.-]+$ ]]
}

compose() {
    cd "$ROOT"

    local tunnel_token=""
    local transport_mode
    transport_mode="$(env_get MUCHO_TRANSPORT_MODE)"
    if [[ "$transport_mode" == "tunnel" ]]; then
        if [[ -s "$SECRETS/tunnel_token" ]]; then
            tunnel_token="$(cat "$SECRETS/tunnel_token")"
        elif [[ -n "$(env_get MUCHO_TUNNEL_TOKEN)" ]]; then
            tunnel_token="$(env_get MUCHO_TUNNEL_TOKEN)"
        fi
        [[ -n "$tunnel_token" ]] || {
            echo "[MuchoCore] ERROR: Tunnel mode is enabled but the runtime token is missing." >&2
            return 1
        }
        MUCHO_TUNNEL_TOKEN="$tunnel_token" docker compose -f docker-compose.yml -f docker-compose.tunnel.yml "$@"
    else
        docker compose "$@"
    fi
}

compose_test() {
    cd "$ROOT"

    local tunnel_token=""
    if [[ -s "$SECRETS/tunnel_token" ]]; then
        tunnel_token="$(cat "$SECRETS/tunnel_token")"
    elif [[ -n "$(env_get MUCHO_TUNNEL_TOKEN)" ]]; then
        tunnel_token="$(env_get MUCHO_TUNNEL_TOKEN)"
    fi

    if [[ -n "$tunnel_token" ]]; then
        MUCHO_TUNNEL_TOKEN="$tunnel_token" docker compose -f docker-compose.yml -f docker-compose.tunnel.yml -f docker-compose.test.yml "$@"
    else
        docker compose -f docker-compose.yml -f docker-compose.test.yml "$@"
    fi
}

ensure_test_stack_secrets() {
    install -d -m 700 "$SECRETS"

    [[ -s "$SECRETS/testgdps_db_password" ]] || openssl rand -hex 24 > "$SECRETS/testgdps_db_password"
    [[ -s "$SECRETS/testgdps_db_root_password" ]] || openssl rand -hex 32 > "$SECRETS/testgdps_db_root_password"
    [[ -s "$SECRETS/testgdps_admin_password" ]] || openssl rand -base64 24 > "$SECRETS/testgdps_admin_password"
    chmod 600 "$SECRETS"/testgdps_*

    for secret in "$SECRETS/testgdps_db_password" "$SECRETS/testgdps_db_root_password" "$SECRETS/testgdps_admin_password"; do
        [[ -s "$secret" ]] || {
            echo "[MuchoCore] ERROR: test-stack secret is missing: $secret" >&2
            return 1
        }
    done
}


caddy_address_for() {
    local host="$1"
    local root_host="$host"
    root_host="${root_host#http://}"
    root_host="${root_host#https://}"
    root_host="${root_host%%/*}"
    [[ "$root_host" == www.* ]] && root_host="${root_host#www.}"
    printf '"http://%s http://www.%s https://%s https://www.%s"'         "$root_host" "$root_host" "$root_host" "$root_host"
}

restart_services() {
    cd "$ROOT"
    compose up -d --remove-orphans >/dev/null
}

show_status() {
    cd "$ROOT"
    local domain php_version
    domain="$(env_get DOMAIN)"
    echo
    echo "MuchoCore status"
    echo "----------------"
    echo "Version: $(tr -d '[:space:]' < "$ROOT/VERSION" 2>/dev/null || echo unknown)"
    echo "Domain:  ${domain:-not configured}"
    if validate_domain "$domain"; then
        echo "Admin:   https://$domain/admin/"
        echo "Players: https://$domain/dashboard/"
    fi
    php_version="$(compose exec -T app php -r 'echo PHP_VERSION;' 2>/dev/null || echo unknown)"
    echo "PHP:     $php_version"
    echo
    compose ps
}

patch_clients() {
    cd "$ROOT"
    echo "[MuchoCore] Rebuilding patched Windows and Android clients..."
    if compose exec -T app php bin/mucho-client-patch.php; then
        echo "[MuchoCore] Patched clients published."
    else
        echo "[MuchoCore] ERROR: client patching failed." >&2
        return 1
    fi
}

show_logs_cli() {
    cd "$ROOT"
    local follow=0
    if [[ "${1:-}" == "--follow" || "${1:-}" == "-f" ]]; then
        follow=1
        shift
    fi
    if ((follow)); then
        compose logs -f --tail=120 "$@"
    else
        compose logs --tail=120 "$@"
    fi
}

restart_cli() {
    cd "$ROOT"
    compose up -d --remove-orphans
    compose ps
}

repair_cli() {
    cd "$ROOT"
    echo "[MuchoCore] Repairing production services..."
    compose up -d --remove-orphans
    compose exec -T app php bin/migrate.php migrate
    compose exec -T app php bin/mucho-healthcheck.php
    doctor
}

backup_cli() {
    cd "$ROOT"
    compose exec -T app bash /var/www/mucho-core/bin/mucho-db-backup.sh
}

migrate_cli() {
    cd "$ROOT"
    compose exec -T app php bin/migrate.php migrate
}

migration_cli() {
    cd "$ROOT"
    compose exec app php bin/mucho-migrate.php "$@"
}

test_stack_cli() {
    require_root
    ensure_test_stack_secrets
    compose_test "$@"
}
