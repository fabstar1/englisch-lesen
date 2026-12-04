<?php
// Tests für arbeiter/pruefung.php. Aufruf: npm run test:php
declare(strict_types=1);

require __DIR__ . '/../arbeiter/pruefung.php';

$fehler = 0;
function pruefe(string $name, bool $ok): void
{
    global $fehler;
    echo ($ok ? 'ok   ' : 'FEHL ') . $name . "\n";
    if (!$ok) {
        $fehler++;
    }
}

// Dieselben Fälle wie tests/pruefung-faelle.test.mjs
$f = json_decode((string) file_get_contents(__DIR__ . '/faelle/pruefung.json'), true);
foreach ($f['faelle'] as $fall) {
    $r = pr_pruefen($fall['text'], $f['grundwoerter']);
    $ist = [
        'schemaFehler' => $r['fehler'] !== [],
        'fehlend' => $r['fehlend'],
        'wendungenOhne' => $r['wendungen_ohne'],
        'ueberzaehlig' => $r['ueberzaehlig'],
        'woerter' => $r['woerter'],
        'schluessel' => pr_schluessel_liste(array_column($fall['text']['paragraphs'], 'text')),
    ];
    pruefe("Prüffall: {$fall['name']}", $ist === $fall['erwartet']);
    if ($ist !== $fall['erwartet']) {
        echo '     ist: ' . json_encode($ist, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

// Nur in PHP: Steuerzeichen in einzeiligen Feldern
$t = $f['faelle'][0]['text'];
pruefe('Sauberer Text hat keine Steuerzeichen-Fehler', pr_steuerzeichen_fehler($t) === []);
$t['title'] = "A\tToy";
$t['glosses']['toy']['note'] = "x\x07";
pruefe('Steuerzeichen in Titel und Anmerkung gefunden', count(pr_steuerzeichen_fehler($t)) === 2);

// Index-Eintrag wie indexEintrag in tools/lib.mjs
$t = $f['faelle'][0]['text'];
pruefe('Index-Eintrag', pr_index_eintrag($t, 6) === [
    'id' => '2026-12-04-a-toy', 'title' => 'A Toy', 'author' => '', 'source' => '', 'addedAt' => '2026-12-04',
    'level' => 'A2', 'summary' => 'Ein Spielzeug.', 'wordCount' => 6, 'translatedFrom' => '',
]);

// Schlüssel normalisieren wie normalizeKey
pruefe('Schlüssel normalisiert', pr_schluessel('It’S Well‐Known') === "it's well-known");

echo $fehler ? "$fehler Fehler\n" : "Alle Tests bestanden\n";
exit($fehler ? 1 : 0);
