#!/usr/bin/env bash

show_settings() {
    echo
    echo "MuchoCore configuration"
    echo "-----------------------"
    printf '%-24s %s\n' "Domain" "$(env_get DOMAIN)"
    printf '%-24s %s\n' "Transport" "$(env_get MUCHO_TRANSPORT_MODE)"
    printf '%-24s %s\n' "Database name" "$(env_get DB_NAME)"
    printf '%-24s %s\n' "Database user" "$(env_get DB_USER)"
    printf '%-24s %s\n' "GD profile" "$(env_get MUCHO_GD_VERSIONS)"
    printf '%-24s %s\n' "YouTube import" "$(env_get MUCHO_ENABLE_YOUTUBE_IMPORT)"
    printf '%-24s %s\n' "Auto update" "$(env_get MUCHO_AUTO_UPDATE)"
    if [[ -f "$ROOT/storage/control/music-moderation-required.flag" ]]; then
        echo "Music moderation       1"
    else
        echo "Music moderation       0"
    fi
    echo
}

set_domain() {
    local domain
    read -r -p "New GDPS domain: " domain
    validate_domain "$domain" || {
        echo "Invalid domain." >&2
        return 1
    }
    env_set DOMAIN "$domain"
    env_set MUCHO_ACCOUNT_URL "https://$domain"
    if [[ "$(env_get MUCHO_TRANSPORT_MODE)" == "tunnel" ]]; then
        env_set CADDY_ADDRESS '":80"'
    else
        env_set CADDY_ADDRESS "$(caddy_address_for "$domain")"
    fi
    restart_services
    patch_clients || echo "[MuchoCore] WARNING: automatic client repatching failed. Run: sudo mucho client-patch"
    echo "Domain updated to https://$domain"
}

set_gd_profile() {
    local profile
    echo
    echo "1) all"
    echo "2) 1"
    echo "3) 11"
    echo "4) 19"
    echo "5) 20"
    echo "6) 21"
    echo "7) 22"
    echo "8) custom"
    read -r -p "Select profile: " profile
    case "$profile" in
        1) profile="all" ;;
        2) profile="1" ;;
        3) profile="11" ;;
        4) profile="19" ;;
        5) profile="20" ;;
        6) profile="21" ;;
        7) profile="22" ;;
        8) read -r -p "Enter versions (example 11,19,22): " profile ;;
        *) echo "Invalid selection."; return 1 ;;
    esac
    env_set MUCHO_GD_VERSIONS "$profile"
    restart_services
    echo "GD profile updated to $profile"
}

toggle_env() {
    local key="$1"
    local label="$2"
    local current
    current="$(env_get "$key")"
    if [[ "$current" == "1" ]]; then
        env_set "$key" 0
    else
        env_set "$key" 1
    fi
    restart_services
    echo "$label updated."
}

toggle_music_moderation() {
    install -d -m 770 "$ROOT/storage/control"
    if [[ -f "$ROOT/storage/control/music-moderation-required.flag" ]]; then
        rm -f "$ROOT/storage/control/music-moderation-required.flag"
        echo "Music moderation disabled."
    else
        : > "$ROOT/storage/control/music-moderation-required.flag"
        echo "Music moderation required."
    fi
}

set_admin_password() {
    local first second
    read -r -s -p "New admin password: " first < /dev/tty
    printf '\\n'
    read -r -s -p "Confirm admin password: " second < /dev/tty
    printf '\\n'
    [[ -n "$first" && "$first" == "$second" ]] || {
        echo "Passwords are empty or do not match."
        return 1
    }
    [[ "${#first}" -ge 10 ]] || {
        echo "Admin password must contain at least 10 characters."
        return 1
    }

    printf '%s' "$first" > "$SECRETS/admin_password"
    chmod 600 "$SECRETS/admin_password"

    cd "$ROOT"
    compose up -d --force-recreate app >/dev/null
    compose exec -T app php bin/mucho-sync-admin.php --reset-password
    echo "Admin password updated."
}

set_cache_driver() {
    local value ttl
    echo
    echo "1) Database (default, no extra service)"
    echo "2) Redis (optional)"
    echo "3) Disabled"
    read -r -p "Select: " value
    case "$value" in
        1) value="database" ;;
        2) value="redis" ;;
        3) value="none" ;;
        *) echo "Invalid selection."; return 1 ;;
    esac

    env_set MUCHO_CACHE_DRIVER "$value"

    read -r -p "Level cache TTL in seconds [15]: " ttl
    ttl="${ttl:-15}"

    [[ "$ttl" =~ ^[0-9]+$ ]] || {
        echo "Invalid TTL."
        return 1
    }

    ttl=$((ttl < 1 ? 1 : ttl))
    ttl=$((ttl > 300 ? 300 : ttl))
    env_set MUCHO_LEVEL_CACHE_TTL "$ttl"

    restart_services
    echo "Cache driver: $value (TTL ${ttl}s)"
}

set_webhook() {
    local url secret events
    echo
    echo "Optional operator webhook"
    read -r -p "Webhook URL (empty disables): " url

    if [[ -n "$url" ]]; then
        [[ "$url" =~ ^https?://[^[:space:]]+$ ]] || {
            echo "Invalid webhook URL."
            return 1
        }
    fi

    read -r -s -p "Webhook secret (empty = unsigned): " secret
    printf '\n'
    read -r -p "Events CSV [*]: " events
    events="${events:-*}"

    env_set MUCHO_WEBHOOK_URL "$url"
    env_set MUCHO_WEBHOOK_SECRET "$secret"
    env_set MUCHO_WEBHOOK_EVENTS "$events"

    restart_services
    echo "Webhook configuration saved."
}

set_auto_update() {
    local value
    echo
    echo "1) Enable automatic stable-release updates"
    echo "2) Disable automatic stable-release updates"
    read -r -p "Select: " value
    case "$value" in
        1) env_set MUCHO_AUTO_UPDATE 1 ;;
        2) env_set MUCHO_AUTO_UPDATE 0 ;;
        *) echo "Invalid selection."; return 1 ;;
    esac
    if [[ -x "$ROOT/bin/mucho-install-auto-update.sh" ]]; then
        "$ROOT/bin/mucho-install-auto-update.sh"
    fi
    echo "Automatic updates setting saved."
}

admin_account_cli() {
    local action="$1" username="" second_factor=keep-2fa password confirmation
    shift
    if [[ "$action" == recover && "${1:-}" == --reset-2fa ]]; then
        second_factor=reset-2fa
        shift
    fi
    if [[ $# -gt 1 || "${1:-}" == -* ]]; then
        echo "Usage: sudo mucho admin create [USERNAME] or sudo mucho admin recover [--reset-2fa] [USERNAME]" >&2
        return 2
    fi
    username="${1:-}"
    if ! [[ -t 0 && -t 1 ]]; then
        echo "Run this command in your private VPS terminal to enter the password." >&2
        return 1
    fi
    if [[ "$action" == create && -z "$username" ]]; then
        read -r -p 'Owner username [admin]: ' username || return 1
        username="${username:-admin}"
    fi
    if [[ -n "$username" && ! "$username" =~ ^[A-Za-z_][A-Za-z0-9_-]{0,31}$ ]]; then
        echo "Enter a valid administrator username." >&2
        return 2
    fi
    if [[ "$second_factor" == reset-2fa ]]; then
        echo "This resets the owner's authenticator, backup codes, and passkeys."
    fi

    IFS= read -r -s -p 'New owner password (12–72 bytes): ' password || return 1
    printf '\n'
    IFS= read -r -s -p 'Confirm owner password: ' confirmation || return 1
    printf '\n'
    if [[ "$password" != "$confirmation" ]]; then
        echo "Passwords do not match. No changes were made." >&2
        return 1
    fi
    printf '%s' "$password" | compose exec -T app php bin/mucho-owner-account.php "$action" "$username" "$second_factor"
}

admin_cli() {
    case "${1:-}" in
        create|recover)
            admin_account_cli "$@"
            return
            ;;
        "")
            ;;
        *)
            echo "Usage: sudo mucho admin [create|recover]" >&2
            return 2
            ;;
    esac

    cd "$ROOT"
    local state domain
    domain="$(env_get DOMAIN)"
    if ! state="$(compose exec -T app php bin/mucho-admin-readiness.php 2>/dev/null)"; then
        echo "Cannot inspect admin setup. Run: sudo mucho doctor" >&2
        return 1
    fi

    case "$state" in
        *MUCHO_ADMIN_STATE=ready*)
            echo "Administrator account already exists."
            if [[ -n "$domain" ]] && validate_domain "$domain"; then
                echo "Open: https://$domain/admin/"
            fi
            echo "Lost password? Use verified email recovery or run: sudo mucho admin recover"
            echo "Lost your authenticator too? Run: sudo mucho admin recover --reset-2fa"
            ;;
        *MUCHO_ADMIN_STATE=pending*)
            if [[ -t 0 && -t 1 ]]; then
                echo "Create the first administrator in this terminal: sudo mucho admin create"
                echo "For browser setup, generate a private link: sudo mucho owner-link"
            else
                echo "For security, the private setup link is shown only in an interactive terminal."
                echo "Run: sudo mucho admin create"
            fi
            ;;
        *MUCHO_ADMIN_STATE=sealed_no_owner*|*MUCHO_ADMIN_STATE=owner_missing*)
            echo "No active owner was found. Restore the owner from a database backup before running sudo mucho admin recover." >&2
            return 1
            ;;
        *)
            echo "Unknown administrator setup state. Run: sudo mucho doctor" >&2
            return 1
            ;;
    esac
}
