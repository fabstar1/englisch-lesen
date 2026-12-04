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

/** Tokens eines Absatzes: ['wort' => bool, 'key' => string, 'leer_davor' => bool].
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

/** Wie checkGloss. */
function pr_eintrag_fehler(string $key, mixed $wert): array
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
    if (count(explode(' ', $key)) > PR_WENDUNG_MAX) {
        $f[] = 'Wendung hat mehr als 4 Wörter';
    }
    if (!pr_ist_objekt($wert) || $wert === []) {
        return [...$f, 'Eintrag ist kein Objekt'];
    }
    if (!is_string($wert['de'] ?? null) || pr_trim($wert['de']) === '') {
        $f[] = 'de fehlt oder leer';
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
            foreach (pr_eintrag_fehler((string) $k, $v) as $e) {
                $f[] = "Eintrag \"$k\": $e";
            }
        }
    }
    return $f;
}

/** Wie validateText: Schema, dann Abdeckung. Bei Schemafehlern bleibt die Abdeckung leer. */
function pr_pruefen(array $text, array $grund): array
{
    $fehler = pr_schema_fehler($text);
    if ($fehler !== []) {
        return ['fehler' => $fehler, 'fehlend' => [], 'ueberzaehlig' => [], 'wendungen_ohne' => [], 'woerter' => 0];
    }
    $absaetze = array_column($text['paragraphs'], 'text');
    $schluessel = pr_schluessel_liste($absaetze);
    $woerter = array_fill_keys($schluessel, true);
    $wendungen = pr_wendungen($absaetze);
    $g = $text['glosses'];
    $fehlend = array_values(array_filter($schluessel, fn($k) => !array_key_exists($k, $g) && !array_key_exists($k, $grund)));
    $ueberzaehlig = [];
    $ohne = [];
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
    sort($ueberzaehlig, SORT_STRING);
    sort($ohne, SORT_STRING);
    return ['fehler' => [], 'fehlend' => $fehlend, 'ueberzaehlig' => $ueberzaehlig, 'wendungen_ohne' => $ohne,
        'woerter' => pr_wortzahl($absaetze)];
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
        foreach (['de', 'base', 'note'] as $feld) {
            $pruefe("Eintrag \"$k\" $feld", is_array($v) ? ($v[$feld] ?? null) : null);
        }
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
    ];
}
