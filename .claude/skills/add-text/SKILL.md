---
name: add-text
description: Legt einen Text für den Reader an (aus URL, Datei oder eingefügtem Text), übersetzt jedes Wort im Kontext ins Deutsche, prüft und veröffentlicht ihn auf dem Server. Deutsche Quellen werden entweder auf Deutsch gelesen (englische Bedeutung beim Antippen) oder zuvor ins Englische übertragen. Ohne Argument wird die Warteschlange vom Handy abgearbeitet. Nutzen, wenn der Nutzer einen Text hinzufügen, importieren oder übersetzen lassen will.
---

# Text hinzufügen

Eingabe (Argument oder Nachricht des Nutzers): eine URL, ein Dateipfad oder direkt eingefügter Text, auf Englisch oder auf Deutsch. Ist die Quelle deutsch, gibt es zwei Wege: auf Deutsch lesen, mit englischer Bedeutung beim Antippen (siehe „Deutsche Texte lesen"), oder zuerst ins Englische übertragen (siehe „Deutsche Quellen"). Bei einer deutschen Quelle ohne ausdrückliche Ansage einmal kurz nachfragen, welcher Weg, und beim Übertragen auf welchem Niveau. Alle Befehle aus dem Projektstamm ausführen. Datum = heute als JJJJ-MM-TT.

**Ohne Argument: die Warteschlange abarbeiten** (siehe unten). Nur wenn die Warteschlange leer ist und kein Argument kam, nachfragen, was hinzugefügt werden soll.

## Warteschlange abarbeiten (Aufruf ohne Argument)

Normalerweise erledigt das der Arbeiter auf dem Server von selbst (README, „Arbeiter auf dem Server“). Am Rechner ist das der Notweg und nimmt nur Einträge mit `status: "fehler"` (den `grund` lesen und dem Nutzer nennen), dazu offene Einträge ohne Status, aber nur wenn der Nutzer sagt, dass der Arbeiter steht. Einträge mit `status: "arbeit"` nie nehmen, auch nicht, wenn sie alt aussehen: an denen arbeitet der Server, und ein hängender wird dort nach drei Stunden von selbst wieder offen.

Die Seite legt unterwegs Links und Texte in der Warteschlange auf dem Server ab (www.stilno.de/englisch-lesen). Die Werkzeuge erreichen sie über SSH (`tools/server.mjs`). So werden sie verarbeitet:

1. `node tools/queue.mjs list` liefert ein JSON-Array. Leer: dem Nutzer sagen, dass nichts wartet, und aufhören. Scheitert der Aufruf an SSH, den Fehler nennen und aufhören.
2. Für jeden Eintrag den Ablauf unten ausführen:
   - `kind: "url"` wie eine URL behandeln (Schritt 1 „Beschaffen").
   - `kind: "text"` wie eingefügten Text behandeln. `title` als Titel nehmen; ist er leer, einen passenden aus dem Inhalt bilden. `body` sind die Absätze, getrennt durch Leerzeilen.
   - **Ist `translate` gesetzt, zuerst ins Englische übertragen** (siehe „Deutsche Quellen" unten), danach normal weiter.
   - **Ist `lang: "de"` gesetzt, auf Deutsch lesen** (siehe „Deutsche Texte lesen" unten).
   - `addedAt` ist der Zeitpunkt der Erfassung; für `addedAt` im Text trotzdem das heutige Datum verwenden.
   - Sieht ein Eintrag offensichtlich nach einem Versehen aus (ein Satz Fehlermeldung, ein leerer Text, ein Zufallsschnipsel), nicht übersetzen, sondern nachfragen und auf Wunsch mit `node tools/queue.mjs clear <datei>` entfernen.
3. Nach jedem veröffentlichten Text `node tools/queue.mjs clear <datei>` aufrufen, damit ein Abbruch nicht alles wiederholt.
4. Am Ende einmal berichten, wie viele Texte hinzugekommen sind. Zu committen gibt es nichts: Die Texte liegen auf dem Server, nicht im Repo.

Scheitert ein einzelner Eintrag (Paywall, tote URL), diesen Eintrag stehen lassen, den Grund nennen und mit den übrigen weitermachen.

## Ablauf

1. **Beschaffen.** URL: mit WebFetch laden, Prompt: „Gib den vollständigen Artikeltext wörtlich zurück: Titel, Autor, Zwischenüberschriften und alle Absätze in Originalreihenfolge. Keine Navigation, Werbung, Bildunterschriften, Kommentare oder verwandten Links. Nichts kürzen, nichts umformulieren." Scheitert das (Paywall, Blockierung, leerer Inhalt): den Nutzer bitten, den Text einzufügen oder als Datei zu speichern, und hier abbrechen. Dateipfad: Datei lesen. Eingefügter Text: direkt verwenden.
2. **Extrahieren.** Titel; Autor, falls erkennbar (sonst `""`); Absätze in Lesereihenfolge; Zwischenüberschriften als `h2`; eingerückte Zitate als `quote`. Wortlaut exakt erhalten. Jeder Absatz ist eine Zeile ohne Zeilenumbrüche. Nichts kürzen, umformulieren oder zusammenfassen.
3. **Metadaten.** `id` = Datum + `-` + Slug des Titels (Kleinbuchstaben, nur a-z, 0-9 und Bindestrich, höchstens 40 Zeichen; existiert die Datei in `library/` schon oder steht die Id in der Ausgabe von `node tools/pull.mjs --list`, `-2` anhängen). `level` nach GER schätzen (A2 bis C2). `summary` = ein deutscher Satz zum Inhalt. `source` = URL oder Angabe des Nutzers, sonst `""`.
4. **Klartext schreiben.** `library/<id>.json` im Format unten, `glosses` ist `{}`.
5. **Wortliste.** `node tools/words.mjs library/<id>.json --chunk 150 --json` liefert Blöcke von Wortschlüsseln ohne Eintrag (Wörter der Grundliste sind schon abgezogen).
6. **Übersetzen.** Ein Block: selbst übersetzen und als `library/.parts/<id>/1.json` schreiben. Mehrere Blöcke: je Block einen Unteragenten parallel starten (Agent-Tool, `subagent_type` `general-purpose`) mit dem Prompt unten; Block `n` schreibt `library/.parts/<id>/<n>.json`. Zusätzlich in einem eigenen Teil `library/.parts/<id>/wendungen.json`: Phrasal Verbs, Redewendungen und feste Ausdrücke aus dem Text als Einträge mit Leerzeichen-Schlüssel (2 bis 4 Wörter, in Kleinschreibung, genau so aufeinander folgend wie im Text, z.B. `gave up`, nicht `give up`, wenn im Text `gave up` steht).
7. **Mergen.** `node tools/merge.mjs library/<id>.json`. Verworfene Einträge (Meldungen auf stderr) korrigieren, als neuen Teil schreiben, erneut mergen.
8. **Prüfen.** `node tools/validate.mjs library/<id>.json`. Fehlende Wörter selbst nachliefern (`library/.parts/<id>/fehlend.json`), mergen, prüfen, bis die letzte Zeile mit `OK:` beginnt. Warnungen zu Wendungen ohne Vorkommen beheben (Schlüssel an den Text anpassen oder Eintrag aus der Datei entfernen).
9. **Veröffentlichen.** `node tools/publish.mjs <id>`. Das prüft noch einmal und legt Text und Bibliothekseintrag auf dem Server ab; ein Text mit derselben Id wird ersetzt. Sofort auf allen Geräten sichtbar, kein Commit nötig.
10. **Bericht.** Titel, Wortzahl, Anzahl Einträge, Niveau.

## Deutsche Quellen ins Englische übertragen

Verlangt der Nutzer es (Schalter im Formular, `translate: true` im Warteschlangen-Eintrag, oder er sagt es hier direkt), wird ein deutschsprachiger Text zuerst ins Englische übertragen und danach wie jeder andere englische Text verglost. So liest er einen Inhalt, den er kennt, auf Englisch.

Der Ablauf schiebt sich zwischen Schritt 2 (Extrahieren) und Schritt 3 (Metadaten):

1. Deutschen Text extrahieren wie üblich, mit Überschriften und Absätzen.
2. Ins Englische übertragen, Absatz für Absatz, Struktur eins zu eins erhalten. Gleiche Anzahl Absätze, gleiche Reihenfolge, Überschriften bleiben Überschriften. Bei langen Texten Unteragenten je Abschnitt einsetzen, jeder bekommt den vollständigen deutschen Text als Kontext.
3. Zielniveau ist `targetLevel` aus dem Eintrag, sonst B2. Es steuert Wortwahl und Satzbau:
   - **A2**: kurze Hauptsätze, Grundwortschatz, keine Nebensatzketten. Fachbegriffe im Satz erklären.
   - **B1**: einfache, klare Sprache, gängige Wörter, höchstens ein Nebensatz je Satz.
   - **B2**: natürliches Zeitungsenglisch, normale Satzlänge, gängige Redewendungen erlaubt.
   - **C1**: anspruchsvoll und idiomatisch, so wie ein englischer Muttersprachler den Text geschrieben hätte.
4. Inhaltstreu bleiben. Nichts hinzuerfinden, nichts weglassen, keine Meinung ändern. Zahlen, Namen und Zitate exakt übernehmen. Deutsche Eigennamen und Institutionen behalten ihren Namen, bei Bedarf mit kurzer Erläuterung im Satz („the Bundestag, Germany's federal parliament").
5. Den Titel mit übersetzen.
6. In die Klartextdatei zusätzlich `"translatedFrom": "Deutschen"` schreiben und `level` auf das Zielniveau setzen. `source` bleibt die deutsche Quelle. `summary` wie immer auf Deutsch.
7. Ab hier normal weiter: Wortliste, Verglosung, Prüfung, Veröffentlichung. Verglost wird der **englische** Text.

Prompt für Übersetzer-Unteragenten:

```
Du überträgst einen deutschen Text ins Englische für einen Lern-Reader. Der Leser ist deutscher Muttersprachler und will den Inhalt auf Englisch lesen.

Hier ist der vollständige deutsche Text (Absätze nummeriert):
TEXT

Übertrage die Absätze ABSCHNITT ins Englische.

Zielniveau: NIVEAU. Das bestimmt Wortwahl und Satzbau:
- A2: kurze Hauptsätze, Grundwortschatz, keine Nebensatzketten.
- B1: einfache klare Sprache, gängige Wörter, höchstens ein Nebensatz je Satz.
- B2: natürliches Zeitungsenglisch, normale Satzlänge.
- C1: anspruchsvoll und idiomatisch.

Regeln:
- Genau ein englischer Absatz je deutschem Absatz, gleiche Reihenfolge. Überschriften bleiben Überschriften.
- Inhaltstreu: nichts hinzufügen, nichts weglassen, keine Wertung ändern. Zahlen, Namen und Zitate exakt.
- Deutsche Eigennamen und Institutionen behalten ihren Namen, bei Bedarf mit drei bis fünf Wörtern Erläuterung im Satz.
- Natürliches Englisch schreiben, keine wörtliche Übersetzung deutscher Satzstellung.

Schreibe die Datei PFAD als JSON-Array. Jeder Eintrag: { "type": "p" | "h2" | "quote", "text": "..." }. Gültiges JSON, UTF-8, keine Kommentare. Antworte danach nur mit der Anzahl der Absätze.
```

Nach dem Zusammenführen prüfen: Hat der englische Text gleich viele Absätze wie der deutsche, und stimmen die Typen überein? Sonst nacharbeiten.

## Deutsche Texte lesen

Verlangt der Nutzer es (`lang: "de"` im Warteschlangen-Eintrag, Wahl „Deutsch lesen“ im Formular, oder er sagt es hier), bleibt der Text deutsch. Er liest ihn auf Deutsch und tippt Wörter an, um die englische Bedeutung zu sehen; er lernt damit englische Vokabeln, besonders Wortkombinationen, wie sie im Satz vorkommen.

Die Regeln für Einträge, Wendungen und Stellen stehen in `arbeiter/anweisungen.md`, Abschnitt „Deutsche Texte“; sie gelten hier genauso. Abweichend vom Ablauf oben:

1. Extrahieren wie üblich, nicht übersetzen. Klartextdatei zusätzlich mit `"lang": "de"` und `"stellen": []`; `level` = Schwierigkeit des deutschen Textes.
2. `node tools/words.mjs` nimmt bei `lang: "de"` selbst die deutsche Grundliste (`docs/base-words-de.json`).
3. Teile: Einträge mit `en` statt `de` (deutscher Unteragenten-Prompt in `arbeiter/anweisungen.md`; statt `text.json` bekommt der Unteragent den Pfad `library/<id>.json`). Wendungen nach `library/.parts/<id>/wendungen.json`, ihre Stellen nach `library/.parts/<id>/stellen.json`. `tools/merge.mjs` hängt die Stellen an `stellen` an.
4. `node tools/validate.mjs` warnt mit „ungültige Stellen“ und „Wendungen nicht im Text“: vor dem Veröffentlichen beheben (Stelle in der Klartextdatei korrigieren oder löschen, Wendung ohne Stelle löschen). Die Nummer in der Warnung zählt ab 1.

## Format `library/<id>.json`

```json
{
  "id": "2026-09-13-the-open-window",
  "title": "The Open Window",
  "author": "Saki",
  "source": "https://example.org/the-open-window",
  "addedAt": "2026-09-13",
  "level": "B2",
  "summary": "Ein nervöser Besucher gerät an eine Nichte mit lebhafter Fantasie.",
  "paragraphs": [
    { "type": "p", "text": "Erster Absatz im Originalwortlaut." },
    { "type": "h2", "text": "Zwischenüberschrift" },
    { "type": "quote", "text": "Eingerücktes Zitat." }
  ],
  "glosses": {}
}
```

Ein Wörterbucheintrag (Schlüssel = Wort in Kleinschreibung mit geradem Apostroph, so wie `words.mjs` es ausgibt):

```json
"presently": { "de": "gleich / in Kürze", "base": "", "pos": "Adverb", "note": "Hier im älteren Sinn von 'bald', nicht 'derzeit'." }
```

- `de` (Pflicht): Bedeutung, wie das Wort in diesem Text gebraucht wird. 1 bis 6 Wörter, Varianten mit ` / `. Substantive mit Artikel („der Ausflug"), Verben im Infinitiv („zögern"), Adjektive in der Grundform.
- `base`: Grundform nur bei flektierten Formen (`ran` → `run`, `children` → `child`), sonst `""`.
- `pos`: eine Wortart aus: Substantiv, Verb, Adjektiv, Adverb, Pronomen, Präposition, Konjunktion, Artikel, Zahlwort, Interjektion, Eigenname, Phrasal Verb, Wendung, Abkürzung.
- `note`: 1 bis 2 kurze deutsche Sätze, höchstens etwa 200 Zeichen, nur wenn sie etwas bringen: Nuance, Register (förmlich, umgangssprachlich, veraltet, literarisch), Gebrauch im Satz, wörtliche gegenüber übertragener Bedeutung. Kommt das Wort im Text in zwei Bedeutungen vor, beide nennen mit Absatzangabe. Bei einfachen Wörtern `""`.

## Stilregeln

- Deutsch, knapp, nie Englisch außer dem Wort selbst.
- Eigennamen: `de` = Name mit kurzer Einordnung („Nuttel (Nachname des Besuchers)"), `pos` Eigenname.
- Abkürzungen und Zahlen mit Buchstaben (`1990s`, `mp3`) kurz erklären.
- Wörter aus `docs/base-words.json` nur eintragen, wenn sie im Text eine andere Bedeutung haben als dort (`will` als Testament, `can` als Dose).
- Jeder Schlüssel aus der Wortliste bekommt genau einen Eintrag. Keine Schlüssel erfinden, die nicht in der Liste oder als Wendung im Text stehen.

## Prompt für Unteragenten

```
Du übersetzt englische Wörter im Kontext eines Textes ins Deutsche für einen Lern-Reader.

Hier ist der vollständige Text (Absätze nummeriert):
TEXT

Übersetze GENAU diese Wörter, jedes so, wie es in diesem Text gebraucht wird:
WORTLISTE

Schreibe die Datei PFAD als JSON-Objekt. Schlüssel = das Wort exakt wie in der Liste. Wert = Objekt mit den Feldern de, base, pos, note:
- de (Pflicht): Bedeutung im Kontext, 1 bis 6 Wörter, Varianten mit " / ". Substantive mit Artikel, Verben im Infinitiv, Adjektive in Grundform.
- base: Grundform nur bei flektierten Formen (ran -> run, children -> child), sonst "".
- pos: genau eine Wortart aus: Substantiv, Verb, Adjektiv, Adverb, Pronomen, Präposition, Konjunktion, Artikel, Zahlwort, Interjektion, Eigenname, Phrasal Verb, Wendung, Abkürzung.
- note: 1 bis 2 kurze deutsche Sätze (höchstens 200 Zeichen), nur wenn hilfreich: Nuance, Register, Gebrauch im Satz, übertragene Bedeutung; bei zwei Bedeutungen im Text beide mit Absatzangabe. Sonst "".

Regeln: Deutsch, knapp, nie Englisch außer dem Wort selbst. Eigennamen mit kurzer Einordnung und pos Eigenname. Jedes Wort der Liste genau einmal, keine zusätzlichen Schlüssel. Gültiges JSON, UTF-8, keine Kommentare. Schreibe die Datei mit dem Write-Werkzeug und antworte danach nur mit der Anzahl der Einträge.
```
