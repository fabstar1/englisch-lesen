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
pruefe('Ungültiger Dateiname beim Löschen abgelehnt', wirft(fn() => queue_loeschen('../index.json')));
queue_loeschen($url);
pruefe('Eintrag gelöscht', array_column(queue_liste(), 'file') === [$txt]);

exec('rm -rf ' . escapeshellarg($tmp));
echo $fehler ? "$fehler Fehler\n" : "Alle Tests bestanden\n";
exit($fehler ? 1 : 0);
