// Zugriff auf api.php. Angemeldet ist das Gerät über die PIN-Tür von stilno.de (Cookie).
const API = "api.php";

async function anfrage(url, optionen = {}) {
  let r;
  try {
    r = await fetch(url, { cache: "no-store", credentials: "same-origin", ...optionen });
  } catch {
    throw new Error("Keine Verbindung zum Server. Ist das Gerät online?");
  }
  if (r.status === 401) {
    // Anmeldung abgelaufen: Neu laden zeigt die PIN-Seite, danach geht es hierher zurück.
    location.reload();
    throw new Error("Bitte neu anmelden.");
  }
  if (!r.ok) {
    let meldung = "";
    try { meldung = (await r.json()).fehler; } catch { /* keine JSON-Antwort */ }
    throw new Error(meldung || `Der Server meldet Fehler ${r.status}.`);
  }
  return r.json();
}

const senden = (aktion, daten) => anfrage(`${API}?a=${aktion}`, {
  method: "POST",
  headers: { "Content-Type": "application/json" },
  body: JSON.stringify(daten),
});

export const ladeIndex = () => anfrage(`${API}?a=index`);
export const ladeText = (id) => anfrage(`${API}?a=text&id=${encodeURIComponent(id)}`);
export const ladeWarteschlange = () => anfrage(`${API}?a=queue`);
export const hinzufuegen = (eintrag) => senden("add", eintrag);
export const loescheEintrag = (file) => senden("queue-delete", { file });
export const loescheText = (id) => senden("text-delete", { id });
