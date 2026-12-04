<?php
// Tests für arbeiter/logik.php mit tests/hilfe/claude-attrappe.php statt Claude. Aufruf: npm run test:php
declare(strict_types=1);

date_default_timezone_set('Europe/Berlin');
$tmp = sys_get_temp_dir() . '/el-arbeiter-' . bin2hex(random_bytes(4));
putenv("EL_DATEN=$tmp");
require __DIR__ . '/../docs/api.php';
require __DIR__ . '/../arbeiter/pruefung.php';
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

const GRUND = ['the' => ['de' => 'der, die, das']];
$JETZT = mktime(12, 0, 0, 12, 4, 2026);
$protokoll = [];

/* Führt den Befehl mit der Attrappe statt claude aus */
function attrappe(array $befehl, string $ordner): array
{
    $befehl[0] = PHP_BINARY;
    array_splice($befehl, 1, 0, [__DIR__ . '/hilfe/claude-attrappe.php']);
    return claude_ausfuehren($befehl, $ordner, 30);
}

function neuer_eintrag(): string
{
    static $n = 0;
    $n++;
    $datei = sprintf('20261204T1200%02d-%04x.json', $n, $n);
    json_schreiben(daten() . "/queue/$datei", ['v' => 1, 'kind' => 'url', 'addedAt' => '2026-12-04T11:00:00Z', 'url' => "https://example.org/$n"]);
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
    arbeiten('attrappe', fn() => $JETZT, GRUND, function (string $z) use (&$protokoll) { $protokoll[] = $z; });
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
$art = eintrag_bearbeiten(queue_eintrag($e), 'attrappe', $JETZT, GRUND, fn() => null);
pruefe('Nachbesserung: fertig nach zwei Übersetzungsläufen', $art === 'ok' && index_eintrag('2026-12-04-the-cat') !== null);

// Alle Wörter sind Grundwörter: leere Übersetzungen müssen als {} gespeichert werden, nicht als []
alles_leeren();
$e = neuer_eintrag();
putenv('ATTRAPPE=ok');
putenv('ATTRAPPE_WEITER=ok');
$alle_grund = ['the' => ['de' => 'der, die, das'], 'cat' => ['de' => 'Katze'], 'sat' => ['de' => 'saß']];
$art = eintrag_bearbeiten(queue_eintrag($e), 'attrappe', $JETZT, $alle_grund, fn() => null);
$roh = (string) @file_get_contents(daten() . '/texts/2026-12-04-the-cat.json');
pruefe('Leere Übersetzungen: als Objekt {} gespeichert', $art === 'ok' && str_contains($roh, '"glosses":{}'));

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
pruefe('Kein Text: fehlgeschlagen', queue_eintrag($e)['status'] === 'fehler');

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
$art = eintrag_bearbeiten(queue_eintrag($e), $loeschend, $JETZT, GRUND, fn() => null);
pruefe('Gelöscht: Ergebnis verworfen', $art === 'verworfen' && index_lesen()['texts'] === []);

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

alles_leeren();
echo $fehler ? "$fehler Fehler\n" : "Alle Tests bestanden\n";
exit($fehler ? 1 : 0);
