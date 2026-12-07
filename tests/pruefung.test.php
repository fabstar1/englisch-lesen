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
    $r = pr_pruefen($fall['text'], ($fall['text']['lang'] ?? '') === 'de' ? $f['grundwoerterDe'] : $f['grundwoerter']);
    $ist = [
        'schemaFehler' => $r['fehler'] !== [],
        'fehlend' => $r['fehlend'],
        'wendungenOhne' => $r['wendungen_ohne'],
        'ueberzaehlig' => $r['ueberzaehlig'],
        'woerter' => $r['woerter'],
        'schluessel' => pr_schluessel_liste(array_column($fall['text']['paragraphs'], 'text')),
        'stellenUngueltig' => $r['stellen_ungueltig'],
    ];
    pruefe("Prüffall: {$fall['name']}", $ist === $fall['erwartet']);
    if ($ist !== $fall['erwartet']) {
        echo '     ist: ' . json_encode($ist, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

// Regex-Fehler (z. B. JIT-Stapelgrenze bei absurd langem Token) dürfen nicht still als "0 Wörter" durchgehen
$t = $f['faelle'][0]['text'];
$t['paragraphs'] = [['type' => 'p', 'text' => str_repeat('zz-', 50000) . 'zz']];
$t['glosses'] = [];
try {
    $r = pr_pruefen($t, $f['grundwoerter']);
    pruefe('Absurd langes Token: Fehler oder 1 Wort, nie still 0 Wörter', $r['woerter'] === 1);
} catch (RuntimeException $e) {
    pruefe('Absurd langes Token wirft RuntimeException', true);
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
    'level' => 'A2', 'summary' => 'Ein Spielzeug.', 'wordCount' => 6, 'translatedFrom' => '', 'lang' => 'en',
]);
$de = end($f['faelle'])['text'];
foreach ($f['faelle'] as $fall) {
    if (($fall['text']['lang'] ?? '') === 'de') {
        $de = $fall['text'];
        break;
    }
}
pruefe('Index-Eintrag deutsch', pr_index_eintrag($de, 5)['lang'] === 'de');
pruefe('Sprache: fehlt -> en, de -> de', pr_sprache([]) === 'en' && pr_sprache(['lang' => 'de']) === 'de');
$de['glosses']['treffen']['en'] = "to\x07meet";
$de['stellen'][0]['stelle'] .= "\t";
pruefe('Steuerzeichen in en und stelle gefunden', count(pr_steuerzeichen_fehler($de)) === 2);

// Schlüssel normalisieren wie normalizeKey
pruefe('Schlüssel normalisiert', pr_schluessel('It’S Well‐Known') === "it's well-known");

// Stellen: dieselben Fälle wie tests/tokenizer.test.mjs
$st = json_decode((string) file_get_contents(__DIR__ . '/faelle/stellen.json'), true);
foreach ($st['faelle'] as $fall) {
    $ist = pr_stelle_aufloesen($fall['text'], $fall['stelle']);
    pruefe("Stelle: {$fall['name']}", $ist === $fall['erwartet']);
    if ($ist !== $fall['erwartet']) {
        echo '     ist: ' . json_encode($ist, JSON_UNESCAPED_UNICODE) . "\n";
    }
}
$pf = $st['pruefen'];
$ist = pr_stellen_pruefen($pf['absaetze'], $pf['stellen'], array_fill_keys($pf['eintraege'], ['en' => 'x']));
pruefe('Stellen prüfen: gültige, unbekannte, falscher Absatz, überschneidende', $ist === $pf['erwartet']);
if ($ist !== $pf['erwartet']) {
    echo '     ist: ' . json_encode($ist, JSON_UNESCAPED_UNICODE) . "\n";
}

echo $fehler ? "$fehler Fehler\n" : "Alle Tests bestanden\n";
exit($fehler ? 1 : 0);
