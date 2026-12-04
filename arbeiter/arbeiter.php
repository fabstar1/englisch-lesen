<?php
declare(strict_types=1);

/* Arbeiter von Englisch lesen: arbeitet die Warteschlange ab. Läuft auf dem GEX44 alle 2 Minuten über den
   systemd-Timer englisch-lesen-arbeiter als Benutzer stilno.

   Aufruf:
     php arbeiter.php               Einträge abarbeiten
     php arbeiter.php --grenze <n>  Texte pro Tag festlegen (0 pausiert)
     php arbeiter.php --status      Zähler, Grenze und Warteschlange zeigen

   Umgebung:
     EL_API      Pfad zu api.php (Standard: ../docs/api.php)
     EL_DATEN    Datenordner (Standard aus api.php)
     CLAUDE_BIN  Pfad zu claude (Standard: claude aus PATH) */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
date_default_timezone_set('Europe/Berlin');
$api = getenv('EL_API') ?: __DIR__ . '/../docs/api.php';
require $api;
require __DIR__ . '/pruefung.php';
require __DIR__ . '/logik.php';

function protokoll(string $text): void
{
    echo date('Y-m-d H:i:s') . ' ' . $text . "\n";
}

$heute = date('Y-m-d');
if (($argv[1] ?? '') === '--grenze') {
    if (!preg_match('/^\d+$/', $argv[2] ?? '')) {
        fwrite(STDERR, "Aufruf: php arbeiter.php --grenze <anzahl>\n");
        exit(2);
    }
    $z = zustand_lesen($heute);
    $z['grenze'] = (int) $argv[2];
    zustand_schreiben($z);
    protokoll("Grenze jetzt {$z['grenze']} Texte pro Tag");
    exit(0);
}
if (($argv[1] ?? '') === '--status') {
    $z = zustand_lesen($heute);
    echo "Heute {$z['anzahl']} von {$z['grenze']} Texten\n";
    foreach (queue_liste() as $e) {
        echo "{$e['file']}  " . ($e['status'] ?? 'offen') . (isset($e['grund']) ? "  {$e['grund']}" : '') . "\n";
    }
    exit(0);
}

// Nur ein Lauf gleichzeitig
if (!is_dir(daten())) {
    mkdir(daten(), 0700, true);
}
$sperre = fopen(daten() . '/arbeiter.lock', 'c');
if (!flock($sperre, LOCK_EX | LOCK_NB)) {
    exit(0);
}
$grund = json_lesen(dirname($api) . '/base-words.json');
if (!is_array($grund)) {
    protokoll('base-words.json fehlt neben api.php');
    exit(1);
}
arbeiten('claude_ausfuehren', 'time', $grund, 'protokoll');
