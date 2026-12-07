<?php
declare(strict_types=1);

/* Prüfung eines Textes wie tools/lib.mjs (checkSchema, checkGloss, coverage, indexEintrag), Wortzerlegung wie
   docs/tokenizer.js. Der Server hat kein Node. tests/faelle/pruefung.json hält beide Fassungen gleich:
   Wer hier oder in lib.mjs etwas ändert, ergänzt dort einen Fall. */

const PR_NIVEAUS = ['A2', 'B1', 'B2', 'C1', 'C2'];
const PR_ABSATZTYPEN = ['h2', 'p', 'quote'];
const PR_WORTARTEN = ['Substantiv', 'Verb', 'Adjektiv', 'Adverb', 'Pronomen', 'Präposition', 'Konjunktion',
    'Artikel', 'Zahlwort', 'Interjektion', 'Eigenname', 'Phrasal Verb', 'Wendung', 'Abkürzung'];
const PR_ID_RE = '/^\d{4}-\d{2}-\d{2}-[a-z0-9-]{1,44}$/D';
const PR_DATUM_RE = '/^\d{4}-\d{2}-\d{2}$/D';
/* Ein Wort: Buchstaben/Ziffern, innen mit Apostroph (' U+2019 U+2018) oder Bindestrich (- U+2010 U+2011) */
const PR_WORT_RE = '/[\p{L}\p{N}]+(?:[\'\x{2019}\x{2018}\-\x{2010}\x{2011}][\p{L}\p{N}]+)*/u';
const PR_WENDUNG_MAX = 4;
const PR_WENDUNG_MAX_SPRACHE = ['en' => 4, 'de' => 6];
/* Leerraum wie \s und String.prototype.trim in JavaScript (PHP-trim und PCRE-\s weichen ab) */
const PR_LEER = '\t\n\x0B\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

/** Wie String.prototype.trim. */
function pr_trim(string $s): string
{
    return (string) preg_replace('/^[' . PR_LEER . ']+|[' . PR_LEER . ']+\z/u', '', $s);
}

/** Wie normalizeKey: Kleinschreibung, gerade Apostrophe, einfacher Bindestrich. */
function pr_schluessel(string $s): string
{
    return str_replace(["\u{2019}", "\u{2018}", "\u{2010}", "\u{2011}"], ["'", "'", '-', '-'], mb_strtolower($s, 'UTF-8'));
}

/** Tokens eines Absatzes: ['wort' => bool, 'key' => string, 'leer_davor' => bool, 'start' => int, 'ende' => int] (Byte-Offsets).
    Ein Token ohne Buchstaben (Zahl) ist kein Wort und trennt Wendungen. */
function pr_tokens(string $text): array
{
    if (preg_match_all(PR_WORT_RE, $text, $m, PREG_OFFSET_CAPTURE) === false) {
        throw new RuntimeException('Wortzerlegung fehlgeschlagen: ' . preg_last_error_msg());
    }
    $teile = [];
    $ende = 0;
    foreach ($m[0] as [$token, $anfang]) {
        $dazwischen = substr($text, $ende, $anfang - $ende);
        $teile[] = [
            'wort' => (bool) preg_match('/\p{L}/u', $token),
            'key' => pr_schluessel($token),
            'leer_davor' => $dazwischen !== '' && (bool) preg_match('/^[' . PR_LEER . ']+$/Du', $dazwischen),
            'start' => $anfang,
            'ende' => $anfang + strlen($token),
        ];
        $ende = $anfang + strlen($token);
    }
    return $teile;
}

/** Wie keysOf: alle Wortschlüssel, sortiert und eindeutig. */
function pr_schluessel_liste(array $absaetze): array
{
    $keys = [];
    foreach ($absaetze as $text) {
        foreach (pr_tokens((string) $text) as $t) {
            if ($t['wort']) {
                $keys[$t['key']] = true;
            }
        }
    }
    $keys = array_map('strval', array_keys($keys));
    sort($keys, SORT_STRING);
    return $keys;
}

/** Wie countWords. */
function pr_wortzahl(array $absaetze): int
{
    $n = 0;
    foreach ($absaetze as $text) {
        foreach (pr_tokens((string) $text) as $t) {
            $n += $t['wort'] ? 1 : 0;
        }
    }
    return $n;
}

/** Alle Wendungen (2 bis 4 Wörter, nur durch Leerraum getrennt, innerhalb eines Absatzes) als Schlüssel => true.
    Entspricht phraseOccurs: annotate findet eine Wendung genau dann, wenn so eine Wortfolge im Absatz steht. */
function pr_wendungen(array $absaetze): array
{
    $da = [];
    foreach ($absaetze as $text) {
        $t = pr_tokens((string) $text);
        $n = count($t);
        for ($i = 0; $i < $n; $i++) {
            if (!$t[$i]['wort']) {
                continue;
            }
            $k = $t[$i]['key'];
            for ($j = $i + 1; $j < $n && $j - $i < PR_WENDUNG_MAX; $j++) {
                if (!$t[$j]['wort'] || !$t[$j]['leer_davor']) {
                    break;
                }
                $k .= ' ' . $t[$j]['key'];
                $da[$k] = true;
            }
        }
    }
    return $da;
}

function pr_ist_objekt(mixed $x): bool
{
    return is_array($x) && ($x === [] || !array_is_list($x));
}

/** Wie textLang: 'de' nur bei lang "de", sonst 'en'. */
function pr_sprache(array $text): string
{
    return ($text['lang'] ?? null) === 'de' ? 'de' : 'en';
}

/** Wie checkGloss. */
function pr_eintrag_fehler(string $key, mixed $wert, string $lang = 'en'): array
{
    if ($key === '') {
        return ['Schlüssel fehlt'];
    }
    $f = [];
    if ($key !== pr_schluessel($key)) {
        $f[] = 'Schlüssel nicht normalisiert (Kleinschreibung, gerader Apostroph)';
    }
    if ($key !== pr_trim($key) || preg_match('/[' . PR_LEER . ']{2,}/u', $key)) {
        $f[] = 'Schlüssel mit überflüssigem Leerraum';
    }
    $max = PR_WENDUNG_MAX_SPRACHE[$lang];
    if (count(explode(' ', $key)) > $max) {
        $f[] = "Wendung hat mehr als $max Wörter";
    }
    if (!pr_ist_objekt($wert) || $wert === []) {
        return [...$f, 'Eintrag ist kein Objekt'];
    }
    $feld = $lang === 'de' ? 'en' : 'de';
    if (!is_string($wert[$feld] ?? null) || pr_trim($wert[$feld]) === '') {
        $f[] = "$feld fehlt oder leer";
    }
    if ($lang === 'de' && array_key_exists('de', $wert)) {
        $f[] = 'de statt en (deutscher Text)';
    }
    if ($lang === 'en' && array_key_exists('en', $wert)) {
        $f[] = 'en in englischem Text';
    }
    foreach (['base', 'pos', 'note'] as $feld) {
        if (array_key_exists($feld, $wert) && !is_string($wert[$feld])) {
            $f[] = "$feld ist kein String";
        }
    }
    if (is_string($wert['pos'] ?? null) && $wert['pos'] !== '' && !in_array($wert['pos'], PR_WORTARTEN, true)) {
        $f[] = "unbekannte Wortart \"{$wert['pos']}\"";
    }
    return $f;
}

/** Wie checkSchema. */
function pr_schema_fehler(mixed $text): array
{
    if (!pr_ist_objekt($text) || $text === []) {
        return ['Text ist kein Objekt'];
    }
    $f = [];
    if (array_key_exists('lang', $text) && !in_array($text['lang'], ['en', 'de'], true)) {
        $f[] = 'lang muss en oder de sein';
    }
    $lang = pr_sprache($text);
    if (!is_string($text['id'] ?? null) || !preg_match(PR_ID_RE, $text['id'])) {
        $f[] = 'id fehlt oder hat nicht die Form JJJJ-MM-TT-slug';
    }
    if (!is_string($text['title'] ?? null) || pr_trim($text['title']) === '') {
        $f[] = 'title fehlt';
    }
    foreach (['author', 'source'] as $feld) {
        if (!is_string($text[$feld] ?? null)) {
            $f[] = "$feld fehlt (leerer String ist erlaubt)";
        }
    }
    if (!is_string($text['addedAt'] ?? null) || !preg_match(PR_DATUM_RE, $text['addedAt'])) {
        $f[] = 'addedAt fehlt oder hat nicht die Form JJJJ-MM-TT';
    }
    if (!in_array($text['level'] ?? null, PR_NIVEAUS, true)) {
        $f[] = 'level muss eins von ' . implode(', ', PR_NIVEAUS) . ' sein';
    }
    if (!is_string($text['summary'] ?? null) || pr_trim($text['summary']) === '') {
        $f[] = 'summary fehlt';
    }
    $p = $text['paragraphs'] ?? null;
    if (!is_array($p) || !array_is_list($p) || $p === []) {
        $f[] = 'paragraphs fehlt oder ist leer';
    } else {
        foreach ($p as $i => $a) {
            $nr = $i + 1;
            if (!is_array($a)) {
                $f[] = "Absatz $nr: kein Objekt";
                continue;
            }
            if (!in_array($a['type'] ?? null, PR_ABSATZTYPEN, true)) {
                $f[] = "Absatz $nr: type muss h2, p oder quote sein";
            }
            if (!is_string($a['text'] ?? null) || pr_trim($a['text']) === '') {
                $f[] = "Absatz $nr: text fehlt";
            } elseif (preg_match('/[\r\n]/', $a['text'])) {
                $f[] = "Absatz $nr: text enthält Zeilenumbrüche";
            }
        }
    }
    $g = $text['glosses'] ?? null;
    if (!pr_ist_objekt($g)) {
        $f[] = 'glosses fehlt oder ist kein Objekt';
    } else {
        foreach ($g as $k => $v) {
            foreach (pr_eintrag_fehler((string) $k, $v, $lang) as $e) {
                $f[] = "Eintrag \"$k\": $e";
            }
        }
    }
    if ($lang === 'de') {
        $st = $text['stellen'] ?? null;
        if (!is_array($st) || !array_is_list($st)) {
            $f[] = 'stellen fehlt oder ist keine Liste';
        } else {
            foreach ($st as $i => $s) {
                $ok = pr_ist_objekt($s) && is_string($s['key'] ?? null) && is_int($s['p'] ?? null) && $s['p'] >= 1
                    && is_string($s['stelle'] ?? null);
                if (!$ok) {
                    $f[] = 'Stelle ' . ($i + 1) . ': key, p oder stelle ungültig';
                }
            }
        }
    } elseif (array_key_exists('stellen', $text)) {
        $f[] = 'stellen nur bei deutschen Texten';
    }
    return $f;
}

/** Wie validateText: Schema, dann Abdeckung. Bei Schemafehlern bleibt die Abdeckung leer. */
function pr_pruefen(array $text, array $grund): array
{
    $fehler = pr_schema_fehler($text);
    if ($fehler !== []) {
        return ['fehler' => $fehler, 'fehlend' => [], 'ueberzaehlig' => [], 'wendungen_ohne' => [], 'woerter' => 0, 'stellen_ungueltig' => []];
    }
    $absaetze = array_column($text['paragraphs'], 'text');
    $schluessel = pr_schluessel_liste($absaetze);
    $woerter = array_fill_keys($schluessel, true);
    $wendungen = pr_wendungen($absaetze);
    $g = $text['glosses'];
    $fehlend = array_values(array_filter($schluessel, fn($k) => !array_key_exists($k, $g) && !array_key_exists($k, $grund)));
    $ueberzaehlig = [];
    $ohne = [];
    $stellen_ungueltig = [];
    if (pr_sprache($text) === 'de') {
        // Wendung ist jeder Schlüssel mit gültiger Stelle (auch ohne Leerzeichen, etwa „aufstehen“)
        $st = pr_stellen_pruefen($absaetze, $text['stellen'], $g);
        $stellen_ungueltig = $st['ungueltig'];
        $wendungen = array_fill_keys(array_column($st['gueltig'], 'key'), true);
        foreach (array_keys($g) as $k) {
            $k = (string) $k;
            if (isset($wendungen[$k])) {
                continue;
            }
            if (str_contains($k, ' ')) {
                $ohne[] = $k;
            } elseif (!isset($woerter[$k])) {
                $ueberzaehlig[] = $k;
            }
        }
    } else {
        foreach (array_keys($g) as $k) {
            $k = (string) $k;
            if (str_contains($k, ' ')) {
                if (!isset($wendungen[$k])) {
                    $ohne[] = $k;
                }
            } elseif (!isset($woerter[$k])) {
                $ueberzaehlig[] = $k;
            }
        }
    }
    sort($ueberzaehlig, SORT_STRING);
    sort($ohne, SORT_STRING);
    return ['fehler' => [], 'fehlend' => $fehlend, 'ueberzaehlig' => $ueberzaehlig, 'wendungen_ohne' => $ohne,
        'woerter' => pr_wortzahl($absaetze), 'stellen_ungueltig' => $stellen_ungueltig];
}

/** Nur in PHP, zusätzlich: keine Steuerzeichen in Titel, Angaben, Absätzen und Übersetzungen. */
function pr_steuerzeichen_fehler(array $text): array
{
    $f = [];
    $pruefe = function (string $wo, mixed $s) use (&$f) {
        if (is_string($s) && preg_match('/[\x00-\x1F\x7F]/', $s)) {
            $f[] = "$wo enthält Steuerzeichen";
        }
    };
    foreach (['title', 'author', 'source', 'summary'] as $feld) {
        $pruefe($feld, $text[$feld] ?? null);
    }
    foreach ($text['paragraphs'] ?? [] as $i => $a) {
        $pruefe('Absatz ' . ($i + 1), is_array($a) ? ($a['text'] ?? null) : null);
    }
    foreach ($text['glosses'] ?? [] as $k => $v) {
        foreach (['de', 'en', 'base', 'note'] as $feld) {
            $pruefe("Eintrag \"$k\" $feld", is_array($v) ? ($v[$feld] ?? null) : null);
        }
    }
    foreach (is_array($text['stellen'] ?? null) ? $text['stellen'] : [] as $i => $s) {
        $pruefe('Stelle ' . ($i + 1), is_array($s) ? ($s['stelle'] ?? null) : null);
    }
    return $f;
}

/** Wie indexEintrag: Kurzangaben für die Bibliothek. */
function pr_index_eintrag(array $text, int $woerter): array
{
    return [
        'id' => $text['id'], 'title' => $text['title'], 'author' => $text['author'], 'source' => $text['source'],
        'addedAt' => $text['addedAt'], 'level' => $text['level'], 'summary' => $text['summary'],
        'wordCount' => $woerter, 'translatedFrom' => is_string($text['translatedFrom'] ?? null) ? $text['translatedFrom'] : '',
        'lang' => pr_sprache($text),
    ];
}

// ---------------------------------------------------------------- Stellen (deutsche Texte)
/* Wie resolveStelle und pruefeStellen in docs/tokenizer.js. Fälle in tests/faelle/stellen.json. */

const PR_STELLE_MAX_ABSTAND = 13;

/** Auszug zerlegen: ['plain' => string, 'bereiche' => [[von, bis], …]] (Byte-Offsets) oder null bei ungültigen Klammern. */
function pr_stelle_zerlegen(string $stelle): ?array
{
    $plain = '';
    $offen = -1;
    $bereiche = [];
    foreach (preg_split('/(\[\[|\]\])/', $stelle, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $teil) {
        if ($i % 2 === 0) {
            $plain .= $teil;
        } elseif ($teil === '[[') {
            if ($offen >= 0) {
                return null;
            }
            $offen = strlen($plain);
        } else {
            if ($offen < 0 || pr_trim(substr($plain, $offen)) === '') {
                return null;
            }
            $bereiche[] = [$offen, strlen($plain)];
            $offen = -1;
        }
    }
    if ($offen >= 0 || $bereiche === []) {
        return null;
    }
    return ['plain' => $plain, 'bereiche' => $bereiche];
}

/** Wie resolveStelle: ['ok' => true, 'words' => [...]] oder ['ok' => false, 'grund' => '...']. */
function pr_stelle_aufloesen(string $text, mixed $stelle): array
{
    $z = is_string($stelle) ? pr_stelle_zerlegen($stelle) : null;
    if ($z === null) {
        return ['ok' => false, 'grund' => 'Klammern ungültig'];
    }
    $pos = strpos($text, $z['plain']);
    if ($pos === false) {
        return ['ok' => false, 'grund' => 'nicht gefunden'];
    }
    if (strpos($text, $z['plain'], $pos + 1) !== false) {
        return ['ok' => false, 'grund' => 'mehrfach im Absatz'];
    }
    $woerter = array_values(array_filter(pr_tokens($text), fn($t) => $t['wort']));
    $words = [];
    foreach ($z['bereiche'] as [$a, $b]) {
        $von = $pos + $a;
        $bis = $pos + $b;
        $drin = 0;
        foreach ($woerter as $i => $w) {
            if ($w['start'] >= $bis || $w['ende'] <= $von) {
                continue;
            }
            if ($w['start'] < $von || $w['ende'] > $bis) {
                return ['ok' => false, 'grund' => 'nicht an Wortgrenze'];
            }
            $words[] = $i;
            $drin++;
        }
        if ($drin === 0) {
            return ['ok' => false, 'grund' => 'Klammern ungültig'];
        }
    }
    if (count($words) < 2) {
        return ['ok' => false, 'grund' => 'weniger als 2 Wörter'];
    }
    if ($words[count($words) - 1] - $words[0] > PR_STELLE_MAX_ABSTAND) {
        return ['ok' => false, 'grund' => 'zu weit auseinander'];
    }
    return ['ok' => true, 'words' => $words];
}

/** Wie pruefeStellen: $absaetze sind die Texte der Absätze, p zählt ab 1. */
function pr_stellen_pruefen(array $absaetze, array $stellen, array $glosses): array
{
    $gueltig = [];
    $ungueltig = [];
    $belegt = [];
    foreach (array_values($stellen) as $index => $s) {
        $key = is_array($s) && is_string($s['key'] ?? null) ? $s['key'] : '';
        $p = is_array($s) ? ($s['p'] ?? null) : null;
        if (!array_key_exists($key, $glosses)) {
            $ungueltig[] = ['index' => $index, 'key' => $key, 'grund' => 'kein Eintrag'];
            continue;
        }
        if (!is_int($p) || $p < 1 || $p > count($absaetze)) {
            $ungueltig[] = ['index' => $index, 'key' => $key, 'grund' => 'Absatz fehlt'];
            continue;
        }
        $r = pr_stelle_aufloesen((string) $absaetze[$p - 1], $s['stelle'] ?? null);
        if (!$r['ok']) {
            $ungueltig[] = ['index' => $index, 'key' => $key, 'grund' => $r['grund']];
            continue;
        }
        $belegt[$p] ??= [];
        if (array_intersect($r['words'], array_keys($belegt[$p])) !== []) {
            $ungueltig[] = ['index' => $index, 'key' => $key, 'grund' => 'überschneidet sich'];
            continue;
        }
        foreach ($r['words'] as $w) {
            $belegt[$p][$w] = true;
        }
        $gueltig[] = ['index' => $index, 'key' => $key, 'p' => $p, 'words' => $r['words']];
    }
    return ['gueltig' => $gueltig, 'ungueltig' => $ungueltig];
}
