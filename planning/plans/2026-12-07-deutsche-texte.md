# Deutsche Texte lesen – Bauplan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Deutsche Texte in die Bibliothek aufnehmen und lesen; ein Tipp zeigt die englische Bedeutung, auch für getrennte Wendungen („Wir **treffen** morgen **eine Entscheidung**“).

**Architecture:** Ein Text bekommt `lang: "de"`, Einträge mit `en` statt `de` und eine Liste `stellen` (Auszug mit `[[…]]`). Das Auflösen und Prüfen der Stellen steht einmal in `docs/tokenizer.js` (Seite und Werkzeuge) und gleich in `arbeiter/pruefung.php` (Server ohne Node); gemeinsame Fälle in `tests/faelle/` halten beide gleich. Arbeiter, `/add-text`, Formular und Reader wählen nach `lang`.

**Tech Stack:** Node 22 (ES-Module, `node:test`), PHP 8.5, Vanilla-JS im Browser, keine neuen Abhängigkeiten.

**Spec:** `planning/specs/2026-12-07-deutsche-texte-design.md`

## Global Constraints

- Texte ohne `lang` oder mit `lang: "en"` verhalten sich in Prüfung, Merge, Arbeiter und Reader genau wie heute. Alle bestehenden Tests bleiben grün.
- Ausgangslage am Mac: `npm test` 85 grün; `npm run test:php` scheitert nur in `tests/seite.test.php` (Zeitmessungen, Socket), unabhängig von diesem Vorhaben. Dieser Stand darf sich nicht verschlechtern.
- Node-Fassung (`tools/lib.mjs`, `docs/tokenizer.js`) und PHP-Fassung (`arbeiter/pruefung.php`) urteilen gleich, inklusive der Wortlaute der Gründe. Jede Regel bekommt einen Fall in `tests/faelle/`.
- Gründe für ungültige Stellen, genau diese Strings: `kein Eintrag`, `Absatz fehlt`, `Klammern ungültig`, `nicht gefunden`, `mehrfach im Absatz`, `nicht an Wortgrenze`, `weniger als 2 Wörter`, `zu weit auseinander`, `überschneidet sich`.
- „Zu weit auseinander“: Wortnummer des letzten minus des ersten markierten Wortes > 13 (also mehr als 12 Wörter dazwischen).
- Wendungsschlüssel: höchstens 4 Wörter bei Englisch, höchstens 6 bei Deutsch.
- Mängel an Stellen sind nie harte Fehler: `validate` warnt, `publish` veröffentlicht trotzdem, der Arbeiter bessert höchstens einmal nach und entfernt dann, was ungültig bleibt.
- Kommentare und Meldungen auf Deutsch, Stil wie im bestehenden Code (Funktionsnamen in PHP mit `pr_` in `pruefung.php`).
- Nach jeder Änderung an `docs/*.js` stempelt `npm run deploy` selbst; nicht von Hand stempeln.

## Review Focus

1. **Typografische Zeichen im Auszug** („ “ » « ’ –): Claude kopiert sie oft falsch. Erwartet: genaue Kopie löst auf, abweichende Zeichen ergeben `nicht gefunden`, und der Arbeiter nennt es als Mangel. Test in Task 1.
2. **Gleiche Wortfolge zweimal im Absatz:** Erwartet `mehrfach im Absatz`, nie stilles Anheften an das erste Vorkommen. Test in Task 1.
3. **Bestehende englische Texte:** Eine englische Datei ohne `lang` mit zusammenhängender Wendung prüft, mergt und rendert genau wie vorher. Tests in Task 2 (bestehende Fälle unverändert) und Task 8 (`annotate`-Weg unverändert).
4. **Wort mit eigenem Eintrag, das zugleich Teil einer Stelle ist:** Der Tipp zeigt die Wendung, das Wort zählt nicht als `extra` oder `fehlend`. Test in Task 2.
5. **Deutscher Eintrag mit `translate` zugleich:** Wird abgelehnt statt still eins von beiden zu tun. Test in Task 5.

---

### Task 1: Stellen auflösen und prüfen (JS und PHP)

**Files:**
- Modify: `docs/tokenizer.js`
- Modify: `arbeiter/pruefung.php`
- Create: `tests/faelle/stellen.json`
- Modify: `tests/tokenizer.test.mjs`, `tests/pruefung.test.php`

**Interfaces:**
- Produces (JS, `docs/tokenizer.js`):
  - `resolveStelle(text: string, stelle: string) => { ok: true, words: number[] } | { ok: false, grund: string }`. `words` = Nummern der Wortsegmente (nur `type === "word"`, ab 0) in Textreihenfolge.
  - `pruefeStellen(paragraphs: Array<{text}>, stellen: Array<{key, p, stelle}>, hatEintrag: (key) => boolean) => { gueltig: Array<{ index: number, key: string, p: number, words: number[] }>, ungueltig: Array<{ index: number, key: string, grund: string }> }`. `index` = Position in `stellen`, `p` hier ab 1 wie gespeichert.
- Produces (PHP, `arbeiter/pruefung.php`): `pr_stelle_aufloesen(string $text, string $stelle): array` → `['ok' => true, 'words' => [...]]` oder `['ok' => false, 'grund' => '...']`; `pr_stellen_pruefen(array $absaetze /* Texte */, array $stellen, array $glosses): array` → `['gueltig' => [...], 'ungueltig' => [...]]` mit denselben Feldern wie JS.

Ablauf von `resolveStelle` (Reihenfolge der Prüfungen legt fest, welcher Grund kommt):
1. Auszug zerlegen: `[[` öffnet, `]]` schließt, keine Verschachtelung, jedes `[[` hat ein `]]`, keine Markierung ohne Nicht-Leerzeichen-Inhalt, mindestens eine Markierung → sonst `Klammern ungültig`. Ergebnis: Klartext `plain` und markierte Bereiche als Offsets in `plain`.
2. `pos = text.indexOf(plain)`; `-1` → `nicht gefunden`; `text.indexOf(plain, pos + 1) !== -1` → `mehrfach im Absatz`.
3. Wortsegmente des Absatzes mit Start/Ende (aus `segment()`, Längen aufsummieren; in PHP Byte-Offsets aus `pr_tokens`, dafür `pr_tokens` um `start`/`ende` erweitern). Jedes Wortsegment, das einen markierten Bereich (verschoben um `pos`) schneidet, muss ganz darin liegen → sonst `nicht an Wortgrenze`. Ein Bereich ohne Wortsegment → `Klammern ungültig`.
4. Weniger als 2 Wörter insgesamt → `weniger als 2 Wörter`; letzte minus erste Nummer > 13 → `zu weit auseinander`.

`pruefeStellen` geht `stellen` der Reihe nach durch: kein Eintrag → `kein Eintrag`; `p` keine ganze Zahl in 1..Anzahl Absätze → `Absatz fehlt`; dann `resolveStelle`; teilt sie ein Wort mit einer früheren gültigen Stelle desselben Absatzes → `überschneidet sich`.

- [ ] **Step 1: Gemeinsame Fälle anlegen** in `tests/faelle/stellen.json`: `{ "faelle": [ { "name", "text", "stelle", "erwartet": { "ok": true, "words": [...] } | { "ok": false, "grund": "..." } } ] }`. Mindestens:
  - `"Wir treffen morgen eine Entscheidung."`, `"Wir [[treffen]] morgen [[eine Entscheidung]]"` → `words [1,3,4]`
  - `"Er stand früh auf."`, `"Er [[stand]] früh [[auf]]"` → `[1,3]`
  - Anführungszeichen genau kopiert: `"Sie sagte: „Wir geben nicht auf.“"`, `"„Wir [[geben]] nicht [[auf]]"` → `[3,5]`
  - dieselbe Stelle mit `"` statt `„` → `nicht gefunden`
  - `"Er stand auf, sie stand auf."`, `"[[stand]] [[auf]]"` → `mehrfach im Absatz`
  - `"Er stand früh auf."`, `"Er [[sta]]nd früh [[auf]]"` → `nicht an Wortgrenze`
  - `"[[stand]] früh auf"` → `weniger als 2 Wörter`
  - `"Er [[stand]] früh [[auf"` → `Klammern ungültig`; `"Er [[ ]] stand"` → `Klammern ungültig`
  - Zahl zählt nicht: `"Er gab 3 Mal auf."`, `"Er [[gab]] 3 Mal [[auf]]"` → `[1,3]`
  - 15 Wörter Abstand → `zu weit auseinander`; genau 13 Abstand → ok
- [ ] **Step 2: Tests schreiben.** `tests/tokenizer.test.mjs`: Schleife über `stellen.json`, `assert.deepEqual(resolveStelle(f.text, f.stelle), f.erwartet)`; dazu `pruefeStellen`-Test mit zwei Absätzen: eine gültige Stelle, eine mit unbekanntem Schlüssel (`kein Eintrag`), eine mit `p: 3` (`Absatz fehlt`), eine überlappende (`überschneidet sich`), erwartete `gueltig`/`ungueltig` vollständig ausgeschrieben. `tests/pruefung.test.php`: dieselbe Schleife gegen `pr_stelle_aufloesen` und derselbe `pruefeStellen`-Fall gegen `pr_stellen_pruefen` (Fall dafür ebenfalls in `stellen.json` unter `"pruefen"` ablegen, damit beide denselben benutzen).
- [ ] **Step 3: Laufen lassen, schlagen fehl:** `npm test` (resolveStelle is not a function), `npm run test:php` (Call to undefined function).
- [ ] **Step 4: Implementieren** wie oben beschrieben.
- [ ] **Step 5: Laufen lassen:** `npm test` alle grün; `npm run test:php` alle neuen Fälle `ok`, nur die bekannten Fehler in `seite.test.php`.
- [ ] **Step 6: Commit** `git commit -m "Stellen: Auszug mit [[…]] auflösen und prüfen (JS und PHP)"`

### Task 2: Prüfung kennt deutsche Texte (`lang`, `en`, `stellen`)

**Files:**
- Modify: `tools/lib.mjs` (`checkGloss`, `checkSchema`, `coverage`, `validateText`, `indexEintrag`)
- Modify: `arbeiter/pruefung.php` (`pr_eintrag_fehler`, `pr_schema_fehler`, `pr_pruefen`, `pr_steuerzeichen_fehler`, `pr_index_eintrag`)
- Modify: `tests/faelle/pruefung.json`, `tests/pruefung-faelle.test.mjs`, `tests/pruefung.test.php`, `tests/lib.test.mjs`

**Interfaces:**
- Consumes: `pruefeStellen`, `pr_stellen_pruefen` (Task 1).
- Produces:
  - `checkGloss(key, value, lang = "en") => string[]`; PHP `pr_eintrag_fehler(string $key, mixed $wert, string $lang = 'en'): array`.
  - `validateText(text, baseWords)` liefert zusätzlich `badStellen: Array<{index, key, grund}>`; PHP `pr_pruefen` liefert zusätzlich `'stellen_ungueltig'` (gleiche Struktur).
  - `textLang(text) => "de" | "en"` in `tools/lib.mjs` (`"de"` nur bei `text.lang === "de"`); PHP `pr_sprache(array $text): string`.
  - `indexEintrag` und `pr_index_eintrag` setzen zusätzlich `lang` (`textLang(text)`).

Regeln (Wortlaute der Fehler genau so):
- `lang` fehlt, `"en"` oder `"de"`; sonst `lang muss en oder de sein`.
- Deutsch: Eintrag braucht `en` (`en fehlt oder leer`); hat er `de` → `de statt en (deutscher Text)`. Englisch: Eintrag mit `en` → `en in englischem Text`. Grenze `Wendung hat mehr als 6 Wörter` (de) bzw. wie heute `… 4 Wörter` (en).
- Deutsch: `stellen` muss eine Liste sein (`stellen fehlt oder ist keine Liste`); jeder Eintrag Objekt mit String `key`, ganzer Zahl `p` ≥ 1, String `stelle`, sonst `Stelle N: key, p oder stelle ungültig` (N ab 1). Englisch mit `stellen` → `stellen nur bei deutschen Texten`.
- Abdeckung Deutsch: `missing` wie heute. Wendungsschlüssel = Schlüssel der gültigen Stellen. `extra` = Schlüssel ohne Leerzeichen, die weder Wort im Text noch Wendungsschlüssel sind. `badPhrases` = Schlüssel mit Leerzeichen ohne gültige Stelle. `badStellen` = `ungueltig` aus `pruefeStellen`. Englisch: `badStellen` immer `[]`, sonst unverändert.
- `pr_steuerzeichen_fehler` prüft zusätzlich `en` und jede `stelle`.

- [ ] **Step 1: Fälle ergänzen.** In `tests/faelle/pruefung.json`: allen bestehenden `erwartet` ein `"stellenUngueltig": []` hinzufügen; Top-Level `"grundwoerterDe": { "wir": { "en": "we" }, "morgen": { "en": "tomorrow" } }`. Neue Fälle:
  - deutsch gültig: Absatz `"Wir treffen morgen eine Entscheidung."`, glosses `treffen`, `eine`, `entscheidung` (je `en`), `eine entscheidung treffen` (`en: "to make a decision"`), eine Stelle `{key:"eine entscheidung treffen", p:1, stelle:"Wir [[treffen]] morgen [[eine Entscheidung]]"}` → alles leer, `woerter: 5`.
  - deutsch, Wort zugleich in Stelle und mit eigenem Eintrag (Review Focus 4): wie oben → `ueberzaehlig: []`.
  - trennbares Verb: `"Er stand früh auf."`, glosses `er`, `stand`, `früh`, `auf` (je `en`) und `aufstehen` mit Stelle `"Er [[stand]] früh [[auf]]"` → `ueberzaehlig: []` (Schlüssel ohne Leerzeichen, aber Wendung).
  - ungültige Stelle: Stelle mit falschem Auszug → `stellenUngueltig: [{index:0,key:"eine entscheidung treffen",grund:"nicht gefunden"}]`, `wendungenOhne: ["eine entscheidung treffen"]`, `schemaFehler: false`.
  - deutsch mit `de`-Eintrag → `schemaFehler: true`; englisch mit `stellen` → `schemaFehler: true`; deutsch ohne `stellen` → `schemaFehler: true`.
- [ ] **Step 2: Runner anpassen:** beide wählen `text.lang === "de" ? grundwoerterDe : grundwoerter` und geben `stellenUngueltig` (aus `badStellen` / `stellen_ungueltig`) mit aus. `tests/pruefung.test.php`: erwarteten Index-Eintrag um `'lang' => 'en'` ergänzen, einen deutschen Index-Eintrag mit `'lang' => 'de'` prüfen. `tests/lib.test.mjs`: `checkGloss("x", {en:"y"}, "de")` → `[]`, `checkGloss("x", {de:"y"}, "de")` enthält `de statt en (deutscher Text)`, `indexEintrag` mit `lang`.
- [ ] **Step 3: Laufen lassen, schlagen fehl** (`npm test`, `npm run test:php`).
- [ ] **Step 4: Implementieren** in beiden Fassungen.
- [ ] **Step 5: Laufen lassen:** alles grün bis auf die bekannten `seite.test.php`-Fehler.
- [ ] **Step 6: Commit** `"Prüfung: deutsche Texte mit en-Einträgen und Stellen"`

### Task 3: Deutsche Grundliste und Werkzeuge nach Sprache

**Files:**
- Create: `docs/base-words-de.json`
- Modify: `tools/lib.mjs` (`paths`, `loadBaseWords`), `tools/words.mjs`, `tools/validate.mjs`, `tools/publish.mjs`
- Modify: `tests/base-words.test.mjs`, `tests/words.test.mjs`, `tests/validate.test.mjs`

**Interfaces:**
- Consumes: `textLang`, `validateText` mit `badStellen` (Task 2).
- Produces: `paths(root).baseWordsDe`; `loadBaseWords(root = ROOT, lang = "en")` lädt `base-words-de.json` bei `"de"`.

- [ ] **Step 1: Tests schreiben.** `tests/base-words.test.mjs`: für `base-words-de.json` mindestens 150 Einträge, Schlüssel normalisierte Einzelwörter, jeder Eintrag mit `en` und `pos` aus `POS`, kein Feld `de`; enthält `der`, `die`, `das`, `und`, `ist`, `nicht`, `ich`, `mit`, `sie`, `es`, `zu`, `ein`. `tests/words.test.mjs`: deutscher Text `"Wir treffen morgen eine Entscheidung."` gibt `entscheidung`, `treffen` aus (nicht `wir`, `eine`). `tests/validate.test.mjs`: deutscher Text mit ungültiger Stelle → Exit 0, stderr enthält `Warnung: ungültige Stellen (1)` und `nicht gefunden`.
- [ ] **Step 2: Laufen lassen, schlagen fehl.**
- [ ] **Step 3: Implementieren.** Grundliste: häufigste Funktionswörter und Formen (Artikel in allen Fällen, Personal- und Possessivpronomen, sein/haben/werden/können/müssen/sollen/wollen in häufigen Formen, Präpositionen, Konjunktionen, nicht/auch/noch/schon/nur/sehr), `en` kontextfrei mit Varianten (`"sie": { "en": "she / they / you (formal)", "pos": "Pronomen" }`). `words.mjs`, `validate.mjs`, `publish.mjs` laden die Liste nach `textLang(text)`. `validate.mjs` gibt `badStellen` als `Warnung: ungültige Stellen (n): <index+1> <key>: <grund>, …` aus; `publish.mjs` lässt Warnungen durch wie heute.
- [ ] **Step 4: Laufen lassen:** `npm test` grün.
- [ ] **Step 5: Commit** `"Deutsche Grundliste; words, validate und publish nach Sprache"`

### Task 4: Merge liest `en` und `stellen*.json`

**Files:**
- Modify: `tools/merge.mjs`
- Modify: `tests/merge.test.mjs`

**Interfaces:**
- Consumes: `checkGloss(key, value, lang)`, `textLang` (Task 2).
- Produces: Verhalten: Teile `stellen*.json` (Liste von `{key,p,stelle}`) werden nicht als Glossar gelesen, sondern in Dateinamen-Reihenfolge an `text.stellen` angehängt (`text.stellen` anlegen, falls es fehlt); exakt gleiche (`key`, `p`, `stelle`) werden übersprungen; Elemente, die nicht die Form haben, werden verworfen und gemeldet. Deutsche Einträge werden als `{ en, base, pos, note }` gespeichert.

- [ ] **Step 1: Tests schreiben:** deutscher Text mit Teilen `1.json` (`{"treffen":{"en":"to meet","pos":"Verb"}}`), `wendungen.json`, `stellen.json` (zwei Stellen, eine davon doppelt mit bestehender in `text.stellen`) → `glosses.treffen` deep-equal `{en:"to meet",base:"",pos:"Verb",note:""}`, `text.stellen` hat bestehende + eine neue, Ausgabe meldet keine Verwerfung für `stellen.json`. Englischer Fall unverändert (bestehender Test bleibt).
- [ ] **Step 2: Laufen lassen, schlägt fehl.**
- [ ] **Step 3: Implementieren.**
- [ ] **Step 4: `npm test` grün.**
- [ ] **Step 5: Commit** `"merge: deutsche Einträge und Stellen"`

### Task 5: Warteschlange nimmt `lang: "de"` an

**Files:**
- Modify: `docs/api.php` (`queue_hinzufuegen`)
- Modify: `tests/api.test.php`

**Interfaces:**
- Produces: neuer Kommandozeilenbefehl `queue-add` in `api.php` (wie `text-put`: JSON auf stdin, ruft `queue_hinzufuegen`, gibt den Dateinamen aus), für Task 9.
- Produces: Eintrag bekommt `'lang' => 'de'`, wenn `$roh['lang'] === 'de'`; anderes `lang` wird ignoriert. `lang: "de"` zusammen mit `translate: true` → `ApiFehler('Deutsch lesen und ins Englische übertragen geht nicht zugleich.')`.

- [ ] **Step 1: Tests:** Text-Eintrag mit `lang: 'de'` → gespeichert mit `lang === 'de'` und ohne `translate`; mit `lang: 'fr'` → kein `lang`; mit `lang: 'de', translate: true` → `ApiFehler` (Review Focus 5).
- [ ] **Step 2: Laufen lassen, schlägt fehl** (`npm run test:php`).
- [ ] **Step 3: Implementieren** (`queue_hinzufuegen` und `queue-add`).
- [ ] **Step 4: Laufen lassen, `api.test.php` alle `ok`.**
- [ ] **Step 5: Commit** `"API: Warteschlange nimmt deutsche Texte zum Lesen an"`

### Task 6: Arbeiter verarbeitet deutsche Einträge

**Files:**
- Modify: `arbeiter/logik.php` (`beschaffen_prompt`, `uebersetzen_prompt`, `teile_einlesen`, `eintrag_bearbeiten`, `arbeiten`), `arbeiter/arbeiter.php`
- Modify: `tests/hilfe/claude-attrappe.php`, `tests/arbeiter.test.php`

**Interfaces:**
- Consumes: `pr_pruefen` mit `stellen_ungueltig`, `pr_sprache`, `pr_eintrag_fehler(…, $lang)` (Task 2); `queue_hinzufuegen` mit `lang` (Task 5).
- Produces:
  - `arbeiten(callable $ausfuehren, callable $uhr, array $grundlisten, callable $protokoll, callable $laden)` und `eintrag_bearbeiten(..., array $grundlisten, ...)`: `$grundlisten = ['en' => [...], 'de' => [...]]`. `arbeiter.php` lädt `base-words.json` und `base-words-de.json` neben `api.php`; fehlt eine, bricht es ab wie heute.
  - `uebersetzen_prompt(int $bloecke, array $maengel, int $runde, string $lang = 'en'): string`.
  - `stellen_bereinigen(array $text, array $befund): array` in `logik.php`: entfernt Stellen aus `stellen_ungueltig` und danach Einträge aus `wendungen_ohne` und `ueberzaehlig`.

Ablauf in `eintrag_bearbeiten` bei deutschem Eintrag (`($eintrag['lang'] ?? '') === 'de'`):
- Nach Lauf 1 setzt der Arbeiter `$text['lang'] = 'de'` und `$text['stellen'] ??= []`; bei englischem Eintrag `unset($text['lang'], $text['stellen'])`.
- `teile_einlesen($text, $ordner)`: Einträge mit `en` statt `de` bei deutschem Text; `teile/stellen*.json` werden angehängt wie in Task 4, nicht als Glossar gelesen.
- Je Runde: `ueberzaehlig` löschen wie heute. Bei Deutsch `wendungen_ohne` **nicht** löschen. Weiche Mängel = je ungültige Stelle `Stelle <index+1> (<key>): <grund>` und je Wendung ohne Stelle `Wendung ohne gültige Stelle: <key>`.
- Abbruch der Schleife: harte Mängel leer und `fehlend` leer und (weiche Mängel leer oder `$runde >= 1`). Dann `stellen_bereinigen`, neu prüfen, ablegen. Weiche Mängel gehen sonst mit in die Mängelliste der Nachbesserung. Scheitern nur wegen harter Mängel oder fehlender Wörter, wie heute.
- `beschaffen_prompt` bei Deutsch zusätzlich: `Der Eintrag ist ein deutscher Text zum Lesen auf Deutsch (Abschnitt „Deutsche Texte“ der Anweisungen). Nicht übersetzen; text.json mit "lang": "de" und "stellen": [].`
- `uebersetzen_prompt` bei Deutsch, Runde 0: statt der Wendungszeile `Schreibe außerdem die Wendungen nach teile/wendungen.json und ihre Stellen nach teile/stellen.json (Abschnitt „Deutsche Texte“).`; Blockzeilen sagen `ins Englische` und verweisen auf den deutschen Unteragenten-Prompt.

- [ ] **Step 1: Attrappe erweitern:** `ATTRAPPE=deutsch` schreibt `text.json` mit `lang: "de"`, Titel `Die Entscheidung`, Absatz `Wir treffen morgen eine Entscheidung.`, `stellen: []`. Folgeaufrufe übersetzen bei deutschem `text.json` mit `en: "en-<wort>"`. Neue `ATTRAPPE_WEITER`-Werte: `stellen` (zusätzlich `teile/wendungen.json` mit `eine entscheidung treffen` und `teile/stellen.json` mit gültiger Stelle `Wir [[treffen]] morgen [[eine Entscheidung]]`), `stellen-falsch` (Stelle `Wir [[treffen]] heute [[eine Entscheidung]]` in jeder Runde).
- [ ] **Step 2: Tests schreiben** in `tests/arbeiter.test.php`; `neuer_eintrag(array $extra = [])` mischt `lang` ein; `lauf()` übergibt `['en' => GRUND, 'de' => ['wir' => ['en' => 'we']]]`.
  - deutsch + `stellen`: Text `2026-12-04-die-entscheidung` liegt in der Bibliothek, `lang === 'de'`, `glosses.treffen.en === 'en-treffen'`, kein `glosses.wir`, `stellen` hat 1 Eintrag, Index-Eintrag `lang === 'de'`, `aufrufe() === 2`.
  - deutsch + `stellen-falsch`: Text liegt trotzdem in der Bibliothek, `stellen === []`, kein Eintrag `eine entscheidung treffen`, `aufrufe() === 3` (eine Nachbesserung), Protokoll enthält `Runde 1`.
  - englischer Erfolg wie bisher (bestehende Tests, nur neue Signatur).
  - `uebersetzen_prompt(1, [], 0, 'de')` enthält `teile/stellen.json`; `beschaffen_prompt(['lang' => 'de', 'kind' => 'text'])` enthält `"lang": "de"`.
- [ ] **Step 3: Laufen lassen, schlägt fehl.**
- [ ] **Step 4: Implementieren.**
- [ ] **Step 5: `npm run test:php`: `arbeiter.test.php` alle `ok`.**
- [ ] **Step 6: Commit** `"Arbeiter: deutsche Texte mit Stellen, eine Nachbesserung für Stellen"`

### Task 7: Anweisungen für Claude (Arbeiter und `/add-text`) und README

**Files:**
- Modify: `arbeiter/anweisungen.md`, `.claude/skills/add-text/SKILL.md`, `README.md`

Kein automatischer Test; geprüft wird in Task 9 mit einem echten Lauf.

- [ ] **Step 1: `arbeiter/anweisungen.md`:** In „eintrag.json“ ergänzen: `lang: "de"`: Der Text ist deutsch und wird auf Deutsch gelesen (Abschnitt „Deutsche Texte“). Ist er nicht deutsch → `fehler.txt` „Der Text hat die falsche Sprache.“ Neuer Abschnitt **Deutsche Texte** mit diesem Inhalt:
  - Text wörtlich extrahieren, nicht übersetzen; `text.json` mit `"lang": "de"` und `"stellen": []`; `summary` deutsch; `level` = Schwierigkeit des deutschen Textes.
  - Einträge: `en` (Pflicht, statt `de`): englische Bedeutung, wie das Wort in diesem Text gebraucht wird, 1 bis 6 Wörter, Varianten mit ` / `, Verben mit „to“ („to hesitate“), Substantive ohne Artikel, außer er gehört dazu. `base` = deutsche Grundform bei flektierten Formen („ging“ → „gehen“, „Häuser“ → „Haus“), sonst `""`. `pos` wie gehabt. `note` auf Deutsch, z. B. Unterschied zu einem naheliegenden falschen englischen Wort.
  - Wendungen nach `teile/wendungen.json`: Schlüssel = Grundform, klein, höchstens 6 Wörter („eine entscheidung treffen“, „sich freuen auf“); trennbare Verben mit Infinitiv als Schlüssel („aufstehen“). Aufnehmen: trennbare Verben, Funktionsverbgefüge, feste Verbindungen mit Präposition, Redewendungen. Nur, was man auf Englisch anders sagt oder als Einheit lernen sollte; im Zweifel weglassen. Falsch verbundene Wörter sind schlimmer als eine fehlende Wendung.
  - Jedes Vorkommen nach `teile/stellen.json`: Liste `{ "key", "p" (Absatz ab 1), "stelle" }`, `stelle` = wörtlicher Auszug, Zeichen für Zeichen kopiert (auch „ “ » « ’ –), nur mit `[[` `]]` um die zugehörigen Wörter, ganze Wörter, ohne Klammern genau einmal im Absatz (sonst verlängern), Teile höchstens 12 Wörter auseinander. Beispiel mit beiden Fällen aus der Spec.
  - Lange Texte: Unteragenten je Abschnitt dürfen `wendungen-<n>.json` und `stellen-<n>.json` schreiben.
  - Nachbesserung: ungültige Stellen in `text.json` korrigieren oder löschen, fehlende in neuer `teile/stellen.json`.
  - Deutscher Unteragenten-Prompt (Fassung des bestehenden, umgekehrt): „Du übersetzt deutsche Wörter im Kontext eines Textes ins Englische für einen Lern-Reader. Der Leser ist deutscher Muttersprachler und lernt englische Vokabeln …“, Felder `en`, `base` (deutsche Grundform), `pos`, `note` (deutsch), mit denselben Sicherheitssätzen wie der bestehende Prompt.
- [ ] **Step 2: `SKILL.md`:** Eingabe-Absatz: Bei deutscher Quelle ohne Ansage einmal fragen: auf Deutsch lesen oder ins Englische übertragen (Niveau). Abschnitt **Deutsche Texte lesen** mit denselben Regeln wie in Step 1, angepasst an `library/.parts/<id>/` (`wendungen.json`, `stellen.json`), `node tools/words.mjs` (wählt die Liste selbst), Warnungen zu Stellen vor `publish` beheben. Warteschlangen-Abschnitt: `lang: "de"` → dieser Abschnitt.
- [ ] **Step 3: `README.md`:** Einleitung um deutsche Texte ergänzen; unter „Unterwegs, auf dem Handy“ die drei Möglichkeiten des Formulars; Aufbau: `docs/base-words-de.json`.
- [ ] **Step 4: Prüfen:** `npm test` und `npm run test:php` unverändert (der Arbeiter liest `anweisungen.md` in Tests nur als Inhalt).
- [ ] **Step 5: Commit** `"Anweisungen und Skill: deutsche Texte lesen"`

### Task 8: Formular und Reader

**Files:**
- Modify: `docs/tokenizer.js` (neue Funktion), `docs/leser.js`, `docs/app.js`, `docs/add.js`, `docs/styles.css`
- Modify: `tests/tokenizer.test.mjs`

**Interfaces:**
- Consumes: `pruefeStellen` (Task 1).
- Produces:
  - `annotateStellen(segments, stellen: Array<{ id: string, key: string, words: number[] }>) => segments` in `docs/tokenizer.js`: Wortsegmente einer Stelle werden zu `{ type: "phrase", text, key, stelle: id }`; aufeinander folgende Teile derselben Stelle, nur durch reinen Leerraum getrennt, werden zu einem Segment zusammengefasst; alles andere bleibt unverändert.
  - `renderParagraph(p, hasKey, hervorheben = new Set(), stellen = null)` in `docs/leser.js`: Mit `stellen` (Array, auch leer) wird `annotateStellen` statt `annotate` benutzt, Phrase-Spans tragen `data-stelle`. Ohne `stellen` genau wie heute.
  - `popupEinrichten(main, popup, lookup)`: `lookup(key)` liefert `{ bedeutung, base, pos, note } | null`; bei einem Span mit `data-stelle` bekommen alle Spans `[data-stelle="<id>"]` `active`, der Kopf zeigt deren Texte verbunden mit ` … `.

- [ ] **Step 1: Tests schreiben** (`tests/tokenizer.test.mjs`): `annotateStellen(segment("Wir treffen morgen eine Entscheidung."), [{id:"1-0",key:"k",words:[1,3,4]}])` ergibt in Reihenfolge: word `Wir`, phrase `treffen` (stelle `1-0`), word `morgen`, phrase `eine Entscheidung` (stelle `1-0`), other `.`. Leere Stellenliste → identisch mit `segment()`. Review Focus 3: `annotate` für `"He gave up."` mit Schlüssel `gave up` unverändert eine Phrase.
- [ ] **Step 2: Laufen lassen, schlägt fehl.**
- [ ] **Step 3: Implementieren.**
  - `app.js`, `renderText`: bei `text.lang === "de"` Grundliste `base-words-de.json` beim ersten deutschen Text laden (`state.baseDe`), `pruefeStellen(text.paragraphs, text.stellen || [], hasKey).gueltig` nach Absatz gruppieren (`id = "<p>-<index>"`, `p` ab 1, Absatz `p - 1`), an `renderParagraph` geben; `state.current.lang` setzen. `lookup`: bei Deutsch `glosses` dann `state.baseDe`, Bedeutung aus `en`; bei Englisch wie heute aus `de`. Deutscher Text zeigt nie `de` (Anti-Ziel).
  - Schild **Deutsch** (`badge`) in Bibliothekskarte, Lesekopf und Warteschlangen-Karte bei `lang === "de"`. Lesbare Vorschau eines wartenden deutschen Textes nutzt `state.baseDe`.
  - `add.js`: Haken ersetzen durch drei Radioknöpfe `Englisch lesen` (Voreinstellung), `Deutsch lesen, Englisch beim Antippen`, `Deutsch, ins Englische übertragen` mit Niveauwahl (nur bei der dritten sichtbar). Zweite setzt `eintrag.lang = "de"`, dritte wie bisher `translate`/`targetLevel`. Bestätigungstext nach dem Speichern bei Deutsch: „Er steht in der Warteschlange und wird auf Deutsch vorbereitet.“
  - `styles.css`: Radiogruppe im Stil von `.schalter`; keine neue Farbe für die Hervorhebung (`.active` wie heute).
- [ ] **Step 4: `npm test` grün.**
- [ ] **Step 5: Commit** `"Reader und Formular: deutsche Texte, getrennte Wendungen"`

### Task 9: Ausliefern und echt prüfen

- [ ] **Step 1:** `npm test` und `npm run test:php` (Ausgangslage wie oben).
- [ ] **Step 2:** `npm run deploy` (lädt `docs/` mit `base-words-de.json` und den Arbeiter hoch).
- [ ] **Step 3:** `node tools/screenshot.mjs`: keine JavaScript-Fehler; Formular mit drei Möglichkeiten sichtbar.
- [ ] **Step 4:** Einen kurzen deutschen Text (3 bis 4 Absätze mit mindestens einem trennbaren Verb und einem Funktionsverbgefüge) mit `node -e` über `api(["queue-add"], JSON.stringify({kind:"text", title, body, lang:"de"}))` aus `tools/server.mjs` in die Warteschlange legen, Arbeiter mit `sudo systemctl start --no-block englisch-lesen-arbeiter.service` anstoßen, im Journal verfolgen, bis er in der Bibliothek liegt. `npm run pull <id>` und `node tools/validate.mjs library/<id>.json`: `OK`, keine Warnung zu Stellen.
- [ ] **Step 5:** Im Browser (Screenshot-Werkzeug, Handy und Desktop): getrennte Wendung antippen, beide Teile hervorgehoben, Popup mit englischer Wendung. Einen bestehenden englischen Text öffnen: unverändert.
- [ ] **Step 6:** Den Testtext in der Bibliothek lassen oder auf Wunsch des Nutzers löschen. CHANGELOG gibt es im Projekt nicht; README ist in Task 7 aktualisiert. `git push`.
