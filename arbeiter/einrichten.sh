#!/usr/bin/env bash
# =========================================================
# Einmalige Einrichtung des Arbeiters von Englisch lesen auf dem GEX44. Läuft als root, kann mehrmals laufen.
# Liegt nicht auf dem Server (npm run deploy lässt es aus: was root ausführt, darf nicht dem Benutzer stilno gehören).
# Start am PC oder Mac, im Projektordner:
#
#   npm run einrichten
#
#  1. Ordner (HOME des Arbeiters, Umgebung)
#  2. Claude Code für den Arbeiter (eigene Kopie in /var/lib/englisch-lesen-arbeiter)
#  3. Umgebung mit dem OAuth-Token aus /etc/lern-arbeiter/env (root, 600)
#  4. systemd-Dienst englisch-lesen-arbeiter (alle 2 Min.), abgeschottet
#  5. Probe: Claude mit den Werkzeugen des Arbeiters
# =========================================================
set -euo pipefail

[ "$(id -u)" = 0 ] || { echo "Bitte als root starten (sudo)."; exit 1; }

SITE=stilno
KI=/home/stilno/englisch-lesen-ki
WEB=/home/stilno/htdocs/www.stilno.de/englisch-lesen
DATEN=/home/stilno/daten/englisch-lesen
STATE=/var/lib/englisch-lesen-arbeiter
ETC=/etc/englisch-lesen-arbeiter
WERKZEUGE=$(sed -n "s/^const CLAUDE_WERKZEUGE = '\([^']*\)'.*/\1/p" $KI/logik.php)
[ -n "$WERKZEUGE" ] || { echo "CLAUDE_WERKZEUGE nicht in $KI/logik.php gefunden. Abbruch."; exit 1; }

schritt(){ printf '\n== %s\n' "$1"; }

schritt "1. Ordner"
install -d -o $SITE -g $SITE -m 700 $STATE /home/stilno/daten $DATEN
install -d -o root -g root -m 700 $ETC
ls -ld $STATE $ETC $DATEN $KI

schritt "2. Claude Code für den Arbeiter"
if [ -x $STATE/.local/bin/claude ]; then
  echo "schon installiert"
else
  sudo -u $SITE env HOME=$STATE bash -c 'cd ~ && curl -fsSL https://claude.ai/install.sh | bash' </dev/null
fi
sudo -u $SITE env HOME=$STATE $STATE/.local/bin/claude --version </dev/null

schritt "3. Umgebung"
if [ ! -f $ETC/env ]; then
  zeile=$(grep -E '^CLAUDE_CODE_OAUTH_TOKEN=' /etc/lern-arbeiter/env || true)
  [ -n "$zeile" ] || { echo "Kein CLAUDE_CODE_OAUTH_TOKEN in /etc/lern-arbeiter/env gefunden. Abbruch."; exit 1; }
  umask 077
  {
    echo "$zeile"
    echo "CLAUDE_BIN=$STATE/.local/bin/claude"
    echo "EL_API=$WEB/api.php"
    echo "EL_DATEN=$DATEN"
    echo "HOME=$STATE"
  } > $ETC/env
  umask 022
fi
chown root:root $ETC/env
chmod 600 $ETC/env
echo "$ETC/env: $(stat -c '%U:%G %a' $ETC/env), Schlüssel: $(cut -d= -f1 $ETC/env | tr '\n' ' ')"

schritt "4. systemd-Dienst"
cat > /etc/systemd/system/englisch-lesen-arbeiter.service <<EOF
[Unit]
Description=Englisch lesen: Claude-Arbeiter für die Warteschlange
After=network-online.target
Wants=network-online.target
ConditionPathExists=$KI/arbeiter.php

[Service]
Type=oneshot
User=$SITE
Group=$SITE
EnvironmentFile=$ETC/env
WorkingDirectory=$STATE
ExecStart=/usr/bin/php8.5 $KI/arbeiter.php
TimeoutStartSec=3h
ProtectSystem=strict
ProtectHome=tmpfs
BindPaths=$DATEN
BindReadOnlyPaths=$KI $WEB
ReadWritePaths=$STATE
PrivateTmp=yes
PrivateDevices=yes
NoNewPrivileges=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
RestrictSUIDSGID=yes
LockPersonality=yes
EOF

cat > /etc/systemd/system/englisch-lesen-arbeiter.timer <<EOF
[Unit]
Description=Englisch lesen: Claude-Arbeiter alle 2 Minuten

[Timer]
OnBootSec=2min
OnUnitInactiveSec=2min
Persistent=false

[Install]
WantedBy=timers.target
EOF

systemctl daemon-reload
systemctl enable --now englisch-lesen-arbeiter.timer
systemctl list-timers 'englisch-lesen-*' --no-pager

schritt "5. Probe: Claude mit den Werkzeugen des Arbeiters ($WERKZEUGE)"
systemd-run --wait --pipe --quiet -p User=$SITE -p EnvironmentFile=$ETC/env -p WorkingDirectory=$STATE \
  $STATE/.local/bin/claude -p 'Nenne nur die Namen aller Werkzeuge, die du hast, durch Komma getrennt.' \
  --model opus --tools "$WERKZEUGE" --allowedTools "$WERKZEUGE" --output-format json \
  | php8.5 -r '$j = json_decode(stream_get_contents(STDIN), true); echo ($j["is_error"] ?? true) ? "FEHLER: " : "ok: ", $j["result"] ?? "keine Antwort", "\n";'

printf '\nFertig. Bitte die ganze Ausgabe an Claude zurückgeben.\n'
