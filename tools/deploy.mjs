// Lädt docs/ nach www.stilno.de/englisch-lesen/ (als fab mit sudo, Besitzer wird stilno).
// Der Ordner wird als Ganzes ausgetauscht, damit gelöschte Dateien auch auf dem Server verschwinden.
// Die Texte liegen getrennt in /home/stilno/daten/englisch-lesen und bleiben unberührt.
// Aufruf: node tools/deploy.mjs   (vorher läuft stamp, damit Browser die neuen Dateien laden)
import { spawn, spawnSync } from "node:child_process";
import { join } from "node:path";
import { ROOT } from "./lib.mjs";
import { SSH, HOST, WEB, DATEN } from "./server.mjs";

const stamp = spawnSync(process.execPath, [join(ROOT, "tools", "stamp.mjs")], { stdio: "inherit" });
if (stamp.status !== 0) process.exit(1);

const skript = `set -euo pipefail
W='${WEB}'
install -d -o stilno -g stilno -m 700 /home/stilno/daten '${DATEN}'
rm -rf "$W.neu" "$W.alt"
mkdir "$W.neu"
tar xzf - -C "$W.neu"
chown -R stilno:stilno "$W.neu"
chmod -R u=rwX,g=rwX,o=rX "$W.neu"
if [ -d "$W" ]; then mv "$W" "$W.alt"; fi
mv "$W.neu" "$W"
rm -rf "$W.alt"
php8.5 -l "$W/api.php" >/dev/null
echo "Hochgeladen nach $W"`;

// Das Skript geht als Argument mit, die Dateien über die Standardeingabe.
const befehl = `sudo bash -c "$(echo ${Buffer.from(skript).toString("base64")} | base64 -d)"`;
const tar = spawn("tar", ["czf", "-", "."], { cwd: join(ROOT, "docs"), stdio: ["ignore", "pipe", "inherit"] });
const ssh = spawn(SSH, [HOST, befehl], { stdio: ["pipe", "inherit", "inherit"] });
tar.stdout.pipe(ssh.stdin);

const ende = (p) => new Promise((fertig) => p.on("close", fertig));
const [tarCode, sshCode] = await Promise.all([ende(tar), ende(ssh)]);
if (tarCode !== 0 || sshCode !== 0) {
  console.error(`Fehlgeschlagen (tar ${tarCode}, ssh ${sshCode}).`);
  process.exit(1);
}
