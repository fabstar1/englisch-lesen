// Gemeinsame Helfer für die Werkzeuge (nur Node).
import { readFileSync, writeFileSync, mkdirSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { keysOf, countWords, segment, annotate, normalizeKey, pruefeStellen } from "../docs/tokenizer.js";

export const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), "..");

export const LEVELS = ["A2", "B1", "B2", "C1", "C2"];
export const PARA_TYPES = ["h2", "p", "quote"];
export const POS = [
  "Substantiv", "Verb", "Adjektiv", "Adverb", "Pronomen", "Präposition", "Konjunktion",
  "Artikel", "Zahlwort", "Interjektion", "Eigenname", "Phrasal Verb", "Wendung", "Abkürzung",
];
const ID_RE = /^\d{4}-\d{2}-\d{2}-[a-z0-9-]{1,44}$/;
const DATE_RE = /^\d{4}-\d{2}-\d{2}$/;

/** Alle Projektpfade, optional relativ zu einem anderen Stammverzeichnis (für Tests). */
export function paths(root = ROOT) {
  return {
    root,
    library: join(root, "library"),
    baseWords: join(root, "docs", "base-words.json"),
    baseWordsDe: join(root, "docs", "base-words-de.json"),
  };
}

export function readJson(file) {
  return JSON.parse(readFileSync(file, "utf8"));
}

export function writeJson(file, obj, { pretty = true } = {}) {
  mkdirSync(dirname(file), { recursive: true });
  writeFileSync(file, (pretty ? JSON.stringify(obj, null, 2) : JSON.stringify(obj)) + "\n");
}

/** Grundliste je Sprache: base-words.json (englische Wörter) oder base-words-de.json (deutsche Wörter). */
export function loadBaseWords(root = ROOT, lang = "en") {
  const p = paths(root);
  return readJson(lang === "de" ? p.baseWordsDe : p.baseWords);
}

/** Eigene Eigenschaft vorhanden (schützt vor Prototyp-Schlüsseln wie "constructor"). */
export const has = (obj, key) => obj !== null && typeof obj === "object" && Object.hasOwn(obj, key);

/** Sprache eines Textes: "de" nur bei lang "de", sonst "en" (alle älteren Texte). */
export const textLang = (text) => (text && text.lang === "de" ? "de" : "en");

/** Höchstzahl Wörter einer Wendung je Sprache. */
const WENDUNG_MAX = { en: 4, de: 6 };

/**
 * Prüft einen Wörterbucheintrag. Liefert eine Liste von Fehlern (leer = in Ordnung).
 * Englische Texte: Bedeutung in de. Deutsche Texte: englische Bedeutung in en.
 */
export function checkGloss(key, value, lang = "en") {
  if (typeof key !== "string" || key.length === 0) return ["Schlüssel fehlt"];
  const errors = [];
  if (key !== normalizeKey(key)) errors.push("Schlüssel nicht normalisiert (Kleinschreibung, gerader Apostroph)");
  if (key !== key.trim() || /\s{2,}/.test(key)) errors.push("Schlüssel mit überflüssigem Leerraum");
  if (key.split(" ").length > WENDUNG_MAX[lang]) errors.push(`Wendung hat mehr als ${WENDUNG_MAX[lang]} Wörter`);
  if (value === null || typeof value !== "object" || Array.isArray(value)) return [...errors, "Eintrag ist kein Objekt"];
  const feld = lang === "de" ? "en" : "de";
  if (typeof value[feld] !== "string" || value[feld].trim().length === 0) errors.push(`${feld} fehlt oder leer`);
  if (lang === "de" && "de" in value) errors.push("de statt en (deutscher Text)");
  if (lang === "en" && "en" in value) errors.push("en in englischem Text");
  for (const f of ["base", "pos", "note"]) {
    if (f in value && typeof value[f] !== "string") errors.push(`${f} ist kein String`);
  }
  if (typeof value.pos === "string" && value.pos !== "" && !POS.includes(value.pos)) {
    errors.push(`unbekannte Wortart "${value.pos}"`);
  }
  return errors;
}

/** Prüft die Form einer Klartextdatei. Liefert eine Liste von Fehlern. */
export function checkSchema(text) {
  if (text === null || typeof text !== "object" || Array.isArray(text)) return ["Text ist kein Objekt"];
  const errors = [];
  if (!(text.lang === undefined || text.lang === "en" || text.lang === "de")) errors.push("lang muss en oder de sein");
  const lang = textLang(text);
  if (typeof text.id !== "string" || !ID_RE.test(text.id)) errors.push("id fehlt oder hat nicht die Form JJJJ-MM-TT-slug");
  if (typeof text.title !== "string" || text.title.trim() === "") errors.push("title fehlt");
  for (const f of ["author", "source"]) {
    if (typeof text[f] !== "string") errors.push(`${f} fehlt (leerer String ist erlaubt)`);
  }
  if (typeof text.addedAt !== "string" || !DATE_RE.test(text.addedAt)) errors.push("addedAt fehlt oder hat nicht die Form JJJJ-MM-TT");
  if (!LEVELS.includes(text.level)) errors.push(`level muss eins von ${LEVELS.join(", ")} sein`);
  if (typeof text.summary !== "string" || text.summary.trim() === "") errors.push("summary fehlt");
  if (!Array.isArray(text.paragraphs) || text.paragraphs.length === 0) {
    errors.push("paragraphs fehlt oder ist leer");
  } else {
    text.paragraphs.forEach((p, i) => {
      if (p === null || typeof p !== "object") return errors.push(`Absatz ${i + 1}: kein Objekt`);
      if (!PARA_TYPES.includes(p.type)) errors.push(`Absatz ${i + 1}: type muss h2, p oder quote sein`);
      if (typeof p.text !== "string" || p.text.trim() === "") errors.push(`Absatz ${i + 1}: text fehlt`);
      else if (/[\r\n]/.test(p.text)) errors.push(`Absatz ${i + 1}: text enthält Zeilenumbrüche`);
    });
  }
  if (text.glosses === null || typeof text.glosses !== "object" || Array.isArray(text.glosses)) {
    errors.push("glosses fehlt oder ist kein Objekt");
  } else {
    for (const [k, v] of Object.entries(text.glosses)) {
      for (const e of checkGloss(k, v, lang)) errors.push(`Eintrag "${k}": ${e}`);
    }
  }
  if (lang === "de") {
    if (!Array.isArray(text.stellen)) {
      errors.push("stellen fehlt oder ist keine Liste");
    } else {
      text.stellen.forEach((s, i) => {
        const ok = s !== null && typeof s === "object" && typeof s.key === "string"
          && Number.isInteger(s.p) && s.p >= 1 && typeof s.stelle === "string";
        if (!ok) errors.push(`Stelle ${i + 1}: key, p oder stelle ungültig`);
      });
    }
  } else if ("stellen" in text) {
    errors.push("stellen nur bei deutschen Texten");
  }
  return errors;
}

/** Kommt die Wendung als aufeinander folgende Wörter in einem Absatz vor? */
export function phraseOccurs(paragraphs, phraseKey) {
  const n = phraseKey.split(" ").length;
  for (const p of paragraphs) {
    const text = typeof p === "string" ? p : p.text;
    if (annotate(segment(text), (k) => k === phraseKey, n).some((s) => s.type === "phrase")) return true;
  }
  return false;
}

/**
 * Abdeckung: fehlende Wörter, Einträge ohne Vorkommen, Wendungen ohne Vorkommen, ungültige Stellen.
 * Deutsche Texte: Wendung ist jeder Schlüssel mit gültiger Stelle (auch ohne Leerzeichen, etwa „aufstehen“).
 */
export function coverage(text, baseWords) {
  const keys = new Set(keysOf(text.paragraphs));
  const glosses = text.glosses || {};
  const missing = [...keys].filter((k) => !has(glosses, k) && !has(baseWords, k)).sort();
  if (textLang(text) === "de") {
    const { gueltig, ungueltig } = pruefeStellen(text.paragraphs, text.stellen || [], (k) => has(glosses, k));
    const wendungen = new Set(gueltig.map((g) => g.key));
    const extra = [];
    const badPhrases = [];
    for (const k of Object.keys(glosses)) {
      if (wendungen.has(k)) continue;
      if (k.includes(" ")) badPhrases.push(k);
      else if (!keys.has(k)) extra.push(k);
    }
    return { missing, extra: extra.sort(), badPhrases: badPhrases.sort(), badStellen: ungueltig };
  }
  const extra = [];
  const badPhrases = [];
  for (const k of Object.keys(glosses)) {
    if (k.includes(" ")) {
      if (!phraseOccurs(text.paragraphs, k)) badPhrases.push(k);
    } else if (!keys.has(k)) {
      extra.push(k);
    }
  }
  return { missing, extra: extra.sort(), badPhrases: badPhrases.sort(), badStellen: [] };
}

/** Schema plus Abdeckung plus Zähler. Bei Schemafehlern wird die Abdeckung übersprungen. */
export function validateText(text, baseWords) {
  const errors = checkSchema(text);
  if (errors.length) return { errors, missing: [], extra: [], badPhrases: [], badStellen: [], wordCount: 0, glossCount: 0 };
  return {
    errors,
    ...coverage(text, baseWords),
    wordCount: countWords(text.paragraphs),
    glossCount: Object.keys(text.glosses).length,
  };
}

export function chunk(arr, size) {
  const out = [];
  for (let i = 0; i < arr.length; i += size) out.push(arr.slice(i, i + size));
  return out;
}

/** Kurzangaben eines Textes für die Bibliothek (index.json auf dem Server). */
export function indexEintrag(text, wordCount) {
  return {
    id: text.id, title: text.title, author: text.author, source: text.source, addedAt: text.addedAt,
    level: text.level, summary: text.summary, wordCount,
    translatedFrom: text.translatedFrom || "",
    lang: textLang(text),
  };
}
