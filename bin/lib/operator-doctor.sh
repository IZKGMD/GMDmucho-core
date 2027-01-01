#!/usr/bin/env bash

doctor() {
    cd "$ROOT"
    local ok=0
    echo
    echo "MuchoCore Doctor"
    echo "----------------"
    [[ -f "$ENV_FILE" ]] && echo "✓ .env" || { echo "✗ .env"; ok=1; }
    [[ -s "$SECRETS/db_password" ]] && echo "✓ database secret" || { echo "✗ database secret"; ok=1; }
    [[ -s "$SECRETS/db_root_password" ]] && echo "✓ database root secret" || { echo "✗ database root secret"; ok=1; }
    [[ -s "$SECRETS/cloudsave_key" ]] && echo "✓ Cloud Save secret" || { echo "✗ Cloud Save secret"; ok=1; }
    if ! docker info >/dev/null 2>&1; then
        echo "✗ Docker unavailable. Check: sudo systemctl status docker"
        return 1
    fi
    echo "✓ Docker"
    if ! compose config -q >/dev/null 2>&1; then
        echo "✗ Compose configuration unavailable. Check Docker Compose and the installation's .env."
        return 1
    fi
    echo "✓ Compose"

    local service container_id state
    local services=(db app worker caddy)
    local tunnel_mode=0
    local transport_mode
    transport_mode="$(env_get MUCHO_TRANSPORT_MODE)"
    if [[ "$transport_mode" == "tunnel" || ( -z "$transport_mode" && ( -s "$SECRETS/tunnel_token" || -n "$(env_get MUCHO_TUNNEL_TOKEN)" ) ) ]]; then
        tunnel_mode=1
        services+=(cloudflared)
    fi

    for service in "${services[@]}"; do
        container_id="$(compose ps --all -q "$service" 2>/dev/null || true)"
        if [[ -z "$container_id" ]]; then
            echo "✗ service $service (missing)"
            ok=1
            continue
        fi
        state="$(docker inspect -f '{{.State.Status}}{{if .State.Health}}/{{.State.Health.Status}}{{end}}' "$container_id" 2>/dev/null || true)"
        case "$state" in
            running|running/healthy) echo "✓ service $service" ;;
            *)
                echo "✗ service $service (${state:-unknown}); check: sudo mucho logs $service"
                ok=1
                ;;
        esac
    done

    # The application firewall cannot patch vulnerabilities inside PHP itself.
    # Check BOTH PHP runtimes (web app and background worker) against the
    # 2026-10-21 official fixed-release baseline.
    local runtime_check
    for service in app worker; do
        if runtime_check="$(compose exec -T "$service" php bin/php-runtime-security.php 2>&1)"; then
            echo "✓ $service runtime: $runtime_check"
        else
            echo "✗ $service runtime: $runtime_check"
            echo "  Rebuild patched images: docker compose build --pull app worker"
            ok=1
        fi
    done

    local domain health public_health admin_state migration_status
    domain="$(env_get DOMAIN)"
    if [[ -z "$domain" ]] || ! validate_domain "$domain"; then
        echo "✗ Domain missing or invalid; run: sudo mucho config"
        ok=1
    elif [[ "$tunnel_mode" == 1 ]]; then
        if health="$(curl -4fsS --connect-timeout 3 --max-time 5 http://127.0.0.1/health 2>/dev/null)" &&
            [[ "$health" == "1" ]]; then
            echo "✓ /health (local tunnel origin)"
        else
            echo "✗ /health (local tunnel origin): inspect Caddy and app containers"
            ok=1
        fi
    else
        if health="$(curl -4kfsS --connect-timeout 3 --max-time 5 \
            --resolve "$domain:443:127.0.0.1" "https://$domain/health" 2>/dev/null)" &&
            [[ "$health" == "1" ]]; then
            echo "✓ /health (local HTTPS origin, TLS bypassed for loopback check)"
        else
            echo "✗ /health (local HTTPS origin): inspect Caddy, PHP-FPM and MariaDB"
            ok=1
        fi
    fi

    # Never use -k for the public HTTPS check: an invalid certificate breaks
    # browsers and some game clients even when the origin itself responds.
    if [[ -n "$domain" ]] && validate_domain "$domain"; then
        if public_health="$(curl -4fsS --connect-timeout 5 --max-time 8 "https://$domain/health" 2>/dev/null)" &&
            [[ "$public_health" == "1" ]]; then
            echo "✓ /health (public HTTPS, TLS verified)"
        else
            echo "✗ /health (public HTTPS): server is not ready for players"
            if ! getent ahostsv4 "$domain" >/dev/null 2>&1; then
                echo "  DNS: public IPv4 record cannot be resolved from this VPS"
                echo "  Check the domain A record and authoritative nameservers."
            else
                echo "  DNS resolves. Check TCP 443, TLS certificate, reverse proxy and domain routing."
                if [[ "$tunnel_mode" == 1 ]]; then
                    echo "  Tunnel mode: check cloudflared service and tunnel hostname routing."
                fi
            fi
            ok=1
        fi
    fi

    if migration_status="$(compose exec -T app php bin/migrate.php status 2>/dev/null)"; then
        if grep -q '^\[PENDING\]' <<< "$migration_status"; then
            echo "✗ pending database migrations. Run: sudo mucho migrate"
            ok=1
        else
            echo "✓ database migrations up to date"
        fi
    else
        echo "✗ database migrations unavailable; check MariaDB/app logs"
        ok=1
    fi

    if admin_state="$(compose exec -T app php bin/mucho-admin-readiness.php 2>/dev/null)"; then
        case "$admin_state" in
            *MUCHO_ADMIN_STATE=ready*)
                echo "✓ active administrator owner"
                ;;
            *MUCHO_ADMIN_STATE=pending*)
                echo "✗ administrator not registered yet"
                echo "  In a private VPS terminal, run: sudo mucho admin"
                ok=1
                ;;
            *MUCHO_ADMIN_STATE=sealed_no_owner*)
                echo "✗ previous administrator was removed; enrollment is permanently sealed"
                echo "  Use a verified recovery method or explicit server-console reset."
                ok=1
                ;;
            *MUCHO_ADMIN_STATE=owner_missing*)
                echo "✗ no active owner; recover administrator access from the server console"
                ok=1
                ;;
            *)
                echo "✗ unknown administrator setup state"
                ok=1
                ;;
        esac
    else
        echo "✗ cannot inspect administrator state (application/database unavailable)"
        ok=1
    fi

    echo
    if [[ "$ok" == 0 ]]; then
        echo "No problems found."
    else
        echo "Some checks failed. See the lines above."
    fi
    return "$ok"
}
