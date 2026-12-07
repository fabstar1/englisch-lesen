// Veröffentlicht fertige Texte aus library/ auf dem Server (Text plus Eintrag in der Bibliothek).
// Ein Text, der schon dort liegt, wird ersetzt.
// Aufruf: node tools/publish.mjs <id>… | --all
import { readdirSync, existsSync } from "node:fs";
import { join, basename } from "node:path";
import { readJson, validateText, indexEintrag, loadBaseWords, textLang, paths, ROOT } from "./lib.mjs";
import { api } from "./server.mjs";

const args = process.argv.slice(2);
const p = paths(ROOT);
const ids = args.includes("--all")
  ? (existsSync(p.library) ? readdirSync(p.library).filter((f) => f.endsWith(".json")).map((f) => basename(f, ".json")) : [])
  : args.map((a) => basename(a, ".json"));
if (!ids.length) {
  console.error("Aufruf: node tools/publish.mjs <id>… | --all");
  process.exit(2);
}

const base = { en: loadBaseWords(ROOT, "en"), de: loadBaseWords(ROOT, "de") };
let fehler = 0;
for (const id of ids) {
  const datei = join(p.library, `${id}.json`);
  if (!existsSync(datei)) {
    console.error(`${id}: library/${id}.json fehlt`);
    fehler++;
    continue;
  }
  const text = readJson(datei);
  if (text.id !== id) {
    console.error(`${id}: id "${text.id}" passt nicht zum Dateinamen`);
    fehler++;
    continue;
  }
  const r = validateText(text, base[textLang(text)]);
  if (r.errors.length || r.missing.length) {
    for (const e of r.errors) console.error(`${id}: Schema: ${e}`);
    if (r.missing.length) console.error(`${id}: ${r.missing.length} fehlende Einträge (node tools/validate.mjs zeigt sie)`);
    console.error(`${id}: nicht veröffentlicht`);
    fehler++;
    continue;
  }
  try {
    api(["text-put"], JSON.stringify({ text, entry: indexEintrag(text, r.wordCount) }));
    console.log(`veröffentlicht: ${id} (${r.wordCount} Wörter, ${r.glossCount} Einträge)`);
  } catch (e) {
    console.error(`${id}: ${e.message}`);
    fehler++;
  }
}
process.exit(fehler ? 1 : 0);
