// Lädt docs/ nach www.stilno.de/englisch-lesen/ und arbeiter/ nach /home/stilno/englisch-lesen-ki/
// (als fab mit sudo, Besitzer wird stilno). Beide Ordner werden als Ganzes ausgetauscht, damit gelöschte
// Dateien auch auf dem Server verschwinden. Die Texte liegen getrennt in /home/stilno/daten/englisch-lesen.
// Aufruf: node tools/deploy.mjs   (vorher läuft stamp, damit Browser die neuen Dateien laden)
import { spawn, spawnSync } from "node:child_process";
import { join } from "node:path";
import { ROOT } from "./lib.mjs";
import { SSH, HOST, WEB, DATEN } from "./server.mjs";

const KI = "/home/stilno/englisch-lesen-ki";

const stamp = spawnSync(process.execPath, [join(ROOT, "tools", "stamp.mjs")], { stdio: "inherit" });
if (stamp.status !== 0) process.exit(1);

const skript = `set -euo pipefail
T=/home/stilno/.deploy-neu
install -d -o stilno -g stilno -m 700 /home/stilno/daten '${DATEN}'
rm -rf "$T"
mkdir "$T"
tar xzf - -C "$T"
chown -R stilno:stilno "$T"
chmod -R u=rwX,g=rwX,o=rX "$T/docs"
chmod -R u=rwX,g=rX,o= "$T/arbeiter"
ersetzen() {
  rm -rf "$2.alt"
  if [ -d "$2" ]; then mv "$2" "$2.alt"; fi
  mv "$T/$1" "$2"
  rm -rf "$2.alt"
}
ersetzen docs '${WEB}'
ersetzen arbeiter '${KI}'
rm -rf "$T"
php8.5 -l '${WEB}/api.php' >/dev/null
for f in '${KI}'/*.php; do php8.5 -l "$f" >/dev/null; done
echo "Hochgeladen nach ${WEB} und ${KI}"`;

// Das Skript geht als Argument mit, die Dateien über die Standardeingabe.
const befehl = `sudo bash -c "$(echo ${Buffer.from(skript).toString("base64")} | base64 -d)"`;
const tar = spawn("tar", ["czf", "-", "--exclude=arbeiter/einrichten.sh", "docs", "arbeiter"], { cwd: ROOT, stdio: ["ignore", "pipe", "inherit"] });
const ssh = spawn(SSH, [HOST, befehl], { stdio: ["pipe", "inherit", "inherit"] });
tar.stdout.pipe(ssh.stdin);

const ende = (p) => new Promise((fertig) => p.on("close", fertig));
const [tarCode, sshCode] = await Promise.all([ende(tar), ende(ssh)]);
if (tarCode !== 0 || sshCode !== 0) {
  console.error(`Fehlgeschlagen (tar ${tarCode}, ssh ${sshCode}).`);
  process.exit(1);
}
