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
//   php8.5 api.php import-token    gibt den Schlüssel für die Lernplattform Schule aus (legt ihn beim ersten Mal an)
//
// Lesetexte der Lernplattform Schule (Projekt Schule) kommen über den internen Port 8080 des Servers, also ohne
// PIN-Tür; dafür braucht jede Anfrage den Kopf X-Import-Token (Datei import-token im Datenordner):
//   GET ?a=import-list | POST ?a=import {id, child, wordCount, addedAt (JJJJ-MM-TT), text} | POST ?a=import-delete {id}
// Solche Texte tragen "child" (Name des Kindes). Nur sie lassen sich so ändern oder löschen, und nur so:
// In der Bibliothek gibt es für sie kein Löschen, ausgeblendet werden sie im Elternbereich von Schule.
//
// EL_DATEN überschreibt den Datenordner (für Tests).

declare(strict_types=1);

const DATEN_STANDARD = '/home/stilno/daten/englisch-lesen';
const ID_RE = '/^\d{4}-\d{2}-\d{2}-[a-z0-9-]{1,44}$/';
const DATEI_RE = '/^\d{8}T\d{6}-[0-9a-f]{4}\.json$/';
const NIVEAUS = ['A2', 'B1', 'B2', 'C1'];
const MAX_ANFRAGE = 2_000_000;
const ARBEIT_HAENGT = 3 * 3600; // ein Eintrag „in Arbeit“, der älter ist, gilt wieder als offen
const IMPORT_NIVEAUS = ['A1', 'A2', 'B1', 'B2', 'C1'];
const IMPORT_ABSATZTYPEN = ['p', 'h2', 'quote'];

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

/** Index-Eintrag eines Textes oder null. */
function index_eintrag(string $id): ?array
{
    foreach (index_lesen()['texts'] as $t) {
        if (($t['id'] ?? '') === $id) {
            return $t;
        }
    }
    return null;
}

/** Löschen aus der Bibliothek: Texte der Lernplattform Schule nicht, die verwaltet ihr Elternbereich. */
function text_loeschen_web(mixed $id): void
{
    $eintrag = index_eintrag(id_pruefen($id));
    if ($eintrag !== null && ($eintrag['child'] ?? '') !== '') {
        throw new ApiFehler('Diesen Text verwaltet die Lernplattform Schule: dort im Elternbereich ausblenden.');
    }
    text_loeschen($id);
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
    if (($roh['lang'] ?? null) === 'de' && ($roh['translate'] ?? false) === true) {
        throw new ApiFehler('Deutsch lesen und ins Englische übertragen geht nicht zugleich.');
    }
    if (($roh['lang'] ?? null) === 'de') {
        $eintrag['lang'] = 'de';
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

/** Pfad eines Eintrags; prüft den Dateinamen. */
function queue_pfad(mixed $datei): string
{
    if (!is_string($datei) || !preg_match(DATEI_RE, $datei)) {
        throw new ApiFehler('Ungültiger Eintrag.');
    }
    return daten() . '/queue/' . $datei;
}

/** Löscht einen Eintrag. Unter der Sperre, damit der Arbeiter ihn nicht gleichzeitig neu schreibt. */
function queue_loeschen(mixed $datei): void
{
    $pfad = queue_pfad($datei);
    gesperrt(fn() => @unlink($pfad));
}

/** Ein Eintrag mit Dateinamen oder null. */
function queue_eintrag(mixed $datei): ?array
{
    $pfad = queue_pfad($datei);
    $e = json_lesen($pfad);
    return is_array($e) ? ['file' => basename($pfad)] + $e : null;
}

/** Ändert Felder eines Eintrags, null entfernt ein Feld. Fehlt der Eintrag, bleibt er weg (Rückgabe false). */
function queue_status_setzen(mixed $datei, array $felder): bool
{
    $pfad = queue_pfad($datei);
    return gesperrt(function () use ($pfad, $felder) {
        $e = json_lesen($pfad);
        if (!is_array($e)) {
            return false;
        }
        foreach ($felder as $k => $v) {
            if ($v === null) {
                unset($e[$k]);
            } else {
                $e[$k] = $v;
            }
        }
        json_schreiben($pfad, $e);
        return true;
    });
}

/** Der älteste Eintrag, den der Arbeiter jetzt nehmen darf, oder null. */
function queue_naechster(int $jetzt): ?array
{
    foreach (array_reverse(queue_liste()) as $e) {
        $status = $e['status'] ?? '';
        if ($status === 'fehler') {
            continue;
        }
        if ($status === 'arbeit' && $jetzt - (int) ($e['seit'] ?? 0) < ARBEIT_HAENGT) {
            continue;
        }
        if ((int) ($e['nicht_vor'] ?? 0) > $jetzt) {
            continue;
        }
        return $e;
    }
    return null;
}

// ---------------------------------------------------------------- Lesetexte der Lernplattform Schule

function import_token_datei(): string
{
    return daten() . '/import-token';
}

/** Den Schlüssel lesen, beim ersten Mal anlegen. */
function import_token(): string
{
    $token = trim((string) @file_get_contents(import_token_datei()));
    if (strlen($token) < 32) {
        if (!is_dir(daten())) {
            mkdir(daten(), 0700, true);
        }
        $token = bin2hex(random_bytes(32));
        file_put_contents(import_token_datei(), $token . "\n");
        chmod(import_token_datei(), 0600);
    }
    return $token;
}

/** Ohne angelegten Schlüssel ist der Import zu. */
function import_erlaubt(mixed $kopf): bool
{
    $token = trim((string) @file_get_contents(import_token_datei()));
    return strlen($token) >= 32 && is_string($kopf) && hash_equals($token, $kopf);
}

/** Einzeiliger Text ohne spitze Klammern und Steuerzeichen, höchstens $max Zeichen. */
function import_zeile(mixed $s, int $max, string $feld, bool $leerErlaubt = false): string
{
    if (!is_string($s) || mb_strlen($s) > $max || (!$leerErlaubt && trim($s) === '')
        || preg_match('/[<>\x00-\x1F\x7F]/', $s)) {
        throw new ApiFehler("Feld $feld ungültig.");
    }
    return $s;
}

/** Baut aus einer Anfrage der Lernplattform Schule Text und Index-Eintrag; prüft dabei jedes Feld. */
function import_bauen(mixed $roh): array
{
    if (!is_array($roh) || !is_array($roh['text'] ?? null)) {
        throw new ApiFehler('Erwartet {id, child, wordCount, addedAt, text}.');
    }
    $q = $roh['text'];
    $id = id_pruefen($roh['id'] ?? null);
    $child = import_zeile($roh['child'] ?? null, 40, 'child');
    $woerter = $roh['wordCount'] ?? null;
    if (!is_int($woerter) || $woerter < 0 || $woerter > 100_000) {
        throw new ApiFehler('Feld wordCount ungültig.');
    }
    $addedAt = $roh['addedAt'] ?? null;
    if (!is_string($addedAt) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $addedAt)) {
        throw new ApiFehler('Feld addedAt ungültig.');
    }
    if (!in_array($q['level'] ?? null, IMPORT_NIVEAUS, true)) {
        throw new ApiFehler('Feld level ungültig.');
    }
    $absaetze = $q['paragraphs'] ?? null;
    if (!is_array($absaetze) || !array_is_list($absaetze) || $absaetze === [] || count($absaetze) > 200) {
        throw new ApiFehler('Feld paragraphs ungültig.');
    }
    $absaetze = array_map(function ($p) {
        if (!is_array($p) || !in_array($p['type'] ?? null, IMPORT_ABSATZTYPEN, true)) {
            throw new ApiFehler('Absatz ungültig.');
        }
        return ['type' => $p['type'], 'text' => import_zeile($p['text'] ?? null, 5000, 'paragraphs')];
    }, $absaetze);
    $glosses = $q['glosses'] ?? null;
    if (!is_array($glosses) || ($glosses !== [] && array_is_list($glosses))) {
        throw new ApiFehler('Feld glosses ungültig.');
    }
    $sauber = [];
    foreach ($glosses as $schluessel => $g) {
        if (!is_array($g)) {
            throw new ApiFehler('Übersetzung ungültig.');
        }
        $sauber[import_zeile((string) $schluessel, 100, 'glosses')] = [
            'de' => import_zeile($g['de'] ?? null, 300, 'de'),
            'base' => import_zeile($g['base'] ?? '', 100, 'base', true),
            'pos' => import_zeile($g['pos'] ?? '', 40, 'pos', true),
            'note' => import_zeile($g['note'] ?? '', 300, 'note', true),
        ];
    }
    $hervorheben = $q['hervorheben'] ?? [];
    if (!is_array($hervorheben) || !array_is_list($hervorheben)) {
        throw new ApiFehler('Feld hervorheben ungültig.');
    }
    $hervorheben = array_values(array_filter($hervorheben, fn($w) => is_string($w) && isset($sauber[$w])));
    $titel = import_zeile($q['title'] ?? null, 300, 'title');
    $summary = import_zeile($q['summary'] ?? '', 500, 'summary', true);
    $text = [
        'id' => $id, 'title' => $titel, 'author' => '', 'source' => '', 'addedAt' => $addedAt,
        'level' => $q['level'], 'summary' => $summary, 'child' => $child,
        'paragraphs' => $absaetze, 'glosses' => (object) $sauber, 'hervorheben' => $hervorheben,
    ];
    $eintrag = [
        'id' => $id, 'title' => $titel, 'author' => '', 'source' => '', 'addedAt' => $addedAt,
        'level' => $q['level'], 'summary' => $summary, 'wordCount' => $woerter, 'translatedFrom' => '', 'child' => $child,
    ];
    return [$text, $eintrag];
}

/** Legt einen Text der Lernplattform Schule an oder ersetzt ihn. Einen eigenen Text der Bibliothek ersetzt er nie. */
function import_speichern(mixed $roh): string
{
    [$text, $eintrag] = import_bauen($roh);
    $vorhanden = index_eintrag($text['id']);
    if ($vorhanden !== null && ($vorhanden['child'] ?? '') === '') {
        throw new ApiFehler('Die Id gehört einem Text der Bibliothek.');
    }
    text_speichern($text, $eintrag);
    return $text['id'];
}

/** Löscht einen Text der Lernplattform Schule; einen fehlenden still, einen eigenen Text der Bibliothek nie. */
function import_loeschen(mixed $id): void
{
    $eintrag = index_eintrag(id_pruefen($id));
    if ($eintrag === null) {
        @unlink(text_datei($id));
        return;
    }
    if (($eintrag['child'] ?? '') === '') {
        throw new ApiFehler('Die Id gehört einem Text der Bibliothek.');
    }
    text_loeschen($id);
}

/** Ids aller Texte der Lernplattform Schule. */
function import_liste(): array
{
    $ids = [];
    foreach (index_lesen()['texts'] as $t) {
        if (($t['child'] ?? '') !== '') {
            $ids[] = $t['id'];
        }
    }
    sort($ids);
    return $ids;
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
        if (str_starts_with((string) $aktion, 'import') && !import_erlaubt($_SERVER['HTTP_X_IMPORT_TOKEN'] ?? null)) {
            antwort(['fehler' => 'Kein Zugang.'], 403);
        }
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            if ($aktion === 'import-list') {
                antwort(import_liste());
            }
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
                text_loeschen_web($daten['id'] ?? null);
                antwort(['ok' => true]);
            }
            if ($aktion === 'import') {
                antwort(['id' => import_speichern($daten)]);
            }
            if ($aktion === 'import-delete') {
                import_loeschen($daten['id'] ?? null);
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
            case 'queue-add':
                echo queue_hinzufuegen(json_decode((string) stream_get_contents(STDIN), true)), "\n";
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
            case 'import-token':
                echo import_token(), "\n";
                return 0;
            default:
                fwrite(STDERR, "Aufruf: api.php queue-list | queue-add | queue-clear <datei>…|--all | text-put | text-list | text-get <id> | text-delete <id> | import-token\n");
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
