#!/usr/bin/env bash
# MyUcto.cz — Docker upgrade watcher.
#
# Sleduje storage/upgrade-requested.json **uvnitř** kontejneru (přes
# `docker compose exec`) a když ho UI vytvoří (POST /api/admin/update/
# trigger), spustí docker-update.sh a výsledek zapíše zpět do containeru
# do storage/upgrade-result.json. UI to v Systém → Aktualizace zobrazí
# jako „aplikováno / selhalo".
#
# Storage je Docker named volume (ne bind-mount), takže host watcher
# musí na flag soubor sahat přes `exec`. Tohle je oprava bugu v3.0.0/3.0.1
# kdy watcher na hostu neviděl flag uvnitř volume.
#
# Provoz:
#   - Produkce: služba systemd `myucto-update-watcher`. Zaregistruje ji
#     `sudo bash cmd/docker-install-watcher.sh` (v instalaci bez klonu
#     `sudo ./docker-install-watcher.sh`), instalátor docker-ghcr.sh to dělá sám.
#   - Test: spusť v popředí, zastavíš Ctrl+C.
#
# Skript funguje ze dvou umístění (stejně jako docker-ghcr.sh):
#   a) klon repa: cmd/docker-update-watcher.sh, compose soubor o úroveň výš,
#   b) instalace bez klonu: vedle docker-compose.production.yml v jedné složce.
# docker-update.sh spouští vždy ze své vlastní složky.
#
# Heartbeat: v každém kole zapíše do kontejneru storage/upgrade-watcher.json
# (čas, interval, PID). Podle něj Systém → Aktualizace pozná, že watcher běží,
# a když ne, ukáže příkazy k instalaci nebo ruční aktualizaci.
#
# Idempotent — flag se zpracovává jednou (move před spuštěním).

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
if [[ -f "${SCRIPT_DIR}/docker-compose.production.yml" || -f "${SCRIPT_DIR}/docker-compose.yml" ]]; then
    PROJECT_ROOT="${SCRIPT_DIR}"
else
    PROJECT_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
fi
cd "$PROJECT_ROOT"

INTERVAL_S="${MYINVOICE_WATCHER_INTERVAL:-30}"
[[ "$INTERVAL_S" =~ ^[1-9][0-9]{0,4}$ ]] || INTERVAL_S=30

# Compose soubor — preferuj production.yml, pokud na něm běží stack, nebo když
# vedle něj žádný výchozí compose soubor není (instalace bez klonu).
#
# Ask compose for the container id instead of grepping the human-readable table:
# older Compose v2 printed "running" in the STATUS column, newer releases print
# the docker-style "Up 2 weeks", so the grep silently stopped matching and the
# watcher always fell back to the default compose file.
#
# Detekce se opakuje, dokud kontejner neodpovídá: služba systemd startuje dřív,
# než Docker nahodí stack, a jednou zvolený soubor by jinak platil navždy.
COMPOSE_ARGS=()
detect_compose() {
    COMPOSE_ARGS=()
    [[ -f docker-compose.production.yml ]] || return 0
    if [[ -n "$(docker compose -f docker-compose.production.yml ps --status running -q app 2>/dev/null || true)" ]]; then
        COMPOSE_ARGS=("-f" "docker-compose.production.yml")
        return 0
    fi
    local f
    for f in compose.yaml compose.yml docker-compose.yaml docker-compose.yml; do
        [[ -f "$f" ]] && return 0
    done
    COMPOSE_ARGS=("-f" "docker-compose.production.yml")
}

dc() { docker compose "${COMPOSE_ARGS[@]}" "$@"; }

# Storage cesta v kontejneru — single-volume layout používá `/data/storage`
# (MYINVOICE_DATA_DIR), starší 3-volume layout WORKDIR-relative `storage`.
# Prázdný výstup = kontejner neodpovídá, detekce se zopakuje v dalším kole.
detect_storage_dir() {
    local data_dir
    data_dir="$(dc exec -T app sh -c 'printf "%s" "${MYINVOICE_DATA_DIR:-}"' 2>/dev/null)" || return 0
    data_dir="$(printf '%s' "$data_dir" | tr -d '\r')"
    if [[ -n "$data_dir" ]]; then
        echo "${data_dir}/storage"
    else
        echo "storage"
    fi
}

# Jedno `exec` na kolo: zapíše heartbeat (JSON ze stdin) a otestuje flag.
# Exit 0 = flag existuje, 3 = neexistuje, cokoli jiného = kontejner neodpovídá.
# Skript je bez uvozovek kvůli paritě s PowerShell verzí (cesta nemá mezery).
POLL_SH='cat > $1/upgrade-watcher.json.tmp 2>/dev/null && mv -f $1/upgrade-watcher.json.tmp $1/upgrade-watcher.json 2>/dev/null; if test -f $1/upgrade-requested.json; then exit 0; else exit 3; fi'

heartbeat_json() {
    printf '{"heartbeat_at":"%s","interval_s":%s,"pid":%s,"watcher":"sh"}' \
        "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$INTERVAL_S" "$$"
}

STORAGE_DIR=""

echo "[watcher] start, polling upgrade-requested.json inside container every ${INTERVAL_S}s"
echo "[watcher] project root: ${PROJECT_ROOT}"

while true; do
    # Lazy-init — kontejner nemusí běžet hned při startu watcheru.
    if [[ -z "$STORAGE_DIR" ]]; then
        detect_compose
        STORAGE_DIR="$(detect_storage_dir)"
        if [[ -n "$STORAGE_DIR" ]]; then
            echo "[watcher] compose: ${COMPOSE_ARGS[*]:-<default docker-compose.yml>}"
            echo "[watcher] storage dir in container: ${STORAGE_DIR}"
        fi
    fi

    POLL_RC=99
    if [[ -n "$STORAGE_DIR" ]]; then
        POLL_RC=0
        heartbeat_json | dc exec -T app sh -c "$POLL_SH" sh "$STORAGE_DIR" 2>/dev/null || POLL_RC=$?
        if [[ "$POLL_RC" != 0 && "$POLL_RC" != 3 ]]; then
            # Kontejner neodpovídá (restart, ruční update) — po návratu znovu detekuj.
            STORAGE_DIR=""
        fi
    fi

    if [[ "$POLL_RC" == 0 ]]; then
        FLAG_JSON="$(dc exec -T app cat "${STORAGE_DIR}/upgrade-requested.json" 2>/dev/null || echo '{}')"
        TARGET="$(printf '%s' "$FLAG_JSON" \
            | grep -oE '"target_version"[[:space:]]*:[[:space:]]*"[^"]+"' \
            | head -1 \
            | sed -E 's/.*"target_version"[[:space:]]*:[[:space:]]*"([^"]+)".*/\1/' \
            || true)"
        TARGET="${TARGET:-latest}"

        echo "[watcher] $(date -u +%FT%TZ) upgrade requested → ${TARGET}"

        # Lock: přejmenuj uvnitř kontejneru — vyhne se double-trigger
        dc exec -T app mv -f "${STORAGE_DIR}/upgrade-requested.json" "${STORAGE_DIR}/upgrade-inflight.json" 2>/dev/null || true

        LOG="/tmp/myucto-upgrade-$(date -u +%Y%m%dT%H%M%SZ).log"
        if MYINVOICE_TARGET_VERSION="$TARGET" bash "$SCRIPT_DIR/docker-update.sh" >"$LOG" 2>&1; then
            STATUS="applied"
            MESSAGE="Upgrade dokončen. Log na hostu: ${LOG}"
            echo "[watcher] OK"
        else
            RC=$?
            STATUS="failed"
            # Do UI posíláme i DŮVOD, ne jen cestu k logu na hostu (do které se
            # uživatel z prohlížeče stejně nedostane) — jinak vypadá selhání jako
            # „nedokončená aktualizace" bez vysvětlení (issue #14).
            REASON="$(grep -a 'ERROR' "$LOG" 2>/dev/null | tail -n 3 | awk '{ printf "%s | ", $0 }' || true)"
            if [[ -z "$REASON" ]]; then
                REASON="$(tail -n 5 "$LOG" 2>/dev/null | awk '{ printf "%s | ", $0 }' || true)"
            fi
            REASON="$(printf '%s' "$REASON" | tr -d '\000-\037' | cut -c1-400)"
            MESSAGE="Upgrade selhal (exit ${RC}). ${REASON}Log na hostu: ${LOG}"
            echo "[watcher] FAILED (rc=${RC}). Viz ${LOG}"
        fi

        # Po `docker-update.sh` se kontejner restartuje — počkej, až bude zpátky.
        for _i in $(seq 1 30); do
            if dc exec -T app true 2>/dev/null; then break; fi
            sleep 2
        done

        APPLIED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
        # Escape pro JSON — message může obsahovat /, mezery, ne ale uvozovky.
        SAFE_MSG="$(printf '%s' "$MESSAGE" | sed 's/\\/\\\\/g; s/"/\\"/g')"
        RESULT_JSON=$(printf '{"status":"%s","target_version":"%s","applied_at":"%s","message":"%s"}' \
            "$STATUS" "$TARGET" "$APPLIED_AT" "$SAFE_MSG")

        # Po recreate kontejneru se mohla změnit storage cesta (3.5.x → 3.6.0 auto-migrate).
        # Re-detekuj před zápisem výsledku.
        PREV_STORAGE_DIR="$STORAGE_DIR"
        detect_compose
        STORAGE_DIR="$(detect_storage_dir)"
        [[ -n "$STORAGE_DIR" ]] || STORAGE_DIR="$PREV_STORAGE_DIR"

        printf '%s' "$RESULT_JSON" \
            | dc exec -T app sh -c "cat > ${STORAGE_DIR}/upgrade-result.json" \
            || echo "[watcher] WARN: nelze zapsat upgrade-result.json"
        dc exec -T app rm -f "${STORAGE_DIR}/upgrade-inflight.json" 2>/dev/null || true
    fi
    sleep "$INTERVAL_S"
done
