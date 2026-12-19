#!/usr/bin/env bash
# MyUcto.cz — registrace host-side update watcheru jako služby systemd.
#
# Tlačítko Aktualizovat v Systém → Aktualizace jen zapíše příznak do kontejneru.
# Upgrade provede až watcher na hostu (docker-update-watcher.sh). Tenhle skript
# z něj udělá službu `myucto-update-watcher`, která naběhne i po restartu serveru.
#
# Použití:
#   sudo bash cmd/docker-install-watcher.sh              # klon repa
#   sudo ./docker-install-watcher.sh                     # instalace bez klonu (jedna složka)
#   sudo bash cmd/docker-install-watcher.sh --uninstall  # odebrání služby
#   bash cmd/docker-install-watcher.sh --print-unit      # jen vypíše jednotku
#
# Skript je idempotentní: jednotku přepíše jen při změně a službu restartuje jen
# tehdy, když se jednotka změnila nebo služba neběží (běžící upgrade nepřeruší).
#
# Potřebuje root (nebo `sudo` bez hesla). Když práva nemá nebo na hostu není
# systemd, vypíše přesné příkazy pro ruční registraci a skončí nulou, takže
# nerozbije instalaci, ze které se volá.
set -Eeuo pipefail

UNIT_NAME="myucto-update-watcher"
UNIT_DIR="${MYINVOICE_SYSTEMD_UNIT_DIR:-/etc/systemd/system}"
UNIT_PATH="${UNIT_DIR}/${UNIT_NAME}.service"

ACTION="install"
for arg in "$@"; do
  case "$arg" in
    --uninstall)  ACTION="uninstall" ;;
    --print-unit) ACTION="print" ;;
    -h|--help)
      sed -n '2,19p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
      exit 0
      ;;
    *) echo "    Pozn.: neznámý argument '${arg}' ignoruji (povolené: --uninstall, --print-unit)." >&2 ;;
  esac
done

# Stejná detekce jako docker-ghcr.sh: compose soubor vedle skriptu = instalace
# bez klonu, jinak klon repa se skriptem v cmd/.
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
if [[ -f "${SCRIPT_DIR}/docker-compose.production.yml" || -f "${SCRIPT_DIR}/docker-compose.yml" ]]; then
  PROJECT_ROOT="${SCRIPT_DIR}"
else
  PROJECT_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
fi
WATCHER="${SCRIPT_DIR}/docker-update-watcher.sh"
SELF="${SCRIPT_DIR}/$(basename "${BASH_SOURCE[0]}")"
BASH_BIN="$(command -v bash || echo /bin/bash)"

has_systemd() {
  command -v systemctl >/dev/null 2>&1 && [[ -d /run/systemd/system ]]
}

has_docker_unit() {
  has_systemd && systemctl list-unit-files docker.service --no-legend 2>/dev/null | grep -q '^docker\.service'
}

render_unit() {
  local deps="After=docker.service
Requires=docker.service"
  # Docker ze snapu nebo rootless Docker nemá docker.service; Requires= na
  # neexistující jednotku by start služby shodil.
  if has_systemd && ! has_docker_unit; then
    deps="After=network-online.target
Wants=network-online.target"
  fi
  cat <<EOF
[Unit]
Description=MyUcto update watcher
${deps}

[Service]
Type=simple
WorkingDirectory=${PROJECT_ROOT}
ExecStart=${BASH_BIN} "${WATCHER}"
Restart=always
RestartSec=10

[Install]
WantedBy=multi-user.target
EOF
}

print_manual() {
  local reason="$1"
  echo ""
  echo "==> Watcher aktualizací nebyl zaregistrován: ${reason}"
  if [[ "$ACTION" == "uninstall" ]]; then
    echo "    Službu odeberete ručně:"
    echo "      sudo systemctl disable --now ${UNIT_NAME}"
    echo "      sudo rm -f ${UNIT_PATH}"
    echo "      sudo systemctl daemon-reload"
    return 0
  fi
  echo "    Bez něj tlačítko Aktualizovat v aplikaci jen zařadí požadavek a upgrade"
  echo "    se neprovede. Zaregistrujte ho jedním příkazem:"
  echo ""
  echo "      sudo bash \"${SELF}\""
  echo ""
  echo "    nebo ručně (blok zkopírujte celý, bez odsazení):"
  echo ""
  echo "sudo tee ${UNIT_PATH} >/dev/null <<'UNIT'"
  render_unit
  echo "UNIT"
  echo "sudo systemctl daemon-reload"
  echo "sudo systemctl enable --now ${UNIT_NAME}"
  echo ""
  echo "    Bez watcheru aktualizujte ručně: bash \"${SCRIPT_DIR}/docker-update.sh\""
}

if [[ "$ACTION" == "print" ]]; then
  render_unit
  exit 0
fi

if [[ "$ACTION" == "install" && ! -f "$WATCHER" ]]; then
  echo "ERROR: Chybí ${WATCHER}." >&2
  echo "       Stáhni ho vedle tohoto skriptu:" >&2
  echo "       curl -O https://raw.githubusercontent.com/radekhulan/myucto/master/cmd/docker-update-watcher.sh" >&2
  exit 1
fi

if ! has_systemd; then
  print_manual "na hostu neběží systemd"
  exit 0
fi

SUDO=()
if [[ "$(id -u)" != "0" ]]; then
  if command -v sudo >/dev/null 2>&1 && sudo -n true >/dev/null 2>&1; then
    SUDO=(sudo -n)
  else
    print_manual "skript neběží jako root a sudo vyžaduje heslo"
    exit 0
  fi
fi

as_root() {
  if [[ "${#SUDO[@]}" -gt 0 ]]; then "${SUDO[@]}" "$@"; else "$@"; fi
}

if [[ "$ACTION" == "uninstall" ]]; then
  if [[ -f "$UNIT_PATH" ]] || systemctl list-unit-files "${UNIT_NAME}.service" --no-legend 2>/dev/null | grep -q .; then
    as_root systemctl disable --now "$UNIT_NAME" >/dev/null 2>&1 || true
    if ! as_root rm -f "$UNIT_PATH"; then
      print_manual "jednotku ${UNIT_PATH} nelze smazat"
      exit 0
    fi
    as_root systemctl daemon-reload || true
    echo "==> Služba ${UNIT_NAME} odebrána."
  else
    echo "==> Služba ${UNIT_NAME} není zaregistrovaná, není co odebírat."
  fi
  exit 0
fi

chmod +x "$WATCHER" "${SCRIPT_DIR}/docker-update.sh" 2>/dev/null || true

TMP_UNIT="$(mktemp)"
trap 'rm -f -- "$TMP_UNIT"' EXIT
render_unit > "$TMP_UNIT"

CHANGED=0
if [[ ! -f "$UNIT_PATH" ]] || ! cmp -s "$TMP_UNIT" "$UNIT_PATH"; then
  if ! as_root install -m 0644 "$TMP_UNIT" "$UNIT_PATH"; then
    print_manual "jednotku nelze zapsat do ${UNIT_PATH}"
    exit 0
  fi
  CHANGED=1
  if ! as_root systemctl daemon-reload; then
    print_manual "systemctl daemon-reload selhal"
    exit 0
  fi
fi

if ! as_root systemctl enable "$UNIT_NAME" >/dev/null 2>&1; then
  print_manual "systemctl enable ${UNIT_NAME} selhal"
  exit 0
fi
if [[ "$CHANGED" == "1" ]] || ! systemctl is-active --quiet "$UNIT_NAME"; then
  if ! as_root systemctl restart "$UNIT_NAME"; then
    print_manual "službu ${UNIT_NAME} se nepodařilo spustit (journalctl -u ${UNIT_NAME})"
    exit 0
  fi
fi

if [[ "$CHANGED" == "1" ]]; then
  echo "==> Watcher aktualizací zaregistrován jako služba ${UNIT_NAME}."
else
  echo "==> Watcher aktualizací už je zaregistrovaný (${UNIT_NAME}), jednotka beze změny."
  echo "    Novou verzi skriptu watcheru načtete: sudo systemctl restart ${UNIT_NAME}"
fi
echo "    Složka instalace: ${PROJECT_ROOT}"
echo "    Logy:             journalctl -u ${UNIT_NAME} -f"
