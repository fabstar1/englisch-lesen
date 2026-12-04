<?php
declare(strict_types=1);

/* Lädt eine Webseite selbst (der Arbeiter, nicht Claude) und macht den Artikeltext daraus. WebFetch schickt die Seite
   durch ein kleines Modell, das kürzt und Zitate begrenzt; für wörtlichen Artikeltext taugt es nicht. Braucht dom und
   mbstring. Ohne Abhängigkeit zu api.php, damit sich die Funktionen einzeln testen lassen. */

const SEITE_MAX_BYTES = 5 * 1024 * 1024;
const SEITE_MAX_ZEICHEN = 300000;
const SEITE_MAX_WEITERLEITUNGEN = 5;
const SEITE_ZEITGRENZE = 30;
const SEITE_KENNUNG = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
const SEITE_ENTFERNEN = ['script', 'style', 'noscript', 'nav', 'header', 'footer', 'aside', 'form', 'svg', 'figure', 'iframe'];
const SEITE_UEBERSCHRIFTEN = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
const SEITE_ZEILEN = ['p', 'li', 'pre', 'dt', 'dd'];
// Elemente, die eine eigene Zeile bekommen, wenn sie keine Blöcke mehr enthalten
const SEITE_BEHAELTER = ['div', 'section', 'article', 'main', 'ul', 'ol', 'dl', 'table', 'tbody', 'thead', 'tr', 'td', 'th',
    'figcaption', 'details', 'summary', 'address', 'center', 'body'];

/** Leerraum (auch geschützte Leerzeichen) zusammenziehen, Steuerzeichen raus. */
function seite_leerraum(string $s): string
{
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
        if ($name === 'br') {
            $lose .= ' ';
        } elseif (in_array($name, SEITE_UEBERSCHRIFTEN, true) || $name === 'blockquote' || in_array($name, SEITE_ZEILEN, true)) {
            $leeren();
            $t = seite_leerraum($k->textContent);
            if ($t !== '') {
                $aus[] = (in_array($name, SEITE_UEBERSCHRIFTEN, true) ? '## ' : ($name === 'blockquote' ? '> ' : '')) . $t;
            }
        } elseif (in_array($name, SEITE_BEHAELTER, true)) {
            $leeren();
            seite_bloecke($k, $aus);
        } elseif (seite_hat_block($k)) {
            $leeren();
            seite_bloecke($k, $aus);
        } else {
            $lose .= $k->textContent;
        }
    }
    $leeren();
}

/** Aus HTML den Artikeltext machen: Titel/Autor oben, dann Absätze, Überschriften mit „## “, Zitate mit „> “. */
function html_zu_text(string $html): string
{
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

    // <br> trennt Wörter, auch wo nur textContent gelesen wird
    $umbrueche = $doc->getElementsByTagName('br');
    for ($i = $umbrueche->length - 1; $i >= 0; $i--) {
        $br = $umbrueche->item($i);
        $br?->parentNode?->replaceChild($doc->createTextNode(' '), $br);
    }
    foreach (SEITE_ENTFERNEN as $tag) {
        $liste = $doc->getElementsByTagName($tag);
        for ($i = $liste->length - 1; $i >= 0; $i--) {
            $n = $liste->item($i);
            $n?->parentNode?->removeChild($n);
        }
    }
    $wurzel = $doc->getElementsByTagName('article')->item(0)
        ?? $doc->getElementsByTagName('main')->item(0)
        ?? $doc->getElementsByTagName('body')->item(0)
        ?? $doc->documentElement;

    $bloecke = [];
    if ($wurzel !== null) {
        // die Wurzel selbst ist ein Behälter: ihre Kinder durchgehen
        seite_bloecke($wurzel, $bloecke);
    }
    $text = implode("\n\n", [...($kopf === [] ? [] : [implode("\n", $kopf)]), ...$bloecke]);
    return mb_strlen($text) > SEITE_MAX_ZEICHEN ? mb_substr($text, 0, SEITE_MAX_ZEICHEN) : $text;
}

/** null, wenn die Adresse abgerufen werden darf, sonst der Grund. */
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
    $adressen = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : gethostbynamel($host);
    if ($adressen === false || $adressen === []) {
        return 'Adresse nicht auflösbar';
    }
    foreach ($adressen as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return 'interne Adresse';
        }
        // Carrier-grade NAT (100.64.0.0/10) kennt filter_var nicht
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && (ip2long($ip) & 0xFFC00000) === 0x64400000) {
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

/** Zeichensatz aus Header oder meta-Tag, sonst UTF-8; Ergebnis ist gültiges UTF-8. */
function seite_nach_utf8(string $html, string $inhaltsart): string
{
    $satz = '';
    if (preg_match('/charset\s*=\s*["\']?([\w:.-]+)/i', $inhaltsart, $m)) {
        $satz = $m[1];
    } elseif (preg_match('/<meta[^>]+charset\s*=\s*["\']?([\w:.-]+)/i', substr($html, 0, 4096), $m)) {
        $satz = $m[1];
    }
    try {
        return mb_convert_encoding($html, 'UTF-8', $satz !== '' ? $satz : 'UTF-8');
    } catch (ValueError) {
        return mb_convert_encoding($html, 'UTF-8', 'UTF-8');
    }
}

/** @return array{ok: bool, text: string, grund: string} */
function seite_holen(string $url): array
{
    $kontext = stream_context_create(['http' => [
        'method' => 'GET',
        'header' => "User-Agent: " . SEITE_KENNUNG . "\r\nAccept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.5\r\nAccept-Language: en,de\r\n",
        'timeout' => SEITE_ZEITGRENZE,
        'follow_location' => 0,
        'ignore_errors' => true,
    ]]);
    for ($sprung = 0; $sprung <= SEITE_MAX_WEITERLEITUNGEN; $sprung++) {
        $verboten = seite_adresse_pruefen($url);
        if ($verboten !== null) {
            return ['ok' => false, 'text' => '', 'grund' => "Adresse nicht erlaubt ($verboten)"];
        }
        $fh = @fopen($url, 'rb', false, $kontext);
        if ($fh === false) {
            return ['ok' => false, 'text' => '', 'grund' => 'Seite nicht erreichbar'];
        }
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
        if (!preg_match('#^text/html\b#i', $art)) {
            fclose($fh);
            return ['ok' => false, 'text' => '', 'grund' => 'kein HTML (' . ($art === '' ? 'ohne Inhaltsart' : $art) . ')'];
        }
        $html = (string) stream_get_contents($fh, SEITE_MAX_BYTES);
        fclose($fh);
        return ['ok' => true, 'text' => html_zu_text(seite_nach_utf8($html, $art)), 'grund' => ''];
    }
    return ['ok' => false, 'text' => '', 'grund' => 'zu viele Weiterleitungen'];
}
