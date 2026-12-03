// Formular zum Hinzufügen: eine URL oder ein eingefügter Text landen in der
// Warteschlange auf dem Server. Claude Code übersetzt sie später.
import { hinzufuegen } from "./server.js?v=5f172039";

/** Element bauen, wie in app.js. */
function el(tag, attrs = {}, children = []) {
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

/** Zeigt das Formular. onDone() wird nach erfolgreichem Speichern gerufen. */
export function openAddSheet({ onDone }) {
  const vorhandene = document.getElementById("addsheet");
  if (vorhandene) vorhandene.remove();

  const status = el("p", { class: "error" });
  const urlFeld = el("input", { type: "url", inputmode: "url", autocomplete: "off", placeholder: "https://…" });
  const titelFeld = el("input", { type: "text", autocomplete: "off", placeholder: "Titel (darf leer bleiben)" });
  const textFeld = el("textarea", { rows: "7", placeholder: "Text hier einfügen" });
  const speichern = el("button", { class: "btn", type: "submit", text: "Speichern" });

  // Deutsche Quelle: wird zuerst ins Englische übersetzt, dann wie üblich verglost.
  const uebersetzen = el("input", { type: "checkbox", id: "uebersetzen" });
  const niveau = el("select", { id: "niveau", hidden: "" }, [
    el("option", { value: "A2", text: "A2, sehr einfach" }),
    el("option", { value: "B1", text: "B1, einfach" }),
    el("option", { value: "B2", text: "B2, mittel" }),
    el("option", { value: "C1", text: "C1, anspruchsvoll" }),
  ]);
  niveau.value = "B2";
  const uebersetzenBereich = el("div", { class: "schalter" }, [
    el("label", { for: "uebersetzen" }, [uebersetzen, el("span", { text: " Quelle ist deutsch, ins Englische übersetzen" })]),
    el("div", { class: "niveauzeile", hidden: "" }, [el("label", { for: "niveau", text: "Englisch-Niveau: " }), niveau]),
  ]);
  uebersetzen.addEventListener("change", () => {
    uebersetzenBereich.querySelector(".niveauzeile").hidden = !uebersetzen.checked;
    niveau.hidden = !uebersetzen.checked;
  });

  let modus = "url";
  const urlBereich = el("div", {}, [urlFeld]);
  const textBereich = el("div", { hidden: "" }, [titelFeld, textFeld]);
  const tabUrl = el("button", { type: "button", class: "tab aktiv", text: "Link" });
  const tabText = el("button", { type: "button", class: "tab", text: "Text" });
  const wechseln = (neu) => {
    modus = neu;
    tabUrl.classList.toggle("aktiv", neu === "url");
    tabText.classList.toggle("aktiv", neu === "text");
    urlBereich.hidden = neu !== "url";
    textBereich.hidden = neu !== "text";
    status.textContent = "";
    (neu === "url" ? urlFeld : textFeld).focus();
  };
  tabUrl.addEventListener("click", () => wechseln("url"));
  tabText.addEventListener("click", () => wechseln("text"));

  const formular = el("form", {
    class: "addform",
    onsubmit: async (ev) => {
      ev.preventDefault();
      status.textContent = "";
      const eintrag = { kind: modus };
      if (uebersetzen.checked) {
        eintrag.translate = true;
        eintrag.targetLevel = niveau.value;
      }
      if (modus === "url") {
        const url = urlFeld.value.trim();
        if (!/^https?:\/\/\S+$/.test(url)) {
          status.textContent = "Das sieht nicht nach einer Adresse aus.";
          return;
        }
        eintrag.url = url;
      } else {
        const body = textFeld.value.trim();
        if (body.length < 40) {
          status.textContent = "Der Text ist sehr kurz. Bitte mehr einfügen.";
          return;
        }
        eintrag.title = titelFeld.value.trim();
        eintrag.body = body;
      }
      speichern.disabled = true;
      speichern.textContent = "Speichere…";
      try {
        await hinzufuegen(eintrag);
        schliessen();
        onDone(modus, uebersetzen.checked);
      } catch (e) {
        status.textContent = e.message;
        speichern.disabled = false;
        speichern.textContent = "Speichern";
      }
    },
  }, [
    el("div", { class: "tabs" }, [tabUrl, tabText]),
    urlBereich,
    textBereich,
    uebersetzenBereich,
    speichern,
    status,
    el("p", { class: "klein", text: "In Claude Code holt /add-text den Eintrag ab und übersetzt ihn." }),
  ]);

  const blatt = el("div", { class: "sheet", id: "addsheet" }, [
    el("div", { class: "sheet-inner" }, [
      el("div", { class: "sheet-kopf" }, [
        el("h2", { text: "Hinzufügen" }),
        el("button", { type: "button", class: "pop-close", "aria-label": "Schließen", onclick: () => schliessen(), text: "×" }),
      ]),
      formular,
    ]),
  ]);
  blatt.addEventListener("click", (ev) => {
    if (ev.target === blatt) schliessen();
  });

  function schliessen() {
    document.removeEventListener("keydown", beiEscape);
    blatt.remove();
  }
  function beiEscape(ev) {
    if (ev.key === "Escape") schliessen();
  }
  document.addEventListener("keydown", beiEscape);
  document.body.append(blatt);
  wechseln("url");
}
