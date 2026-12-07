import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { normalizeKey } from "../docs/tokenizer.js";

const base = JSON.parse(readFileSync(new URL("../docs/base-words.json", import.meta.url), "utf8"));

test("Grundliste hat mindestens 200 Einträge", () => {
  assert.ok(Object.keys(base).length >= 200);
});

test("Alle Schlüssel sind normalisierte Einzelwörter", () => {
  for (const key of Object.keys(base)) {
    assert.equal(key, normalizeKey(key), `Schlüssel nicht normalisiert: ${key}`);
    assert.ok(!key.includes(" "), `Schlüssel enthält Leerzeichen: ${key}`);
  }
});

test("Alle Einträge haben de und pos", () => {
  for (const [key, value] of Object.entries(base)) {
    assert.ok(typeof value.de === "string" && value.de.length > 0, `de fehlt bei ${key}`);
    assert.ok(typeof value.pos === "string" && value.pos.length > 0, `pos fehlt bei ${key}`);
    if ("note" in value) assert.equal(typeof value.note, "string");
  }
});

test("Wichtige Wörter sind enthalten", () => {
  for (const key of ["the", "a", "don't", "it's", "i'll", "of", "and", "very", "will"]) {
    assert.ok(key in base, `${key} fehlt`);
  }
});

// ---------- Deutsche Grundliste (englische Bedeutung in en) ----------
import { POS } from "../tools/lib.mjs";

const baseDe = JSON.parse(readFileSync(new URL("../docs/base-words-de.json", import.meta.url), "utf8"));

test("Deutsche Grundliste hat mindestens 150 Einträge", () => {
  assert.ok(Object.keys(baseDe).length >= 150, `nur ${Object.keys(baseDe).length}`);
});

test("Deutsche Grundliste: normalisierte Einzelwörter mit en und gültiger Wortart, ohne de", () => {
  for (const [key, value] of Object.entries(baseDe)) {
    assert.equal(key, normalizeKey(key), `Schlüssel nicht normalisiert: ${key}`);
    assert.ok(!key.includes(" "), `Schlüssel enthält Leerzeichen: ${key}`);
    assert.ok(typeof value.en === "string" && value.en.trim().length > 0, `en fehlt bei ${key}`);
    assert.ok(POS.includes(value.pos), `Wortart bei ${key}: ${value.pos}`);
    assert.ok(!("de" in value), `de bei ${key}`);
    if ("note" in value) assert.equal(typeof value.note, "string");
  }
});

test("Deutsche Grundliste: wichtige Wörter sind enthalten", () => {
  for (const key of ["der", "die", "das", "und", "ist", "nicht", "ich", "mit", "sie", "es", "zu", "ein"]) {
    assert.ok(key in baseDe, `${key} fehlt`);
  }
});
