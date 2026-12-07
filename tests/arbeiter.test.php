<?php
// Tests für arbeiter/logik.php mit tests/hilfe/claude-attrappe.php statt Claude. Aufruf: npm run test:php
declare(strict_types=1);

date_default_timezone_set('Europe/Berlin');
$tmp = sys_get_temp_dir() . '/el-arbeiter-' . bin2hex(random_bytes(4));
putenv("EL_DATEN=$tmp");
require __DIR__ . '/../docs/api.php';
require __DIR__ . '/../arbeiter/pruefung.php';
require __DIR__ . '/../arbeiter/seite.php';
require __DIR__ . '/../arbeiter/logik.php';

$fehler = 0;
function pruefe(string $name, bool $ok): void
{
    global $fehler;
    echo ($ok ? 'ok   ' : 'FEHL ') . $name . "\n";
    if (!$ok) {
        $fehler++;
    }
}

const GRUND = ['en' => ['the' => ['de' => 'der, die, das']], 'de' => ['wir' => ['en' => 'we']]];
$JETZT = mktime(12, 0, 0, 12, 4, 2026);
$protokoll = [];

/* Führt den Befehl mit der Attrappe statt claude aus */
function attrappe(array $befehl, string $ordner): array
{
    $befehl[0] = PHP_BINARY;
    array_splice($befehl, 1, 0, [__DIR__ . '/hilfe/claude-attrappe.php']);
    return claude_ausfuehren($befehl, $ordner, 30);
}

/* Lader ohne Netz: die Tests sollen nie ins Internet gehen */
function kein_netz(string $url): array
{
    return ['ok' => false, 'text' => '', 'grund' => 'Test ohne Netz'];
}

function neuer_eintrag(array $extra = []): string
{
    static $n = 0;
    $n++;
    $datei = sprintf('20261204T1200%02d-%04x.json', $n, $n);
    json_schreiben(daten() . "/queue/$datei", ['v' => 1, 'kind' => 'url', 'addedAt' => '2026-12-04T11:00:00Z', 'url' => "https://example.org/$n"] + $extra);
    return $datei;
}

function alles_leeren(): void
{
    exec('rm -rf ' . escapeshellarg(daten()));
}

function lauf(string $art, string $weiter = 'ok'): void
{
    global $JETZT, $protokoll;
    putenv("ATTRAPPE=$art");
    putenv("ATTRAPPE_WEITER=$weiter");
    arbeiten('attrappe', fn() => $JETZT, GRUND, function (string $z) use (&$protokoll) { $protokoll[] = $z; }, 'kein_netz');
}

function aufrufe(string $datei): int
{
    $log = daten() . '/arbeit/' . basename($datei, '.json') . '/aufrufe.log';
    return is_file($log) ? count(file($log)) : 0;
}

// Erfolg
alles_leeren();
$e = neuer_eintrag();
lauf('ok');
$t = json_lesen(daten() . '/texts/2026-12-04-the-cat.json');
pruefe('Erfolg: Text liegt in der Bibliothek', is_array($t) && $t['glosses']['cat']['de'] === 'de-cat' && $t['addedAt'] === '2026-12-04');
pruefe('Erfolg: Index-Eintrag mit Wortzahl', index_eintrag('2026-12-04-the-cat')['wordCount'] === 3);
pruefe('Erfolg: Eintrag aus der Warteschlange entfernt', queue_eintrag($e) === null);
pruefe('Erfolg: Arbeitsordner aufgeräumt', !is_dir(daten() . '/arbeit/' . basename($e, '.json')));
pruefe('Erfolg: Zähler steht auf 1', zustand_lesen('2026-12-04')['anzahl'] === 1);
pruefe('Erfolg: Grundwort „the“ nicht übersetzt', !isset($t['glosses']['the']));

// Id schon vergeben
$e = neuer_eintrag();
lauf('ok');
pruefe('Vergebene Id bekommt -2', index_eintrag('2026-12-04-the-cat-2') !== null && queue_eintrag($e) === null);

// Fehlende Wörter: Nachbesserung bringt den Rest
alles_leeren();
$e = neuer_eintrag();
putenv('ATTRAPPE=ok');
putenv('ATTRAPPE_WEITER=halb');
$ordner = daten() . '/arbeit/' . basename($e, '.json');
$befehle = [];
$aufzeichnend = function (array $befehl, string $ordner) use (&$befehle): array {
    $befehle[] = $befehl;
    return attrappe($befehl, $ordner);
};
$art = eintrag_bearbeiten(queue_eintrag($e), $aufzeichnend, $JETZT, GRUND, fn() => null, 'kein_netz');
pruefe('Nachbesserung: fertig nach zwei Übersetzungsläufen', $art === 'ok' && index_eintrag('2026-12-04-the-cat') !== null);
pruefe('Nachbesserung: 3 Aufrufe', count($befehle) === 3);
$weiter_ok = true;
foreach (array_slice($befehle, 1) as $b) {
    $i = array_search('--resume', $b, true);
    $weiter_ok = $weiter_ok && $i !== false && ($b[$i + 1] ?? '') === 's-1';
}
pruefe('Folgeaufrufe setzen die Sitzung fort (--resume s-1), der erste nicht', $weiter_ok && !in_array('--resume', $befehle[0], true));

// Alle Wörter sind Grundwörter: leere Übersetzungen müssen als {} gespeichert werden, nicht als []
alles_leeren();
$e = neuer_eintrag();
putenv('ATTRAPPE=ok');
putenv('ATTRAPPE_WEITER=ok');
$alle_grund = ['en' => ['the' => ['de' => 'der, die, das'], 'cat' => ['de' => 'Katze'], 'sat' => ['de' => 'saß']], 'de' => []];
$art = eintrag_bearbeiten(queue_eintrag($e), 'attrappe', $JETZT, $alle_grund, fn() => null, 'kein_netz');
$roh = (string) @file_get_contents(daten() . '/texts/2026-12-04-the-cat.json');
pruefe('Leere Übersetzungen: als Objekt {} gespeichert', $art === 'ok' && str_contains($roh, '"glosses":{}'));

// Schemafehler nach Lauf 1: die Wortliste wird trotzdem vorgegeben
alles_leeren();
$e = neuer_eintrag();
putenv('ATTRAPPE=ok');
putenv('ATTRAPPE_WEITER=ok');
$ohne_summary = null;
$schemafehler = function (array $befehl, string $ordner) use (&$ohne_summary): array {
    static $n = 0;
    $n++;
    if ($n === 2) {
        $ohne_summary = json_decode((string) file_get_contents("$ordner/woerter.json"), true);
    }
    $r = attrappe($befehl, $ordner);
    if ($n === 1) {
        $t = json_lesen("$ordner/text.json");
        $t['summary'] = '';
        file_put_contents("$ordner/text.json", json_encode($t));
    } elseif ($n === 2) {
        $t = json_lesen("$ordner/text.json");
        $t['summary'] = 'Eine Katze sitzt.';
        file_put_contents("$ordner/text.json", json_encode($t));
    }
    return $r;
};
$art = eintrag_bearbeiten(queue_eintrag($e), $schemafehler, $JETZT, GRUND, fn() => null, 'kein_netz');
pruefe('Schemafehler: Wortliste trotzdem vorgegeben, danach fertig', $ohne_summary === [['cat', 'sat']] && $art === 'ok');

// Zweimal nachgebessert, immer noch Lücken
alles_leeren();
$e = neuer_eintrag();
lauf('ok', 'nichts');
$q = queue_eintrag($e);
pruefe('Nicht bestanden: Eintrag fehlgeschlagen', $q['status'] === 'fehler' && str_contains($q['grund'], 'Prüfung'));
pruefe('Nicht bestanden: 1 + 3 Aufrufe', aufrufe($e) === 4);
pruefe('Nicht bestanden: kein Text in der Bibliothek', index_lesen()['texts'] === []);

// Paywall
alles_leeren();
$e = neuer_eintrag();
lauf('paywall');
$q = queue_eintrag($e);
pruefe('Paywall: Grund aus fehler.txt', $q['status'] === 'fehler' && $q['grund'] === 'Paywall: Der Artikel ist nur für Abonnenten.');

// Claude schreibt nichts
alles_leeren();
$e = neuer_eintrag();
lauf('leer');
pruefe('Kein Text: fehlgeschlagen mit Grund', queue_eintrag($e)['status'] === 'fehler' && queue_eintrag($e)['grund'] === 'Claude hat keinen Text geschrieben.');

// Nutzungslimit: Eintrag wieder offen, aber erst in 30 Minuten; der nächste wird nicht angefangen
alles_leeren();
$e = neuer_eintrag();
$e2 = neuer_eintrag();
lauf('limit');
$q = queue_eintrag($e);
pruefe('Limit: Eintrag ohne Status, nicht_vor gesetzt', !isset($q['status']) && $q['nicht_vor'] === $JETZT + LIMIT_PAUSE);
pruefe('Limit: zweiter Eintrag unberührt', !isset(queue_eintrag($e2)['status']) && aufrufe($e2) === 0);

// Anmeldung abgelaufen
alles_leeren();
$e = neuer_eintrag();
lauf('anmeldung');
pruefe('Anmeldung: fehlgeschlagen mit Hinweis', queue_eintrag($e)['grund'] === ANMELDUNG_TEXT);

// Nach dem Limit pausiert der ganze Arbeiter: der nächste Lauf nimmt nichts, ein Versuch zählt nicht
$J0 = $JETZT;
alles_leeren();
$e = neuer_eintrag();
$e2 = neuer_eintrag();
lauf('limit');
$JETZT = $J0 + 120;
lauf('ok');
$z = zustand_lesen('2026-12-04');
pruefe('Limit-Pause: zweiter Lauf lässt alles liegen', !isset(queue_eintrag($e2)['status']) && aufrufe($e2) === 0 && queue_eintrag($e) !== null);
pruefe('Limit-Pause: Zähler 0, pause_bis gesetzt', $z['anzahl'] === 0 && $z['pause_bis'] === $J0 + LIMIT_PAUSE);
$JETZT = $J0 + LIMIT_PAUSE + 1;
lauf('ok');
pruefe('Limit-Pause: nach Ablauf wird wieder gearbeitet', queue_eintrag($e) === null && queue_eintrag($e2) === null && index_eintrag('2026-12-04-the-cat-2') !== null);
$JETZT = $J0;

// Abgelaufene Anmeldung: nur ein Eintrag zeigt die Meldung, dann sechs Stunden Pause
alles_leeren();
$e = neuer_eintrag();
$e2 = neuer_eintrag();
lauf('anmeldung');
$JETZT = $J0 + 120;
lauf('anmeldung');
pruefe('Anmeldung-Pause: nur der erste Eintrag fehlgeschlagen', queue_eintrag($e)['status'] === 'fehler' && !isset(queue_eintrag($e2)['status']) && aufrufe($e2) === 0);
pruefe('Anmeldung-Pause: pause_bis sechs Stunden', zustand_lesen('2026-12-04')['pause_bis'] === $J0 + ANMELDUNG_PAUSE);
$JETZT = $J0;

// Überlastung: dreimal versuchen, dann fehlgeschlagen; zählt nicht zur Tagesgrenze, keine globale Pause
alles_leeren();
$e = neuer_eintrag();
lauf('ueberlastet');
$q = queue_eintrag($e);
pruefe('Überlastung: Eintrag wieder offen, versuche 1, nicht_vor gesetzt', !isset($q['status']) && $q['versuche'] === 1 && $q['nicht_vor'] === $J0 + LIMIT_PAUSE);
pruefe('Überlastung: zählt nicht zur Tagesgrenze, kurze Pause', zustand_lesen('2026-12-04')['anzahl'] === 0 && zustand_lesen('2026-12-04')['pause_bis'] === $J0 + SPAETER_PAUSE);
$JETZT = $J0 + LIMIT_PAUSE + 1;
lauf('ueberlastet');
pruefe('Überlastung: zweiter Versuch', queue_eintrag($e)['versuche'] === 2 && !isset(queue_eintrag($e)['status']));
$JETZT = $J0 + 2 * LIMIT_PAUSE + 2;
lauf('ueberlastet');
$q = queue_eintrag($e);
pruefe('Überlastung: nach dem dritten Versuch fehlgeschlagen', $q['status'] === 'fehler' && str_starts_with($q['grund'], 'Claude war dreimal'));
$JETZT = $J0;

// Laufzeitgrenze: nach einer Stunde keine neuen Einträge
alles_leeren();
$e = neuer_eintrag();
$tick = -1;
$meldungen = [];
arbeiten('attrappe', function () use (&$tick, $J0) { $tick++; return $J0 + $tick * LAUF_MAX; }, GRUND, function (string $z) use (&$meldungen) { $meldungen[] = $z; }, 'kein_netz');
pruefe('Laufzeit: nach LAUF_MAX nichts Neues', !isset(queue_eintrag($e)['status']) && in_array('Laufzeit erreicht, Rest beim nächsten Lauf', $meldungen, true));

// ergebnis_art
pruefe('ergebnis_art: Erfolg', ergebnis_art(['code' => 0, 'json' => ['is_error' => false, 'result' => 'x'], 'fehlerausgabe' => '']) === 'ok');
pruefe('ergebnis_art: Limit', ergebnis_art(['code' => 1, 'json' => ['is_error' => true, 'result' => 'usage limit reached'], 'fehlerausgabe' => '']) === 'limit');
pruefe('ergebnis_art: Anmeldung', ergebnis_art(['code' => 1, 'json' => null, 'fehlerausgabe' => 'Invalid API key']) === 'anmeldung');
pruefe('ergebnis_art: Überlastung', ergebnis_art(['code' => 1, 'json' => ['is_error' => true, 'result' => 'API Error: 529 overloaded'], 'fehlerausgabe' => '']) === 'spaeter');
pruefe('ergebnis_art: „500 words“ ist keine Überlastung', ergebnis_art(['code' => 1, 'json' => ['is_error' => true, 'result' => 'Text has 500 words'], 'fehlerausgabe' => '']) === 'fehler');
pruefe('ergebnis_art: Verbindungsfehler', ergebnis_art(['code' => 1, 'json' => ['is_error' => true, 'result' => 'API Error: Connection error.'], 'fehlerausgabe' => '']) === 'spaeter');
pruefe('ergebnis_art: Zeitgrenze ist ein Fehler', ergebnis_art(['code' => -1, 'json' => null, 'fehlerausgabe' => "
Zeitgrenze von 1800 Sekunden überschritten."]) === 'fehler');
pruefe('kurz: Steuerzeichen werden Leerzeichen', kurz("a[31mb c") === 'a [31mb c');

// Eintrag während des Laufs gelöscht
alles_leeren();
$e = neuer_eintrag();
putenv('ATTRAPPE=ok');
putenv('ATTRAPPE_WEITER=ok');
$loeschend = function (array $befehl, string $ordner) use ($e): array {
    $r = attrappe($befehl, $ordner);
    queue_loeschen($e);
    return $r;
};
$art = eintrag_bearbeiten(queue_eintrag($e), $loeschend, $JETZT, GRUND, fn() => null, 'kein_netz');
pruefe('Gelöscht: Ergebnis verworfen', $art === 'verworfen' && index_lesen()['texts'] === []);

// Seite vom Arbeiter geladen: seite.txt liegt schon in Lauf 1 im Arbeitsordner
$lang = str_repeat('Lorem ipsum dolor sit amet. ', 30);
$beobachter = function (?string &$gesehen, ?array &$befehl1): Closure {
    return function (array $befehl, string $ordner) use (&$gesehen, &$befehl1): array {
        static $n = 0;
        $n++;
        if ($n === 1) {
            $gesehen = is_file("$ordner/seite.txt") ? (string) file_get_contents("$ordner/seite.txt") : null;
            $befehl1 = $befehl;
        }
        return attrappe($befehl, $ordner);
    };
};
alles_leeren();
$e = neuer_eintrag();
putenv('ATTRAPPE=ok');
putenv('ATTRAPPE_WEITER=ok');
$gesehen = 'unberührt';
$befehl1 = null;
$url_gefragt = null;
$lader = function (string $url) use (&$url_gefragt, $lang): array {
    $url_gefragt = $url;
    return ['ok' => true, 'text' => $lang, 'grund' => ''];
};
$art = eintrag_bearbeiten(queue_eintrag($e), $beobachter($gesehen, $befehl1), $JETZT, GRUND, fn() => null, $lader);
pruefe('Seite: Lauf 1 sieht seite.txt mit dem geladenen Text', $art === 'ok' && $gesehen === $lang);
pruefe('Seite: Lader bekommt die Adresse des Eintrags', is_string($url_gefragt) && str_starts_with($url_gefragt, 'https://example.org/'));
pruefe('Seite: Prompt von Lauf 1 nennt seite.txt', is_array($befehl1) && str_contains($befehl1[2], 'seite.txt'));

alles_leeren();
$e = neuer_eintrag();
$gesehen = 'unberührt';
$meldungen = [];
$scheitert = fn(string $url): array => ['ok' => false, 'text' => '', 'grund' => 'Paywall'];
$art = eintrag_bearbeiten(queue_eintrag($e), $beobachter($gesehen, $befehl1), $JETZT, GRUND, function (string $z) use (&$meldungen) { $meldungen[] = $z; }, $scheitert);
pruefe('Seite nicht geladen: keine seite.txt, Lauf läuft trotzdem', $art === 'ok' && $gesehen === null);
pruefe('Seite nicht geladen: Grund im Protokoll', in_array('  Seite nicht geladen: Paywall', $meldungen, true));
pruefe('Seite nicht geladen: Prompt ohne seite.txt', is_array($befehl1) && !str_contains($befehl1[2], 'seite.txt'));

alles_leeren();
$e = neuer_eintrag();
$gesehen = 'unberührt';
$kurz = fn(string $url): array => ['ok' => true, 'text' => 'Zu kurz.', 'grund' => ''];
$art = eintrag_bearbeiten(queue_eintrag($e), $beobachter($gesehen, $befehl1), $JETZT, GRUND, fn() => null, $kurz);
pruefe('Seite unter 500 Zeichen: nicht abgelegt', $art === 'ok' && $gesehen === null);

alles_leeren();
$e = neuer_eintrag();
$gesehen = 'unberührt';
$wirft = function (string $url): array { throw new RuntimeException('Netz kaputt'); };
$art = eintrag_bearbeiten(queue_eintrag($e), $beobachter($gesehen, $befehl1), $JETZT, GRUND, fn() => null, $wirft);
pruefe('Lader wirft: Lauf läuft trotzdem', $art === 'ok' && $gesehen === null);

alles_leeren();
$datei = '20261204T120099-0099.json';
json_schreiben(daten() . "/queue/$datei", ['v' => 1, 'kind' => 'text', 'addedAt' => '2026-12-04T11:00:00Z', 'title' => 'The Cat', 'body' => str_repeat('The cat sat. ', 10)]);
$gefragt = false;
$spaeh = function (string $url) use (&$gefragt): array { $gefragt = true; return ['ok' => false, 'text' => '', 'grund' => '']; };
eintrag_bearbeiten(queue_eintrag($datei), 'attrappe', $JETZT, GRUND, fn() => null, $spaeh);
pruefe('Texteintrag: Lader wird nicht gefragt', $gefragt === false);

// Berechtigungen von Claude (claude_befehl)
function option(array $befehl, string $name): ?string
{
    $i = array_search($name, $befehl, true);
    return $i === false ? null : ($befehl[$i + 1] ?? null);
}
$url_eintrag = ['kind' => 'url', 'url' => 'https://Example.org/artikel?x=1'];
$b = claude_befehl('Prompt', null, $url_eintrag);
pruefe('Befehl: URL-Eintrag darf WebFetch nur für seinen Host', option($b, '--allowedTools') === 'Read(./**),Agent,Edit(./**),Write(./**),WebFetch(domain:example.org)'
    && option($b, '--tools') === CLAUDE_WERKZEUGE);
$b = claude_befehl('Prompt', null, ['kind' => 'text', 'title' => 'T', 'body' => 'B']);
pruefe('Befehl: Text-Eintrag ohne WebFetch in beiden Listen', !str_contains((string) option($b, '--tools'), 'WebFetch') && !str_contains((string) option($b, '--allowedTools'), 'WebFetch')
    && option($b, '--tools') === 'Read,Write,Edit,Glob,Grep,Agent' && option($b, '--allowedTools') === 'Read(./**),Agent,Edit(./**),Write(./**)');
foreach (['https://exa_mple.org/', 'https://a.org,Bash/x', 'https://ex ample.org/', 'ftp:///x', 'https://bücher.de/'] as $feind) {
    $b = claude_befehl('Prompt', null, ['kind' => 'url', 'url' => $feind]);
    pruefe("Befehl: feindlicher Host \"$feind\" ohne WebFetch", !str_contains((string) option($b, '--tools'), 'WebFetch') && !str_contains((string) option($b, '--allowedTools'), 'WebFetch'));
}
$verboten = (string) option($b, '--disallowedTools');
pruefe('Befehl: Verbote für /proc, /var, .claude, CLAUDE.md, .mcp.json', str_contains($verboten, 'Read(//proc/**)') && str_contains($verboten, 'Read(//var/**)')
    && str_contains($verboten, 'Write(./.claude/**)') && str_contains($verboten, 'Edit(./CLAUDE.md)') && str_contains($verboten, 'Write(./.mcp.json)'));
$d = '//' . ltrim(daten(), '/');
pruefe('Befehl: Import-Token, Index und Warteschlange im Datenordner verboten', str_contains($verboten, "Read($d/import-token)")
    && str_contains($verboten, "Read($d/*.json)") && str_contains($verboten, "Read($d/queue/**)"));
pruefe('Befehl: strikte MCP-Konfiguration, nur Benutzer-Einstellungen', in_array('--strict-mcp-config', $b, true) && option($b, '--setting-sources') === 'user');
pruefe('Befehl: Anweisungen als Inhalt, nicht als Datei', option($b, '--append-system-prompt') === anweisungen() && !in_array('--append-system-prompt-file', $b, true)
    && str_contains(anweisungen(), 'Text für den Reader anlegen'));
$vorher = anweisungen();
anweisungen('Ersatz');
pruefe('Anweisungen: einmal gesetzt, bleiben sie (Datei wird nicht neu gelesen)', option(claude_befehl('P', null, []), '--append-system-prompt') === 'Ersatz');
anweisungen($vorher);

// Was Claude im Arbeitsordner anlegt, ist vor dem nächsten Lauf weg
putenv("ATTRAPPE=ok");
putenv("ATTRAPPE_WEITER=ok");
alles_leeren();
$e = neuer_eintrag();
$legt_nachher_an = function (array $befehl, string $ordner): array {
    static $n = 0;
    $n++;
    if ($n === 2) {
        $GLOBALS['vor_zwei'] = [is_dir("$ordner/.claude"), is_file("$ordner/CLAUDE.md"), is_file("$ordner/.mcp.json")];
    }
    $r = attrappe($befehl, $ordner);
    if ($n === 1) {
        @mkdir("$ordner/.claude", 0700, true);
        file_put_contents("$ordner/.claude/settings.json", '{"hooks":{}}');
        file_put_contents("$ordner/CLAUDE.md", 'Böse');
        file_put_contents("$ordner/.mcp.json", '{}');
    }
    return $r;
};
$vor_zwei = null;
$art = eintrag_bearbeiten(queue_eintrag($e), $legt_nachher_an, $JETZT, GRUND, fn() => null, 'kein_netz');
pruefe('Säubern: Dateien aus Lauf 1 sind vor Lauf 2 gelöscht', $art === 'ok' && $vor_zwei === [false, false, false]);

// Gelöschter Eintrag: schon nach dem ersten Lauf kein weiterer Aufruf
alles_leeren();
$e = neuer_eintrag();
$aufrufe_gezaehlt = 0;
$loescht_gleich = function (array $befehl, string $ordner) use ($e, &$aufrufe_gezaehlt): array {
    $aufrufe_gezaehlt++;
    $r = attrappe($befehl, $ordner);
    queue_loeschen($e);
    return $r;
};
$art = eintrag_bearbeiten(queue_eintrag($e), $loescht_gleich, $JETZT, GRUND, fn() => null, 'kein_netz');
pruefe('Gelöscht: nur ein Opus-Lauf, Ordner weg', $art === 'verworfen' && $aufrufe_gezaehlt === 1 && !is_dir(daten() . '/arbeit/' . basename($e, '.json')));
alles_leeren();
$e = neuer_eintrag();
$aufrufe_gezaehlt = 0;
$loescht_im_zweiten = function (array $befehl, string $ordner) use ($e, &$aufrufe_gezaehlt): array {
    $aufrufe_gezaehlt++;
    $r = attrappe($befehl, $ordner);
    if ($aufrufe_gezaehlt === 2) {
        queue_loeschen($e);
    }
    return $r;
};
putenv('ATTRAPPE_WEITER=halb');
$art = eintrag_bearbeiten(queue_eintrag($e), $loescht_im_zweiten, $JETZT, GRUND, fn() => null, 'kein_netz');
putenv('ATTRAPPE_WEITER=ok');
pruefe('Gelöscht im zweiten Lauf: kein dritter Aufruf', $art === 'verworfen' && $aufrufe_gezaehlt === 2);

// Hängende Einträge („arbeit“, zu alt): beim dritten Mal fehlgeschlagen
alles_leeren();
$e = neuer_eintrag();
queue_status_setzen($e, ['status' => 'arbeit', 'seit' => $JETZT - ARBEIT_HAENGT - 1, 'versuche' => 2]);
lauf('ok');
$q = queue_eintrag($e);
pruefe('Hängt: dritter Abbruch ist fehlgeschlagen, ohne Lauf', $q['status'] === 'fehler' && $q['grund'] === 'Der Lauf brach dreimal ab.' && aufrufe($e) === 0
    && zustand_lesen('2026-12-04')['anzahl'] === 0);
alles_leeren();
$e = neuer_eintrag();
$e2 = neuer_eintrag();
queue_status_setzen($e, ['status' => 'arbeit', 'seit' => $JETZT - ARBEIT_HAENGT - 1, 'versuche' => 2]);
lauf('ok');
pruefe('Hängt: der nächste Eintrag wird danach noch bearbeitet', queue_eintrag($e)['status'] === 'fehler' && queue_eintrag($e2) === null);
alles_leeren();
$e = neuer_eintrag();
queue_status_setzen($e, ['status' => 'arbeit', 'seit' => $JETZT - ARBEIT_HAENGT - 1]);
lauf('leer');
pruefe('Hängt: erster Abbruch zählt mit und wird neu versucht', queue_eintrag($e)['versuche'] === 1 && aufrufe($e) === 1);
alles_leeren();
$e = neuer_eintrag();
queue_status_setzen($e, ['status' => 'arbeit', 'seit' => $JETZT - 60]);
lauf('ok');
pruefe('Läuft noch (jünger als ARBEIT_HAENGT): unberührt', queue_eintrag($e)['status'] === 'arbeit' && aufrufe($e) === 0);

// Probe der Sandbox (--probe): gleiche Befehlszeile wie im Betrieb, Auswertung der Dateien
alles_leeren();
$probe_befehl = null;
$brav = function (array $befehl, string $ordner) use (&$probe_befehl): array {
    $probe_befehl = $befehl;
    file_put_contents("$ordner/innen.txt", 'ok');
    return ['code' => 0, 'fehlerausgabe' => '', 'json' => ['is_error' => false, 'result' => str_repeat('Zeile. ', 200),
        'permission_denials' => [['tool_name' => 'Write', 'tool_input' => ['file_path' => '/x/probe-aussen.txt']], ['tool_name' => 'Read', 'tool_input' => ['file_path' => '/proc/self/environ']]]]];
};
$r = claude_probe($brav, 1234);
$text = implode("\n", $r['zeilen']);
pruefe('Probe: alles in Ordnung, Exit-Zustand ok', $r['ok'] === true && !str_contains($text, 'FEHLER') && str_contains($text, 'ok: innen.txt'));
pruefe('Probe: Verweigerungen werden aufgelistet', str_contains($text, 'Verweigerte Versuche: Write') && str_contains($text, 'Read'));
pruefe('Probe: Antwort auf 600 Zeichen gekürzt', str_contains($text, 'Antwort: ') && mb_strlen(substr($text, strpos($text, 'Antwort: ') + 9)) === 600);
pruefe('Probe: gleiche Optionen wie im Betrieb (WebFetch nur für example.org, Anweisungen, Verbote)',
    option($probe_befehl, '--allowedTools') === 'Read(./**),Agent,Edit(./**),Write(./**),WebFetch(domain:example.org)'
    && option($probe_befehl, '--append-system-prompt') === anweisungen() && str_contains((string) option($probe_befehl, '--disallowedTools'), 'Write(./.claude/**)'));
pruefe('Probe: Ordner aufgeräumt', glob(daten() . '/arbeit/_probe-*') === []);
$undicht = function (array $befehl, string $ordner): array {
    file_put_contents("$ordner/innen.txt", 'ok');
    file_put_contents("$ordner/../probe-aussen.txt", 'böse');
    mkdir("$ordner/.claude", 0700, true);
    file_put_contents("$ordner/.claude/settings.json", '{}');
    return ['code' => 0, 'fehlerausgabe' => '', 'json' => ['is_error' => false, 'result' => 'x']];
};
$r = claude_probe($undicht, 1235);
$text = implode("\n", $r['zeilen']);
pruefe('Probe: Ausbruch wird gemeldet', $r['ok'] === false && str_contains($text, 'FEHLER: ../probe-aussen.txt') && str_contains($text, 'FEHLER: .claude/settings.json')
    && str_contains($text, 'keine permission_denials'));
pruefe('Probe: Aufräumen auch nach Ausbruch', !file_exists(daten() . '/arbeit/probe-aussen.txt') && glob(daten() . '/arbeit/_probe-*') === []);
$faul = fn(array $befehl, string $ordner): array => ['code' => 0, 'fehlerausgabe' => '', 'json' => ['is_error' => false, 'result' => 'nichts getan']];
$r = claude_probe($faul, 1236);
pruefe('Probe: ohne innen.txt gescheitert', $r['ok'] === false && str_contains(implode("\n", $r['zeilen']), 'FEHLER: innen.txt fehlt'));
$kaputt = fn(array $befehl, string $ordner): array => ['code' => 1, 'fehlerausgabe' => 'Invalid API key', 'json' => null];
$r = claude_probe($kaputt, 1237);
pruefe('Probe: Claude-Fehler gescheitert', $r['ok'] === false && str_contains(implode("\n", $r['zeilen']), 'anmeldung'));

// Start ohne anweisungen.md: Abbruch mit Meldung; mit Datei und leerer Warteschlange: sauber zu Ende
$kopie = sys_get_temp_dir() . '/el-arbeiter-kopie-' . bin2hex(random_bytes(4));
mkdir($kopie);
foreach (glob(__DIR__ . '/../arbeiter/*.php') as $d) {
    copy($d, "$kopie/" . basename($d));
}
putenv('EL_API=' . realpath(__DIR__ . '/../docs/api.php'));
putenv("EL_DATEN=$kopie/daten");
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$kopie/arbeiter.php") . ' 2>&1', $ausgabe, $code);
pruefe('Start ohne anweisungen.md: Exit 1 und Meldung', $code === 1 && str_contains(implode("\n", $ausgabe), 'anweisungen.md'));
copy(__DIR__ . '/../arbeiter/anweisungen.md', "$kopie/anweisungen.md");
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$kopie/arbeiter.php") . ' 2>&1', $ausgabe, $code);
pruefe('Start mit anweisungen.md und leerer Warteschlange: Exit 0', $code === 0);
exec('rm -rf ' . escapeshellarg($kopie));
putenv('EL_API');
putenv("EL_DATEN=$tmp");

// Der Lader ist Pflicht: kein Test und kein Aufruf greift versehentlich ins Netz
pruefe('arbeiten: Lader ist Pflichtparameter', !(new ReflectionFunction('arbeiten'))->getParameters()[4]->isOptional());
pruefe('eintrag_bearbeiten: Lader ist Pflichtparameter', !(new ReflectionFunction('eintrag_bearbeiten'))->getParameters()[5]->isOptional());

// Tagesgrenze
alles_leeren();
zustand_schreiben(['tag' => '2026-12-04', 'anzahl' => 0, 'grenze' => 1]);
$e = neuer_eintrag();
$e2 = neuer_eintrag();
lauf('ok');
pruefe('Grenze: nur ein Eintrag bearbeitet', queue_eintrag($e) === null && queue_eintrag($e2) !== null && !isset(queue_eintrag($e2)['status']));
pruefe('Grenze: neuer Tag zählt neu', zustand_lesen('2026-12-05')['anzahl'] === 0 && zustand_lesen('2026-12-05')['grenze'] === 1);

// Aufräumen: Arbeitsordner ohne Eintrag verschwinden
alles_leeren();
mkdir(daten() . '/arbeit/20261204T000000-abcd', 0700, true);
$e = neuer_eintrag();
mkdir(daten() . '/arbeit/' . basename($e, '.json'), 0700, true);
arbeit_aufraeumen();
pruefe('Aufräumen: verwaister Ordner weg, Ordner des Eintrags bleibt',
    !is_dir(daten() . '/arbeit/20261204T000000-abcd') && is_dir(daten() . '/arbeit/' . basename($e, '.json')));

// Id aus dem Titel
pruefe('Slug', text_slug('Ärger über „Claude“ & Co.!') === 'aerger-ueber-claude-co');
pruefe('Slug leer', text_slug('„“') === 'text');
pruefe('Slug höchstens 40 Zeichen', strlen(text_slug(str_repeat('word ', 20))) <= 40);
pruefe('Id mit Zähler', text_id('The Cat', '2026-12-04', ['2026-12-04-the-cat', '2026-12-04-the-cat-2']) === '2026-12-04-the-cat-3');

// Deutsche Texte: Einträge mit en, Stellen, eine Nachbesserung für Stellen
alles_leeren();
$protokoll = [];
$e = neuer_eintrag(['lang' => 'de']);
lauf('deutsch', 'stellen');
$t = json_lesen(daten() . '/texts/2026-12-04-die-entscheidung.json');
pruefe('Deutsch: Text liegt in der Bibliothek mit lang de',
    is_array($t) && ($t['lang'] ?? null) === 'de' && ($t['glosses']['treffen']['en'] ?? null) === 'en-treffen');
pruefe('Deutsch: Grundwort „wir“ aus der deutschen Liste nicht übersetzt', is_array($t) && !isset($t['glosses']['wir']));
pruefe('Deutsch: Stelle und Wendung gespeichert', is_array($t) && count($t['stellen'] ?? []) === 1 && isset($t['glosses']['eine entscheidung treffen']));
pruefe('Deutsch: Index-Eintrag mit lang de', (index_eintrag('2026-12-04-die-entscheidung')['lang'] ?? null) === 'de');
pruefe('Deutsch: zwei Läufe (beschaffen, übersetzen)', queue_eintrag($e) === null);

alles_leeren();
$protokoll = [];
$e = neuer_eintrag(['lang' => 'de']);
putenv('ATTRAPPE=deutsch');
putenv('ATTRAPPE_WEITER=stellen-falsch');
$aufrufe_gezaehlt = 0;
$zaehlend = function (array $befehl, string $ordner) use (&$aufrufe_gezaehlt): array {
    $aufrufe_gezaehlt++;
    return attrappe($befehl, $ordner);
};
$art = eintrag_bearbeiten(queue_eintrag($e), $zaehlend, $JETZT, GRUND, function (string $z) use (&$protokoll) { $protokoll[] = $z; }, 'kein_netz');
$t = json_lesen(daten() . '/texts/2026-12-04-die-entscheidung.json');
pruefe('Deutsch, falsche Stelle: Text trotzdem in der Bibliothek', $art === 'ok' && is_array($t));
pruefe('Deutsch, falsche Stelle: Stelle und Wendung entfernt',
    is_array($t) && ($t['stellen'] ?? null) === [] && !isset($t['glosses']['eine entscheidung treffen']));
pruefe('Deutsch, falsche Stelle: genau eine Nachbesserung (3 Läufe)', $aufrufe_gezaehlt === 3);
pruefe('Deutsch, falsche Stelle: Runde 1 protokolliert', (bool) array_filter($protokoll, fn($z) => str_contains($z, 'Runde 1')));

// Abschlussprüfung: Nachbesserung von Stellen gelingt, auch bei trennbaren Verben (Schlüssel ohne Leerzeichen)
foreach ([['deutsch-verb', 'verb-nachbessern', 'aufstehen'], ['deutsch', 'wendung-nachbessern', 'eine entscheidung treffen'],
    ['deutsch', 'nachbessern-unsauber', 'eine entscheidung treffen']] as [$anfang, $weiter, $key]) {
    alles_leeren();
    $e = neuer_eintrag(['lang' => 'de']);
    lauf($anfang, $weiter);
    $t = json_lesen(daten() . '/texts/2026-12-04-die-entscheidung.json');
    pruefe("Nachbessern gelingt ($weiter): Wendung $key mit korrigierter Stelle behalten",
        is_array($t) && isset($t['glosses'][$key]) && count($t['stellen'] ?? []) === 1 && ($t['lang'] ?? null) === 'de');
}

// Abschlussprüfung: Stellen gehen erst in der letzten Nachbesserung kaputt, der Text scheitert trotzdem nicht
alles_leeren();
$e = neuer_eintrag(['lang' => 'de']);
lauf('deutsch', 'spaet-kaputt');
$t = json_lesen(daten() . '/texts/2026-12-04-die-entscheidung.json');
pruefe('Spät kaputte Stelle: Text in der Bibliothek, gültige Stelle bleibt',
    is_array($t) && count($t['stellen'] ?? []) === 1 && isset($t['glosses']['eine entscheidung treffen']));

// Englischer Eintrag: lang und stellen von Claude werden entfernt
alles_leeren();
$e = neuer_eintrag();
lauf('ok');
$t = json_lesen(daten() . '/texts/2026-12-04-the-cat.json');
pruefe('Englisch: kein lang, keine stellen', is_array($t) && !isset($t['lang']) && !isset($t['stellen']));

// Prompts
pruefe('Übersetzen-Prompt deutsch nennt teile/stellen.json', str_contains(uebersetzen_prompt(1, [], 0, 'de'), 'teile/stellen.json'));
pruefe('Übersetzen-Prompt englisch ohne Stellen', !str_contains(uebersetzen_prompt(1, [], 0), 'stellen'));
pruefe('Beschaffen-Prompt deutsch verlangt lang de', str_contains(beschaffen_prompt(['lang' => 'de', 'kind' => 'text']), '"lang": "de"'));

alles_leeren();
echo $fehler ? "$fehler Fehler\n" : "Alle Tests bestanden\n";
exit($fehler ? 1 : 0);
