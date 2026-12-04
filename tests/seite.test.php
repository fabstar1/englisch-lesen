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

// Verbotene Adressen, ohne dass das Netz gefragt wird
foreach (['file:///etc/passwd', 'ftp://example.org/x', 'gopher://example.org/', 'http://127.0.0.1/', 'http://127.0.0.1:8080/x',
    'http://[::1]/', 'http://10.1.2.3/', 'http://192.168.0.1/', 'http://169.254.169.254/latest/meta-data/', 'http://100.64.0.1/',
    'http://user:pw@example.org/', 'javascript:alert(1)', ''] as $url) {
    $r = seite_holen($url);
    pruefe("seite_holen lehnt ab: $url", $r['ok'] === false && $r['text'] === '' && $r['grund'] !== '');
}

echo $fehler ? "$fehler Fehler\n" : "Alle Tests bestanden\n";
exit($fehler ? 1 : 0);
