// Mergt Übersetzungs-Teile aus library/.parts/<id>/*.json in die Klartextdatei.
// stellen*.json (nur deutsche Texte) sind Listen von Stellen und werden an text.stellen angehängt.
// Aufruf: node tools/merge.mjs <library-datei>
import { readdirSync, rmSync, existsSync } from "node:fs";
import { join, dirname } from "node:path";
import { readJson, writeJson, checkGloss, textLang } from "./lib.mjs";
import { normalizeKey } from "../docs/tokenizer.js";

const file = process.argv[2];
if (!file) {
  console.error("Aufruf: node tools/merge.mjs <library-datei>");
  process.exit(2);
}
const text = readJson(file);
const partsDir = join(dirname(file), ".parts", text.id);
if (!existsSync(partsDir)) {
  console.error(`Kein Ordner ${partsDir}`);
  process.exit(1);
}

text.glosses = text.glosses || {};
const lang = textLang(text);
const feld = lang === "de" ? "en" : "de";
let taken = 0;
let rejected = 0;
let stellenNeu = 0;

/** Stellen anhängen; genau gleiche (key, p, stelle) überspringen, falsch geformte melden. */
function stellenAnhaengen(name, liste) {
  if (!Array.isArray(liste)) {
    console.error(`Verworfen ${name}: keine Liste`);
    return;
  }
  text.stellen = Array.isArray(text.stellen) ? text.stellen : [];
  liste.forEach((s, i) => {
    const ok = s !== null && typeof s === "object" && typeof s.key === "string"
      && Number.isInteger(s.p) && s.p >= 1 && typeof s.stelle === "string";
    if (!ok) {
      console.error(`Verworfen ${name} Nr. ${i + 1}: key, p oder stelle ungültig`);
      return;
    }
    const neu = { key: normalizeKey(s.key.trim()).replace(/\s+/g, " "), p: s.p, stelle: s.stelle };
    if (text.stellen.some((a) => a.key === neu.key && a.p === neu.p && a.stelle === neu.stelle)) return;
    text.stellen.push(neu);
    stellenNeu++;
  });
}

for (const name of readdirSync(partsDir).filter((f) => f.endsWith(".json")).sort()) {
  let part;
  try {
    part = readJson(join(partsDir, name));
  } catch (e) {
    console.error(`Teildatei ${name} nicht lesbar: ${e.message}`);
    continue;
  }
  if (name.startsWith("stellen")) {
    stellenAnhaengen(name, part);
    continue;
  }
  for (const [rawKey, value] of Object.entries(part)) {
    const key = normalizeKey(rawKey.trim()).replace(/\s+/g, " ");
    const errors = checkGloss(key, value, lang);
    if (errors.length) {
      rejected++;
      console.error(`Verworfen ${name} "${rawKey}": ${errors.join("; ")}`);
      continue;
    }
    text.glosses[key] = { [feld]: value[feld].trim(), base: value.base || "", pos: value.pos || "", note: value.note || "" };
    taken++;
  }
}
text.glosses = Object.fromEntries(Object.entries(text.glosses).sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0)));
writeJson(file, text);
rmSync(partsDir, { recursive: true, force: true });
console.log(`${taken} Einträge übernommen, ${rejected} verworfen, ${Object.keys(text.glosses).length} gesamt`
  + (lang === "de" ? `, ${stellenNeu} Stellen angehängt` : ""));
