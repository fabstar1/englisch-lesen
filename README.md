# Englisch lesen

Englische Texte lesen und jedes Wort antippen: Ein Popup zeigt die deutsche Übersetzung, wie das Wort in diesem Text gemeint ist, dazu Grundform, Wortart und eine kurze Erklärung. Gut lesbar auf Handy, iPad und PC, mit Tag- und Nachtmodus.

**Adresse:** https://www.stilno.de/englisch-lesen/ (auch `stilno.de/englisch-lesen`). Die Seite liegt auf dem eigenen Server (GEX44, CloudPanel) hinter der PIN-Tür von stilno.de: Wer dort angemeldet ist, sieht die Bibliothek. Ein eigenes Passwort oder eine Verschlüsselung gibt es nicht mehr (bis 2026-12-03 lief die Seite verschlüsselt auf GitHub Pages).

Texte kommen auf zwei Wegen hinein: unterwegs per **+** auf der Seite selbst, oder am Rechner in Claude Code mit `/add-text`. Übersetzt wird immer in Claude Code, das kostet nichts über dein Abo hinaus.

## Aufbau

- `docs/` die Website. `npm run deploy` lädt sie nach `/home/stilno/htdocs/www.stilno.de/englisch-lesen/`.
- `docs/api.php` die Schnittstelle zum Server: Bibliothek, Texte, Warteschlange, Löschen. Dieselbe Datei bedienen die Werkzeuge über SSH.
- **Die Texte liegen nur auf dem Server**, in `/home/stilno/daten/englisch-lesen/` (außerhalb des Webspaces, ein Deploy berührt sie nie): `texts/<id>.json`, `index.json` (Bibliothek), `queue/` (Einträge vom Handy).
- `library/` (nicht im Repo) ist die Arbeitskopie in Claude Code: Hier entsteht ein Text, bevor `publish` ihn hochlädt.
- `tools/` Skripte, `tests/` Tests, `.claude/skills/add-text/` der Skill, `planning/` alte Spezifikationen (beschreiben noch die GitHub-Fassung).

## Voraussetzungen am Rechner

Node 22 oder neuer und SSH-Zugang zum Server als `fab` (Host-Alias `server`, siehe globale CLAUDE.md). Am Windows-Rechner nehmen die Werkzeuge automatisch den Windows-SSH-Client, weil nur er den Schlüssel aus dem Agenten nutzen kann. Für `npm run test:php` PHP 8.5 mit mbstring oder Docker.

## Text hinzufügen

### Unterwegs, auf dem Handy

In der Bibliothek oben auf **+** tippen. Dort entweder einen Link einfügen oder einen kopierten Text. Der Eintrag landet in der Warteschlange auf dem Server. Ein eingefügter Text ist sofort lesbar, nur ohne die textspezifischen Übersetzungen.

**Deutsche Artikel auf Englisch lesen:** Haken bei **Quelle ist deutsch, ins Englische übersetzen** setzen und ein Niveau von A2 bis C1 wählen (Voreinstellung B2). Der Artikel wird zuerst ins Englische übertragen und dann Wort für Wort verglost. In der Bibliothek steht dann „aus dem Deutschen“.

### Am Rechner, in Claude Code

    /add-text                         holt alles aus der Warteschlange und übersetzt es
    /add-text https://beispiel.org/a  direkt eine URL (oder ein Dateipfad, oder eingefügter Text)

Ein längerer Artikel braucht einige Minuten. Fertige Texte sind sofort auf allen Geräten da, es gibt nichts zu committen.

Von Hand:

    npm run queue list                 Warteschlange ansehen
    npm run queue clear <datei>        einen Eintrag entfernen (oder --all)
    npm run publish <id>               Text aus library/ prüfen und hochladen (ersetzt einen gleichnamigen)

### Lesetexte aus den Lernspielen

Bestellen Eltern in den Lernspielen (spiele.stilno.de) einen englischen Lesetext, stellt das Projekt `Spiele` ihn nach der Prüfung selbst in die Bibliothek: gemischt mit den anderen Texten, mit dem Schild **für <Name des Kindes>** und mit den Vokabeln des Themas gelb hinterlegt. Ausgeblendet oder gelöscht wird so ein Text im Elternbereich der Lernspiele, dann verschwindet er auch hier; in der Bibliothek hat er kein **Löschen**.

Technisch: `api.php?a=import…` über den internen Port 8080 des Servers (ohne PIN-Tür), nur mit dem Schlüssel aus `import-token` im Datenordner. Der Import ändert und löscht nur Texte mit `child`, nie die eigenen der Bibliothek. Eingerichtet wird der Schlüssel einmal auf dem Server, ohne dass er irgendwo erscheint:

    sudo -u stilno php8.5 /home/stilno/htdocs/www.stilno.de/englisch-lesen/api.php import-token \
      | sudo -u stilno-spiele env LERN_API=/home/stilno-spiele/htdocs/spiele.stilno.de/api LERNSTAND_DATEN=/home/stilno-spiele/htdocs/lernstand-daten php8.5 /home/stilno-spiele/htdocs/lern-ki/englisch-lesen.php schluessel-setzen

## Texte löschen

Auf jeder Karte in der Bibliothek steht unten **Löschen**. Der erste Tipp fragt nach, der zweite löscht sofort und endgültig, auf allen Geräten. Das gilt für fertige Texte und für Einträge in der Warteschlange. Eine Kopie in `library/` auf einem Rechner bleibt davon unberührt.

## Einträge korrigieren

    npm run pull <id>         holt den Text vom Server nach library/ (--force überschreibt die lokale Fassung)
    # library/<id>.json bearbeiten
    node tools/validate.mjs library/<id>.json
    npm run publish <id>

`npm run pull` ohne Id holt alle Texte, `node tools/pull.mjs --list` zeigt nur die Ids.

## Website ändern

    npm test              Node-Tests
    npm run test:php      Tests für api.php (PHP am Rechner, ohne mbstring PHP 8.5 in Docker)
    npm run deploy        stempelt und lädt docs/ hoch (der Ordner wird als Ganzes ausgetauscht)

Danach im Browser prüfen. `node tools/screenshot.mjs` macht Bilder auf Handy, Tablet und Desktop, hell und dunkel, und meldet JavaScript-Fehler. Es meldet sich mit einer Testsitzung der PIN-Tür an (`tor.php test-sitzung`, 10 Minuten gültig); die PIN wird dafür nie gebraucht oder verändert.

`npm run serve` zeigt `docs/` lokal, aber ohne `api.php`: Die Bibliothek meldet dort nur, dass sie nicht erreichbar ist. Geprüft wird deshalb auf dem Server.

## Warum die Seite nach einer Änderung sofort neu lädt

nginx liefert `.js` und `.css` mit „expires max“ aus, der Browser würde sie also ewig aus dem Zwischenspeicher nehmen. Deshalb hängt `npm run stamp` an jeden Verweis auf ein Modul oder die Stile eine Kennung aus dem Dateiinhalt, etwa `app.js?v=2c4b5999`. Ändert sich der Inhalt, ändert sich die Kennung, und der Browser holt die Datei neu. `npm run deploy` stempelt automatisch.

## Sicherung

Die Texte liegen nur auf dem Server und werden bewusst nicht gesichert (Entscheidung vom 2026-12-03: Ein verlorener Text lässt sich mit `/add-text` neu anlegen). Wer einzelne Texte am Rechner haben will: `npm run pull`.

## Manuelle Prüfliste

iPhone Safari, iPad Safari, Desktop Chrome; jeweils Hell und Dunkel: PIN-Seite, Bibliothek, Text öffnen, Wort tippen (Blatt bzw. Kästchen), Wendung tippen, zweites Tippen schließt, Escape schließt, A−/A+, Scrollposition nach Zurück und erneutem Öffnen, Zurück-Taste des Browsers, „Zum Home-Bildschirm“, **+** mit Link und mit Text, Löschen, Abmelden.
