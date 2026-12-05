// Richtet den Arbeiter auf dem Server ein (systemd-Dienst, Claude Code, Probe). Läuft als root und kann mehrmals laufen.
// Das Skript arbeiter/einrichten.sh geht von hier aus über SSH zum Server, es liegt dort nicht (deploy lässt es aus):
// Was root ausführt, darf nicht dem Benutzer stilno gehören, unter dem der Arbeiter läuft.
// Aufruf: npm run einrichten   (nach dem ersten npm run deploy; danach nur, wenn sich das Skript ändert)
import { spawnSync } from "node:child_process";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { ROOT } from "./lib.mjs";
import { SSH, HOST } from "./server.mjs";

const skript = readFileSync(join(ROOT, "arbeiter", "einrichten.sh"), "utf8").replace(/\r\n/g, "\n");
const befehl = `sudo bash -c "$(echo ${Buffer.from(skript).toString("base64")} | base64 -d)"`;
const r = spawnSync(SSH, [HOST, befehl], { stdio: "inherit" });
if (r.error) {
  console.error(`SSH lässt sich nicht starten: ${r.error.message}`);
  process.exit(1);
}
process.exit(r.status ?? 1);
