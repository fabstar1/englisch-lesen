// Warteschlange auf dem Server (Einträge vom Handy).
// Aufruf: node tools/queue.mjs list | show <datei> | clear <datei>… | clear --all
import { basename } from "node:path";
import { api } from "./server.mjs";

const [befehl, ...ziele] = process.argv.slice(2);

try {
  if (befehl === "list") {
    const liste = JSON.parse(api(["queue-list"]));
    console.log(JSON.stringify(liste, null, 2));
    console.error(liste.length ? `${liste.length} Einträge` : "Die Warteschlange ist leer.");
  } else if (befehl === "show") {
    const eintrag = JSON.parse(api(["queue-list"])).find((e) => e.file === basename(ziele[0] || ""));
    if (!eintrag) {
      console.error(`nicht gefunden: ${ziele[0] || ""}`);
      process.exit(1);
    }
    console.log(JSON.stringify(eintrag, null, 2));
  } else if (befehl === "clear") {
    if (!ziele.length) {
      console.error("Welche Datei? Name angeben oder --all verwenden.");
      process.exit(2);
    }
    process.stdout.write(api(["queue-clear", ...ziele.map((z) => basename(z))]));
  } else {
    console.error("Aufruf: node tools/queue.mjs list | show <datei> | clear <datei>… | clear --all");
    process.exit(2);
  }
} catch (e) {
  console.error(e.message);
  process.exit(1);
}
