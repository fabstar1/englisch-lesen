<?php
declare(strict_types=1);

/* Ersetzt "claude -p" in tests/arbeiter.test.php. Läuft im Arbeitsordner.
   Erster Aufruf (ohne --resume), Verhalten aus ATTRAPPE:
     ok          schreibt text.json („The Cat“, ein Absatz „The cat sat.“, glosses leer)
     deutsch     schreibt text.json („Die Entscheidung“, „Wir treffen morgen eine Entscheidung.“, lang de)
     paywall     schreibt fehler.txt
     leer        schreibt nichts
     limit       meldet das Nutzungslimit
     anmeldung   bricht mit abgelaufener Anmeldung ab
     ueberlastet meldet Überlastung (Fehler 529)
   Folgeaufrufe (--resume), Verhalten aus ATTRAPPE_WEITER (Standard ok):
     ok          übersetzt jedes Wort aus woerter.json nach teile/<n>.json
     halb        übersetzt je Block nur das erste Wort
     nichts      übersetzt nichts
     stellen     wie ok, dazu Wendung „eine entscheidung treffen“ und eine gültige Stelle
     stellen-falsch  wie ok, dazu die Wendung mit einer Stelle, die nicht im Text steht
     verb-nachbessern  zuerst Wendung „aufstehen“ mit falscher Stelle, in der Nachbesserung Stelle in text.json korrigiert
     wendung-nachbessern  dasselbe mit „eine entscheidung treffen“
     nachbessern-unsauber  wie wendung-nachbessern, aber das korrigierte text.json hat kein lang und eine kaputte Stelle
     spaet-kaputt  übersetzt je Lauf nur ein Wort je Block, schreibt erst im vierten Aufruf alles und dann eine falsche Stelle
   Bei deutschem text.json (lang de) bekommen die Einträge en statt de.
   Jeder Aufruf hängt seine Argumente an aufrufe.log im Arbeitsordner an. */

$argumente = array_slice($argv, 1);
$fortsetzen = in_array('--resume', $argumente, true);
file_put_contents('aufrufe.log', json_encode($argumente, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);

function antwort(string $text, bool $fehler = false): never
{
    echo json_encode(['type' => 'result', 'is_error' => $fehler, 'result' => $text, 'session_id' => 's-1']);
    exit($fehler ? 1 : 0);
}

if (!$fortsetzen) {
    switch (getenv('ATTRAPPE') ?: 'ok') {
        case 'ok':
            file_put_contents('text.json', json_encode([
                'title' => 'The Cat', 'author' => '', 'source' => 'https://example.org/cat', 'level' => 'A2',
                'summary' => 'Eine Katze sitzt.', 'paragraphs' => [['type' => 'p', 'text' => 'The cat sat.']], 'glosses' => new stdClass(),
            ]));
            antwort('The Cat');
        case 'deutsch':
            file_put_contents('text.json', json_encode([
                'title' => 'Die Entscheidung', 'author' => '', 'source' => '', 'level' => 'B1', 'lang' => 'de', 'stellen' => [],
                'summary' => 'Eine Entscheidung.', 'paragraphs' => [['type' => 'p', 'text' => 'Wir treffen morgen eine Entscheidung.']],
                'glosses' => new stdClass(),
            ]));
            antwort('Die Entscheidung');
        case 'deutsch-verb':
            file_put_contents('text.json', json_encode([
                'title' => 'Die Entscheidung', 'author' => '', 'source' => '', 'level' => 'B1', 'lang' => 'de', 'stellen' => [],
                'summary' => 'Früh aufstehen.', 'paragraphs' => [['type' => 'p', 'text' => 'Er stand früh auf.']],
                'glosses' => new stdClass(),
            ]));
            antwort('Die Entscheidung');
        case 'paywall':
            file_put_contents('fehler.txt', "Paywall: Der Artikel ist nur für Abonnenten.\n");
            antwort('fehler.txt geschrieben');
        case 'leer':
            antwort('Nichts gemacht.');
        case 'limit':
            antwort('Claude AI usage limit reached|1764000000', true);
        case 'ueberlastet':
            antwort('API Error: 529 {"type":"overloaded_error"}', true);
        case 'anmeldung':
            fwrite(STDERR, "Invalid API key · Please run /login\n");
            exit(1);
    }
}

$bloecke = json_decode((string) @file_get_contents('woerter.json'), true) ?: [];
$aufruf = count(file('aufrufe.log'));
$text = json_decode((string) @file_get_contents('text.json'), true) ?: [];
$deutsch = (json_decode((string) @file_get_contents('text.json'), true)['lang'] ?? '') === 'de';
$feld = $deutsch ? 'en' : 'de';
$art = getenv('ATTRAPPE_WEITER') ?: 'ok';
@mkdir('teile', 0700, true);
foreach ($bloecke as $i => $block) {
    if ($art === 'nichts') {
        break;
    }
    $halb = $art === 'halb' || ($art === 'spaet-kaputt' && $aufruf < 4);
    $woerter = $halb ? array_slice($block, 0, 1) : $block;
    $teil = [];
    foreach ($woerter as $w) {
        $teil[$w] = [$feld => "$feld-$w", 'base' => '', 'pos' => 'Substantiv', 'note' => ''];
    }
    file_put_contents('teile/' . ($i + 1) . '.json', json_encode($teil));
}
if ($art === 'stellen' || $art === 'stellen-falsch') {
    file_put_contents('teile/wendungen.json', json_encode(['eine entscheidung treffen' => ['en' => 'to make a decision', 'pos' => 'Wendung']]));
    $stelle = $art === 'stellen' ? 'Wir [[treffen]] morgen [[eine Entscheidung]]' : 'Wir [[treffen]] heute [[eine Entscheidung]]';
    file_put_contents('teile/stellen.json', json_encode([['key' => 'eine entscheidung treffen', 'p' => 1, 'stelle' => $stelle]]));
}
// Nachbessern: Stellen stehen schon in text.json, die erste wird korrigiert
$nachbessern = ['verb-nachbessern' => ['aufstehen', 'Er [[stand]] frueh [[auf]]', 'Er [[stand]] früh [[auf]]'],
    'wendung-nachbessern' => ['eine entscheidung treffen', 'Wir [[treffen]] heute [[eine Entscheidung]]', 'Wir [[treffen]] morgen [[eine Entscheidung]]']];
$nachbessern['nachbessern-unsauber'] = $nachbessern['wendung-nachbessern'];
if (isset($nachbessern[$art])) {
    [$key, $falsch, $richtig] = $nachbessern[$art];
    if (($text['stellen'] ?? []) === []) {
        file_put_contents('teile/wendungen.json', json_encode([$key => ['en' => 'en-wendung', 'pos' => 'Wendung']]));
        file_put_contents('teile/stellen.json', json_encode([['key' => $key, 'p' => 1, 'stelle' => $falsch]]));
    } else {
        $text['stellen'] = [['key' => $key, 'p' => 1, 'stelle' => $richtig]];
        if ($art === 'nachbessern-unsauber') {
            unset($text['lang']);
            $text['stellen'][] = ['key' => $key, 'p' => '1', 'stelle' => $richtig];
        }
        file_put_contents('text.json', json_encode($text));
    }
}
if ($art === 'spaet-kaputt') {
    if ($aufruf === 2) {
        file_put_contents('teile/wendungen.json', json_encode(['eine entscheidung treffen' => ['en' => 'to make a decision', 'pos' => 'Wendung']]));
        file_put_contents('teile/stellen.json', json_encode([['key' => 'eine entscheidung treffen', 'p' => 1, 'stelle' => 'Wir [[treffen]] morgen [[eine Entscheidung]]']]));
    } elseif ($aufruf === 4) {
        file_put_contents('teile/stellen.json', json_encode([['key' => 'eine entscheidung treffen', 'p' => 1, 'stelle' => 'Wir [[treffen]] heute [[eine Entscheidung]]']]));
    }
}
antwort('fertig');
