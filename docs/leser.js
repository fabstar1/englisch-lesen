// Lesecode: Darstellung der Absätze und Wort-Popup.
import { segment, annotate, annotateStellen } from "./tokenizer.js?v=64bb5b56";

export const has = (obj, key) => obj !== null && typeof obj === "object" && Object.hasOwn(obj, key);
export const isNarrow = () => matchMedia("(max-width: 699px)").matches;

/** Element bauen: el("a", { class: "x", href: "#", text: "Hi", onclick: fn }, [kinder]) */
export function el(tag, attrs = {}, children = []) {
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (k === "class") node.className = v;
    else if (k === "text") node.textContent = v;
    else if (k.startsWith("on")) node.addEventListener(k.slice(2), v);
    else node.setAttribute(k, v);
  }
  for (const c of [].concat(children)) if (c !== null && c !== undefined) node.append(c);
  return node;
}

/**
 * Absatz darstellen: jedes Wort und jede Wendung wird antippbar; Schlüssel aus hervorheben bekommen die Klasse "v".
 * Mit stellen (deutsche Texte, auch leer) kommen Wendungen nur aus den Stellen; Teile einer Stelle tragen data-stelle.
 */
export function renderParagraph(p, hasKey, hervorheben = new Set(), stellen = null) {
  const frag = document.createDocumentFragment();
  const segs = stellen ? annotateStellen(segment(p.text), stellen) : annotate(segment(p.text), hasKey);
  for (const seg of segs) {
    if (seg.type === "word" || seg.type === "phrase") {
      const klasse = (seg.type === "phrase" ? "w phrase" : "w") + (hervorheben.has(seg.key) ? " v" : "");
      const attrs = { class: klasse, "data-key": seg.key, text: seg.text };
      if (seg.stelle) attrs["data-stelle"] = seg.stelle;
      frag.append(el("span", attrs));
    } else {
      frag.append(seg.text);
    }
  }
  if (p.type === "h2") return el("h2", {}, [frag]);
  if (p.type === "quote") return el("blockquote", {}, [el("p", {}, [frag])]);
  return el("p", {}, [frag]);
}

// ---------- Popup ----------
// Öffnet nur per Klick oder Tippen, auf allen Geräten gleich. Kein Hover.

/**
 * Wort-Popup einrichten. lookup(key) liefert { bedeutung, base, pos, note } oder null. Gibt { close } zurück.
 * Gehört das Wort zu einer Stelle (data-stelle), werden alle Teile der Stelle hervorgehoben.
 */
export function popupEinrichten(main, popup, lookup) {
  let offen = null; // { span, teile } des gerade geöffneten Popups

  const teileVon = (span) => (span.dataset.stelle
    ? [...main.querySelectorAll(`.w[data-stelle="${CSS.escape(span.dataset.stelle)}"]`)]
    : [span]);

  function fillPopup(span, teile) {
    const g = lookup(span.dataset.key);
    popup.replaceChildren();
    if (isNarrow()) popup.append(el("button", { class: "pop-close", "aria-label": "Schließen", onclick: close, text: "×" }));
    const wort = teile.map((t) => t.textContent).join(" … ");
    const head = el("div", { class: "pop-head" }, [el("span", { class: "pop-word", text: wort })]);
    if (g && g.base) head.append(el("span", { class: "pop-base", text: `(${g.base})` }));
    if (g && g.pos) head.append(el("span", { class: "badge", text: g.pos }));
    popup.append(head);
    if (g) {
      popup.append(el("div", { class: "pop-de", text: g.bedeutung }));
      if (g.note) popup.append(el("div", { class: "pop-note", text: g.note }));
    } else {
      popup.append(el("div", { class: "pop-de muted", text: "Keine Übersetzung gespeichert." }));
    }
  }

  function positionPopup(span) {
    const r = span.getBoundingClientRect();
    const pw = popup.offsetWidth;
    const ph = popup.offsetHeight;
    const margin = 8;
    const gap = 8;
    let left = r.left + r.width / 2 - pw / 2;
    left = Math.max(margin, Math.min(left, window.innerWidth - pw - margin));
    let top = r.bottom + gap;
    if (top + ph > window.innerHeight - margin && r.top - gap - ph >= margin) top = r.top - gap - ph;
    popup.style.left = `${Math.round(left)}px`;
    popup.style.top = `${Math.round(top)}px`;
  }

  function open(span) {
    if (offen) for (const t of offen.teile) t.classList.remove("active");
    const teile = teileVon(span);
    fillPopup(span, teile);
    for (const t of teile) t.classList.add("active");
    offen = { span, teile };
    popup.hidden = false;
    if (isNarrow()) {
      popup.style.left = "";
      popup.style.top = "";
    } else {
      positionPopup(span);
    }
  }

  function close() {
    if (!offen) return;
    for (const t of offen.teile) t.classList.remove("active");
    offen = null;
    popup.hidden = true;
  }

  main.addEventListener("click", (ev) => {
    const span = ev.target.closest(".w");
    if (!span) return;
    ev.stopPropagation();
    // Dasselbe Wort (oder ein Teil derselben Wendung) noch einmal antippen schließt das Popup.
    if (offen && offen.teile.includes(span)) {
      close();
      return;
    }
    open(span);
  });

  document.addEventListener("click", (ev) => {
    if (!offen || popup.contains(ev.target)) return;
    close();
  });

  document.addEventListener("keydown", (ev) => {
    if (ev.key === "Escape") close();
  });

  window.addEventListener("resize", () => {
    if (offen && !isNarrow()) positionPopup(offen.span);
  });

  return { close };
}
