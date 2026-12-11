#!/usr/bin/env bash
# Remove tudo do goDesk desta máquina: serviço, pacotes apt, binários,
# módulo do frontend do Zabbix, configs, logs, dados e o repositório apt.
#
# Uso:
#   sudo ./uninstall.sh                 # só LISTA o que seria removido (não apaga nada)
#   sudo ./uninstall.sh --yes           # remove (faz backup antes)
#
# Opções:
#   --yes          remove de verdade (sem ele, é só simulação)
#   --no-backup    não gera o backup de /etc/zabbix/godesk e /var/lib/godesk
#   --keep-repo    mantém o repositório apt do goDesk (pra reinstalar depois)
#   --keep-config  mantém /etc/zabbix/godesk (rules, fluxos, tokens)
#
# O que NÃO é removido (fica no banco do Zabbix, faça pela UI):
#   - o registro do módulo (Administration → General → Modules)
#   - o media type que chama o goDesk e as actions que usam ele
set -u

YES=0
BACKUP=1
KEEP_REPO=0
KEEP_CONFIG=0
for a in "$@"; do
  case "$a" in
    --yes) YES=1 ;;
    --no-backup) BACKUP=0 ;;
    --keep-repo) KEEP_REPO=1 ;;
    --keep-config) KEEP_CONFIG=1 ;;
    -h|--help) sed -n '2,19p' "$0"; exit 0 ;;
    *) echo "opção desconhecida: $a (use --help)"; exit 2 ;;
  esac
done

if [ "$(id -u)" -ne 0 ]; then
  echo "rode como root: sudo $0 $*"
  exit 1
fi

if [ "$YES" -eq 1 ]; then
  echo "=== goDesk: REMOÇÃO ==="
else
  echo "=== goDesk: SIMULAÇÃO (nada será apagado — use --yes para remover) ==="
fi
echo

FOUND=0
say() { echo "  - $*"; FOUND=1; }
run() {
  if [ "$YES" -eq 1 ]; then
    "$@" || echo "    (aviso: falhou: $*)"
  fi
}

# apaga só caminhos esperados (proteção contra variável vazia ou caminho errado)
safe_rm() {
  local p="$1"
  case "$p" in
    /etc/zabbix/godesk|/var/log/godesk|/var/lib/godesk) ;;
    /etc/systemd/system/godesk.service|/usr/lib/systemd/system/godesk.service|/lib/systemd/system/godesk.service) ;;
    /etc/systemd/system/multi-user.target.wants/godesk.service) ;;
    /usr/lib/zabbix/alertscripts/*) ;;
    /usr/bin/godesk|/usr/bin/godesk-client|/usr/local/bin/godesk|/usr/local/bin/godesk-client) ;;
    /etc/apt/sources.list.d/godesk.list|/usr/share/keyrings/godesk-archive-keyring.gpg) ;;
    */modules/*) ;;
    *) echo "    (recusado: caminho inesperado: $p)"; return ;;
  esac
  [ -e "$p" ] || [ -L "$p" ] || return
  run rm -rf -- "$p"
}

# ---------- 1. serviço ----------
echo "[1] Serviço systemd"
if command -v systemctl >/dev/null 2>&1 && systemctl list-unit-files 2>/dev/null | grep -q '^godesk\.service'; then
  say "parar e desabilitar godesk.service ($(systemctl is-active godesk 2>/dev/null))"
  run systemctl disable --now godesk.service
fi
for u in /etc/systemd/system/godesk.service /etc/systemd/system/multi-user.target.wants/godesk.service; do
  if [ -e "$u" ] || [ -L "$u" ]; then say "$u (instalação manual antiga)"; safe_rm "$u"; fi
done
echo

# ---------- 2. backup ----------
BK=""
if [ "$BACKUP" -eq 1 ] && { [ -d /etc/zabbix/godesk ] || [ -d /var/lib/godesk ]; }; then
  BK="/root/godesk-backup-$(date +%Y%m%d-%H%M%S).tar.gz"
  echo "[2] Backup"
  say "backup de /etc/zabbix/godesk e /var/lib/godesk em $BK"
  if [ "$YES" -eq 1 ]; then
    tar -czf "$BK" $( [ -d /etc/zabbix/godesk ] && echo /etc/zabbix/godesk ) $( [ -d /var/lib/godesk ] && echo /var/lib/godesk ) 2>/dev/null \
      || { echo "    ERRO no backup — nada foi apagado. Use --no-backup se quiser seguir sem ele."; exit 1; }
  fi
  echo
fi

# ---------- 3. pacotes apt ----------
echo "[3] Pacotes apt"
for pkg in godesk godesk-client; do
  if dpkg -s "$pkg" >/dev/null 2>&1; then
    # purge apaga os conffiles (/etc/zabbix/godesk/*); com --keep-config, só remove
    if [ "$KEEP_CONFIG" -eq 1 ]; then act=remove; else act=purge; fi
    say "apt $act $pkg ($(dpkg-query -W -f='${Version}' "$pkg" 2>/dev/null))"
    run env DEBIAN_FRONTEND=noninteractive apt-get "$act" -y "$pkg"
  fi
done
echo

# ---------- 4. binários ----------
echo "[4] Binários"
for f in /usr/lib/zabbix/alertscripts/*; do
  [ -e "$f" ] || [ -L "$f" ] || continue
  case "$(basename "$f" | tr '[:upper:]' '[:lower:]')" in
    godesk|godesk-*|godesk.*|godesk_*) say "$f"; safe_rm "$f" ;;
  esac
done
for f in /usr/bin/godesk /usr/bin/godesk-client /usr/local/bin/godesk /usr/local/bin/godesk-client; do
  if [ -e "$f" ] || [ -L "$f" ]; then say "$f"; safe_rm "$f"; fi
done
for u in /usr/lib/systemd/system/godesk.service /lib/systemd/system/godesk.service; do
  if [ -e "$u" ]; then say "$u (sobra fora do apt)"; safe_rm "$u"; fi
done
echo

# ---------- 5. módulo do frontend ----------
echo "[5] Módulo do frontend do Zabbix"
for base in /usr/share/zabbix /var/www /usr/share/nginx /srv; do
  [ -d "$base" ] || continue
  find "$base" -maxdepth 6 -name manifest.json -path '*modules*' 2>/dev/null | while read -r m; do
    if grep -qiE '"id"[[:space:]]*:[[:space:]]*"godesk"' "$m"; then
      d="$(dirname "$m")"
      echo "  - $d"
      safe_rm "$d"
    fi
  done
done
echo

# ---------- 6. configs, logs, dados ----------
echo "[6] Configs, logs e dados"
if [ "$KEEP_CONFIG" -eq 0 ] && [ -d /etc/zabbix/godesk ]; then say "/etc/zabbix/godesk ($(ls /etc/zabbix/godesk | wc -l) arquivos)"; safe_rm /etc/zabbix/godesk; fi
if [ "$KEEP_CONFIG" -eq 1 ] && [ -d /etc/zabbix/godesk ]; then echo "  (mantido: /etc/zabbix/godesk — --keep-config)"; fi
for d in /var/log/godesk /var/lib/godesk; do
  if [ -d "$d" ]; then say "$d"; safe_rm "$d"; fi
done
echo

# ---------- 7. repositório apt ----------
echo "[7] Repositório apt"
if [ "$KEEP_REPO" -eq 0 ]; then
  for f in /etc/apt/sources.list.d/godesk.list /usr/share/keyrings/godesk-archive-keyring.gpg; do
    if [ -e "$f" ]; then say "$f"; safe_rm "$f"; fi
  done
else
  echo "  (mantido — --keep-repo)"
fi
echo

# ---------- 8. processos que sobraram ----------
echo "[8] Processos"
PIDS="$(pgrep -fi '(^|/)godesk( |$)|godesk serve|godesk-client' 2>/dev/null | grep -vx "$$" || true)"
if [ -n "$PIDS" ]; then
  say "encerrar processos: $(echo $PIDS)"
  run kill $PIDS
fi
echo

if [ "$YES" -eq 1 ] && command -v systemctl >/dev/null 2>&1; then
  systemctl daemon-reload || true
  systemctl reset-failed godesk.service 2>/dev/null || true
fi

echo "======================================"
if [ "$YES" -eq 1 ]; then
  echo "Concluído."
  [ -n "$BK" ] && echo "Backup: $BK"
else
  echo "Simulação concluída. Para remover de verdade: sudo $0 --yes $*"
fi
echo "Lembrete (pela UI do Zabbix): desabilitar/remover o módulo goDesk em"
echo "Administration → General → Modules e o media type/actions que chamam o goDesk."
