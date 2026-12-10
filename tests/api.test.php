<?php
// Tests für docs/api.php. Aufruf: npm run test:php (PHP 8.5 über Docker)
declare(strict_types=1);

$tmp = sys_get_temp_dir() . '/el-test-' . bin2hex(random_bytes(4));
putenv("EL_DATEN=$tmp");
require __DIR__ . '/../docs/api.php';

$fehler = 0;
function pruefe(string $name, bool $ok): void
{
    global $fehler;
    echo ($ok ? 'ok   ' : 'FEHL ') . $name . "\n";
    if (!$ok) {
        $fehler++;
    }
}
function wirft(callable $f): bool
{
    try {
        $f();
        return false;
    } catch (ApiFehler) {
        return true;
    }
}
function text(string $id, string $datum, string $titel): array
{
    return ['id' => $id, 'title' => $titel, 'addedAt' => $datum, 'paragraphs' => [['type' => 'p', 'text' => 'Hi.']], 'glosses' => []];
}
function eintrag(array $t): array
{
    return ['id' => $t['id'], 'title' => $t['title'], 'addedAt' => $t['addedAt'], 'wordCount' => 1];
}
function queue_loeschen_alle(): void
{
    foreach (queue_liste() as $e) {
        queue_loeschen($e['file']);
    }
}

// Leerer Anfang
pruefe('Index ohne Daten ist leer', index_lesen()['texts'] === []);
pruefe('Warteschlange ohne Daten ist leer', queue_liste() === []);

// Texte speichern, sortieren, ersetzen, löschen
$a = text('2026-12-01-alpha', '2026-12-01', 'Alpha');
$b = text('2026-12-03-beta', '2026-12-03', 'Beta');
$c = text('2026-12-03-apfel', '2026-12-03', 'Apfel');
text_speichern($a, eintrag($a));
text_speichern($b, eintrag($b));
text_speichern($c, eintrag($c));
pruefe('Index neueste zuerst, gleiches Datum nach Titel', array_column(index_lesen()['texts'], 'id') === ['2026-12-03-apfel', '2026-12-03-beta', '2026-12-01-alpha']);
$a2 = $a;
$a2['title'] = 'Alpha neu';
text_speichern($a2, eintrag($a2));
pruefe('Erneutes Speichern ersetzt statt zu verdoppeln', count(index_lesen()['texts']) === 3 && index_lesen()['texts'][2]['title'] === 'Alpha neu');
pruefe('Textdatei liegt vor', json_lesen("$tmp/texts/2026-12-01-alpha.json")['title'] === 'Alpha neu');
pruefe('text_ids sortiert', text_ids() === ['2026-12-01-alpha', '2026-12-03-apfel', '2026-12-03-beta']);
text_loeschen('2026-12-03-beta');
pruefe('Löschen entfernt Datei und Indexeintrag', !is_file("$tmp/texts/2026-12-03-beta.json") && array_column(index_lesen()['texts'], 'id') === ['2026-12-03-apfel', '2026-12-01-alpha']);
pruefe('Löschen eines fehlenden Textes ist kein Fehler', !wirft(fn() => text_loeschen('2026-01-01-gibtsnicht')));

// Ungültige Ids kommen nie bis ins Dateisystem
foreach (['../index', '2026-12-01-../../x', '2026-12-01-ABC', '', null, 5] as $schlecht) {
    pruefe('Ungültige Id abgelehnt: ' . var_export($schlecht, true), wirft(fn() => text_datei($schlecht)));
}
pruefe('Eintrag mit anderer Id abgelehnt', wirft(fn() => text_speichern($a, eintrag($c))));

// Warteschlange
$url = queue_hinzufuegen(['kind' => 'url', 'url' => 'https://example.org/a', 'addedAt' => 'gefälscht', 'extra' => 'weg']);
pruefe('Dateiname hat die erwartete Form', (bool) preg_match(DATEI_RE, $url));
$gespeichert = json_lesen("$tmp/queue/$url");
pruefe('Nur bekannte Felder, Zeit vom Server', array_keys($gespeichert) === ['v', 'kind', 'addedAt', 'url'] && $gespeichert['addedAt'] !== 'gefälscht');
$txt = queue_hinzufuegen(['kind' => 'text', 'title' => ' Titel ', 'body' => str_repeat('Wort ', 20), 'translate' => true, 'targetLevel' => 'X9']);
$t = json_lesen("$tmp/queue/$txt");
pruefe('Text: Titel getrimmt, Übersetzen mit Standardniveau', $t['title'] === 'Titel' && $t['translate'] === true && $t['targetLevel'] === 'B2');
pruefe('Liste enthält beide mit Dateinamen', count(queue_liste()) === 2 && isset(queue_liste()[0]['file']));
pruefe('Kurzer Text abgelehnt', wirft(fn() => queue_hinzufuegen(['kind' => 'text', 'body' => 'kurz'])));
pruefe('Keine Adresse abgelehnt', wirft(fn() => queue_hinzufuegen(['kind' => 'url', 'url' => 'javascript:alert(1)'])));
pruefe('Unbekannte Art abgelehnt', wirft(fn() => queue_hinzufuegen(['kind' => 'delete', 'id' => 'x'])));
pruefe('Kein Objekt abgelehnt', wirft(fn() => queue_hinzufuegen('text')));

// Deutsche Texte zum Lesen auf Deutsch
$de = queue_hinzufuegen(['kind' => 'text', 'body' => str_repeat('Wort ', 20), 'lang' => 'de']);
$t = json_lesen("$tmp/queue/$de");
pruefe('Deutsch lesen: lang de, kein translate', ($t['lang'] ?? null) === 'de' && !isset($t['translate']));
$fr = queue_hinzufuegen(['kind' => 'text', 'body' => str_repeat('Wort ', 20), 'lang' => 'fr']);
pruefe('Andere Sprache wird ignoriert', !array_key_exists('lang', json_lesen("$tmp/queue/$fr")));
pruefe('Deutsch lesen und übertragen zugleich abgelehnt',
    wirft(fn() => queue_hinzufuegen(['kind' => 'text', 'body' => str_repeat('Wort ', 20), 'lang' => 'de', 'translate' => true])));
queue_loeschen($de);
queue_loeschen($fr);

// Kommandozeile: queue-add liest JSON von stdin
$proc = proc_open([PHP_BINARY, __DIR__ . '/../docs/api.php', 'queue-add'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
    null, ['EL_DATEN' => $tmp] + getenv());
fwrite($pipes[0], json_encode(['kind' => 'text', 'body' => str_repeat('Wort ', 20), 'lang' => 'de']));
fclose($pipes[0]);
$aus = trim((string) stream_get_contents($pipes[1]));
$code = proc_close($proc);
pruefe('queue-add: Exit 0, Dateiname ausgegeben, Eintrag mit lang de',
    $code === 0 && preg_match(DATEI_RE, $aus) === 1 && (json_lesen("$tmp/queue/$aus")['lang'] ?? null) === 'de');
if ($code === 0 && preg_match(DATEI_RE, $aus) === 1) {
    queue_loeschen($aus);
}
pruefe('Ungültiger Dateiname beim Löschen abgelehnt', wirft(fn() => queue_loeschen('../index.json')));
queue_loeschen($url);
pruefe('Eintrag gelöscht', array_column(queue_liste(), 'file') === [$txt]);

// Lesetexte der Lernplattform Schule
pruefe('Ohne Schlüssel ist der Import zu', !import_erlaubt('') && !import_erlaubt(str_repeat('a', 64)));
$token = import_token();
pruefe('Schlüssel angelegt und stabil', strlen($token) === 64 && import_token() === $token
    && (PHP_OS_FAMILY === 'Windows' || (fileperms("$tmp/import-token") & 0777) === 0600));
pruefe('Richtiger Schlüssel erlaubt, falscher nicht', import_erlaubt($token) && !import_erlaubt($token . 'x') && !import_erlaubt(null));
function kinderText(string $id): array
{
    return ['id' => $id, 'child' => 'Lena', 'wordCount' => 42, 'addedAt' => '2026-12-02', 'text' => [
        'id' => '003_my-day', 'title' => 'My day', 'level' => 'A1', 'summary' => 'Ein Tag.', 'extra' => 'weg',
        'paragraphs' => [['type' => 'p', 'text' => 'I have a school bag.', 'x' => 1]],
        'glosses' => ['school bag' => ['de' => 'die Schultasche', 'base' => '', 'pos' => 'Substantiv', 'note' => '']],
        'hervorheben' => ['school bag', 'fehlt'],
    ]];
}
$kid = '2026-12-02-k1-003-my-day';
pruefe('Import speichert', import_speichern(kinderText($kid)) === $kid);
$gespeichert = json_lesen("$tmp/texts/$kid.json");
pruefe('Text: Id der Bibliothek, Kind, nur bekannte Felder', $gespeichert['id'] === $kid && $gespeichert['child'] === 'Lena'
    && !isset($gespeichert['extra']) && $gespeichert['paragraphs'] === [['type' => 'p', 'text' => 'I have a school bag.']]);
pruefe('hervorheben nur mit Übersetzung', $gespeichert['hervorheben'] === ['school bag']);
$e = index_eintrag($kid);
pruefe('Index-Eintrag mit Kind und Wortzahl', $e['child'] === 'Lena' && $e['wordCount'] === 42 && $e['level'] === 'A1');
pruefe('import_liste nennt nur Texte der Lernplattform Schule', import_liste() === [$kid]);
pruefe('Import ersetzt keinen Text der Bibliothek', wirft(fn() => import_speichern(kinderText('2026-12-01-alpha'))));
pruefe('import_loeschen löscht keinen Text der Bibliothek', wirft(fn() => import_loeschen('2026-12-01-alpha')) && index_eintrag('2026-12-01-alpha') !== null);
pruefe('Bibliothek löscht keinen Text der Lernplattform Schule', wirft(fn() => text_loeschen_web($kid)) && index_eintrag($kid) !== null);
$schlecht = [
    'spitze Klammern' => ['text', 'paragraphs', 0, 'text', '<b>x</b>'],
    'Zeilenumbruch' => ['text', 'title', "a\nb"],
    'Niveau' => ['text', 'level', 'X1'],
    'Absatztyp' => ['text', 'paragraphs', 0, 'type', 'script'],
    'glosses als Liste' => ['text', 'glosses', [['de' => 'x']]],
    'Übersetzung ohne de' => ['text', 'glosses', 'school bag', 'de', ''],
    'Wortzahl als Text' => ['wordCount', '42'],
    'Datum' => ['addedAt', 'gestern'],
    'Kind leer' => ['child', ' '],
    'Id' => ['id', '../x'],
];
foreach ($schlecht as $was => $pfad) {
    $r = kinderText('2026-12-02-k1-004-x');
    $wert = array_pop($pfad);
    $ziel = &$r;
    foreach ($pfad as $schritt) {
        $ziel = &$ziel[$schritt];
    }
    $ziel = $wert;
    unset($ziel);
    pruefe("Import abgelehnt: $was", wirft(fn() => import_speichern($r)));
}
pruefe('Abgelehnte Importe hinterlassen nichts', import_liste() === [$kid]);
import_loeschen($kid);
pruefe('import_loeschen entfernt Text der Lernplattform Schule', index_eintrag($kid) === null && !is_file("$tmp/texts/$kid.json"));
pruefe('import_loeschen eines fehlenden Textes ist kein Fehler', !wirft(fn() => import_loeschen($kid)));

// Warteschlange mit Status (Arbeiter)
queue_loeschen_alle();
$q1 = queue_hinzufuegen(['kind' => 'url', 'url' => 'https://example.org/eins']);
sleep(1);
$q2 = queue_hinzufuegen(['kind' => 'url', 'url' => 'https://example.org/zwei']);
$jetzt = time();
pruefe('Nächster ist der älteste Eintrag', queue_naechster($jetzt)['file'] === $q1);
pruefe('Status setzen', queue_status_setzen($q1, ['status' => 'arbeit', 'seit' => $jetzt]) === true);
pruefe('Status steht im Eintrag', queue_eintrag($q1)['status'] === 'arbeit' && queue_eintrag($q1)['seit'] === $jetzt);
pruefe('Eintrag in Arbeit wird übersprungen', queue_naechster($jetzt)['file'] === $q2);
pruefe('Hängender Eintrag (über 3 Stunden) gilt wieder als offen', queue_naechster($jetzt + 3 * 3600 + 1)['file'] === $q1);
queue_status_setzen($q1, ['status' => 'fehler', 'grund' => 'Paywall', 'seit' => null]);
pruefe('null entfernt ein Feld', !array_key_exists('seit', queue_eintrag($q1)) && queue_eintrag($q1)['grund'] === 'Paywall');
pruefe('Fehlgeschlagener Eintrag wird übersprungen', queue_naechster($jetzt + 4 * 3600)['file'] === $q2);
queue_status_setzen($q2, ['nicht_vor' => $jetzt + 1800]);
pruefe('nicht_vor hält den Eintrag zurück', queue_naechster($jetzt) === null);
pruefe('nach nicht_vor wieder dran', queue_naechster($jetzt + 1800)['file'] === $q2);
pruefe('queue_liste liefert den Status mit', array_column(queue_liste(), 'status', 'file')[$q1] === 'fehler');
queue_loeschen($q2);
pruefe('Status eines gelöschten Eintrags legt ihn nicht neu an', queue_status_setzen($q2, ['status' => 'arbeit']) === false && queue_eintrag($q2) === null);
pruefe('Ungültiger Dateiname beim Status abgelehnt', wirft(fn() => queue_status_setzen('../index.json', [])));
queue_loeschen_alle();

exec('rm -rf ' . escapeshellarg($tmp));
echo $fehler ? "$fehler Fehler\n" : "Alle Tests bestanden\n";
exit($fehler ? 1 : 0);
