<?php
declare(strict_types=1);

/* Lädt eine Webseite selbst (der Arbeiter, nicht Claude) und macht den Artikeltext daraus. WebFetch schickt die Seite
   durch ein kleines Modell, das kürzt und Zitate begrenzt; für wörtlichen Artikeltext taugt es nicht. Braucht dom und
   mbstring. Ohne Abhängigkeit zu api.php, damit sich die Funktionen einzeln testen lassen. */

const SEITE_MAX_BYTES = 5 * 1024 * 1024;
const SEITE_MAX_ZEICHEN = 300000;
const SEITE_MAX_WEITERLEITUNGEN = 5;
const SEITE_ZEITGRENZE = 30;   // Verbindungsaufbau
const SEITE_LESEPAUSE = 10;    // höchstens so lange ohne neue Bytes
const SEITE_FRIST = 60.0;      // Gesamtzeit für alle Weiterleitungen und das Lesen
const SEITE_ABSATZ_MAX = 1500;  // längere Zeilen werden an einem Satzende umgebrochen
const SEITE_KENNUNG = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
// Unsichtbares, das nie zum Text gehört; überall entfernt
const SEITE_UNSICHTBAR = ['script', 'style', 'noscript', 'template', 'svg', 'iframe'];
// Im gewählten Artikel entfernt (header nur, wenn der ganze body die Wurzel ist)
const SEITE_ENTFERNEN = ['nav', 'aside', 'footer', 'form', 'figure', 'button', 'select', 'textarea'];
const SEITE_UEBERSCHRIFTEN = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
const SEITE_ZEILEN = ['p', 'li', 'pre', 'dt', 'dd'];
// Elemente, die eine eigene Zeile bekommen, wenn sie keine Blöcke mehr enthalten
const SEITE_BEHAELTER = ['div', 'section', 'article', 'main', 'ul', 'ol', 'dl', 'table', 'tbody', 'thead', 'tr', 'td', 'th',
    'figcaption', 'details', 'summary', 'address', 'center', 'body'];
// Blöcke bekommen Leerzeichen davor und danach, damit ihr Text beim Zusammenziehen nicht verklebt
const SEITE_BLOCK_TRENNER = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'li', 'pre', 'dt', 'dd', 'div', 'section', 'article', 'main',
    'ul', 'ol', 'dl', 'table', 'tr', 'td', 'th', 'blockquote', 'details', 'summary', 'address', 'center'];

/** Leerraum (auch geschützte Leerzeichen) zusammenziehen, Steuerzeichen raus, unsichtbare Trennzeichen löschen. */
function seite_leerraum(string $s): string
{
    $s = (string) preg_replace('/[\x{00AD}\x{200C}\x{200D}\x{2060}]+/u', '', $s);
    $s = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/u', ' ', $s);
    return trim((string) preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', ' ', $s));
}

function seite_hat_block(DOMElement $e): bool
{
    foreach ([...SEITE_UEBERSCHRIFTEN, ...SEITE_ZEILEN, ...SEITE_BEHAELTER, 'blockquote'] as $tag) {
        if ($e->getElementsByTagName($tag)->length > 0) {
            return true;
        }
    }
    return false;
}

/** Sammelt die Blöcke unterhalb von $knoten als Zeilen in $aus. */
function seite_bloecke(DOMNode $knoten, array &$aus): void
{
    $lose = '';
    $leeren = function () use (&$lose, &$aus): void {
        $t = seite_leerraum($lose);
        if ($t !== '') {
            $aus[] = $t;
        }
        $lose = '';
    };
    foreach ($knoten->childNodes as $k) {
        if ($k instanceof DOMText) {
            $lose .= $k->nodeValue;
            continue;
        }
        if (!($k instanceof DOMElement)) {
            continue;
        }
        $name = strtolower($k->nodeName);
        if (in_array($name, SEITE_UEBERSCHRIFTEN, true) || $name === 'blockquote' || in_array($name, SEITE_ZEILEN, true)) {
            $leeren();
            $t = seite_leerraum($k->textContent);
            if ($t !== '') {
                $aus[] = (in_array($name, SEITE_UEBERSCHRIFTEN, true) ? '## ' : ($name === 'blockquote' ? '> ' : '')) . $t;
            }
        } elseif (in_array($name, SEITE_BEHAELTER, true) || seite_hat_block($k)) {
            $leeren();
            seite_bloecke($k, $aus);
        } else {
            $lose .= $k->textContent;
        }
    }
    $leeren();
}

/** Eine sehr lange Zeile an Satzenden in Stücke von höchstens SEITE_ABSATZ_MAX Zeichen teilen (ein Satz länger als das bleibt ganz). */
function seite_umbrechen(string $zeile, int $max = SEITE_ABSATZ_MAX): array
{
    $vorsatz = str_starts_with($zeile, '> ') ? '> ' : '';
    $satzende = '/[.!?][»"”’)\]]*(?=\s)/u';
    $aus = [];
    $rest = $zeile;
    while (mb_strlen($rest) > $max) {
        $schnitt = null;
        $kopf = mb_substr($rest, 0, $max + 1);
        if (preg_match_all($satzende, $kopf, $m, PREG_OFFSET_CAPTURE)) {
            foreach (array_reverse($m[0]) as [$treffer, $stelle]) {
                $ende = $stelle + strlen($treffer);
                if (mb_strlen(substr($kopf, 0, $ende)) >= 300) {
                    $schnitt = $ende;
                    break;
                }
            }
        }
        if ($schnitt === null) {
            // kein brauchbares Satzende davor: das nächste dahinter
            if (!preg_match($satzende, $rest, $m2, PREG_OFFSET_CAPTURE, strlen(mb_substr($rest, 0, $max)))) {
                break;
            }
            $schnitt = $m2[0][1] + strlen($m2[0][0]);
        }
        $aus[] = rtrim(substr($rest, 0, $schnitt));
        $rest = ltrim(substr($rest, $schnitt));
        if ($rest === '') {
            return $aus;
        }
        $rest = $vorsatz . $rest;
    }
    $aus[] = $rest;
    return $aus;
}

/** Alle Elemente der Liste unterhalb von $wurzel (null: im ganzen Dokument) als Array, damit Änderungen nichts verschieben. */
function seite_elemente(DOMDocument $doc, array $namen, ?DOMNode $wurzel = null): array
{
    $bedingung = implode(' or ', array_map(fn($n) => "self::$n", $namen));
    $liste = [];
    foreach ((new DOMXPath($doc))->query(($wurzel === null ? '//' : './/') . "*[$bedingung]", $wurzel) ?: [] as $n) {
        $liste[] = $n;
    }
    return $liste;
}

/** Aus HTML den Artikeltext machen: Titel/Autor oben, dann Absätze, Überschriften mit „## “, Zitate mit „> “. */
function html_zu_text(string $html): string
{
    // libxml würde sonst ein meta-charset über das schon nach UTF-8 gewandelte HTML stellen
    $html = (string) preg_replace('/<meta\b[^>]*\bcharset\s*=[^>]*>/i', '', $html);
    // Zwei oder mehr <br> hintereinander (auch mit Leerraum dazwischen) sind ein Absatzwechsel, ein einzelnes <br> bleibt ein Leerzeichen
    $html = (string) preg_replace('/(?:<br\b[^>]*>\s*){2,}/i', '</p><p>', $html);
    $doc = new DOMDocument();
    $alt = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($alt);

    $kopf = [];
    $titel = $doc->getElementsByTagName('title')->item(0);
    if ($titel !== null && seite_leerraum($titel->textContent) !== '') {
        $kopf[] = 'Titel: ' . seite_leerraum($titel->textContent);
    }
    foreach ($doc->getElementsByTagName('meta') as $meta) {
        if (strtolower($meta->getAttribute('name')) === 'author' && seite_leerraum($meta->getAttribute('content')) !== '') {
            $kopf[] = 'Autor: ' . seite_leerraum($meta->getAttribute('content'));
            break;
        }
    }

    foreach (seite_elemente($doc, SEITE_UNSICHTBAR) as $n) {
        $n->parentNode?->removeChild($n);
    }
    // Wurzel: der längste article (ein Teaser davor soll nicht gewinnen), sonst main, sonst body
    $wurzel = null;
    $laenge = -1;
    foreach (seite_elemente($doc, ['article']) as $a) {
        $l = mb_strlen(seite_leerraum($a->textContent));
        if ($l > $laenge) {
            $wurzel = $a;
            $laenge = $l;
        }
    }
    $wurzel ??= $doc->getElementsByTagName('main')->item(0);
    $ganze_seite = $wurzel === null;
    $wurzel ??= $doc->getElementsByTagName('body')->item(0) ?? $doc->documentElement;
    if ($wurzel === null) {
        return '';
    }
    // Im Artikel bleibt der header (oft mit der Überschrift), auf der ganzen Seite ist er Kopf der Seite
    foreach (seite_elemente($doc, $ganze_seite ? [...SEITE_ENTFERNEN, 'header'] : SEITE_ENTFERNEN, $wurzel) as $n) {
        $n->parentNode?->removeChild($n);
    }
    // Blöcke und Zeilenumbrüche trennen Wörter, auch wo nur textContent gelesen wird
    foreach (seite_elemente($doc, SEITE_BLOCK_TRENNER, $wurzel) as $n) {
        $n->parentNode?->insertBefore($doc->createTextNode(' '), $n);
        $n->parentNode?->insertBefore($doc->createTextNode(' '), $n->nextSibling);
    }
    foreach (seite_elemente($doc, ['br'], $wurzel) as $br) {
        $br->parentNode?->replaceChild($doc->createTextNode(' '), $br);
    }

    $bloecke = [];
    seite_bloecke($wurzel, $bloecke);
    $bloecke = array_merge(...array_map('seite_umbrechen', $bloecke ?: ['']));
    $bloecke = array_values(array_filter($bloecke, fn($b) => $b !== ''));
    $text = implode("\n\n", [...($kopf === [] ? [] : [implode("\n", $kopf)]), ...$bloecke]);
    return mb_strlen($text) > SEITE_MAX_ZEICHEN ? mb_substr($text, 0, SEITE_MAX_ZEICHEN) : $text;
}

/** Darf diese IP-Adresse (v4 oder v6) abgerufen werden? Nein bei privaten, internen, Link-lokalen, Multicast- und Übergangsadressen. */
function seite_ip_erlaubt(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return false;
    }
    $b = @inet_pton($ip);
    if ($b === false) {
        return false;
    }
    if (strlen($b) === 4) {
        $o = ord($b[0]);
        // Multicast ab 224, Carrier-grade NAT 100.64.0.0/10
        return $o < 224 && !($o === 100 && (ord($b[1]) & 0xC0) === 64);
    }
    $kopf12 = substr($b, 0, 12);
    $z = ord($b[0]) * 256 + ord($b[1]);
    if ($kopf12 === str_repeat("\0", 12)) {
        return false;                                  // ::, ::1 und IPv4-kompatibel
    }
    if ($kopf12 === str_repeat("\0", 10) . "\xFF\xFF") {
        return seite_ip_erlaubt((string) inet_ntop(substr($b, 12)));   // IPv4-gemappt
    }
    return !(
        ord($b[0]) === 0xFF                            // Multicast ff00::/8
        || ($z & 0xFE00) === 0xFC00                    // Unique local fc00::/7
        || ($z & 0xFFC0) === 0xFE80                    // Link-lokal fe80::/10
        || substr($b, 0, 12) === "\x00\x64\xFF\x9B" . str_repeat("\0", 8)   // NAT64 64:ff9b::/96
        || $z === 0x2002                               // 6to4
        || substr($b, 0, 4) === "\x20\x01\x00\x00"     // Teredo
        || substr($b, 0, 4) === "\x20\x01\x0D\xB8"     // Dokumentation
    );
}

/** null, wenn die Adresse abgerufen werden darf, sonst der Grund. Port und Schema werden vor jeder Namensauflösung geprüft. */
function seite_adresse_pruefen(string $url): ?string
{
    $teile = parse_url($url);
    $schema = strtolower((string) ($teile['scheme'] ?? ''));
    $host = strtolower(trim((string) ($teile['host'] ?? ''), '[]'));
    if (!in_array($schema, ['http', 'https'], true) || $host === '') {
        return 'nur http und https erlaubt';
    }
    if (isset($teile['user']) || isset($teile['pass'])) {
        return 'Adresse mit Zugangsdaten';
    }
    if (!in_array((int) ($teile['port'] ?? ($schema === 'https' ? 443 : 80)), [80, 443], true)) {
        return 'Port nicht erlaubt';
    }
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        $adressen = [$host];
    } else {
        $adressen = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $satz) {
            if (is_string($satz['ipv6'] ?? null)) {
                $adressen[] = $satz['ipv6'];
            }
        }
    }
    if ($adressen === []) {
        return 'Adresse nicht auflösbar';
    }
    foreach ($adressen as $ip) {
        if (!seite_ip_erlaubt($ip)) {
            return 'interne Adresse';
        }
    }
    return null;
}

/** Ziel einer Weiterleitung (absolut, host-relativ oder pfad-relativ) zur absoluten Adresse machen. */
function seite_weiterleitung(string $von, string $ziel): string
{
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $ziel)) {
        return $ziel;
    }
    $t = parse_url($von);
    $basis = ($t['scheme'] ?? 'http') . '://' . ($t['host'] ?? '') . (isset($t['port']) ? ':' . $t['port'] : '');
    if (str_starts_with($ziel, '//')) {
        return ($t['scheme'] ?? 'http') . ':' . $ziel;
    }
    if (str_starts_with($ziel, '/')) {
        return $basis . $ziel;
    }
    $pfad = (string) ($t['path'] ?? '/');
    return $basis . substr($pfad, 0, (int) strrpos($pfad, '/') + 1) . $ziel;
}

/** Zeichensatz aus Header oder meta-Tag; ohne Angabe UTF-8, und was dafür ungültig ist, gilt als Windows-1252. Ergebnis ist UTF-8. */
function seite_nach_utf8(string $html, string $inhaltsart): string
{
    $satz = '';
    if (preg_match('/charset\s*=\s*["\']?([\w:.-]+)/i', $inhaltsart, $m)) {
        $satz = $m[1];
    } elseif (preg_match('/<meta[^>]+charset\s*=\s*["\']?([\w:.-]+)/i', substr($html, 0, 4096), $m)) {
        $satz = $m[1];
    }
    if ($satz === '') {
        $satz = mb_check_encoding($html, 'UTF-8') ? 'UTF-8' : 'Windows-1252';
    }
    try {
        return mb_convert_encoding($html, 'UTF-8', $satz);
    } catch (ValueError) {
        return mb_convert_encoding($html, 'UTF-8', mb_check_encoding($html, 'UTF-8') ? 'UTF-8' : 'Windows-1252');
    }
}

function seite_inhaltsart_ok(string $art): bool
{
    return (bool) preg_match('#^(?:text/html|application/xhtml\+xml)\s*(?:;|$)#i', trim($art));
}

/** Liest in Stücken bis Ende, $max Bytes oder Ablauf der Frist ($start + $frist). null: zu langsam. */
function seite_lesen($fh, float $start, float $frist = SEITE_FRIST, int $max = SEITE_MAX_BYTES): ?string
{
    $aus = '';
    while (!feof($fh) && strlen($aus) < $max) {
        if (microtime(true) - $start > $frist) {
            return null;
        }
        $stueck = fread($fh, 65536);
        if ($stueck === false || $stueck === '') {
            if (stream_get_meta_data($fh)['timed_out'] ?? false) {
                return null;
            }
            break;
        }
        $aus .= $stueck;
    }
    return strlen($aus) > $max ? substr($aus, 0, $max) : $aus;
}

/** @return array{ok: bool, text: string, grund: string} */
function seite_holen(string $url): array
{
    $start = microtime(true);
    $kontext = stream_context_create(['http' => [
        'method' => 'GET',
        'header' => "User-Agent: " . SEITE_KENNUNG . "\r\nAccept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.5\r\nAccept-Language: en,de\r\n",
        'timeout' => SEITE_ZEITGRENZE,
        'follow_location' => 0,
        'ignore_errors' => true,
    ]]);
    for ($sprung = 0; $sprung <= SEITE_MAX_WEITERLEITUNGEN; $sprung++) {
        if (microtime(true) - $start > SEITE_FRIST) {
            return ['ok' => false, 'text' => '', 'grund' => 'Seite zu langsam'];
        }
        $verboten = seite_adresse_pruefen($url);
        if ($verboten !== null) {
            return ['ok' => false, 'text' => '', 'grund' => "Adresse nicht erlaubt ($verboten)"];
        }
        $fh = @fopen($url, 'rb', false, $kontext);
        if ($fh === false) {
            return ['ok' => false, 'text' => '', 'grund' => 'Seite nicht erreichbar'];
        }
        stream_set_timeout($fh, SEITE_LESEPAUSE);
        $kopf = (array) (stream_get_meta_data($fh)['wrapper_data'] ?? []);
        $status = preg_match('#^HTTP/\S+\s+(\d{3})#', (string) ($kopf[0] ?? ''), $m) ? (int) $m[1] : 0;
        $ort = '';
        $art = '';
        foreach ($kopf as $zeile) {
            if (preg_match('/^location:\s*(\S.*)$/i', (string) $zeile, $m)) {
                $ort = trim($m[1]);
            } elseif (preg_match('/^content-type:\s*(.*)$/i', (string) $zeile, $m)) {
                $art = trim($m[1]);
            }
        }
        if ($status >= 300 && $status < 400 && $ort !== '') {
            fclose($fh);
            $url = seite_weiterleitung($url, $ort);
            continue;
        }
        if ($status !== 200) {
            fclose($fh);
            return ['ok' => false, 'text' => '', 'grund' => "HTTP-Status $status"];
        }
        if (!seite_inhaltsart_ok($art)) {
            fclose($fh);
            return ['ok' => false, 'text' => '', 'grund' => 'kein HTML (' . ($art === '' ? 'ohne Inhaltsart' : $art) . ')'];
        }
        $html = seite_lesen($fh, $start);
        fclose($fh);
        if ($html === null) {
            return ['ok' => false, 'text' => '', 'grund' => 'Seite zu langsam'];
        }
        return ['ok' => true, 'text' => html_zu_text(seite_nach_utf8($html, $art)), 'grund' => ''];
    }
    return ['ok' => false, 'text' => '', 'grund' => 'zu viele Weiterleitungen'];
}
