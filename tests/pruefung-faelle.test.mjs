// Prüffälle für tools/lib.mjs. Dieselben Fälle prüft tests/pruefung.test.php gegen arbeiter/pruefung.php,
// damit der Arbeiter auf dem Server genauso urteilt wie /add-text am Rechner.
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { validateText } from "../tools/lib.mjs";
import { keysOf } from "../docs/tokenizer.js";

const { grundwoerter, grundwoerterDe, faelle } = JSON.parse(readFileSync(new URL("./faelle/pruefung.json", import.meta.url), "utf8"));

for (const f of faelle) {
  test(`Prüffall: ${f.name}`, () => {
    const r = validateText(f.text, f.text.lang === "de" ? grundwoerterDe : grundwoerter);
    assert.deepEqual({
      schemaFehler: r.errors.length > 0,
      fehlend: r.missing,
      wendungenOhne: r.badPhrases,
      ueberzaehlig: r.extra,
      woerter: r.wordCount,
      schluessel: keysOf(f.text.paragraphs),
      stellenUngueltig: r.badStellen,
    }, f.erwartet);
  });
}
