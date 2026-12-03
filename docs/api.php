<?php
// Server-Schnittstelle von Englisch-Lesen (www.stilno.de/englisch-lesen/api.php).
// Bis hierher kommen nur Geräte, die an der PIN-Tür von stilno.de angemeldet sind.
//
// Daten (außerhalb des Webspaces, ein Deploy berührt sie nie):
//   texts/<id>.json   fertige Texte
//   index.json        Bibliothek: Kurzangaben zu allen Texten
//   queue/<datei>     Einträge vom Handy, die /add-text noch übersetzen muss
//
// Aus dem Browser:
//   GET  ?a=index | ?a=text&id=… | ?a=queue
//   POST ?a=add | ?a=queue-delete {file} | ?a=text-delete {id}   (Content-Type: application/json)
//
// Von Claude Code über SSH (tools/server.mjs), als Site-User stilno:
//   php8.5 api.php queue-list | queue-clear <datei>… | text-put < {text, entry} | text-list | text-get <id> | text-delete <id>
//
// EL_DATEN überschreibt den Datenordner (für Tests).

declare(strict_types=1);

const DATEN_STANDARD = '/home/stilno/daten/englisch-lesen';
const ID_RE = '/^\d{4}-\d{2}-\d{2}-[a-z0-9-]{1,44}$/';
const DATEI_RE = '/^\d{8}T\d{6}-[0-9a-f]{4}\.json$/';
const NIVEAUS = ['A2', 'B1', 'B2', 'C1'];
const MAX_ANFRAGE = 2_000_000;

final class ApiFehler extends RuntimeException {}

function daten(): string
{
    return rtrim(getenv('EL_DATEN') ?: DATEN_STANDARD, '/');
}

// ---------------------------------------------------------------- Dateien

function json_lesen(string $datei): mixed
{
    $inhalt = @file_get_contents($datei);
    return $inhalt === false ? null : json_decode($inhalt, true);
}

/** Schreibt atomar: erst eine temporäre Datei, dann umbenennen. */
function json_schreiben(string $datei, mixed $wert): void
{
    $ordner = dirname($datei);
    if (!is_dir($ordner)) {
        mkdir($ordner, 0700, true);
    }
    $tmp = $datei . '.' . bin2hex(random_bytes(4)) . '.tmp';
    file_put_contents($tmp, json_encode($wert, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    rename($tmp, $datei);
}

/** Führt $arbeit unter einer Sperre aus, damit sich Änderungen am Index nicht überholen. */
function gesperrt(callable $arbeit): mixed
{
    if (!is_dir(daten())) {
        mkdir(daten(), 0700, true);
    }
    $f = fopen(daten() . '/.sperre', 'c');
    flock($f, LOCK_EX);
    try {
        return $arbeit();
    } finally {
        flock($f, LOCK_UN);
        fclose($f);
    }
}

// ---------------------------------------------------------------- Texte

function index_lesen(): array
{
    $index = json_lesen(daten() . '/index.json');
    return is_array($index) ? $index : ['v' => 1, 'texts' => []];
}

function id_pruefen(mixed $id): string
{
    if (!is_string($id) || !preg_match(ID_RE, $id)) {
        throw new ApiFehler('Ungültige Text-Id.');
    }
    return $id;
}

function text_datei(mixed $id): string
{
    return daten() . '/texts/' . id_pruefen($id) . '.json';
}

/** Legt einen Text an oder ersetzt ihn und trägt ihn in den Index ein. */
function text_speichern(array $text, array $eintrag): void
{
    $id = id_pruefen($text['id'] ?? null);
    if (($eintrag['id'] ?? null) !== $id) {
        throw new ApiFehler('Index-Eintrag passt nicht zum Text.');
    }
    gesperrt(function () use ($id, $text, $eintrag) {
        json_schreiben(text_datei($id), $text);
        $index = index_lesen();
        $texte = array_values(array_filter($index['texts'], fn($t) => ($t['id'] ?? '') !== $id));
        $texte[] = $eintrag;
        usort($texte, fn($a, $b) => [$b['addedAt'] ?? '', $a['title'] ?? ''] <=> [$a['addedAt'] ?? '', $b['title'] ?? '']);
        json_schreiben(daten() . '/index.json', ['v' => 1, 'generatedAt' => gmdate('c'), 'texts' => $texte]);
    });
}

function text_loeschen(mixed $id): void
{
    $id = id_pruefen($id);
    gesperrt(function () use ($id) {
        @unlink(text_datei($id));
        $index = index_lesen();
        $index['texts'] = array_values(array_filter($index['texts'], fn($t) => ($t['id'] ?? '') !== $id));
        $index['generatedAt'] = gmdate('c');
        json_schreiben(daten() . '/index.json', $index);
    });
}

function text_ids(): array
{
    $ids = [];
    foreach (glob(daten() . '/texts/*.json') ?: [] as $f) {
        $ids[] = basename($f, '.json');
    }
    sort($ids);
    return $ids;
}

// ---------------------------------------------------------------- Warteschlange

/** Prüft einen Eintrag vom Handy und baut daraus einen sauberen. Liefert den Dateinamen. */
function queue_hinzufuegen(mixed $roh): string
{
    if (!is_array($roh)) {
        throw new ApiFehler('Leere Anfrage.');
    }
    $kind = $roh['kind'] ?? '';
    $eintrag = ['v' => 1, 'kind' => $kind, 'addedAt' => gmdate('Y-m-d\TH:i:s\Z')];
    if ($kind === 'url') {
        $url = trim((string) ($roh['url'] ?? ''));
        if (strlen($url) > 2000 || !preg_match('#^https?://\S+$#', $url)) {
            throw new ApiFehler('Das sieht nicht nach einer Adresse aus.');
        }
        $eintrag['url'] = $url;
    } elseif ($kind === 'text') {
        $body = trim((string) ($roh['body'] ?? ''));
        if (mb_strlen($body) < 40) {
            throw new ApiFehler('Der Text ist sehr kurz. Bitte mehr einfügen.');
        }
        $eintrag['title'] = mb_substr(trim((string) ($roh['title'] ?? '')), 0, 300);
        $eintrag['body'] = $body;
    } else {
        throw new ApiFehler('Unbekannte Art von Eintrag.');
    }
    if (($roh['translate'] ?? false) === true) {
        $eintrag['translate'] = true;
        $eintrag['sourceLang'] = 'Deutschen';
        $eintrag['targetLevel'] = in_array($roh['targetLevel'] ?? '', NIVEAUS, true) ? $roh['targetLevel'] : 'B2';
    }
    $name = gmdate('Ymd\THis') . '-' . bin2hex(random_bytes(2)) . '.json';
    json_schreiben(daten() . '/queue/' . $name, $eintrag);
    return $name;
}

/** Alle Einträge, neueste zuerst, je mit Dateinamen. */
function queue_liste(): array
{
    $liste = [];
    foreach (glob(daten() . '/queue/*.json') ?: [] as $f) {
        $eintrag = json_lesen($f);
        if (is_array($eintrag) && preg_match(DATEI_RE, basename($f))) {
            $liste[] = ['file' => basename($f)] + $eintrag;
        }
    }
    usort($liste, fn($a, $b) => strcmp($b['file'], $a['file']));
    return $liste;
}

function queue_loeschen(mixed $datei): void
{
    if (!is_string($datei) || !preg_match(DATEI_RE, $datei)) {
        throw new ApiFehler('Ungültiger Eintrag.');
    }
    @unlink(daten() . '/queue/' . $datei);
}

// ---------------------------------------------------------------- Web

function antwort(mixed $wert, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($wert, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function web(): never
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $aktion = $_GET['a'] ?? '';
    try {
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            if ($aktion === 'index') {
                antwort(index_lesen());
            }
            if ($aktion === 'text') {
                $text = json_lesen(text_datei($_GET['id'] ?? null));
                $text === null ? antwort(['fehler' => 'Text nicht gefunden.'], 404) : antwort($text);
            }
            if ($aktion === 'queue') {
                antwort(queue_liste());
            }
        } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
            // Nur JSON: ein fremdes Formular kann das nicht ohne Vorabanfrage schicken.
            if (!str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
                antwort(['fehler' => 'Erwartet JSON.'], 415);
            }
            $roh = file_get_contents('php://input', false, null, 0, MAX_ANFRAGE + 1);
            if (strlen((string) $roh) > MAX_ANFRAGE) {
                antwort(['fehler' => 'Der Eintrag ist zu groß.'], 413);
            }
            $daten = json_decode((string) $roh, true);
            if ($aktion === 'add') {
                antwort(['file' => queue_hinzufuegen($daten)]);
            }
            if ($aktion === 'queue-delete') {
                queue_loeschen($daten['file'] ?? null);
                antwort(['ok' => true]);
            }
            if ($aktion === 'text-delete') {
                text_loeschen($daten['id'] ?? null);
                antwort(['ok' => true]);
            }
        }
        antwort(['fehler' => 'Unbekannte Aktion.'], 404);
    } catch (ApiFehler $e) {
        antwort(['fehler' => $e->getMessage()], 400);
    }
}

// ---------------------------------------------------------------- Kommandozeile

function cli(array $args): int
{
    $befehl = array_shift($args) ?? '';
    try {
        switch ($befehl) {
            case 'queue-list':
                echo json_encode(array_reverse(queue_liste()), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
                return 0;
            case 'queue-clear':
                $namen = $args === ['--all'] ? array_column(queue_liste(), 'file') : $args;
                foreach ($namen as $name) {
                    queue_loeschen($name);
                    echo "entfernt: $name\n";
                }
                return 0;
            case 'text-put':
                $eingabe = json_decode((string) stream_get_contents(STDIN), true);
                if (!is_array($eingabe['text'] ?? null) || !is_array($eingabe['entry'] ?? null)) {
                    throw new ApiFehler('Erwartet {"text": …, "entry": …} auf der Standardeingabe.');
                }
                text_speichern($eingabe['text'], $eingabe['entry']);
                echo "gespeichert: {$eingabe['text']['id']}\n";
                return 0;
            case 'text-list':
                echo implode("\n", text_ids()), "\n";
                return 0;
            case 'text-get':
                $text = json_lesen(text_datei($args[0] ?? null));
                if ($text === null) {
                    throw new ApiFehler('Text nicht gefunden.');
                }
                echo json_encode($text, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
                return 0;
            case 'text-delete':
                text_loeschen($args[0] ?? null);
                echo "gelöscht: {$args[0]}\n";
                return 0;
            default:
                fwrite(STDERR, "Aufruf: api.php queue-list | queue-clear <datei>…|--all | text-put | text-list | text-get <id> | text-delete <id>\n");
                return 2;
        }
    } catch (ApiFehler $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        return 1;
    }
}

// Nur ausführen, wenn direkt aufgerufen (nicht beim Einbinden in den Tests).
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (PHP_SAPI === 'cli') {
        exit(cli(array_slice($argv, 1)));
    }
    web();
}
