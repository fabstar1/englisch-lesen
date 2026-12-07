// Tokenizer, geteilt zwischen Browser (docs/app.js) und Node (tools/).
// Ein Wort: Buchstaben/Ziffern, optional mit inneren Apostrophen oder Bindestrichen.
const WORD_RE = /[\p{L}\p{N}]+(?:['’‘\-\u2010\u2011][\p{L}\p{N}]+)*/gu;
const LETTER_RE = /\p{L}/u;

/** Schlüssel für das Wörterbuch: Kleinschreibung, gerade Apostrophe, einfacher Bindestrich. */
export function normalizeKey(text) {
  return text.toLowerCase().replace(/[’‘]/g, "'").replace(/[\u2010\u2011]/g, "-");
}

/** Zerlegt einen Absatz lückenlos in Segmente vom Typ word, number oder other. */
export function segment(text) {
  const out = [];
  let last = 0;
  for (const m of text.matchAll(WORD_RE)) {
    if (m.index > last) out.push({ type: "other", text: text.slice(last, m.index) });
    const t = m[0];
    if (LETTER_RE.test(t)) out.push({ type: "word", text: t, key: normalizeKey(t) });
    else out.push({ type: "number", text: t });
    last = m.index + t.length;
  }
  if (last < text.length) out.push({ type: "other", text: text.slice(last) });
  return out;
}

/** n aufeinander folgende Wortsegmente ab i, getrennt durch je ein reines Leerraum-Segment. */
function wordRun(segments, i, n) {
  const words = [];
  let j = i;
  for (;;) {
    const s = segments[j];
    if (!s || s.type !== "word") return null;
    words.push(s);
    j++;
    if (words.length === n) return { words, end: j };
    const gap = segments[j];
    if (!gap || gap.type !== "other" || !/^\s+$/.test(gap.text)) return null;
    j++;
  }
}

/**
 * Fasst Wortfolgen zu Wendungen zusammen, wenn hasKey(zusammengesetzter Schlüssel) wahr ist.
 * Längster Treffer zuerst, von links nach rechts, keine Überlappung.
 */
export function annotate(segments, hasKey, maxWords = 4) {
  const out = [];
  let i = 0;
  while (i < segments.length) {
    const seg = segments[i];
    if (seg.type !== "word") {
      out.push(seg);
      i++;
      continue;
    }
    let hit = null;
    for (let n = maxWords; n >= 2 && !hit; n--) {
      const run = wordRun(segments, i, n);
      if (!run) continue;
      const key = run.words.map((w) => w.key).join(" ");
      if (hasKey(key)) hit = { run, key };
    }
    if (!hit) {
      out.push(seg);
      i++;
      continue;
    }
    out.push({
      type: "phrase",
      text: segments.slice(i, hit.run.end).map((s) => s.text).join(""),
      key: hit.key,
      parts: hit.run.words,
    });
    i = hit.run.end;
  }
  return out;
}

const textOf = (p) => (typeof p === "string" ? p : p.text);

/** Alle Wortschlüssel eines Textes, sortiert und eindeutig. */
export function keysOf(paragraphs) {
  const keys = new Set();
  for (const p of paragraphs) for (const s of segment(textOf(p))) if (s.type === "word") keys.add(s.key);
  return [...keys].sort();
}

/** Anzahl der Wortsegmente eines Textes. */
export function countWords(paragraphs) {
  let n = 0;
  for (const p of paragraphs) for (const s of segment(textOf(p))) if (s.type === "word") n++;
  return n;
}

// ---------- Stellen: getrennte Wendungen in deutschen Texten ----------
// Eine Stelle ist ein wörtlicher Auszug aus einem Absatz mit [[…]] um die Wörter, die zusammengehören.
// Gleiche Fassung in arbeiter/pruefung.php (pr_stelle_aufloesen, pr_stellen_pruefen), Fälle in tests/faelle/stellen.json.

const STELLE_MAX_ABSTAND = 13;
const fail = (grund) => ({ ok: false, grund });

/** Auszug zerlegen: Klartext und markierte Bereiche (Offsets im Klartext), oder null bei ungültigen Klammern. */
function stelleZerlegen(stelle) {
  let plain = "";
  let offen = -1;
  let last = 0;
  const bereiche = [];
  for (const m of stelle.matchAll(/\[\[|\]\]/g)) {
    plain += stelle.slice(last, m.index);
    last = m.index + 2;
    if (m[0] === "[[") {
      if (offen >= 0) return null;
      offen = plain.length;
    } else {
      if (offen < 0 || plain.slice(offen).trim() === "") return null;
      bereiche.push([offen, plain.length]);
      offen = -1;
    }
  }
  plain += stelle.slice(last);
  if (offen >= 0 || bereiche.length === 0) return null;
  return { plain, bereiche };
}

/** Löst eine Stelle in einem Absatz auf: Nummern der Wortsegmente (ab 0) oder ein Grund, warum nicht. */
export function resolveStelle(text, stelle) {
  const z = typeof stelle === "string" ? stelleZerlegen(stelle) : null;
  if (!z) return fail("Klammern ungültig");
  const pos = text.indexOf(z.plain);
  if (pos < 0) return fail("nicht gefunden");
  if (text.indexOf(z.plain, pos + 1) >= 0) return fail("mehrfach im Absatz");
  const woerter = [];
  let offset = 0;
  for (const s of segment(text)) {
    if (s.type === "word") woerter.push({ start: offset, ende: offset + s.text.length });
    offset += s.text.length;
  }
  const words = [];
  for (const [a, b] of z.bereiche) {
    const von = pos + a;
    const bis = pos + b;
    let drin = 0;
    for (let i = 0; i < woerter.length; i++) {
      const w = woerter[i];
      if (w.start >= bis || w.ende <= von) continue;
      if (w.start < von || w.ende > bis) return fail("nicht an Wortgrenze");
      words.push(i);
      drin++;
    }
    if (drin === 0) return fail("Klammern ungültig");
  }
  if (words.length < 2) return fail("weniger als 2 Wörter");
  if (words[words.length - 1] - words[0] > STELLE_MAX_ABSTAND) return fail("zu weit auseinander");
  return { ok: true, words };
}

/**
 * Prüft die Stellen eines Textes der Reihe nach. p zählt ab 1. Eine Stelle, die ein Wort mit einer früheren
 * gültigen Stelle desselben Absatzes teilt, ist ungültig.
 */
export function pruefeStellen(paragraphs, stellen, hatEintrag) {
  const gueltig = [];
  const ungueltig = [];
  const belegt = new Map();
  stellen.forEach((s, index) => {
    const key = s && typeof s.key === "string" ? s.key : "";
    const p = s ? s.p : undefined;
    if (!hatEintrag(key)) return ungueltig.push({ index, key, grund: "kein Eintrag" });
    if (!Number.isInteger(p) || p < 1 || p > paragraphs.length) return ungueltig.push({ index, key, grund: "Absatz fehlt" });
    const r = resolveStelle(textOf(paragraphs[p - 1]), s.stelle);
    if (!r.ok) return ungueltig.push({ index, key, grund: r.grund });
    if (!belegt.has(p)) belegt.set(p, new Set());
    const set = belegt.get(p);
    if (r.words.some((w) => set.has(w))) return ungueltig.push({ index, key, grund: "überschneidet sich" });
    for (const w of r.words) set.add(w);
    gueltig.push({ index, key, p, words: r.words });
  });
  return { gueltig, ungueltig };
}

/**
 * Fasst die Wörter gültiger Stellen zu Wendungs-Segmenten zusammen (deutsche Texte).
 * stellen: [{ id, key, words }] mit Wortnummern wie resolveStelle. Teile derselben Stelle, die nur durch
 * Leerraum getrennt sind, werden ein Segment; getrennte Teile sind je ein Segment mit derselben stelle-Id.
 */
export function annotateStellen(segments, stellen) {
  const zuStelle = new Map();
  for (const s of stellen) for (const w of s.words) zuStelle.set(w, s);
  if (zuStelle.size === 0) return segments;
  const out = [];
  let wortNr = -1;
  for (let i = 0; i < segments.length; i++) {
    const seg = segments[i];
    if (seg.type !== "word") {
      out.push(seg);
      continue;
    }
    wortNr++;
    const st = zuStelle.get(wortNr);
    if (!st) {
      out.push(seg);
      continue;
    }
    const parts = [seg];
    let text = seg.text;
    // Folgt nach reinem Leerraum das nächste Wort derselben Stelle, gehört es in dasselbe Segment
    while (segments[i + 1]?.type === "other" && /^\s+$/.test(segments[i + 1].text)
      && segments[i + 2]?.type === "word" && zuStelle.get(wortNr + 1) === st) {
      text += segments[i + 1].text + segments[i + 2].text;
      parts.push(segments[i + 2]);
      i += 2;
      wortNr++;
    }
    out.push({ type: "phrase", text, key: st.key, stelle: st.id, parts });
  }
  return out;
}
