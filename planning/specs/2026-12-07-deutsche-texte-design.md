# Deutsche Texte lesen, englische Bedeutung antippen

Stand 2026-12-07.

## Absicht

Der Nutzer will englische Vokabeln lernen. Er liest deshalb nicht nur englische Texte mit deutscher Bedeutung, sondern auch deutsche Texte und tippt auf ein Wort, um zu sehen, wie man es an dieser Stelle auf Englisch sagt. Das ist derselbe Reader in umgekehrter Richtung. Leser ist er selbst, deutscher Muttersprachler.

Besonders wichtig sind ihm Wortkombinationen, so wie sie im Satz vorkommen („eine Entscheidung treffen“ → make a decision). Im Deutschen stehen deren Teile oft auseinander („Wir **treffen** morgen eine **Entscheidung**“, „Er **stand** früh **auf**“). Solche getrennten Wendungen sollen als Ganzes erkannt werden: Ein Tipp auf einen Teil markiert alle Teile und zeigt die englische Wendung.

## Ziele

- Unter **+** einen deutschen Text (Link oder eingefügt) zum Lesen auf Deutsch hinzufügen. Der Arbeiter auf dem Server verarbeitet ihn wie einen englischen.
- Im Reader zeigt ein Tipp auf ein deutsches Wort die englische Bedeutung im Kontext, dazu deutsche Grundform, Wortart und bei Bedarf einen deutschen Hinweis.
- Wendungen, zusammenhängend oder getrennt, werden markiert: Ein Tipp auf einen Teil hebt alle Teile hervor und zeigt die Wendung.
- `/add-text` am Rechner kann dasselbe (Notweg, wie heute).

## Nicht-Ziele

- Keine Satzübersetzung, keine englische Fassung des ganzen Textes daneben.
- Kein Vokabeltrainer, keine Wortliste zum Üben.
- Getrennte Wendungen nur für deutsche Texte. Englische Texte bleiben, wie sie sind (zusammenhängende Wendungen per Schlüssel).
- Der Import aus den Lernspielen (`Spiele`) bleibt englisch und unverändert.

## Anti-Ziele

- Bestehende englische Texte dürfen sich weder in der Anzeige noch in der Prüfung ändern. Alte Texte ohne `lang` gelten als englisch.
- Falsch zusammengefügte Wendungen (Teile, die im Satz nicht zusammengehören) sind schlimmer als keine. Lieber eine Wendung weniger.
- Das Popup darf für deutsche Texte nie eine deutsche Bedeutung als „Übersetzung“ anzeigen (Verwechslung der Richtung).

## Vorgehen (Approaches)

Betrachtet wurden zwei Wege für die Wortkombinationen:

- **A: nur zusammenhängende Wendungen wie heute.** Getrennte Teile bekommen ihre Bedeutung beim einzelnen Wort mit Hinweis. Wenig Umbau, aber gerade die typisch deutschen getrennten Wendungen wären nicht als Ganzes zu sehen.
- **B: getrennte Wendungen mit festen Stellen im Text.** Der Übersetzer markiert je Vorkommen, welche Wörter zusammengehören; der Reader verbindet sie. Mehr Umbau (Datenformat, Prüfung in Node und PHP, Reader).

Gewählt: **B** (Entscheidung des Nutzers), weil es ihm um die Wortkombinationen geht und sie im Deutschen meist getrennt stehen.

Weitere Entscheidungen (vom Assistenten getroffen, nicht ausdrücklich vom Nutzer):

- Eine Bibliothek für beide Sprachen; deutsche Texte tragen das Schild **Deutsch**.
- Eine eigene Grundliste häufiger deutscher Wörter mit englischer Bedeutung, wie heute `base-words.json` für Englisch.
- Die Erkennung getrennter Wendungen nutzt Stellen mit Markierung (siehe unten), nicht Wortnummern, weil Claude Markierungen zuverlässiger schreibt als Zählungen.

## Datenformat

### Text

Neues Feld `lang`: `"de"` für deutsche Texte. Fehlt es oder ist es `"en"`, ist der Text englisch (alle bestehenden Texte).

```json
{
  "id": "2026-12-07-die-stadt-am-fluss",
  "lang": "de",
  "title": "Die Stadt am Fluss",
  "author": "",
  "source": "https://example.org/artikel",
  "addedAt": "2026-12-07",
  "level": "B2",
  "summary": "Eine Kleinstadt streitet über eine neue Brücke.",
  "paragraphs": [ { "type": "p", "text": "Wir treffen morgen eine Entscheidung." } ],
  "glosses": {
    "treffen": { "en": "to meet / to hit", "base": "", "pos": "Verb", "note": "" },
    "eine entscheidung treffen": { "en": "to make a decision", "base": "", "pos": "Wendung", "note": "Nicht 'meet a decision'." }
  },
  "stellen": [
    { "key": "eine entscheidung treffen", "p": 1, "stelle": "Wir [[treffen]] morgen [[eine Entscheidung]]" }
  ]
}
```

- **`glosses` bei `lang: "de"`:** Pflichtfeld `en` statt `de` (englische Bedeutung im Kontext, 1 bis 6 Wörter, Varianten mit ` / `, Verben mit „to“). `base` = deutsche Grundform bei flektierten Formen („ging“ → „gehen“, „Häuser“ → „Haus“). `pos` aus derselben Liste wie heute. `note` auf Deutsch. Ein Eintrag mit `de` statt `en` ist in einem deutschen Text ein Fehler und umgekehrt.
- **Wendungsschlüssel bei `lang: "de"`:** die Grundform der Wendung, klein geschrieben, Wörter durch ein Leerzeichen getrennt, höchstens 6 Wörter („eine entscheidung treffen“, „sich freuen auf“). Trennbare Verben bekommen ihren Infinitiv als Schlüssel („stand … auf“ → `aufstehen`, `pos` „Verb“). Der Schlüssel muss im Text nicht wörtlich vorkommen; er ist nur Kennung, angezeigt werden die angetippten Teile und `base`.
- **Was bei `lang: "de"` eine Wendung ist:** jeder Schlüssel, auf den mindestens eine Stelle in `stellen` verweist. Ein Schlüssel ohne Stelle muss ein einzelnes Wort aus dem Text sein (sonst Warnung wie heute `extra`). Ein Schlüssel kann beides sein: `aufstehen` als Wort im Text und als Wendung „stand … auf“ teilen sich den Eintrag. Die 4-Wörter-Grenze und die Prüfung „kommt zusammenhängend vor“ gelten nur für englische Texte.
- **`stellen`** (nur bei `lang: "de"`, Pflicht, darf leer sein): Liste der Vorkommen von Wendungen, gespeichert so, wie Claude sie schreibt (siehe „Erzeugung der Stellen“): `key`, `p` = Absatz ab 1, `stelle` = wörtlicher Auszug mit `[[…]]` um die zugehörigen Wörter. Gespeichert wird bewusst der Auszug, keine Wortnummern: Wird ein Absatz später geändert (Nachbesserung, Korrektur von Hand per `pull`/`publish`), passt der Auszug nicht mehr und die Prüfung meldet es, statt still auf falsche Wörter zu zeigen.
- **Auflösen:** `resolveStelle(paragraphText, stelle)` liefert die Nummern der Wortsegmente (ab 0, gezählt wie `segment()`: nur Segmente vom Typ `word`) oder einen Grund, warum es nicht geht. Sie steht in `docs/tokenizer.js` (Seite und Werkzeuge teilen sie) und gleich in `arbeiter/pruefung.php` (`pr_stelle_aufloesen`), gemeinsame Fälle in `tests/faelle/`. Der Reader löst beim Anzeigen auf; eine Stelle, die sich nicht auflösen lässt, ignoriert er still.

### Prüfung von `stellen`

Eine Stelle ist gültig, wenn:

- `key` einen Eintrag in `glosses` hat,
- `p` ein gültiger Absatz ist und `stelle` ohne die Klammern genau einmal darin vorkommt,
- die Klammern mindestens 2 Wörter umfassen und nur ganze Wörter (eine Klammer, die mitten in einem Wort beginnt oder endet, ist ungültig),
- zwischen erstem und letztem markierten Wort höchstens 12 Wörter liegen (Schutz gegen Fehlzuordnungen über den Satz hinaus),
- sie kein Wort mit einer früheren gültigen Stelle desselben Absatzes teilt (Reihenfolge in `stellen` entscheidet).

Ungültige Stellen sind **keine harten Fehler**, sondern Warnungen (neues Feld `badStellen` in `validateText` bzw. `stellen_ungueltig` in `pr_pruefen`, je mit Grund). Ein Schlüssel mit Leerzeichen ohne gültige Stelle ergibt die Warnung `badPhrases` wie heute. `checkSchema` prüft nur die Form (`stellen` ist eine Liste, jeder Eintrag hat `key`, `p` als ganze Zahl ≥ 1 und `stelle` als String). Eine einzelne schlechte Stelle kann damit nie einen ganzen Text scheitern lassen. Die Regeln stehen in `tools/lib.mjs` und gleich in `arbeiter/pruefung.php`, mit neuen Fällen in `tests/faelle/pruefung.json`.

`tools/validate.mjs` gibt `badStellen` wie heute `badPhrases` als Warnung aus; `tools/publish.mjs` veröffentlicht trotz Warnungen (wie heute), der Reader ignoriert ungültige Stellen.

### Bibliothek

`index.json` bekommt je Text `lang` (`indexEintrag` in `tools/lib.mjs`, `pr_index_eintrag` in `arbeiter/pruefung.php`). Fehlt es, gilt `"en"`.

### Grundliste

Neue Datei `docs/base-words-de.json`, rund 150 bis 250 häufige deutsche Funktionswörter und Formen (der, die, das, und, ist, nicht, ich, mit …) mit `en` und `pos`. Wörter darin brauchen keinen eigenen Eintrag im Text; ein Text darf sie trotzdem eintragen, wenn sie dort anders gemeint sind. `tools/words.mjs`, `tools/validate.mjs`, `tools/publish.mjs`, der Arbeiter und die Seite wählen die Liste nach `lang`.

## Erzeugung der Stellen (Claude)

Claude schreibt Stellen nicht als Nummern, sondern als Auszug mit Markierung, in `teile/stellen.json` (Arbeiter) bzw. `library/.parts/<id>/stellen.json` (`/add-text`):

```json
[
  { "key": "eine entscheidung treffen", "p": 1, "stelle": "Wir [[treffen]] morgen [[eine Entscheidung]]" },
  { "key": "aufstehen", "p": 2, "stelle": "Er [[stand]] früh [[auf]]" }
]
```

- `p` ab 1 (wie in den übrigen Anweisungen an Claude).
- `stelle` ist ein wörtlicher Auszug aus dem Absatz, nur mit `[[` und `]]` um die zugehörigen Wörter, und muss ohne die Klammern genau einmal im Absatz vorkommen (sonst den Auszug verlängern).
- Zusammenhängende deutsche Wendungen („im Grunde genommen“) laufen genauso über Stellen.
- **Mehrere Dateien:** Alle Dateien `stellen*.json` im Teile-Ordner werden eingelesen (`stellen.json`, bei langen Texten auch `stellen-<n>.json` von Unteragenten je Abschnitt, die dann auch `wendungen-<n>.json` schreiben). Neue Stellen werden an `stellen` im Text **angehängt**; eine Stelle, die mit `key`, `p` und `stelle` schon genau so vorhanden ist, wird übersprungen. Überlappungen entscheidet die Prüfung (frühere gewinnt). `teile_einlesen` und `tools/merge.mjs` lesen `stellen*.json` nicht als Glossar-Teil.
- **Nachbesserung:** Wie bei den Übersetzungen arbeitet Claude dann direkt in `text.json`: ungültige Stellen dort korrigieren oder löschen, fehlende in einer neuen `teile/stellen.json` nachliefern (wird angehängt).

### Was der Arbeiter mit Mängeln an Stellen macht

- **Runde 1 und Nachbesserungen:** Ungültige Stellen (mit Grund) und Wendungen ohne gültige Stelle kommen in die Mängelliste. Bei deutschen Texten löscht der Arbeiter Wendungen ohne Stelle in diesen Runden **nicht** (anders als heute `wendungen_ohne` bei englischen Texten), damit eine nachgelieferte Stelle ihren Eintrag noch findet.
- **Vor dem Ablegen in die Bibliothek** (nach bestandener Prüfung oder in der letzten Runde): ungültige Stellen aus `stellen` entfernen, danach Wendungen ohne gültige Stelle aus `glosses` entfernen, protokollieren. Mängel an Stellen allein lassen einen Text nie scheitern.
- `/add-text`: Der Skill behebt Warnungen zu Stellen wie heute die zu Wendungen (korrigieren oder entfernen), bevor er veröffentlicht.

## Ablauf

### Formular (`docs/add.js`)

Statt des Hakens eine Wahl mit drei Möglichkeiten:

```
Sprache des Textes
( ) Englisch lesen
( ) Deutsch lesen, Englisch beim Antippen
( ) Deutsch, ins Englische übertragen   [Niveau B2 ▾]
```

Voreinstellung „Englisch lesen“. Die dritte entspricht dem bisherigen Haken. Die zweite setzt im Eintrag `lang: "de"`. `queue_hinzufuegen` in `docs/api.php` übernimmt `lang` (nur `"de"`, sonst weglassen); `translate` und `lang: "de"` zusammen werden abgelehnt.

### Arbeiter (`arbeiter/`)

- `beschaffen_prompt` sagt bei `lang: "de"`: deutscher Text, nicht übersetzen, `text.json` mit `"lang": "de"`. Falsche Sprache (nicht Deutsch) → `fehler.txt`.
- Die Wortliste (`woerter.json`) rechnet mit `base-words-de.json`. Der Arbeiter lädt die Grundliste passend zu `lang`.
- `uebersetzen_prompt` und `anweisungen.md` bekommen einen Abschnitt „Deutsche Texte“: Einträge mit `en`, deutsche Grundform in `base`, deutsche Hinweise, Wendungen in `teile/wendungen.json` mit Grundform-Schlüssel und alle Vorkommen in `teile/stellen.json`. Der Unteragenten-Prompt gibt es in einer deutschen Fassung („Du übersetzt deutsche Wörter im Kontext ins Englische …“).
- Hilfen für die Wendungen im Prompt: trennbare Verben, Funktionsverbgefüge (eine Entscheidung treffen, in Frage stellen), feste Verbindungen mit Präposition (sich freuen auf), Redewendungen. Nur aufnehmen, was im Englischen anders gesagt wird oder als Einheit lernenswert ist; im Zweifel weglassen.
- `teile_einlesen` hängt die Stellen aus `teile/stellen*.json` an `stellen` im Text an (siehe „Mehrere Dateien“). Prüfung und Umgang mit Mängeln wie oben.

### `/add-text` (`.claude/skills/add-text/SKILL.md`, `tools/`)

Gleicher Abschnitt „Deutsche Texte“ wie in den Anweisungen. `tools/merge.mjs` nimmt `stellen.json` auf und löst es auf, `tools/validate.mjs` und `tools/publish.mjs` prüfen nach `lang`. Bei deutscher Quelle ohne Ansage fragt der Skill wie heute nach, jetzt mit drei Möglichkeiten.

### Reader (`docs/leser.js`, `docs/app.js`)

- `renderParagraph` bekommt die Stellen des Absatzes. Für deutsche Texte keine automatische Erkennung zusammenhängender Wendungen; stattdessen trägt jedes Wort einer Stelle zusätzlich `data-stelle="<p>-<n>"` und `data-key` = Wendungsschlüssel. Zusammenhängende Teile einer Stelle (direkt aufeinander, nur Leerraum dazwischen) werden wie heute zu einem `.w.phrase`-Span zusammengefasst; getrennte Teile sind je ein `.w.phrase`-Span mit derselben `data-stelle`.
- Tipp auf einen Teil: alle Spans mit derselben `data-stelle` bekommen `active`. Das Popup steht am angetippten Teil.
- Popup bei deutschen Texten: Kopf = angetippte Teile verbunden mit „ … “ („treffen … eine Entscheidung“), dahinter `base` falls vorhanden, Wortart; Hauptzeile = `en`; Hinweis wie heute. Ohne Eintrag: „Keine Übersetzung gespeichert.“
- `lookup` nimmt bei deutschen Texten `glosses` und dann `base-words-de.json` (wird erst beim Öffnen des ersten deutschen Textes geladen). Angezeigt wird `en`, nie `de`.
- Bibliothek und Lesekopf zeigen bei `lang: "de"` das Schild **Deutsch**.
- Englische Texte: keine Änderung.

## Tests

- Node: neue Fälle für `checkSchema`/`coverage` mit `lang`, `resolveStelle`, `merge` mit `stellen.json`, `words` mit deutscher Grundliste, `renderParagraph` mit Stellen (Smoke-Test).
- PHP: dieselben Prüffälle über `tests/faelle/pruefung.json`, Arbeiter mit Claude-Attrappe für einen deutschen Eintrag (Stellen auflösen, verwerfen, nachbessern), `queue_hinzufuegen` mit `lang`.
- Bestehende Tests bleiben grün; ein bestehender englischer Text aus dem Server (`npm run pull`) muss unverändert durch `validate` gehen.
- Manuell: einen deutschen Text per **+** einstellen, Arbeiter abwarten, auf iPhone und Desktop getrennte Wendung antippen.

## Dem Bauenden überlassen

- Genaue Wortauswahl der deutschen Grundliste.
- Gestaltung der gleichzeitigen Hervorhebung (gleiche Farbe wie heute `active`).
- Ob `resolveStelle` Groß/Kleinschreibung oder typografische Anführungszeichen im Auszug tolerant behandelt (empfohlen: nein, wörtlich; Claude soll exakt kopieren).
