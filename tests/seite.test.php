<?php
// Tests für arbeiter/seite.php (HTML zu Text, Adressprüfung). Ohne Netz. Aufruf: npm run test:php
declare(strict_types=1);

require __DIR__ . '/../arbeiter/seite.php';

$fehler = 0;
function pruefe(string $name, bool $ok): void
{
    global $fehler;
    echo ($ok ? 'ok   ' : 'FEHL ') . $name . "\n";
    if (!$ok) {
        $fehler++;
    }
}

$html = <<<'HTML'
<!DOCTYPE html>
<html lang="en"><head>
<meta charset="utf-8">
<title>  The Open   Window | Example </title>
<meta name="author" content="Saki">
<script>var spaeter = "SCRIPT-INHALT";</script>
<style>.x { color: red }</style>
</head><body>
<nav><ul><li>MENUE-EINTRAG</li></ul></nav>
<header><h1>KOPF-LEISTE</h1></header>
<article>
  <h1>The Open Window</h1>
  <p>First   paragraph
     with a line break and an &amp; sign, caf&eacute;.</p>
  <script>alert("INNEN-SCRIPT")</script>
  <h2>A heading</h2>
  <ul><li>Erster Punkt</li><li>Zweiter <b>Punkt</b></li></ul>
  <blockquote><p>A quote.</p></blockquote>
  <figure><img src="x.png"><figcaption>BILDUNTERSCHRIFT</figcaption></figure>
  <div>Text in a div leaf.</div>
  <p>Last<br>paragraph.</p>
</article>
<aside>RANDSPALTE</aside>
<footer>FUSSZEILE Cookies</footer>
</body></html>
HTML;
$t = html_zu_text($html);
pruefe('Titelzeile oben, Leerraum zusammengezogen', str_starts_with($t, 'Titel: The Open Window | Example'));
pruefe('Autorzeile', str_contains($t, "\nAutor: Saki\n"));
pruefe('Artikel gewählt: Absatz da', str_contains($t, "First paragraph with a line break and an & sign, café."));
foreach (['MENUE-EINTRAG', 'KOPF-LEISTE', 'FUSSZEILE', 'RANDSPALTE', 'BILDUNTERSCHRIFT'] as $weg) {
    pruefe("Außerhalb des Artikels / entfernt: $weg fehlt", !str_contains($t, $weg));
}
pruefe('Script und Style verschwinden', !str_contains($t, 'SCRIPT-INHALT') && !str_contains($t, 'INNEN-SCRIPT') && !str_contains($t, 'color: red'));
pruefe('Überschriften mit „## “', str_contains($t, "\n\n## The Open Window\n\n") && str_contains($t, "\n\n## A heading\n\n"));
pruefe('Listenpunkte als eigene Zeilen', str_contains($t, "\n\nErster Punkt\n\nZweiter Punkt\n\n"));
pruefe('Zitat mit „> “', str_contains($t, "\n\n> A quote.\n\n"));
pruefe('Div-Blatt und br', str_contains($t, "\n\nText in a div leaf.\n\n") && str_contains($t, "\n\nLast paragraph."));

// Ohne article: main; ohne main: body
$t = html_zu_text('<html><body><p>Draußen</p><main><p>Im Hauptteil</p></main></body></html>');
pruefe('main statt body', str_contains($t, 'Im Hauptteil') && !str_contains($t, 'Draußen'));
$t = html_zu_text('<p>Nur Body-Text</p><div>Ein Blatt</div>');
pruefe('Fallback body', str_contains($t, "Nur Body-Text\n\nEin Blatt"));
pruefe('Kein Titel, kein Autor: keine Kopfzeilen', !str_contains($t, 'Titel:') && !str_contains($t, 'Autor:'));

// Länge begrenzt
$t = html_zu_text('<p>' . str_repeat('ä', 400000) . '</p>');
pruefe('Höchstens 300000 Zeichen', mb_strlen($t) === SEITE_MAX_ZEICHEN);
pruefe('Kaputtes HTML wirft nicht', is_string(html_zu_text('<p>offen <b>fett <i>kursiv')) && html_zu_text('') === '');

// Zeichensatz
pruefe('Latin-1 über Header', str_contains(seite_nach_utf8("caf\xE9", 'text/html; charset=ISO-8859-1'), 'café'));
pruefe('Latin-1 über meta', str_contains(seite_nach_utf8("<meta charset=\"iso-8859-1\"><p>caf\xE9", 'text/html'), 'café'));
pruefe('Unbekannter Zeichensatz fällt auf UTF-8 zurück', seite_nach_utf8('abc', 'text/html; charset=quatsch') === 'abc');

// Weiterleitungen auflösen
pruefe('Weiterleitung absolut', seite_weiterleitung('https://a.example/x/y', 'https://b.example/z') === 'https://b.example/z');
pruefe('Weiterleitung host-relativ', seite_weiterleitung('https://a.example:8443/x/y', '/z') === 'https://a.example:8443/z');
pruefe('Weiterleitung schema-relativ', seite_weiterleitung('https://a.example/x', '//b.example/z') === 'https://b.example/z');
pruefe('Weiterleitung pfad-relativ', seite_weiterleitung('https://a.example/x/y', 'z') === 'https://a.example/x/z');

// Meta-Charset: nach der Umwandlung darf libxml es nicht noch einmal anwenden
$t = html_zu_text(seite_nach_utf8("<meta charset=\"iso-8859-1\"><p>caf\xE9</p>", 'text/html'));
pruefe('meta charset: kein Zeichensalat', str_contains($t, 'café'));
$t = html_zu_text(seite_nach_utf8("<meta http-equiv=\"Content-Type\" content=\"text/html; charset=iso-8859-1\"><p>caf\xE9</p>", 'text/html'));
pruefe('meta http-equiv: kein Zeichensalat', str_contains($t, 'café'));
pruefe('Ohne Angabe und ungültiges UTF-8: Windows-1252', seite_nach_utf8("<p>caf\xE9 \x93x\x94</p>", 'text/html') === "<p>café “x”</p>");
pruefe('Ohne Angabe und gültiges UTF-8 bleibt', seite_nach_utf8('<p>café</p>', 'text/html') === '<p>café</p>');

// Blöcke kleben nicht zusammen
$t = html_zu_text('<article><ul><li><p>A.</p><p>B.</p></li></ul></article>');
pruefe('li mit zwei p: getrennt', str_contains($t, 'A. B.') && !str_contains($t, 'A.B.'));
$t = html_zu_text('<article><ul><li>Outer<ul><li>Inner</li></ul></li></ul></article>');
pruefe('Verschachteltes li: getrennt', str_contains($t, 'Outer') && !str_contains($t, 'OuterInner'));
$t = html_zu_text('<article><blockquote><p>One.</p><p>Two.</p></blockquote></article>');
pruefe('Zitat mit zwei Absätzen: getrennt', str_contains($t, '> One. Two.'));
$t = html_zu_text('<article><ul><li><div>X</div><div>Y</div></li></ul></article>');
pruefe('div/div in li: getrennt', str_contains($t, 'X Y') && !str_contains($t, 'XY'));

// Große Eingaben: keine quadratischen Schleifen
$start = microtime(true);
$t = html_zu_text('<article><p>' . str_repeat('a<br>', 60000) . '</p></article>');
pruefe('60000 br in unter 2 Sekunden', microtime(true) - $start < 2.0 && str_contains($t, 'a a a'));
$start = microtime(true);
html_zu_text('<body>' . str_repeat('<script>x</script><span>y</span>', 30000) . '</body>');
pruefe('30000 Skripte in unter 2 Sekunden', microtime(true) - $start < 2.0);

// Gesamtzeit beim Lesen
[$a, $b] = stream_socket_pair(STREAM_PF_INET, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
fwrite($b, 'abc');
stream_set_timeout($a, 1);
$start = microtime(true);
pruefe('Lesen: Stillstand ergibt null (zu langsam)', seite_lesen($a, $start) === null && microtime(true) - $start < 6.0);
$start = microtime(true);
pruefe('Lesen: abgelaufene Frist ergibt null', seite_lesen($a, $start - 100.0) === null);
fclose($a);
fclose($b);
[$a, $b] = stream_socket_pair(STREAM_PF_INET, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
fwrite($b, str_repeat('x', 100));
fclose($b);
pruefe('Lesen: bis Ende', seite_lesen($a, microtime(true)) === str_repeat('x', 100));
fclose($a);
[$a, $b] = stream_socket_pair(STREAM_PF_INET, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
fwrite($b, str_repeat('x', 100));
fclose($b);
pruefe('Lesen: höchstens $max Bytes', seite_lesen($a, microtime(true), 60.0, 10) === str_repeat('x', 10));
fclose($a);

// IPv6 und Sonderbereiche
foreach (['::1', '::', 'fe80::1', 'fc00::1', 'fd12:3456::1', 'ff02::1', '64:ff9b::7f00:1', '::ffff:127.0.0.1', '::ffff:10.0.0.1',
    '2002:7f00:1::1', '224.0.0.1', '239.255.255.250', '100.64.0.1', '172.16.5.4', '0.0.0.0', '2001:db8::1'] as $ip) {
    pruefe("IP nicht erlaubt: $ip", !seite_ip_erlaubt($ip));
}
foreach (['93.184.216.34', '8.8.8.8', '2606:4700:4700::1111'] as $ip) {
    pruefe("IP erlaubt: $ip", seite_ip_erlaubt($ip));
}
pruefe('IPv6-Adresse in der URL wird geprüft', seite_adresse_pruefen('http://[fe80::1]/') === 'interne Adresse');

// Ports: vor jeder Namensauflösung
pruefe('Port 8080 abgelehnt, ohne zu auflösen', seite_adresse_pruefen('http://nicht-aufloesbar.invalid:8080/') === 'Port nicht erlaubt');
pruefe('Port 22 über https abgelehnt', seite_adresse_pruefen('https://nicht-aufloesbar.invalid:22/') === 'Port nicht erlaubt');
pruefe('Port 80 und 443 kommen bis zur Auflösung', seite_adresse_pruefen('http://nicht-aufloesbar.invalid:80/') === 'Adresse nicht auflösbar'
    && seite_adresse_pruefen('https://nicht-aufloesbar.invalid:443/') === 'Adresse nicht auflösbar');
pruefe('seite_holen lehnt Port ab', str_contains(seite_holen('http://example.org:8080/')['grund'], 'Port nicht erlaubt'));

// Der längste Artikel gewinnt
$t = html_zu_text('<body><article><p>Teaser kurz.</p></article><article><h1>Hauptartikel</h1><p>' . str_repeat('Langer Inhalt. ', 20) . '</p></article></body>');
pruefe('Längster article statt erstem', str_contains($t, '## Hauptartikel') && !str_contains($t, 'Teaser'));

// Kopf im Artikel bleibt
$t = html_zu_text('<article><header><h1>Headline</h1><p>Standfirst</p></header><p>Body text.</p><footer>Fuß</footer><nav>Nav</nav></article>');
pruefe('header im Artikel bleibt', str_contains($t, '## Headline') && str_contains($t, 'Standfirst') && str_contains($t, 'Body text.'));
pruefe('footer und nav im Artikel entfallen', !str_contains($t, 'Fuß') && !str_contains($t, 'Nav'));
$t = html_zu_text('<body><header><p>Seitenkopf</p></header><p>Text.</p></body>');
pruefe('header der ganzen Seite entfällt', !str_contains($t, 'Seitenkopf') && str_contains($t, 'Text.'));

// Unsichtbare Zeichen, Formularelemente
$t = html_zu_text("<p>con\u{AD}sider the\u{200C}\u{200D}\u{2060} case</p>");
pruefe('Weiches Trennzeichen und Joiner werden gelöscht', str_contains($t, 'consider the case'));
$t = html_zu_text('<body><p>Text.</p><template><p>VORLAGE</p></template><button>KNOPF</button><select><option>AUSWAHL</option></select><textarea>FELD</textarea></body>');
foreach (['VORLAGE', 'KNOPF', 'AUSWAHL', 'FELD'] as $weg) {
    pruefe("Entfernt: $weg", !str_contains($t, $weg));
}

// Inhaltsart
pruefe('Inhaltsart text/html', seite_inhaltsart_ok('text/html; charset=utf-8') && seite_inhaltsart_ok('Text/HTML'));
pruefe('Inhaltsart xhtml', seite_inhaltsart_ok('application/xhtml+xml; charset=utf-8'));
pruefe('Inhaltsart sonst nein', !seite_inhaltsart_ok('application/json') && !seite_inhaltsart_ok('text/htmlx') && !seite_inhaltsart_ok(''));

// Absatzwechsel durch <br><br>, Umbruch sehr langer Zeilen
$t = html_zu_text("<article><p>One.<br><br>Two.<br> \n <br>Three<br>four</p></article>");
pruefe('Zwei br: Absatzwechsel, auch mit Leerraum dazwischen', str_contains($t, "One.\n\nTwo.\n\nThree four"));
$t = html_zu_text('<article><div>Alt<br/><br/>Neu<br>und weiter</div></article>');
pruefe('div mit br br: zwei Zeilen, einzelnes br bleibt Leerzeichen', str_contains($t, "Alt\n\nNeu und weiter"));
$satz = 'Dies ist ein Satz mit genau hundert Zeichen, damit sich die Lange leicht berechnen lasst, und es geht weiter. ';
$lang = str_repeat($satz, 40);   // etwa 4400 Zeichen
$t = html_zu_text('<article><p>' . $lang . '</p></article>');
$stuecke = array_values(array_filter(explode("\n\n", $t), fn($z) => str_starts_with($z, 'Dies')));
$laengen = array_map('mb_strlen', $stuecke);
pruefe('Lange Zeile: in Stücke bis 1500 Zeichen geteilt', count($stuecke) >= 3 && max($laengen) <= SEITE_ABSATZ_MAX);
pruefe('Lange Zeile: jedes Stück endet an einem Satzende', array_reduce($stuecke, fn($ok, $z) => $ok && str_ends_with($z, 'weiter.'), true));
pruefe('Lange Zeile: kein Wort verloren', str_replace(["\n\n", ' '], '', implode('', $stuecke)) === str_replace(' ', '', trim($lang)));
$t = html_zu_text('<article><p>' . str_repeat('Kurz. ', 100) . '</p></article>');
pruefe('Zeile unter 1500 Zeichen bleibt ganz', !str_contains(trim(substr($t, strpos($t, 'Kurz'))), "\n\n"));
$t = html_zu_text('<article><blockquote>' . $lang . '</blockquote></article>');
pruefe('Langes Zitat: jedes Stück behält „> “', substr_count($t, "\n\n> ") >= 2 && !preg_match('/\n\nDies/', $t));
$t = html_zu_text('<article><p>' . str_repeat('x', 3000) . '</p></article>');
pruefe('Ohne Satzende: nicht geteilt, nichts verloren', mb_strlen($t) >= 3000 && !str_contains($t, "x\n\nx"));
pruefe('seite_umbrechen: Satz länger als das Maximum bleibt ganz', seite_umbrechen(str_repeat('a', 2000) . '. Ende.', 1500) === [str_repeat('a', 2000) . '.', 'Ende.']);

// Verbotene Adressen, ohne dass das Netz gefragt wird
foreach (['file:///etc/passwd', 'ftp://example.org/x', 'gopher://example.org/', 'http://127.0.0.1/', 'http://127.0.0.1:8080/x',
    'http://[::1]/', 'http://10.1.2.3/', 'http://192.168.0.1/', 'http://169.254.169.254/latest/meta-data/', 'http://100.64.0.1/',
    'http://user:pw@example.org/', 'javascript:alert(1)', ''] as $url) {
    $r = seite_holen($url);
    pruefe("seite_holen lehnt ab: $url", $r['ok'] === false && $r['text'] === '' && $r['grund'] !== '');
}

echo $fehler ? "$fehler Fehler\n" : "Alle Tests bestanden\n";
exit($fehler ? 1 : 0);
