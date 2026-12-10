// Reader: Bibliothek, Leseansicht, Popup. Angemeldet wird an der PIN-Tür von stilno.de.
import { segment, pruefeStellen } from "./tokenizer.js?v=5e85d2b0";
import { ladeIndex, ladeText, ladeWarteschlange, loescheEintrag, loescheText as loescheTextAufServer } from "./server.js?v=5e85d2b0";
import { openAddSheet } from "./add.js?v=5e85d2b0";
import { has, el, renderParagraph, popupEinrichten } from "./leser.js?v=5e85d2b0";

const bar = document.getElementById("bar");
const pfad = document.getElementById("pfad");
const main = document.getElementById("main");
const popup = document.getElementById("popup");

const store = {
  get(key, fallback = null) {
    try {
      const v = localStorage.getItem(key);
      return v === null ? fallback : v;
    } catch {
      return fallback;
    }
  },
  set(key, value) {
    try { localStorage.setItem(key, value); } catch { /* privater Modus */ }
  },
  del(key) {
    try { localStorage.removeItem(key); } catch { /* ignorieren */ }
  },
};

const state = {
  bereit: false, // Bibliothek geladen
  index: null,
  base: {},
  baseDe: null, // Grundliste für deutsche Texte, geladen beim ersten deutschen Text
  texts: new Map(), // id -> Text (nur im Speicher)
  fontSize: 19,
  current: null, // { id, title, glosses, lang } in der Leseansicht
  queue: [], // Warteschlangen-Einträge, je { file, kind, ... }
};

// ---------- Hilfen ----------

function domainOf(source) {
  try {
    return new URL(source).hostname.replace(/^www\./, "");
  } catch {
    return source;
  }
}

function formatDate(iso) {
  const d = new Date(`${iso}T00:00:00`);
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleDateString("de-DE", { day: "2-digit", month: "2-digit", year: "numeric" });
}

function formatWords(n) {
  return `${n.toLocaleString("de-DE")} Wörter · ca. ${Math.max(1, Math.round(n / 200))} Min`;
}

function sourceLink(source) {
  if (/^https?:\/\//.test(source)) return el("a", { href: source, target: "_blank", rel: "noopener", text: domainOf(source) });
  return el("span", { text: source });
}

async function fetchJson(url) {
  try {
    const r = await fetch(url, { cache: "no-store" });
    if (!r.ok) return null;
    return await r.json();
  } catch {
    return null;
  }
}

// ---------- Farbschema und Schriftgröße ----------

function applyTheme() {
  const t = store.get("reader.theme");
  if (t === "light" || t === "dark") document.documentElement.dataset.theme = t;
  else delete document.documentElement.dataset.theme;
}

function isDark() {
  const t = document.documentElement.dataset.theme;
  if (t) return t === "dark";
  return matchMedia("(prefers-color-scheme: dark)").matches;
}

function toggleTheme() {
  store.set("reader.theme", isDark() ? "light" : "dark");
  applyTheme();
  renderBar();
}

function applyFontSize() {
  document.documentElement.style.setProperty("--font-size", `${state.fontSize}px`);
}

function changeFontSize(delta) {
  state.fontSize = Math.min(27, Math.max(15, state.fontSize + delta));
  store.set("reader.fontSize", String(state.fontSize));
  applyFontSize();
}

// ---------- Kopfzeile ----------

/** Brotkrumen „stilno › Englisch lesen › <Titel>“ wie in den anderen Projekten auf stilno.de. */
function renderPfad() {
  pfad.hidden = !state.bereit;
  const teile = [el("a", { href: "/", text: "stilno" }), " › "];
  if (state.current) teile.push(el("a", { href: "#/", text: "Englisch lesen" }), " › ", state.current.title);
  else teile.push("Englisch lesen");
  pfad.replaceChildren(el("span", { class: "pfad-zeile" }, teile));
  pfad.classList.toggle("library", !state.current);
}

function renderBar() {
  renderPfad();
  bar.replaceChildren();
  if (!state.bereit) return;
  const themeBtn = el("button", {
    class: "theme",
    "aria-label": isDark() ? "Hellen Modus einschalten" : "Dunklen Modus einschalten",
    title: "Hell / Dunkel",
    onclick: toggleTheme,
    text: isDark() ? "☀" : "☾",
  });
  if (state.current) {
    bar.append(
      el("button", { class: "back", "aria-label": "Zurück zur Bibliothek", onclick: () => { location.hash = "#/"; }, text: "‹ Zurück" }),
      el("span", { class: "title", text: state.current.title }),
      el("button", { class: "a-minus", "aria-label": "Schrift kleiner", onclick: () => changeFontSize(-2), text: "A−" }),
      el("button", { class: "a-plus", "aria-label": "Schrift größer", onclick: () => changeFontSize(2), text: "A+" }),
      themeBtn,
    );
  } else {
    bar.append(el("span", { class: "title", text: "Englisch lesen" }));
    bar.append(el("button", {
      class: "add",
      "aria-label": "Text oder Link hinzufügen",
      title: "Hinzufügen",
      text: "+",
      onclick: () => openAddSheet({
        onDone: async (modus, sprache) => {
          renderMessage(
            modus === "url" ? "Link gespeichert." : "Text gespeichert.",
            sprache === "uebersetzen"
              ? "Er steht in der Warteschlange und wird zuerst ins Englische übersetzt. Das macht /add-text in Claude Code."
              : sprache === "de"
                ? "Er steht in der Warteschlange und wird auf Deutsch vorbereitet."
                : "Er steht jetzt in der Warteschlange. In Claude Code holt /add-text ihn ab und übersetzt ihn.",
          );
          await loadQueue();
          setTimeout(() => { if (!state.current) renderLibrary(); }, 1400);
        },
      }),
    }));
    bar.append(themeBtn);
  }
}

// ---------- Start ----------

async function boot() {
  applyTheme();
  state.fontSize = Number(store.get("reader.fontSize", "19")) || 19;
  applyFontSize();
  let index;
  let base;
  try {
    [index, base] = await Promise.all([ladeIndex(), fetchJson("base-words.json")]);
  } catch (e) {
    renderMessage("Die Bibliothek ist nicht erreichbar.", e.message);
    return;
  }
  state.base = base || {};
  state.index = index;
  state.bereit = true;
  route();
  refreshQueue();
}

/** Warteschlange nachladen und die Bibliothek auffrischen, falls sie gerade offen ist. */
async function refreshQueue() {
  await loadQueue();
  if (!state.current && state.bereit) renderLibrary();
}

async function reloadIndex() {
  state.index = await ladeIndex();
}

function renderMessage(title, detail = "") {
  state.current = null;
  pop.close();
  renderBar();
  main.className = "view";
  main.replaceChildren(el("div", { class: "msg" }, [el("p", { text: title }), detail ? el("p", { text: detail }) : null]));
}

// ---------- Routing ----------

function route() {
  if (!state.bereit) return;
  pop.close();
  const t = location.hash.match(/^#\/t\/([A-Za-z0-9-]+)$/);
  if (t) return renderText(t[1]);
  const q = location.hash.match(/^#\/q\/([A-Za-z0-9.-]+)$/);
  if (q) return renderQueued(q[1]);
  renderLibrary();
}

// ---------- Warteschlange ----------

/** Holt die Warteschlange vom Server. Fehler sind kein Drama. */
async function loadQueue() {
  try {
    state.queue = await ladeWarteschlange();
  } catch {
    state.queue = [];
  }
}

/** Löscht einen fertigen Text sofort und endgültig, auf allen Geräten. */
async function loescheText(id) {
  await loescheTextAufServer(id);
  state.texts.delete(id);
  await reloadIndex();
}

/** Entfernt einen Warteschlangen-Eintrag sofort und endgültig. */
async function loescheWarteschlangenEintrag(eintrag) {
  await loescheEintrag(eintrag.file);
}

/**
 * Baut den Löschen-Knopf einer Karte. Erster Klick fragt nach, zweiter löscht.
 * `ausfuehren` ist die eigentliche Löschung, `was` erscheint in der Rückfrage.
 */
function loeschKnopf(was, ausfuehren) {
  const leiste = el("div", { class: "kartenaktion" });
  const zeigeFrage = () => {
    leiste.replaceChildren(
      el("span", { class: "frage", text: `${was} löschen?` }),
      el("button", {
        type: "button",
        class: "gefahr",
        text: "Löschen",
        onclick: async (ev) => {
          ev.preventDefault();
          ev.stopPropagation();
          const knopf = ev.currentTarget;
          knopf.disabled = true;
          knopf.textContent = "Lösche…";
          try {
            await ausfuehren();
            await loadQueue();
            renderLibrary();
          } catch (e) {
            leiste.replaceChildren(el("span", { class: "frage fehler", text: e.message }));
          }
        },
      }),
      el("button", {
        type: "button",
        class: "abbrechen",
        text: "Abbrechen",
        onclick: (ev) => {
          ev.preventDefault();
          ev.stopPropagation();
          zeigeStart();
        },
      }),
    );
  };
  const zeigeStart = () => {
    leiste.replaceChildren(el("button", {
      type: "button",
      class: "loeschen",
      "aria-label": `${was} löschen`,
      title: "Löschen",
      text: "Löschen",
      onclick: (ev) => {
        ev.preventDefault();
        ev.stopPropagation();
        zeigeFrage();
      },
    }));
  };
  zeigeStart();
  return leiste;
}

/** Absätze aus eingefügtem Text: an Leerzeilen trennen. */
function bodyToParagraphs(body) {
  return body
    .split(/\n\s*\n/)
    .map((s) => s.replace(/\s+/g, " ").trim())
    .filter(Boolean)
    .map((text) => ({ type: "p", text }));
}

async function renderQueued(file) {
  const eintrag = state.queue.find((e) => e.file === file);
  if (!eintrag || eintrag.kind !== "text") {
    main.className = "view";
    main.replaceChildren(el("div", { class: "msg" }, [
      el("p", { text: "Dieser Eintrag ist nicht lesbar." }),
      el("p", {}, [el("a", { href: "#/", text: "Zurück zur Bibliothek" })]),
    ]));
    return;
  }
  const titel = eintrag.title || "Ohne Titel";
  const lang = eintrag.lang === "de" ? "de" : "en";
  if (lang === "de") await ladeBaseDe();
  if (location.hash !== `#/q/${file}`) return; // inzwischen woanders
  state.current = { id: `q/${file}`, title: titel, glosses: {}, lang };
  renderBar();
  const paragraphs = bodyToParagraphs(eintrag.body);
  main.className = "view";
  main.replaceChildren(el("article", { class: "article" }, [
    el("h1", { text: titel }),
    el("div", { class: "meta byline" }, [
      lang === "de" ? sprachSchild() : null,
      wartetSchild(eintrag, "noch nicht übersetzt"),
      el("span", { text: formatWords(paragraphs.reduce((n, p) => n + segment(p.text).filter((s) => s.type === "word").length, 0)) }),
    ]),
    el("p", { class: "hinweis", text: eintrag.status === "fehler"
      ? "Die Übersetzung ist fehlgeschlagen. Um es noch einmal zu versuchen, den Eintrag löschen und den Text neu einfügen."
      : lang === "de"
        ? "Die englischen Bedeutungen fehlen noch. Häufige Wörter kommen aus der Grundliste. Claude bereitet den Text auf dem Server von selbst vor."
        : eintrag.translate
        ? `Dieser Text ist noch auf Deutsch. Claude überträgt ihn auf dem Server von selbst ins Englische (Niveau ${eintrag.targetLevel || "B2"}) und übersetzt dann jedes Wort.`
        : "Die Übersetzungen fehlen noch. Häufige Wörter kommen aus der Grundliste. Claude übersetzt den Text auf dem Server von selbst." }),
    ...paragraphs.map((p) => renderParagraph(p, () => false)),
  ]));
  restoreScroll(`q/${file}`);
}

/** Schild für deutsche Texte. */
const sprachSchild = () => el("span", { class: "badge sprache", text: "Deutsch" });

/** Grundliste für deutsche Texte einmal laden; fehlt sie, gibt es eben nur die Einträge des Textes. */
async function ladeBaseDe() {
  if (state.baseDe) return;
  try {
    state.baseDe = (await fetchJson("base-words-de.json")) || {};
  } catch {
    state.baseDe = {};
  }
}

/** Schild eines Eintrags: Status des Arbeiters, sonst was noch geschieht. */
function wartetSchild(e, sonst) {
  // „arbeit“ nur, solange der Lauf plausibel noch läuft (wie ARBEIT_HAENGT in api.php); ein toter Lauf zeigt das Warteschild
  if (e.status === "arbeit" && Date.now() / 1000 - (e.seit || 0) < 3 * 3600) return el("span", { class: "badge wartet", text: "wird übersetzt …" });
  if (e.status === "fehler") return el("span", { class: "badge fehler", text: `fehlgeschlagen: ${e.grund || "ohne Angabe"}` });
  return el("span", { class: "badge wartet", text: e.translate ? `wird ins Englische übersetzt, ${e.targetLevel || "B2"}` : sonst });
}

/** Karten für die Warteschlange unterhalb der fertigen Texte. */
function queueCards() {
  if (!state.queue.length) return [];
  const karten = state.queue.map((e) => {
    if (e.kind === "text") {
      const titel = e.title || "Ohne Titel";
      return el("a", { class: "card wartend", href: `#/q/${e.file}` }, [
        el("h2", { text: titel }),
        el("div", { class: "meta" }, [
          e.lang === "de" ? sprachSchild() : null,
          wartetSchild(e, "noch nicht übersetzt"),
          el("span", { text: formatDate(e.addedAt.slice(0, 10)) }),
        ]),
        el("p", { text: e.body.replace(/\s+/g, " ").slice(0, 140) + (e.body.length > 140 ? "…" : "") }),
        loeschKnopf("Eintrag", () => loescheWarteschlangenEintrag(e)),
      ]);
    }
    return el("div", { class: "card wartend" }, [
      el("h2", { text: domainOf(e.url) }),
      el("div", { class: "meta" }, [
        e.lang === "de" ? sprachSchild() : null,
        wartetSchild(e, "wartet auf Verarbeitung"),
        el("span", { text: formatDate(e.addedAt.slice(0, 10)) }),
      ]),
      el("p", { class: "url", text: e.url }),
      loeschKnopf("Eintrag", () => loescheWarteschlangenEintrag(e)),
    ]);
  });
  return [el("h2", { class: "abschnitt", text: "Warteschlange" }), ...karten];
}

// ---------- Bibliothek ----------

function renderLibrary() {
  state.current = null;
  renderBar();
  main.className = "view library";
  const texts = (state.index && state.index.texts) || [];
  const cards = texts.map((t) => el("a", { class: "card", href: `#/t/${t.id}` }, [
    el("h2", { text: t.title }),
    el("div", { class: "meta" }, [
      t.author ? el("span", { text: t.author }) : null,
      t.source ? el("span", { text: domainOf(t.source) }) : null,
      t.child ? el("span", { class: "badge kind", text: `für ${t.child}` }) : null,
      el("span", { class: "badge", text: t.level }),
      t.translatedFrom ? el("span", { class: "badge uebersetzt", text: `aus dem ${t.translatedFrom}` }) : null,
      t.lang === "de" ? sprachSchild() : null,
      el("span", { text: formatWords(t.wordCount) }),
      el("span", { text: formatDate(t.addedAt) }),
    ]),
    t.summary ? el("p", { text: t.summary }) : null,
    // Texte der Lernplattform Schule blendet ihr Elternbereich aus; hier gibt es für sie kein Löschen.
    t.child ? null : loeschKnopf("Text", () => loescheText(t.id)),
  ]));
  const leer = cards.length === 0 && queueCards().length === 0;
  main.replaceChildren(
    el("h1", { text: "Bibliothek" }),
    ...(leer ? [el("p", { class: "msg", text: "Noch keine Texte. Tippe oben auf + oder lege in Claude Code mit /add-text einen an." })] : cards),
    ...queueCards(),
    el("div", { class: "footer" }, [
      el("a", { class: "link-muted", href: "/", text: "Alle Projekte" }),
      el("a", { class: "link-muted", href: "/_tor/abmelden", text: "Abmelden" }),
    ]),
  );
  window.scrollTo(0, 0);
}

// ---------- Leseansicht ----------

async function loadText(id) {
  if (state.texts.has(id)) return state.texts.get(id);
  const text = await ladeText(id);
  state.texts.set(id, text);
  return text;
}

async function renderText(id) {
  const meta = ((state.index && state.index.texts) || []).find((t) => t.id === id);
  main.className = "view";
  main.replaceChildren(el("p", { class: "msg", text: "Lade…" }));
  let text;
  try {
    text = await loadText(id);
  } catch (e) {
    state.current = null;
    renderBar();
    main.replaceChildren(el("div", { class: "msg" }, [
      el("p", { text: e.message }),
      el("p", {}, [el("a", { href: "#/", text: "Zurück zur Bibliothek" })]),
    ]));
    return;
  }
  const lang = text.lang === "de" ? "de" : "en";
  if (lang === "de") await ladeBaseDe();
  if (location.hash !== `#/t/${id}`) return; // inzwischen woanders
  state.current = { id, title: text.title, glosses: text.glosses || {}, lang };
  renderBar();
  const hasKey = (k) => has(state.current.glosses, k);
  // Deutsche Texte: gültige Stellen je Absatz (p zählt ab 1); ungültige ignoriert der Reader still
  let stellenJeAbsatz = null;
  if (lang === "de") {
    stellenJeAbsatz = text.paragraphs.map(() => []);
    const { gueltig } = pruefeStellen(text.paragraphs, Array.isArray(text.stellen) ? text.stellen : [], hasKey);
    for (const g of gueltig) stellenJeAbsatz[g.p - 1].push({ id: `${g.p}-${g.index}`, key: g.key, words: g.words });
  }
  const hervorheben = new Set(Array.isArray(text.hervorheben) ? text.hervorheben : []);
  const article = el("article", { class: "article" }, [
    el("h1", { text: text.title }),
    el("div", { class: "meta byline" }, [
      text.author ? el("span", { text: text.author }) : null,
      text.source ? sourceLink(text.source) : null,
      text.child ? el("span", { class: "badge kind", text: `für ${text.child}` }) : null,
      el("span", { class: "badge", text: text.level }),
      text.translatedFrom ? el("span", { class: "badge uebersetzt", text: `aus dem ${text.translatedFrom} übersetzt` }) : null,
      lang === "de" ? sprachSchild() : null,
      meta ? el("span", { text: formatWords(meta.wordCount) }) : null,
    ]),
    ...text.paragraphs.map((p, i) => renderParagraph(p, hasKey, hervorheben, stellenJeAbsatz ? stellenJeAbsatz[i] : null)),
  ]);
  main.replaceChildren(article);
  restoreScroll(id);
}

// ---------- Leseposition ----------

let scrollTimer = 0;
window.addEventListener("scroll", () => {
  if (!state.current || scrollTimer) return;
  scrollTimer = setTimeout(() => {
    scrollTimer = 0;
    if (!state.current) return;
    const max = document.documentElement.scrollHeight - window.innerHeight;
    if (max > 0) store.set(`reader.pos.${state.current.id}`, (window.scrollY / max).toFixed(4));
  }, 250);
}, { passive: true });

function restoreScroll(id) {
  const frac = Number(store.get(`reader.pos.${id}`, "0"));
  requestAnimationFrame(() => {
    const max = document.documentElement.scrollHeight - window.innerHeight;
    window.scrollTo(0, frac > 0 && max > 0 ? frac * max : 0);
  });
}

// ---------- Popup ----------
// Der Popup-Code liegt in leser.js (gemeinsam mit der öffentlichen Leseseite).

// Englische Texte zeigen de, deutsche Texte en; ein deutscher Text zeigt nie eine deutsche Bedeutung.
const pop = popupEinrichten(main, popup, (key) => {
  const deutsch = state.current && state.current.lang === "de";
  const grund = deutsch ? state.baseDe || {} : state.base;
  let g = null;
  if (state.current && has(state.current.glosses, key)) g = state.current.glosses[key];
  else if (has(grund, key)) g = grund[key];
  const bedeutung = g && (deutsch ? g.en : g.de);
  if (typeof bedeutung !== "string" || bedeutung === "") return null;
  return { bedeutung, base: g.base || "", pos: g.pos || "", note: g.note || "" };
});

window.addEventListener("hashchange", route);

boot();
