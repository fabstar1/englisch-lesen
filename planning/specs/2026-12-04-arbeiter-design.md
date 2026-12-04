# Arbeiter: Warteschlange automatisch abarbeiten

Stand 2026-12-04, vom Nutzer freigegeben.

## Ziel

Was am Handy per **+** in die Warteschlange kommt, wird ohne Zutun übersetzt und erscheint in der Bibliothek, wie Uploads und Übungsblätter im Elternbereich der Lernspiele. Bisher geschah das nur, wenn jemand am Rechner `/add-text` aufrief.

## Entscheidungen

- Eigener Arbeiter auf dem Server (GEX44), gebaut wie der Lern-Arbeiter von Spiele, aber unabhängig von ihm. Verworfen: den Lern-Arbeiter mitbenutzen (läuft als `stilno-spiele`, darf die Bibliothek nicht beschreiben, koppelt die Projekte) und ein geplanter Task am PC (läuft nur, wenn der PC an ist).
- Modell Opus.
- Höchstens 10 Texte pro Tag.
- Fehlgeschlagene Einträge bleiben mit Grund stehen, ohne Knopf „Nochmal“ (neu einfügen genügt).
- `/add-text` am Rechner bleibt als Notweg und für Texte, die direkt in Claude Code kommen.

## Ablauf eines Eintrags

1. Die Seite legt den Eintrag wie bisher in `queue/` ab (`api.php`, `queue_hinzufuegen`).
2. Der systemd-Timer `englisch-lesen-arbeiter` startet alle 2 Minuten nach dem Ende des letzten Laufs `arbeiter.php` als Benutzer `stilno`. Eine Sperre im Datenordner verhindert zwei Läufe gleichzeitig.
3. Der Arbeiter nimmt den ältesten offenen Eintrag und setzt `status: "arbeit"` mit Zeitpunkt `seit`.
4. Er legt den Arbeitsordner `arbeit/<datei>/` im Datenordner an, mit `eintrag.json` (der Eintrag) und `grundwoerter.json` (Kopie von `docs/base-words.json`, damit Claude häufige Wörter weglässt).
5. Er startet `claude -p` im Arbeitsordner:
   - `--model opus`
   - `--allowedTools Read,Write,Edit,Glob,Grep,WebFetch,Task`, kein Bash
   - Prompt: Anweisungen aus `arbeiter/anweisungen.md` (abgeleitet aus `.claude/skills/add-text/SKILL.md`: Beschaffen, Extrahieren, Metadaten, Übersetzen im Kontext, Wendungen, deutsche Quellen ins Englische übertragen), dazu Datum und Id-Vorschlag.
   - Ergebnis: `text.json` im Format der Bibliothek. Lässt sich die Quelle nicht laden (Paywall, tote URL, leerer Inhalt) oder ist der Eintrag offensichtlich ein Versehen, schreibt Claude stattdessen `fehler.txt` mit einem Satz Grund.
6. PHP prüft `text.json` (`arbeiter/pruefung.php`): dieselben Regeln wie `tools/lib.mjs` (`checkSchema`, `checkGloss`, `coverage`). Fehlende Wörter, Schemafehler oder Wendungen ohne Vorkommen gehen als Liste an Claude zurück, in derselben Sitzung (`--resume`), höchstens zweimal.
7. Besteht der Text:
   - Ist der Eintrag inzwischen gelöscht, wird das Ergebnis verworfen.
   - Sonst: Id festlegen (gibt es sie schon, `-2`, `-3` … anhängen), `addedAt` = heute, `text_speichern($text, index_eintrag)` aus `api.php`, Eintrag aus `queue/` löschen, Arbeitsordner löschen.
8. Danach der nächste Eintrag, bis keiner mehr offen ist, die Tagesgrenze erreicht ist oder Claude das Nutzungslimit meldet.

Die Bibliothek zeigt Texte mit `textContent` an, HTML im Text richtet nichts an. Die Prüfung verlangt trotzdem Text ohne Steuerzeichen.

## Teile

| Teil | Zweck |
|---|---|
| `arbeiter/arbeiter.php` | Ablauf oben, Aufruf von Claude, Protokoll (eine Zeile je Schritt) |
| `arbeiter/pruefung.php` | Wortzerlegung (wie `docs/tokenizer.js`, Grundlage `Spiele/ki/textpruefung.php`) und Prüfregeln (wie `tools/lib.mjs`), Bau des Index-Eintrags (wie `indexEintrag`) |
| `arbeiter/anweisungen.md` | Anweisungen für Claude |
| `docs/api.php` | Einträge mit `status` (`arbeit` oder `fehler`), `seit`, `grund`, `nicht_vor`; Funktionen zum Setzen; `queue-list` liefert sie mit |
| `docs/app.js` | Schild „wird übersetzt …“ bzw. „fehlgeschlagen: <Grund>“ statt „wartet auf Verarbeitung“ |
| `tools/deploy.mjs` | lädt `arbeiter/` zusätzlich nach `/home/stilno/englisch-lesen-ki/` (außerhalb des Webspaces) |
| `tools/server/einrichten.sh` | einmalig vom Nutzer mit sudo: HOME `/var/lib/englisch-lesen-arbeiter` mit eigener Claude-Installation, `/etc/englisch-lesen-arbeiter/env` (root, 600; Token aus `/etc/lern-arbeiter/env`), Dienst und Timer |

## Fehler

| Fall | Verhalten | In der Bibliothek |
|---|---|---|
| `fehler.txt` geschrieben | `status: "fehler"`, `grund` = Inhalt (gekürzt) | „fehlgeschlagen: <Grund>“ |
| Prüfung nach zwei Nachbesserungen nicht bestanden | `status: "fehler"`, Grund nennt die Zahl der Mängel | „fehlgeschlagen: …“ |
| Nutzungslimit | Eintrag wieder offen, `nicht_vor` = jetzt + 30 Minuten; Lauf endet | „wartet auf Verarbeitung“ |
| Anmeldung abgelaufen | `status: "fehler"`, Grund „Die Anmeldung von Claude auf dem Server ist abgelaufen“ | „fehlgeschlagen: …“ |
| Lauf stirbt | Ein Eintrag mit `status: "arbeit"` und `seit` älter als 3 Stunden gilt wieder als offen | „wartet auf Verarbeitung“ |
| Tagesgrenze erreicht | Lauf endet, Rest wartet; Zähler und Grenze in `arbeiter.json` im Datenordner, Grenze mit `arbeiter.php --grenze <n>` änderbar (0 pausiert) | „wartet auf Verarbeitung“ |

Gelöscht wird ein fehlgeschlagener Eintrag wie jeder andere über **Löschen**.

## Sandbox (systemd)

- `User=stilno`, oneshot, `TimeoutStartSec=3h`, Timer `OnBootSec=2min`, `OnUnitInactiveSec=2min`
- `ProtectSystem=strict`, `ProtectHome=tmpfs`
- `BindPaths=/home/stilno/daten/englisch-lesen`
- `BindReadOnlyPaths=/home/stilno/englisch-lesen-ki /home/stilno/htdocs/www.stilno.de/englisch-lesen` (Code und `api.php`, `base-words.json`)
- `ReadWritePaths=/var/lib/englisch-lesen-arbeiter`
- `PrivateTmp`, `PrivateDevices`, `NoNewPrivileges` und die übrigen Schalter wie beim Lern-Arbeiter
- Netz: nur ausgehend (Anthropic, `WebFetch`). Kein Port.

## Dokumentation

- README von Englisch-Lesen: neuer Ablauf, Betrieb, Notweg `/add-text`.
- `GEX44-Server`: `services/englisch-lesen-arbeiter.md`, CHANGELOG, Runbook zum Token-Wechsel nennt den dritten Ort (`/etc/englisch-lesen-arbeiter/env`).

## Tests

- PHP: Status der Warteschlange in `api.php` (setzen, auflisten, alte `arbeit` wieder offen).
- PHP gegen Node: dieselben Beispieltexte (gültig, fehlende Wörter, falsche Wortart, Wendung ohne Vorkommen, Apostrophe und Bindestriche) liefern in `pruefung.php` und `tools/lib.mjs` dieselben Befunde und dieselben Wortschlüssel.
- Arbeiter mit Claude-Attrappe (wie `Spiele/tests/hilfe/claude-attrappe.php`): Erfolg, fehlende Wörter mit Nachbesserung, zweimal nicht bestanden, `fehler.txt`, Nutzungslimit, Eintrag während des Laufs gelöscht, Tagesgrenze, Id schon vergeben.
- Live: die beiden wartenden Anthropic-Einträge (der doppelte wird vorher gelöscht) sind der erste echte Lauf.

## Nachtrag aus dem Umsetzungsplan

Claude arbeitet in zwei Schritten: Lauf 1 beschafft den Text und schreibt `text.json` ohne Übersetzungen. Der Arbeiter berechnet die Wörter ohne Eintrag (Grundwörter abgezogen) und gibt sie in Lauf 2 als `woerter.json` in Blöcken zu 150 vor; Claude schreibt `teile/<n>.json`, der Arbeiter führt zusammen. So muss Claude die Wörter nicht selbst zählen (es hat kein Bash), und `grundwoerter.json` im Arbeitsordner entfällt. Plan: `planning/plans/2026-12-04-arbeiter.md`.
