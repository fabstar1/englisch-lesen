<?php
declare(strict_types=1);

/* Arbeiter von Englisch lesen: arbeitet die Warteschlange ab. Läuft auf dem GEX44 alle 2 Minuten über den
   systemd-Timer englisch-lesen-arbeiter als Benutzer stilno.

   Aufruf:
     php arbeiter.php               Einträge abarbeiten
     php arbeiter.php --grenze <n>  Texte pro Tag festlegen (0 pausiert)
     php arbeiter.php --status      Zähler, Grenze, Pause und Warteschlange zeigen
     php arbeiter.php --weiter      Pause aufheben (nach erneuerter Anmeldung)
     php arbeiter.php --probe       Sandbox prüfen: echter Claude-Lauf mit Schreib- und Lesetests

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
require __DIR__ . '/seite.php';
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
if (($argv[1] ?? '') === '--weiter') {
    $z = zustand_lesen($heute);
    $z['pause_bis'] = 0;
    zustand_schreiben($z);
    echo "Pause aufgehoben\n";
    exit(0);
}
if (($argv[1] ?? '') === '--status') {
    $z = zustand_lesen($heute);
    echo "Heute {$z['anzahl']} von {$z['grenze']} Texten\n";
    if ($z['pause_bis'] > time()) {
        echo 'Pause bis ' . date('H:i', $z['pause_bis']) . "\n";
    }
    $sperrdatei = daten() . '/arbeiter.lock';
    if (is_file($sperrdatei) && ($probe = fopen($sperrdatei, 'ce')) !== false) {
        if (flock($probe, LOCK_EX | LOCK_NB)) {
            flock($probe, LOCK_UN);
        } else {
            echo "Ein Lauf ist gerade aktiv\n";
        }
        fclose($probe);
    }
    foreach (queue_liste() as $e) {
        echo "{$e['file']}  " . ($e['status'] ?? 'offen') . (isset($e['grund']) ? "  {$e['grund']}" : '')
            . ((int) ($e['nicht_vor'] ?? 0) > time() ? '  wartet bis ' . date('H:i', (int) $e['nicht_vor']) : '') . "\n";
    }
    exit(0);
}
if (($argv[1] ?? '') === '--probe') {
    // Wie ein Lauf im Betrieb (gleiche Umgebung, gleiche Befehlszeile), ohne Sperre und ohne Warteschlange
    try {
        anweisungen();
    } catch (RuntimeException $t) {
        protokoll($t->getMessage());
        exit(1);
    }
    $probe = claude_probe(fn(array $befehl, string $ordner): array => claude_ausfuehren($befehl, $ordner, 300));
    echo implode("\n", $probe['zeilen']) . "\n";
    exit($probe['ok'] ? 0 : 1);
}
if (count($argv) > 1) {
    fwrite(STDERR, "Unbekannter Aufruf. Möglich: (ohne Argument) | --grenze <anzahl> | --status | --weiter | --probe\n");
    exit(2);
}

// Nur ein Lauf gleichzeitig
if (!is_dir(daten())) {
    mkdir(daten(), 0700, true);
}
$sperre = fopen(daten() . '/arbeiter.lock', 'ce');
if ($sperre === false) {
    protokoll('arbeiter.lock lässt sich nicht öffnen');
    exit(1);
}
if (!flock($sperre, LOCK_EX | LOCK_NB)) {
    exit(0);
}
// Die Anweisungen für Claude einmal lesen: ein Deploy während des Laufs darf sie nicht unter den Läufen wegnehmen
try {
    anweisungen();
} catch (RuntimeException $t) {
    protokoll($t->getMessage());
    exit(1);
}
// Grundlisten je Sprache: englische Wörter (base-words.json), deutsche Wörter (base-words-de.json)
$grundlisten = [];
foreach (['en' => 'base-words.json', 'de' => 'base-words-de.json'] as $lang => $datei) {
    $grundlisten[$lang] = json_lesen(dirname($api) . "/$datei");
    if (!is_array($grundlisten[$lang])) {
        protokoll("$datei fehlt neben api.php");
        exit(1);
    }
}
arbeiten('claude_ausfuehren', 'time', $grundlisten, 'protokoll', 'seite_holen');
