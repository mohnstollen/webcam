<?php
/*
 * Kern der Webcam-Anwendung – gemeinsam genutzt von
 *   index.php        Slideshow fürs Tablet
 *   admin.php        Verwaltung im Browser
 *   webcam-cli.php   Download per Cron, Import/Export, Test auf der Kommandozeile
 *
 * Webcams, Status und Favoriten liegen in einer SQLite-Datenbank (DATEN_VERZ/webcams.sqlite).
 * Einstellungen lassen sich in inc/konfig.local.php überschreiben, z. B.:
 *   <?php define('ANZEIGE_SEKUNDEN', 30); define('MAX_ALTER_MIN', 720);
 */
declare(strict_types=1);

if (is_file(__DIR__ . '/konfig.local.php')) {
    require __DIR__ . '/konfig.local.php';
}
foreach ([
    'DATEN_VERZ'       => '/var/lib/webcam',              // Datenbank, Log – außerhalb des Webverzeichnisses
    'BILD_VERZ'        => dirname(__DIR__) . '/bilder',  // aktuelle Bilder für die Slideshow
    'BILD_URL'         => 'bilder',
    'ANZEIGE_SEKUNDEN' => 20,                             // Anzeigedauer pro Bild
    'WIEDERHOLUNG_MIN' => 60,                             // gezeigtes Bild frühestens nach so vielen Minuten wieder
                                                          // (höchstens ein Drittel Durchlauf, siehe index.php)
    'PARALLEL'         => 8,                              // gleichzeitige Downloads
    'TIMEOUT'          => 20,                             // Sekunden pro Download
    'MIN_BYTES'        => 2000,                           // kleinere Dateien gelten als defekt
    'MAX_ALTER_MIN'    => 1440,                           // ältere Aufnahmen gelten als veraltet (24 h)
    'DEFEKT_TAGE'      => 2,                              // so lange ohne neues Bild = Problemfall
    'AUS_PRUEFEN_TAGE' => 7,                              // ausgeschaltete Webcams so oft testen (0 = nie)
    'SICHERUNG_TAGE'   => 7,                              // automatische Sicherung so oft (0 = nie)
    'SICHERUNG_ANZAHL' => 8,                              // so viele Sicherungen aufbewahren
    // Benachrichtigung "Download läuft nicht": nur zwischen diesen Uhrzeiten prüfen
    // (passend zum Cron-Zeitplan) und melden, wenn so lange kein Lauf war
    'UEBERWACHUNG_VON' => 8,
    'UEBERWACHUNG_BIS' => 21,
    'MAX_LUECKE_MIN'   => 120,
    // Aktueller Firefox (ESR). Manche Server liefern ohne Browser-Kennung nichts aus.
    'USER_AGENT'       => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0',
] as $schluessel => $wert) {
    if (!defined($schluessel)) {
        define($schluessel, $wert);
    }
}
if (!defined('SICHERUNG_VERZ')) {
    define('SICHERUNG_VERZ', DATEN_VERZ . '/sicherungen');   // besser: USB-Stick oder Netzlaufwerk
}
const PRUEF_VERZ = '_pruefung';   // Unterordner von BILD_VERZ: Testbilder ausgeschalteter Webcams
const DARSTELLUNGEN = ['' => 'Wie am Tablet eingestellt', 'ganz' => 'Immer ganzes Bild (nie beschneiden)',
                       'fuellen' => 'Immer bildschirmfüllend'];

const BILD_TYPEN  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
const NAME_MUSTER = '/^[a-z0-9][a-z0-9_-]*$/';

// =============================================================================
// Datenbank
// =============================================================================

function db(): PDO
{
    static $db = null;
    if ($db !== null) {
        return $db;
    }
    if (!is_dir(DATEN_VERZ) && !@mkdir(DATEN_VERZ, 0775, true)) {
        throw new RuntimeException('Datenverzeichnis fehlt: ' . DATEN_VERZ);
    }
    if (!is_writable(DATEN_VERZ)) {
        throw new RuntimeException('Keine Schreibrechte für ' . DATEN_VERZ);
    }
    $db = new PDO('sqlite:' . DATEN_VERZ . '/webcams.sqlite', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    // WAL: Slideshow, Verwaltung und Cron-Download können gleichzeitig zugreifen
    $db->exec('PRAGMA busy_timeout = 10000');
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec('PRAGMA synchronous = NORMAL');
    $db->exec("
        CREATE TABLE IF NOT EXISTS webcams (
            id              INTEGER PRIMARY KEY,
            name            TEXT    NOT NULL UNIQUE,     -- Dateiname ohne Endung
            titel           TEXT    NOT NULL DEFAULT '',
            quelle          TEXT    NOT NULL,            -- URL, optional mit html: / mjpeg:
            gruppe          TEXT    NOT NULL DEFAULT '',
            notiz           TEXT    NOT NULL DEFAULT '',
            aktiv           INTEGER NOT NULL DEFAULT 1,
            favorit         INTEGER NOT NULL DEFAULT 0,
            erstellt        INTEGER NOT NULL,
            status          TEXT    NOT NULL DEFAULT 'NEU', -- NEU, OK, GLEICH, ALT, FEHLER
            meldung         TEXT    NOT NULL DEFAULT '',
            datei           TEXT,                        -- aktuelles Bild in BILD_VERZ
            breite          INTEGER,
            hoehe           INTEGER,
            zuletzt_versuch INTEGER,                     -- letzter Download-Versuch
            zuletzt_ok      INTEGER,                     -- letztes gültiges Bild (auch unverändert)
            zuletzt_neu     INTEGER,                     -- Aufnahmezeit des neuesten Bildes
            fehler_folge    INTEGER NOT NULL DEFAULT 0
            -- weitere Spalten: siehe neueSpalten unten
        );
        CREATE TABLE IF NOT EXISTS einstellungen (
            schluessel TEXT PRIMARY KEY,
            wert       TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS laeufe (
            id       INTEGER PRIMARY KEY,
            start    INTEGER NOT NULL,
            dauer    INTEGER NOT NULL,
            anzahl   INTEGER NOT NULL,
            ok       INTEGER NOT NULL,
            gleich   INTEGER NOT NULL,
            veraltet INTEGER NOT NULL,
            fehler   INTEGER NOT NULL
        );
    ");
    // Spalten, die nach der ersten Version dazukamen – bestehende Datenbanken werden ergänzt
    $neueSpalten = [
        'darstellung'   => "TEXT NOT NULL DEFAULT ''",  // '' = wie am Tablet, 'ganz', 'fuellen'
        'pruef_zeit'    => 'INTEGER',                    // ausgeschaltet: letzter Test
        'pruef_status'  => "TEXT NOT NULL DEFAULT ''",  // LIEFERT, GLEICH, ALT, FEHLER
        'pruef_meldung' => "TEXT NOT NULL DEFAULT ''",
        'pruef_datei'   => 'TEXT',                       // Testbild in BILD_VERZ/_pruefung
        'ausschnitt'    => "TEXT NOT NULL DEFAULT ''",  // '' = ganzes Bild, sonst "links,oben,rechts,unten" in %
    ];
    $vorhanden = array_column($db->query('PRAGMA table_info(webcams)')->fetchAll(), 'name');
    foreach ($neueSpalten as $spalte => $art) {
        if (!in_array($spalte, $vorhanden, true)) {
            $db->exec("ALTER TABLE webcams ADD COLUMN $spalte $art");
        }
    }
    return $db;
}

/** Zahlenspalten als int liefern (PDO-SQLite gibt vor PHP 8.1 Strings zurück). */
function zeile(array $r): array
{
    foreach (['id', 'aktiv', 'favorit', 'erstellt', 'breite', 'hoehe', 'zuletzt_versuch',
              'zuletzt_ok', 'zuletzt_neu', 'fehler_folge', 'pruef_zeit'] as $s) {
        if (isset($r[$s])) {
            $r[$s] = (int) $r[$s];
        }
    }
    return $r;
}

function alleWebcams(string $bedingung = '1', array $param = []): array
{
    $st = db()->prepare("SELECT * FROM webcams WHERE $bedingung ORDER BY gruppe, titel COLLATE NOCASE, name");
    $st->execute($param);
    return array_map('zeile', $st->fetchAll());
}

function webcamPerId(int $id): ?array
{
    $r = alleWebcams('id = ?', [$id]);
    return $r[0] ?? null;
}

function einstellung(string $schluessel, ?string $standard = null): ?string
{
    $st = db()->prepare('SELECT wert FROM einstellungen WHERE schluessel = ?');
    $st->execute([$schluessel]);
    $wert = $st->fetchColumn();
    return $wert === false ? $standard : (string) $wert;
}

function setzeEinstellung(string $schluessel, string $wert): void
{
    db()->prepare('INSERT OR REPLACE INTO einstellungen (schluessel, wert) VALUES (?, ?)')
        ->execute([$schluessel, $wert]);
}

function letzterLauf(): ?array
{
    $r = db()->query('SELECT * FROM laeufe ORDER BY start DESC LIMIT 1')->fetch();
    return $r ? array_map('intval', $r) : null;
}

// =============================================================================
// Webcams anlegen, ändern, löschen
// =============================================================================

/** Kleinschreibung inkl. Umlauten – ohne die oft fehlende PHP-Erweiterung mbstring */
function klein(string $text): string
{
    return strtr(strtolower($text), ['Ä' => 'ä', 'Ö' => 'ö', 'Ü' => 'ü', 'É' => 'é', 'È' => 'è', 'Á' => 'á',
        'À' => 'à', 'Å' => 'å', 'Ø' => 'ø', 'Č' => 'č', 'Š' => 'š', 'Ž' => 'ž']);
}

/** PHP-Erweiterungen, die fehlen → Debian-Paketnamen */
function fehlendeErweiterungen(): array
{
    $pakete = [];
    foreach (['pdo_sqlite' => 'php-sqlite3', 'curl' => 'php-curl', 'fileinfo' => 'php-common'] as $ext => $paket) {
        if (!extension_loaded($ext)) {
            $pakete[] = $paket;
        }
    }
    return array_unique($pakete);
}

/** "Görlitz – Obermarkt" → "goerlitz-obermarkt" */
function slug(string $text): string
{
    $text = strtr(klein($text), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
        'é' => 'e', 'è' => 'e', 'á' => 'a', 'à' => 'a', 'å' => 'a', 'ø' => 'o', 'č' => 'c', 'š' => 's', 'ž' => 'z']);
    return trim((string) preg_replace('/[^a-z0-9]+/', '-', $text), '-');
}

function quelleOhnePrefix(string $quelle): string
{
    return (string) preg_replace('/^(html|mjpeg):/', '', $quelle);
}

/** Liefert den Namen der Webcam, die diese URL schon nutzt (außer $ausser). */
function quelleVergeben(string $quelle, int $ausser = 0): ?string
{
    $url = quelleOhnePrefix($quelle);
    foreach (db()->query('SELECT id, name, quelle FROM webcams') as $r) {
        if ((int) $r['id'] !== $ausser && quelleOhnePrefix($r['quelle']) === $url) {
            return $r['name'];
        }
    }
    return null;
}

/** Formulardaten prüfen → [bereinigte Daten, Fehlermeldungen] */
function pruefeEingaben(array $e, int $id = 0): array
{
    $d = [
        'titel'  => trim((string) ($e['titel'] ?? '')),
        'name'   => strtolower(trim((string) ($e['name'] ?? ''))),
        'quelle' => trim((string) ($e['quelle'] ?? '')),
        'gruppe' => trim((string) ($e['gruppe'] ?? '')),
        'notiz'  => trim((string) ($e['notiz'] ?? '')),
        'aktiv'  => empty($e['aktiv']) ? 0 : 1,
        'darstellung' => in_array($e['darstellung'] ?? '', ['ganz', 'fuellen'], true) ? $e['darstellung'] : '',
        'ausschnitt'  => normalisiereAusschnitt((string) ($e['ausschnitt'] ?? '')),
    ];
    if ($d['name'] === '') {
        $d['name'] = slug($d['titel']);
    }
    $fehler = [];
    if ($d['titel'] === '') {
        $fehler[] = 'Bitte einen Titel angeben.';
    }
    if (!preg_match(NAME_MUSTER, $d['name'])) {
        $fehler[] = 'Der Dateiname darf nur a–z, 0–9, „-“ und „_“ enthalten.';
    } else {
        $st = db()->prepare('SELECT id FROM webcams WHERE name = ? AND id <> ?');
        $st->execute([$d['name'], $id]);
        if ($st->fetchColumn()) {
            $fehler[] = "Der Dateiname „{$d['name']}“ ist schon vergeben.";
        }
    }
    if ($d['ausschnitt'] === null) {
        $fehler[] = 'Ausschnitt: bitte vier Prozentwerte „links,oben,rechts,unten“ angeben, z. B. 35,10,70,100 – oder leer lassen.';
        $d['ausschnitt'] = trim((string) ($e['ausschnitt'] ?? ''));
    } elseif ($d['ausschnitt'] !== '' && !function_exists('imagecreatefromstring')) {
        $fehler[] = 'Für einen Ausschnitt fehlt die PHP-Erweiterung GD: sudo apt install php-gd';
    }
    if (!preg_match('#^((html|mjpeg):)?https?://\S+$#i', $d['quelle'])) {
        $fehler[] = 'Die URL muss mit http:// oder https:// beginnen und darf keine Leerzeichen enthalten.';
    } elseif (($andere = quelleVergeben($d['quelle'], $id)) !== null) {
        $fehler[] = "Diese URL ist bereits als „{$andere}“ eingetragen.";
    }
    return [$d, $fehler];
}

function legeAn(array $d): int
{
    db()->prepare('INSERT INTO webcams (name, titel, quelle, gruppe, notiz, aktiv, darstellung, ausschnitt, erstellt)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$d['name'], $d['titel'], $d['quelle'], $d['gruppe'], $d['notiz'], $d['aktiv'],
                   $d['darstellung'] ?? '', $d['ausschnitt'] ?? '', time()]);
    return (int) db()->lastInsertId();
}

function aendere(array $alt, array $d): void
{
    $datei = $alt['datei'];
    $pruefDatei = $alt['pruef_datei'];
    if ($d['name'] !== $alt['name']) {
        // Umbenennen: Bilder mitnehmen
        if ($datei !== null) {
            $neu = $d['name'] . '.' . pathinfo($datei, PATHINFO_EXTENSION);
            $datei = @rename(BILD_VERZ . "/$datei", BILD_VERZ . "/$neu") ? $neu : null;
        }
        if ($pruefDatei !== null) {
            $neu = $d['name'] . '.' . pathinfo($pruefDatei, PATHINFO_EXTENSION);
            $pruefDatei = @rename(pruefPfad($pruefDatei), pruefPfad($neu)) ? $neu : null;
        }
    }
    $quelleNeu = $d['quelle'] !== $alt['quelle'];
    db()->prepare('UPDATE webcams SET name = ?, titel = ?, quelle = ?, gruppe = ?, notiz = ?, darstellung = ?,
                   ausschnitt = ?, datei = ?, pruef_datei = ?'
                  . ($quelleNeu ? ", status = 'NEU', meldung = '', fehler_folge = 0, pruef_status = '', pruef_meldung = ''" : '')
                  . ' WHERE id = ?')
        ->execute([$d['name'], $d['titel'], $d['quelle'], $d['gruppe'], $d['notiz'], $d['darstellung'],
                   $d['ausschnitt'], $datei, $pruefDatei, $alt['id']]);
    if ((bool) $alt['aktiv'] !== (bool) $d['aktiv']) {
        setzeAktiv($alt['id'], (bool) $d['aktiv']);
    }
}

function pruefPfad(string $datei): string
{
    return BILD_VERZ . '/' . PRUEF_VERZ . '/' . $datei;
}

/**
 * Ein-/Ausschalten. Beim Ausschalten wird das letzte Bild als Vergleichsbild für die
 * wöchentliche Prüfung aufbewahrt: Liefert die Webcam später genau dieses Bild (z. B. ein
 * Störungsbild), gilt sie nicht als "wieder da".
 */
function setzeAktiv(int $id, bool $an): void
{
    $cam = webcamPerId($id);
    if (!$cam) {
        return;
    }
    if ($an) {
        if ($cam['pruef_datei'] !== null) {
            @unlink(pruefPfad($cam['pruef_datei']));
        }
        db()->prepare("UPDATE webcams SET aktiv = 1, pruef_zeit = NULL, pruef_status = '', pruef_meldung = '',
                       pruef_datei = NULL WHERE id = ?")->execute([$id]);
        return;
    }
    $pruefDatei = $cam['pruef_datei'];
    if ($cam['datei'] !== null && is_file(BILD_VERZ . '/' . $cam['datei'])) {
        @mkdir(BILD_VERZ . '/' . PRUEF_VERZ, 0775);
        if ($pruefDatei !== null) {
            @unlink(pruefPfad($pruefDatei));
        }
        $pruefDatei = @rename(BILD_VERZ . '/' . $cam['datei'], pruefPfad($cam['datei'])) ? $cam['datei'] : null;
    }
    db()->prepare("UPDATE webcams SET aktiv = 0, datei = NULL, pruef_zeit = ?, pruef_status = '', pruef_meldung = '',
                   pruef_datei = ? WHERE id = ?")->execute([time(), $pruefDatei, $id]);
}

function loesche(int $id): void
{
    $cam = webcamPerId($id);
    if ($cam && $cam['pruef_datei'] !== null) {
        @unlink(pruefPfad($cam['pruef_datei']));
    }
    entferneBild($id);
    db()->prepare('DELETE FROM webcams WHERE id = ?')->execute([$id]);
}

function entferneBild(int $id): void
{
    $cam = webcamPerId($id);
    if ($cam && $cam['datei'] !== null) {
        @unlink(BILD_VERZ . '/' . $cam['datei']);
        db()->prepare('UPDATE webcams SET datei = NULL WHERE id = ?')->execute([$id]);
    }
}

// =============================================================================
// Download
// =============================================================================

function herkunft(string $url): string
{
    $t = parse_url($url);
    return ($t['scheme'] ?? 'http') . '://' . ($t['host'] ?? '') . (isset($t['port']) ? ':' . $t['port'] : '');
}

/** {utc:%H} bzw. {lokal:%Y-%m-%d} in der URL durch Datum/Uhrzeit ersetzen */
function ersetzePlatzhalter(string $url): string
{
    return (string) preg_replace_callback('/\{(utc|lokal):([^}]+)\}/', function (array $m): string {
        $zeichen = ['Y' => 'Y', 'y' => 'y', 'm' => 'm', 'd' => 'd', 'H' => 'H', 'M' => 'i', 'S' => 's'];
        return (string) preg_replace_callback('/%([YymdHMS])/', function (array $t) use ($m, $zeichen): string {
            return $m[1] === 'utc' ? gmdate($zeichen[$t[1]]) : date($zeichen[$t[1]]);
        }, $m[2]);
    }, $url);
}

/** Quelle → [typ (bild|html|mjpeg), url] */
function zerlegeQuelle(string $quelle): array
{
    if (preg_match('/^(html|mjpeg):(.*)$/s', $quelle, $m)) {
        return [$m[1], ersetzePlatzhalter($m[2])];
    }
    return ['bild', ersetzePlatzhalter($quelle)];
}

function absoluteUrl(string $src, string $basis): string
{
    if (preg_match('#^https?://#i', $src)) {
        return $src;
    }
    $t = parse_url($basis);
    if (substr($src, 0, 2) === '//') {
        return ($t['scheme'] ?? 'http') . ':' . $src;
    }
    if (substr($src, 0, 1) === '/') {
        return herkunft($basis) . $src;
    }
    $pfad = $t['path'] ?? '/';
    return herkunft($basis) . substr($pfad, 0, (int) strrpos($pfad, '/') + 1) . $src;
}

/**
 * Das Webcam-Bild einer HTML-Seite finden. Jedes <img>, jedes Vorschaubild
 * eines <video> (poster) und das Vorschaubild für soziale Netze (og:image) wird bewertet:
 *   + "cam" in Adresse, alt- oder title-Text, + Endung .jpg,
 *   + Wörter wie download/snap/live/aktuell, − Logos, Icons, Banner, Werbung,
 *   + og:image und poster, weil sie meist das eigentliche Webcam-Bild zeigen.
 * So werden auch Bilder gefunden, die ein Skript ausliefert (z. B. src="_download.php").
 */
function findeBild(string $html, string $seite): ?string
{
    preg_match_all('/<(?:img|video|meta)\b[^>]*>/i', $html, $tags);
    $attribut = function (string $tag, string $name): string {
        return preg_match('/\s' . $name . '\s*=\s*(["\'])(.*?)\1/is', $tag, $m)
            ? html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
    };
    $wahl = null;
    $beste = 0;
    foreach ($tags[0] as $tag) {
        $bonus = 0;
        if (stripos($tag, '<meta') === 0) {
            $art = $attribut($tag, 'property') ?: $attribut($tag, 'name');
            if (!preg_match('/^(og:image(:secure_url|:url)?|twitter:image)$/i', $art)) {
                continue;
            }
            // die https-Variante (og:image:secure_url) bevorzugen
            [$src, $bonus] = [trim($attribut($tag, 'content')), stripos($art, 'secure') ? 3 : 2];
        } elseif (stripos($tag, '<video') === 0) {
            [$src, $bonus] = [trim($attribut($tag, 'poster')), 1];
        } else {
            // Lazy-Loading: echte Adresse steht oft in data-src
            $src = trim($attribut($tag, 'data-src') ?: $attribut($tag, 'src'));
        }
        if ($src === '' || stripos($src, 'data:') === 0 || preg_match('/\.(svg|gif|ico)([?#]|$)/i', $src)) {
            continue;
        }
        $text = $attribut($tag, 'alt') . ' ' . $attribut($tag, 'title');
        $punkte = $bonus;
        if (preg_match('/cam/i', $src . ' ' . $text)) {
            $punkte += 3;
        }
        if (preg_match('/\.jpe?g([?#]|$)/i', $src)) {
            $punkte += 2;
        }
        if (preg_match('/download|snap|image|bild|live|current|aktuell|latest/i', $src)) {
            $punkte += 1;
        }
        if (preg_match('/logo|icon|banner|anzeige|werbung|sprite|pixel|button|avatar|\bads?\b/i', $src . ' ' . $text)) {
            $punkte -= 5;
        }
        if ($punkte > $beste) {
            [$wahl, $beste] = [$src, $punkte];
        }
    }
    return $wahl === null ? null : absoluteUrl($wahl, $seite);
}

function neuerCurl(string $url)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => TIMEOUT,
        CURLOPT_ENCODING       => '',      // gzip & Co. annehmen und entpacken
        CURLOPT_FILETIME       => true,    // "Last-Modified" des Servers abfragen
        CURLOPT_MAXFILESIZE    => 30 * 1024 * 1024,
        CURLOPT_USERAGENT      => USER_AGENT,
        CURLOPT_REFERER        => herkunft($url) . '/',
        CURLOPT_HTTPHEADER     => [
            'Accept: image/jpeg,image/png,image/*;q=0.8,*/*;q=0.5',
            'Accept-Language: de-DE,de;q=0.9,en;q=0.6',
        ],
    ]);
    return $ch;
}

function curlFehler(int $code, int $http): string
{
    if ($code === 0) {
        return "HTTP-Fehler $http";
    }
    $texte = [6 => 'Host unbekannt', 7 => 'keine Verbindung', 28 => 'Zeitüberschreitung',
              35 => 'TLS-Fehler', 47 => 'zu viele Weiterleitungen', 52 => 'leere Antwort',
              56 => 'Verbindung abgebrochen', 60 => 'Zertifikat ungültig', 63 => 'Datei zu groß'];
    return $texte[$code] ?? "Fehler $code";
}

function griffId($handle): int
{
    return is_object($handle) ? spl_object_id($handle) : (int) $handle;
}

/**
 * Lädt alle Quellen parallel (curl_multi, ffmpeg für mjpeg:) und ruft für jede
 * fertige Quelle $fertig($schluessel, $ergebnis) auf – so liegen nie alle Bilder
 * gleichzeitig im Speicher.
 * $ergebnis: typ, url, daten | fehler, zeit_server (Last-Modified oder null), content_type
 */
function ladeAlle(array $quellen, callable $fertig): void
{
    $warteschlange = [];
    $streams = [];
    foreach ($quellen as $k => $quelle) {
        [$typ, $url] = zerlegeQuelle($quelle);
        if ($typ === 'mjpeg') {
            $streams[$k] = starteStream($url);
        } else {
            $warteschlange[] = ['k' => $k, 'typ' => $typ, 'url' => $url,
                                'stufe' => $typ === 'html' ? 'seite' : 'bild', 'versuch' => 1];
        }
    }

    $mh = curl_multi_init();
    $aktiv = [];
    $nachfuellen = function () use (&$warteschlange, &$aktiv, $mh): void {
        while (count($aktiv) < PARALLEL && $warteschlange) {
            $job = array_shift($warteschlange);
            $ch = neuerCurl($job['url']);
            curl_multi_add_handle($mh, $ch);
            $aktiv[griffId($ch)] = [$ch, $job];
        }
    };
    $nachfuellen();
    while ($aktiv) {
        curl_multi_exec($mh, $laeuft);
        if ($laeuft && curl_multi_select($mh, 1.0) === -1) {
            usleep(20000);
        }
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            [, $job] = $aktiv[griffId($ch)];
            unset($aktiv[griffId($ch)]);
            $code = (int) $info['result'];
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $typ  = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            $zeit = (int) curl_getinfo($ch, CURLINFO_FILETIME);
            $daten = $code === 0 ? (string) curl_multi_getcontent($ch) : '';
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);

            $basis = ['typ' => $job['typ'], 'url' => $job['url'], 'content_type' => $typ];
            $stream = stripos($typ, 'multipart/x-mixed-replace') !== false;
            if ($code !== 0 || $http >= 400) {
                $voruebergehend = in_array($code, [7, 28, 52, 56], true) || in_array($http, [408, 429, 500, 502, 503, 504], true);
                if ($job['versuch'] === 1 && $voruebergehend && !$stream) {
                    $job['versuch'] = 2;              // einmal wiederholen, wie curl --retry 1
                    $warteschlange[] = $job;
                } else {
                    $fertig($job['k'], $basis + ['fehler' => curlFehler($code, $http), 'stream' => $stream]);
                }
            } elseif ($job['stufe'] === 'seite') {
                $bild = findeBild($daten, $job['url']);
                if ($bild === null) {
                    $fertig($job['k'], $basis + ['fehler' => 'kein Webcam-Bild auf der Seite gefunden']);
                } else {
                    $warteschlange[] = ['stufe' => 'bild', 'url' => $bild, 'versuch' => 1] + $job;
                }
            } else {
                $fertig($job['k'], $basis + ['daten' => $daten, 'zeit_server' => $zeit > 0 ? $zeit : null]);
            }
        }
        $nachfuellen();
    }
    curl_multi_close($mh);

    foreach ($streams as $k => $s) {
        $fertig($k, beendeStream($s));
    }
}

/** Ein Einzelbild aus einem MJPEG-Stream holen – läuft parallel zu den curl-Downloads */
function starteStream(string $url): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'webcam');
    $proc = @proc_open(
        ['timeout', (string) TIMEOUT, 'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
         '-user_agent', USER_AGENT, '-f', 'mjpeg', '-i', $url,
         '-frames:v', '1', '-q:v', '2', '-f', 'image2', '-update', '1', $tmp],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    return ['proc' => $proc, 'tmp' => $tmp, 'url' => $url];
}

function beendeStream(array $s): array
{
    $code = is_resource($s['proc']) ? proc_close($s['proc']) : 127;
    $daten = (string) @file_get_contents($s['tmp']);
    @unlink($s['tmp']);
    $basis = ['typ' => 'mjpeg', 'url' => $s['url'], 'content_type' => ''];
    if ($code !== 0 || $daten === '') {
        $text = $code === 124 ? 'Zeitüberschreitung (Stream)' : ($code === 127 ? 'ffmpeg nicht installiert' : 'Stream nicht lesbar');
        return $basis + ['fehler' => $text];
    }
    return $basis + ['daten' => $daten, 'zeit_server' => null];
}

/** Aufnahmezeit aus den EXIF-Daten eines JPEGs */
function exifZeit(string $daten): ?int
{
    $roh = null;
    if (function_exists('exif_read_data')) {
        $strom = fopen('php://memory', 'w+b');
        fwrite($strom, $daten);
        rewind($strom);
        $exif = @exif_read_data($strom);
        fclose($strom);
        if (is_array($exif)) {
            $roh = $exif['DateTimeOriginal'] ?? $exif['DateTime'] ?? null;
        }
    } elseif (preg_match('/\d{4}:\d\d:\d\d \d\d:\d\d:\d\d/', substr($daten, 0, 65536), $m)) {
        $roh = $m[0];
    }
    if (!is_string($roh)) {
        return null;
    }
    $dt = DateTime::createFromFormat('Y:m:d H:i:s', trim($roh));
    return ($dt && (int) $dt->format('Y') >= 2000) ? $dt->getTimestamp() : null;
}

/**
 * Ausschnitt-Angabe prüfen: "links,oben,rechts,unten" in Prozent des Bildes.
 * Liefert '' (ganzes Bild), die bereinigte Angabe oder null, wenn sie ungültig ist.
 */
function normalisiereAusschnitt(string $text): ?string
{
    $text = trim(str_replace(['%', ';'], ['', ','], $text));
    if ($text === '') {
        return '';
    }
    $werte = preg_split('/\s*,\s*|\s+/', $text);
    if (count($werte) !== 4) {
        return null;
    }
    foreach ($werte as $i => $w) {
        $w = str_replace(',', '.', $w);
        if (!is_numeric($w) || $w < 0 || $w > 100) {
            return null;
        }
        $werte[$i] = round((float) $w, 1);
    }
    [$l, $o, $r, $u] = $werte;
    if ($r - $l < 1 || $u - $o < 1) {
        return null;
    }
    if ([$l, $o, $r, $u] == [0, 0, 100, 100]) {
        return '';
    }
    return implode(',', array_map(function ($w) { return rtrim(rtrim(number_format($w, 1, '.', ''), '0'), '.'); }, $werte));
}

/**
 * Den eingestellten Ausschnitt aus einem geprüften Bild schneiden (z. B. aus 360°-Panoramen).
 * Gleiches Ausgangsbild ergibt gleiches Ergebnis – "Bild unverändert" funktioniert also weiter.
 */
function schneideAus(array $p, string $ausschnitt): array
{
    if ($ausschnitt === '' || isset($p['fehler'])) {
        return $p;
    }
    if (!function_exists('imagecreatefromstring')) {
        return ['fehler' => 'Ausschnitt nicht möglich: PHP-Erweiterung GD fehlt (sudo apt install php-gd)'] + $p;
    }
    [$l, $o, $r, $u] = array_map('floatval', explode(',', $ausschnitt));
    $x = (int) round($p['breite'] * $l / 100);
    $y = (int) round($p['hoehe'] * $o / 100);
    $b = max(1, (int) round($p['breite'] * $r / 100) - $x);
    $h = max(1, (int) round($p['hoehe'] * $u / 100) - $y);
    $bild = @imagecreatefromstring($p['daten']);
    $teil = $bild ? imagecrop($bild, ['x' => $x, 'y' => $y, 'width' => $b, 'height' => $h]) : false;
    if (!$teil) {
        return ['fehler' => 'Ausschnitt nicht möglich (Bild nicht lesbar)'] + $p;
    }
    ob_start();
    $png = $p['endung'] === 'png';
    $png ? imagepng($teil) : imagejpeg($teil, null, 90);
    $p['daten'] = (string) ob_get_clean();
    $p['endung'] = $png ? 'png' : 'jpg';
    [$p['breite'], $p['hoehe'], $p['groesse']] = [$b, $h, strlen($p['daten'])];
    return $p;
}

/**
 * Prüft ein Download-Ergebnis: echtes Bild? Größe? Aufnahmezeit?
 * Ergänzt endung, breite, hoehe, groesse, aufnahme, aufnahme_quelle (server|exif|keine)
 * bzw. fehler und ggf. vorschlag (html:/mjpeg:-Quelle).
 */
function pruefeBild(array $e, int $start): array
{
    if (!empty($e['stream']) && $e['typ'] === 'bild') {
        $e['vorschlag'] = 'mjpeg:' . $e['url'];
    }
    if (isset($e['fehler'])) {
        return $e;
    }
    $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($e['daten']);
    if (!isset(BILD_TYPEN[$mime])) {
        // Webseiten werden je nach libmagic-Version auch als application/javascript o. Ä. erkannt
        $textartig = strpos($mime, 'text/') === 0 || preg_match('/javascript|json|xml|x-empty/', $mime)
            || preg_match('/<(!doctype\s+html|html|head|body)\b/i', substr($e['daten'], 0, 4096));
        if ($e['typ'] === 'bild' && $textartig
            && ($bild = findeBild($e['daten'], $e['url'])) !== null) {
            $e['vorschlag'] = 'html:' . $e['url'];
            $e['gefunden'] = $bild;               // Alternative: Bild-Adresse direkt verwenden
        }
        return ['fehler' => "kein Bild ($mime)"] + $e;
    }
    if (strlen($e['daten']) < MIN_BYTES) {
        return ['fehler' => 'Datei zu klein (' . strlen($e['daten']) . ' Bytes)'] + $e;
    }
    $groesse = @getimagesizefromstring($e['daten']);
    if (!$groesse) {
        return ['fehler' => 'Bild beschädigt'] + $e;
    }
    $e += ['endung' => BILD_TYPEN[$mime], 'breite' => $groesse[0], 'hoehe' => $groesse[1], 'groesse' => strlen($e['daten'])];

    if ($e['zeit_server'] !== null) {
        [$e['aufnahme'], $e['aufnahme_quelle']] = [$e['zeit_server'], 'server'];
    } elseif ($mime === 'image/jpeg' && ($exif = exifZeit($e['daten'])) !== null) {
        [$e['aufnahme'], $e['aufnahme_quelle']] = [$exif, 'exif'];
    } else {
        [$e['aufnahme'], $e['aufnahme_quelle']] = [$start, 'keine'];
    }
    $e['aufnahme'] = min($e['aufnahme'], time());   // Uhren in der Zukunft kappen
    $e['veraltet'] = $e['aufnahme'] < $start - MAX_ALTER_MIN * 60;
    return $e;
}

/**
 * Geprüftes Ergebnis übernehmen: Bild atomar nach BILD_VERZ schreiben, wenn es neu ist.
 * Liefert status (OK, GLEICH, ALT, FEHLER), meldung, aufnahme, datei.
 */
function verarbeite(array $cam, array $e, int $start): array
{
    if (isset($e['fehler'])) {
        return ['status' => 'FEHLER', 'meldung' => $e['fehler']];
    }
    $name = $cam['name'];
    $datei = "$name.{$e['endung']}";
    $ziel = BILD_VERZ . "/$datei";
    if (is_file($ziel) && file_get_contents($ziel) === $e['daten']) {
        // Zeitstempel bleibt → Alter der Aufnahme bleibt sichtbar
        return ['status' => 'GLEICH', 'meldung' => 'Bild unverändert', 'aufnahme' => (int) filemtime($ziel), 'datei' => $datei];
    }
    $zeit = $e['aufnahme'];
    if ($e['veraltet']) {
        // Ändert sich das Bild trotz alter Zeitangabe, lebt die Kamera – nur ihre Uhr geht falsch
        $ref = DATEN_VERZ . "/veraltet/$datei";
        $lebt = is_file($ziel) || (is_file($ref) && file_get_contents($ref) !== $e['daten']);
        if (!$lebt) {
            @mkdir(dirname($ref), 0775);
            @file_put_contents($ref, $e['daten']);
            $quelle = $e['aufnahme_quelle'] === 'exif' ? 'EXIF' : 'Server';
            return ['status' => 'ALT', 'aufnahme' => $zeit,
                    'meldung' => 'veraltet: Aufnahme vom ' . date('d.m.Y H:i', $zeit) . " (laut $quelle)"];
        }
        $zeit = $start;
    }
    if (!is_dir(BILD_VERZ)) {
        @mkdir(BILD_VERZ, 0775, true);
    }
    $tmp = BILD_VERZ . '/.neu-' . $datei;
    if (@file_put_contents($tmp, $e['daten']) === false) {
        return ['status' => 'FEHLER', 'meldung' => 'Keine Schreibrechte für ' . BILD_VERZ];
    }
    chmod($tmp, 0644);
    touch($tmp, $zeit);
    rename($tmp, $ziel);                              // atomar: die Slideshow sieht nie ein halbes Bild
    foreach (BILD_TYPEN as $endung) {
        if ($endung !== $e['endung']) {
            @unlink(BILD_VERZ . "/$name.$endung");
        }
    }
    @unlink(DATEN_VERZ . "/veraltet/$datei");
    return ['status' => 'OK', 'meldung' => '', 'aufnahme' => $zeit, 'datei' => $datei];
}

function speichereStatus(int $id, array $s, int $jetzt): void
{
    $sql = 'UPDATE webcams SET zuletzt_versuch = :j, status = :st, meldung = :m';
    $p = [':j' => $jetzt, ':st' => $s['status'], ':m' => $s['meldung'], ':id' => $id];
    if ($s['status'] === 'FEHLER') {
        $sql .= ', fehler_folge = fehler_folge + 1';
    } else {
        $sql .= ', zuletzt_ok = :j, fehler_folge = 0';
        $p[':a'] = $s['aufnahme'];
        if ($s['status'] === 'OK') {
            $sql .= ', zuletzt_neu = :a, datei = :d, breite = :b, hoehe = :h';
            $p += [':d' => $s['datei'], ':b' => $s['breite'] ?? null, ':h' => $s['hoehe'] ?? null];
        } elseif ($s['status'] === 'GLEICH') {
            $sql .= ', zuletzt_neu = COALESCE(zuletzt_neu, :a), datei = :d';
            $p[':d'] = $s['datei'];
        } else { // ALT
            $sql .= ', zuletzt_neu = MAX(COALESCE(zuletzt_neu, 0), :a)';
        }
    }
    db()->prepare("$sql WHERE id = :id")->execute($p);
}

/** Lädt die angegebenen Webcams, aktualisiert Bilder und Status. Liefert id → Status. */
function ladeWebcams(array $cams): array
{
    if (!$cams) {
        return [];
    }
    $start = time();
    $nachId = [];
    $quellen = [];
    foreach ($cams as $c) {
        $nachId[$c['id']] = $c;
        $quellen[$c['id']] = $c['quelle'];
    }
    $alle = [];
    ladeAlle($quellen, function ($id, array $e) use (&$alle, $nachId, $start): void {
        $p = schneideAus(pruefeBild($e, $start), $nachId[$id]['ausschnitt']);
        $s = verarbeite($nachId[$id], $p, $start) + ['breite' => $p['breite'] ?? null, 'hoehe' => $p['hoehe'] ?? null];
        speichereStatus((int) $id, $s, $start);
        $alle[$id] = $s + ['url' => $p['url']];
    });
    return $alle;
}

/** Eine Quelle testen, ohne etwas zu speichern (Verwaltung, Kommandozeile) */
function testeQuelle(string $quelle): array
{
    $start = time();
    $r = [];
    ladeAlle(['test' => $quelle], function ($k, array $e) use (&$r, $start): void {
        $r = pruefeBild($e, $start);
    });
    return $r + ['start' => $start];
}

/** Bilder entfernen, die zu keiner aktiven Webcam gehören oder zu alt sind */
function raeumeAuf(bool $alteLoeschen): array
{
    $meldungen = [];
    $erlaubt = [];
    foreach (alleWebcams('aktiv = 1 AND datei IS NOT NULL') as $c) {
        $erlaubt[$c['datei']] = $c['id'];
    }
    $grenze = time() - MAX_ALTER_MIN * 60;
    foreach (is_dir(BILD_VERZ) ? scandir(BILD_VERZ) : [] as $f) {
        $pfad = BILD_VERZ . "/$f";
        if (!is_file($pfad)) {
            continue;
        }
        if ($f[0] === '.') {                          // Reste abgebrochener Läufe
            if (strpos($f, '.neu-') === 0 && filemtime($pfad) < time() - 3600) {
                @unlink($pfad);
            }
            continue;
        }
        if (!in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), BILD_TYPEN, true)) {
            continue;
        }
        if (!isset($erlaubt[$f])) {
            @unlink($pfad);
            $meldungen[] = "Entfernt (keine aktive Webcam): $f";
        } elseif ($alteLoeschen && filemtime($pfad) < $grenze) {
            @unlink($pfad);
            $meldungen[] = "Entfernt (veraltet): $f";
        }
    }
    foreach ($erlaubt as $datei => $id) {
        if (!is_file(BILD_VERZ . "/$datei")) {
            db()->prepare('UPDATE webcams SET datei = NULL WHERE id = ?')->execute([$id]);
        }
    }
    // Testbilder, die zu keiner ausgeschalteten Webcam mehr gehören
    $pruefDateien = array_flip(array_filter(array_column(alleWebcams('aktiv = 0'), 'pruef_datei')));
    foreach (glob(BILD_VERZ . '/' . PRUEF_VERZ . '/*') ?: [] as $pfad) {
        if (!isset($pruefDateien[basename($pfad)])) {
            @unlink($pfad);
        }
    }
    foreach (glob(DATEN_VERZ . '/veraltet/*') ?: [] as $ref) {
        if (filemtime($ref) < time() - 7 * 86400) {
            @unlink($ref);
        }
    }
    return $meldungen;
}

/** Kompletter Download-Lauf (Cron). Liefert null, wenn schon ein Lauf aktiv ist. */
function downloadLauf(): ?array
{
    $sperre = fopen(DATEN_VERZ . '/download.lock', 'c');
    if (!$sperre || !flock($sperre, LOCK_EX | LOCK_NB)) {
        return null;
    }
    $start = time();
    $cams = alleWebcams('aktiv = 1');
    $status = ladeWebcams($cams);
    $z = ['OK' => 0, 'GLEICH' => 0, 'ALT' => 0, 'FEHLER' => 0];
    foreach ($status as $s) {
        $z[$s['status']]++;
    }
    // Veraltete Bilder nur löschen, wenn überhaupt etwas geklappt hat
    // (fällt das Netz aus, bleiben die letzten Bilder lieber stehen)
    $aufgeraeumt = raeumeAuf($z['OK'] + $z['GLEICH'] > 0);

    db()->prepare('INSERT INTO laeufe (start, dauer, anzahl, ok, gleich, veraltet, fehler) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$start, time() - $start, count($cams), $z['OK'], $z['GLEICH'], $z['ALT'], $z['FEHLER']]);
    db()->exec('DELETE FROM laeufe WHERE id NOT IN (SELECT id FROM laeufe ORDER BY start DESC LIMIT 500)');

    $text = [sprintf('%s  %d Webcams: %d aktualisiert, %d unverändert, %d veraltet, %d Fehler (%d s)',
        date('Y-m-d H:i:s', $start), count($cams), $z['OK'], $z['GLEICH'], $z['ALT'], $z['FEHLER'], time() - $start)];
    $namen = array_column($cams, 'name', 'id');
    asort($namen);
    foreach ($namen as $id => $name) {
        $s = $status[$id];
        if ($s['status'] === 'FEHLER' || $s['status'] === 'ALT') {
            $text[] = sprintf('  %-9s %-30s %s  %s', $s['status'] === 'ALT' ? 'VERALTET' : 'FEHLER', $name, $s['meldung'], $s['url']);
        }
    }
    foreach ($aufgeraeumt as $m) {
        $text[] = "  $m";
    }

    // Ausgeschaltete Webcams, deren Prüfung fällig ist
    $faellig = AUS_PRUEFEN_TAGE > 0
        ? array_slice(alleWebcams('aktiv = 0 AND (pruef_zeit IS NULL OR pruef_zeit < ?)', [time() - AUS_PRUEFEN_TAGE * 86400]), 0, 20)
        : [];
    if ($faellig) {
        $wieder = pruefeAusgeschaltete($faellig);
        $text[] = sprintf('  %d ausgeschaltete Webcams geprüft%s', count($faellig),
            $wieder ? ', wieder erreichbar: ' . implode(', ', $wieder) : '');
        if ($wieder) {
            benachrichtige('Webcam wieder erreichbar',
                implode(', ', $wieder) . (count($wieder) === 1 ? ' liefert' : ' liefern')
                . ' wieder Bilder. In der Verwaltung unter „Ausgeschaltet“ ansehen und einschalten.', 3, ['camera']);
        }
    }

    // Benachrichtigungen: Lauf hat stattgefunden; ungewöhnlich viele Fehler?
    warnung('lauf', false, '', '', 'Der Webcam-Download läuft wieder.');
    warnung('fehler', count($cams) >= 10 && $z['FEHLER'] > count($cams) / 2,
        'Viele Webcams ausgefallen',
        "{$z['FEHLER']} von " . count($cams) . ' Webcams liefern keine Bilder – ist die Internetverbindung des Raspberry gestört?',
        'Die Webcams liefern wieder normal Bilder.');

    // Automatische Sicherung
    if (SICHERUNG_TAGE > 0 && (int) einstellung('letzte_sicherung', '0') < time() - SICHERUNG_TAGE * 86400 + 600) {
        try {
            $text[] = '  Sicherung erstellt: ' . basename(sichere());
        } catch (Throwable $e) {
            $text[] = '  Sicherung fehlgeschlagen: ' . $e->getMessage();
            benachrichtige('Webcam-Sicherung fehlgeschlagen', $e->getMessage(), 4, ['warning']);
        }
    }

    protokolliere($text);
    flock($sperre, LOCK_UN);
    return ['text' => $text, 'zaehler' => $z];
}

/**
 * Ausgeschaltete Webcams testen. Das Testbild landet in BILD_VERZ/_pruefung (Vorschau in
 * der Verwaltung). "Liefert wieder" gilt nur, wenn das Bild aktuell ist und sich vom
 * letzten bekannten Bild unterscheidet. Gibt die Titel der Webcams zurück, die neu
 * wieder liefern.
 */
function pruefeAusgeschaltete(array $cams): array
{
    if (!$cams) {
        return [];
    }
    $start = time();
    $nachId = array_column($cams, null, 'id');
    $wieder = [];
    @mkdir(BILD_VERZ . '/' . PRUEF_VERZ, 0775, true);
    ladeAlle(array_column($cams, 'quelle', 'id'), function ($id, array $e) use ($nachId, $start, &$wieder): void {
        $c = $nachId[$id];
        $p = schneideAus(pruefeBild($e, $start), $c['ausschnitt']);
        $pruefDatei = $c['pruef_datei'];
        if (isset($p['fehler'])) {
            [$status, $meldung] = ['FEHLER', $p['fehler']];
        } else {
            $alt = $pruefDatei !== null ? @file_get_contents(pruefPfad($pruefDatei)) : false;
            if ($p['veraltet']) {
                [$status, $meldung] = ['ALT', 'veraltet: Aufnahme vom ' . date('d.m.Y H:i', $p['aufnahme'])];
            } elseif ($alt !== false && $alt === $p['daten']) {
                [$status, $meldung] = ['GLEICH', 'liefert dasselbe Bild wie zuletzt (Störungsbild?)'];
            } else {
                [$status, $meldung] = ['LIEFERT', 'liefert wieder aktuelle Bilder'];
                if ($c['pruef_status'] !== 'LIEFERT') {
                    $wieder[] = $c['titel'];
                }
            }
            // Testbild aufbewahren (Vorschau, Vergleich beim nächsten Mal)
            if ($pruefDatei !== null && $pruefDatei !== "{$c['name']}.{$p['endung']}") {
                @unlink(pruefPfad($pruefDatei));
            }
            $pruefDatei = "{$c['name']}.{$p['endung']}";
            @file_put_contents(pruefPfad($pruefDatei), $p['daten']);
        }
        db()->prepare('UPDATE webcams SET pruef_zeit = ?, pruef_status = ?, pruef_meldung = ?, pruef_datei = ? WHERE id = ?')
            ->execute([$start, $status, $meldung, $pruefDatei, $id]);
    });
    return $wieder;
}

// =============================================================================
// Benachrichtigungen (ntfy) und Sicherung
// =============================================================================

/**
 * Nachricht über ntfy (https://ntfy.sh) aufs Handy schicken. Server und Thema werden in
 * der Verwaltung unter "Einstellungen" festgelegt; ohne Thema passiert nichts.
 */
function benachrichtige(string $titel, string $text, int $prioritaet = 3, array $tags = []): bool
{
    $thema = (string) einstellung('ntfy_thema', '');
    if ($thema === '') {
        return false;
    }
    $server = rtrim((string) einstellung('ntfy_server', 'https://ntfy.sh'), '/');
    $ch = curl_init($server);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode(['topic' => $thema, 'title' => $titel, 'message' => $text,
                                               'priority' => $prioritaet, 'tags' => $tags], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $ok = curl_exec($ch) !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) < 300;
    curl_close($ch);
    return $ok;
}

/** Nur beim Wechsel des Zustands benachrichtigen (Warnung bzw. Entwarnung), nicht bei jedem Lauf. */
function warnung(string $schluessel, bool $aktiv, string $titel, string $text, string $entwarnung): void
{
    $war = einstellung("warnung_$schluessel", '0') === '1';
    if ($aktiv && !$war) {
        benachrichtige($titel, $text, 4, ['warning']);
        setzeEinstellung("warnung_$schluessel", '1');
    } elseif (!$aktiv && $war) {
        benachrichtige('Entwarnung', $entwarnung, 2, ['white_check_mark']);
        setzeEinstellung("warnung_$schluessel", '0');
    }
}

/**
 * Läuft der Cron-Download? Wird von Slideshow (alle 5 Minuten) und Verwaltung aufgerufen –
 * fällt der Cron-Job aus, kann er sich ja nicht selbst melden.
 */
function pruefeDownloadLaeuft(): void
{
    $stunde = (int) date('G');
    $lauf = letzterLauf();
    if ($lauf === null || $stunde < UEBERWACHUNG_VON || $stunde >= UEBERWACHUNG_BIS) {
        return;
    }
    warnung('lauf', time() - $lauf['start'] > MAX_LUECKE_MIN * 60,
        'Webcam-Download läuft nicht',
        'Der letzte Download war ' . date('d.m. \u\m H:i', $lauf['start']) . ' Uhr. Läuft der Cron-Job (/etc/cron.d/webcam)?',
        'Der Webcam-Download läuft wieder.');
}

/** Sicherung: vollständige Kopie der Datenbank + Textliste. Liefert den Pfad der Datenbank-Kopie. */
function sichere(): string
{
    if (!is_dir(SICHERUNG_VERZ) && !@mkdir(SICHERUNG_VERZ, 0775, true)) {
        throw new RuntimeException('Sicherungsverzeichnis lässt sich nicht anlegen: ' . SICHERUNG_VERZ);
    }
    $basis = SICHERUNG_VERZ . '/webcams-' . date('Y-m-d_His');
    try {
        db()->exec('VACUUM INTO ' . db()->quote("$basis.sqlite"));     // konsistente Kopie im laufenden Betrieb
    } catch (PDOException $e) {
        db()->exec('PRAGMA wal_checkpoint(TRUNCATE)');                   // ältere SQLite-Versionen
        if (!@copy(DATEN_VERZ . '/webcams.sqlite', "$basis.sqlite")) {
            throw new RuntimeException('Kopieren der Datenbank fehlgeschlagen');
        }
    }
    if (@file_put_contents("$basis.txt", schreibeTextliste()) === false) {
        throw new RuntimeException('Schreiben der Textliste fehlgeschlagen');
    }
    // Ältere Sicherungen aufräumen
    foreach (['sqlite', 'txt'] as $endung) {
        $alle = glob(SICHERUNG_VERZ . "/webcams-*.$endung") ?: [];
        rsort($alle);
        foreach (array_slice($alle, max(1, SICHERUNG_ANZAHL)) as $alt) {
            @unlink($alt);
        }
    }
    setzeEinstellung('letzte_sicherung', (string) time());
    return "$basis.sqlite";
}

/** Vorhandene Sicherungen, neueste zuerst: [datei, groesse, zeit] */
function sicherungen(): array
{
    $liste = [];
    $dateien = array_merge(glob(SICHERUNG_VERZ . '/webcams-*.sqlite') ?: [], glob(SICHERUNG_VERZ . '/webcams-*.txt') ?: []);
    foreach ($dateien as $pfad) {
        $liste[] = ['datei' => basename($pfad), 'groesse' => (int) filesize($pfad), 'zeit' => (int) filemtime($pfad)];
    }
    usort($liste, function (array $a, array $b): int { return strcmp($b['datei'], $a['datei']); });
    return $liste;
}

function protokolliere(array $zeilen): void
{
    $datei = DATEN_VERZ . '/download.log';
    if (is_file($datei) && filesize($datei) > 2 * 1024 * 1024) {   // auf ~1 MB kürzen
        $rest = (string) file_get_contents($datei, false, null, filesize($datei) - 1024 * 1024);
        file_put_contents($datei, substr($rest, (int) strpos($rest, "\n") + 1));
    }
    file_put_contents($datei, implode("\n", $zeilen) . "\n", FILE_APPEND | LOCK_EX);
}

// =============================================================================
// Import / Export im Textformat (webcams.txt)
// =============================================================================

/**
 * Format je Zeile: name  quelle  Titel …
 *   "# --- Gruppe ---"     beginnt eine Gruppe
 *   "#aus DATUM name …"    ausgeschaltete Webcam
 *   "# Text" direkt über einem Eintrag wird zur Notiz
 */
function leseTextliste(string $text): array
{
    $cams = [];
    $gruppe = '';
    $notiz = [];
    foreach (preg_split('/\r?\n/', $text) as $zeile) {
        $zeile = trim($zeile);
        if ($zeile === '') {
            $notiz = [];
            continue;
        }
        if (preg_match('/^#\s*-{2,}\s*(.*?)\s*-*\s*$/u', $zeile, $m)) {
            $gruppe = (string) preg_replace('/\s*\(.*\)$/', '', $m[1]);
            $notiz = [];
            continue;
        }
        $aktiv = 1;
        if (preg_match('/^#aus\s+\S+\s+(.*)$/', $zeile, $m)) {
            [$zeile, $aktiv] = [$m[1], 0];
        } elseif (preg_match('#^\#([a-z0-9][a-z0-9_-]*\s+((html|mjpeg):)?https?://.*)$#', $zeile, $m)) {
            [$zeile, $aktiv] = [$m[1], 0];               // auskommentierter Eintrag
        } elseif ($zeile[0] === '#') {
            $notiz[] = ltrim(substr($zeile, 1));
            continue;
        }
        $teile = preg_split('/\s+/', $zeile, 3);
        if (count($teile) < 2) {
            continue;
        }
        $cams[] = ['name' => $teile[0], 'quelle' => $teile[1], 'titel' => $teile[2] ?? '',
                   'gruppe' => $gruppe, 'notiz' => implode("\n", $notiz), 'aktiv' => $aktiv];
        $notiz = [];
    }
    return $cams;
}

function schreibeTextliste(): string
{
    $aus = ["# Webcam-Liste – exportiert am " . date('d.m.Y H:i'),
            "# Format: name  quelle  Titel   (Import: php webcam-cli.php import DATEI)"];
    $gruppe = null;
    foreach (alleWebcams() as $c) {
        if ($c['gruppe'] !== $gruppe) {
            $gruppe = $c['gruppe'];
            $aus[] = '';
            $aus[] = '# --- ' . ($gruppe !== '' ? $gruppe : 'Ohne Gruppe') . ' ---';
        }
        foreach ($c['notiz'] !== '' ? explode("\n", $c['notiz']) : [] as $n) {
            $aus[] = '# ' . $n;
        }
        $aus[] = ($c['aktiv'] ? '' : '#aus ' . date('Y-m-d') . ' ')
            . str_pad($c['name'], 30) . ' ' . $c['quelle'] . ($c['titel'] !== '' ? '  ' . $c['titel'] : '');
    }
    return implode("\n", $aus) . "\n";
}

// =============================================================================
// Anzeige-Helfer
// =============================================================================

function alterText(int $sekunden): string
{
    if ($sekunden < 60) {
        return 'gerade eben';
    }
    if ($sekunden < 3600) {
        return 'vor ' . intdiv($sekunden, 60) . ' Min.';
    }
    if ($sekunden < 48 * 3600) {
        return 'vor ' . intdiv($sekunden, 3600) . ' Std.';
    }
    return 'vor ' . intdiv($sekunden, 86400) . ' Tagen';
}
