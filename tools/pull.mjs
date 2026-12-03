// Holt veröffentlichte Texte vom Server nach library/, etwa um auf einem anderen Rechner
// einen Text zu korrigieren. Vorhandene Dateien bleiben, außer mit --force.
// Aufruf: node tools/pull.mjs [id…] [--force]
//         node tools/pull.mjs --list   (nur die Ids der veröffentlichten Texte zeigen)
import { existsSync } from "node:fs";
import { join } from "node:path";
import { paths, writeJson, ROOT } from "./lib.mjs";
import { api } from "./server.mjs";

const args = process.argv.slice(2);
const force = args.includes("--force");
const p = paths(ROOT);

try {
  if (args.includes("--list")) {
    process.stdout.write(api(["text-list"]));
    process.exit(0);
  }
  const gewuenscht = args.filter((a) => a !== "--force");
  const ids = gewuenscht.length ? gewuenscht : api(["text-list"]).split("\n").filter(Boolean);
  let geholt = 0;
  let uebersprungen = 0;
  for (const id of ids) {
    const ziel = join(p.library, `${id}.json`);
    if (existsSync(ziel) && !force) {
      uebersprungen++;
      continue;
    }
    writeJson(ziel, JSON.parse(api(["text-get", id])));
    console.log(`geholt: ${id}`);
    geholt++;
  }
  console.log(`${geholt} geholt, ${uebersprungen} schon vorhanden`);
} catch (e) {
  console.error(e.message);
  process.exit(1);
}
