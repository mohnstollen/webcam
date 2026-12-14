<?php
/*
 * Webcam-Verwaltung im Browser: Webcams hinzufügen (mit Test), bearbeiten,
 * ein-/ausschalten, löschen, Problemfälle aufräumen, Download-Protokoll ansehen.
 */
declare(strict_types=1);
require __DIR__ . '/inc/webcam.php';

// Anmeldung 30 Tage merken: eigene Sitzungsdateien, damit die System-Aufräumung
// (Standard 24 Minuten) sie nicht vorzeitig löscht
const SITZUNG_SEKUNDEN = 30 * 86400;
$sitzungen = DATEN_VERZ . '/sitzungen';
if (is_dir($sitzungen) || @mkdir($sitzungen, 0700, true)) {
    session_save_path($sitzungen);
    ini_set('session.gc_maxlifetime', (string) SITZUNG_SEKUNDEN);
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
}
session_name('webcamverwaltung');
session_set_cookie_params(['lifetime' => SITZUNG_SEKUNDEN, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

function h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function token(): string
{
    if (empty($_SESSION['token'])) {
        $_SESSION['token'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['token'];
}

function tokenFeld(): string
{
    return '<input type="hidden" name="token" value="' . h(token()) . '">';
}

function pruefeToken(): void
{
    if (!hash_equals(token(), (string) ($_POST['token'] ?? ''))) {
        http_response_code(400);
        exit('Sitzung abgelaufen – bitte die Seite neu laden.');
    }
}

function weiter(string $ziel, string $meldung = ''): void
{
    if ($meldung !== '') {
        $_SESSION['meldung'] = $meldung;
    }
    header('Location: ' . $ziel);
    exit;
}

function zeitText(?int $t): string
{
    if (!$t) {
        return 'nie';
    }
    return (date('Y-m-d', $t) === date('Y-m-d') ? 'heute ' : date('d.m.Y ', $t)) . date('H:i', $t);
}

/** Quelle ↔ Formularfelder Typ + URL */
function quelleAusFormular(array $p): string
{
    $typ = $p['typ'] ?? 'bild';
    $url = trim((string) ($p['url'] ?? ''));
    return in_array($typ, ['html', 'mjpeg'], true) ? "$typ:$url" : $url;
}

/** Status für die Anzeige: [css-Klasse, Text] */
function statusAnzeige(array $c): array
{
    if (!$c['aktiv']) {
        return ['aus', 'Aus'];
    }
    $texte = ['NEU' => ['neu', 'Neu'], 'OK' => ['ok', 'OK'], 'GLEICH' => ['gleich', 'Unverändert'],
              'ALT' => ['alt', 'Veraltet'], 'FEHLER' => ['fehler', 'Fehler']];
    return $texte[$c['status']] ?? ['neu', $c['status']];
}

function istProblem(array $c): bool
{
    return $c['aktiv'] && $c['zuletzt_versuch'] !== null
        && (in_array($c['status'], ['FEHLER', 'ALT'], true)
            || !$c['zuletzt_neu'] || $c['zuletzt_neu'] < time() - DEFEKT_TAGE * 86400);
}

/** Testergebnis für die Anzeige (ohne Bilddaten, mit kleiner Vorschau) */
function testFuerAnzeige(array $r): array
{
    $a = ['ok' => !isset($r['fehler']), 'url' => $r['url'] ?? '', 'fehler' => $r['fehler'] ?? null,
          'vorschlag' => $r['vorschlag'] ?? null, 'gefunden' => $r['gefunden'] ?? null, 'typ' => $r['typ'] ?? ''];
    if ($a['ok']) {
        $a += [
            'format'   => strtoupper($r['endung']) . ", {$r['breite']}×{$r['hoehe']} Pixel, " . max(1, intdiv($r['groesse'], 1024)) . ' KB',
            'aufnahme' => $r['aufnahme_quelle'] === 'keine'
                ? 'unbekannt (Server sendet kein Datum, keine EXIF-Daten)'
                : date('d.m.Y H:i', $r['aufnahme']) . ' – ' . alterText($r['start'] - $r['aufnahme'])
                  . ($r['aufnahme_quelle'] === 'exif' ? ' (laut EXIF-Daten)' : ' (laut Server)'),
            'veraltet' => $r['veraltet'],
            'klein'    => $r['breite'] < 640,
            'vorschau' => 'data:' . array_search($r['endung'], BILD_TYPEN, true) . ';base64,' . base64_encode($r['daten']),
        ];
    }
    return $a;
}

// -----------------------------------------------------------------------------
// Seitengerüst
// -----------------------------------------------------------------------------

function kopf(string $titel, bool $navigation = true): void
{
    ?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($titel) ?> – Webcam-Verwaltung</title>
<style>
  :root {
    --hg: #f4f5f7; --karte: #fff; --text: #1d2330; --leise: #667085; --linie: #dde1e7;
    --akzent: #2563eb; --akzent-text: #fff; --gefahr: #c62828;
    --ok: #1f8a4c; --gleich: #6b7280; --alt: #c76a00; --fehler: #c62828; --aus: #374151; --neu: #2563eb;
  }
  @media (prefers-color-scheme: dark) {
    :root { --hg: #111418; --karte: #1b2027; --text: #e6e8eb; --leise: #9aa3af; --linie: #2c333d;
            --akzent: #4f8cff; --gefahr: #ef5350; --alt: #f0a020; --fehler: #ef5350; --aus: #6b7280; }
  }
  * { box-sizing: border-box; }
  body { margin: 0; background: var(--hg); color: var(--text);
         font: 16px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; }
  a { color: var(--akzent); }
  header { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 20px;
           padding: 12px 16px; background: var(--karte); border-bottom: 1px solid var(--linie); }
  header h1 { font-size: 20px; margin: 0; margin-right: auto; }
  header h1 a { color: inherit; text-decoration: none; }
  main { max-width: 1400px; margin: 0 auto; padding: 16px; }
  .knopf, button { display: inline-flex; align-items: center; justify-content: center; gap: 6px;
           min-height: 40px; padding: 6px 14px; border: 1px solid var(--linie); border-radius: 8px;
           background: var(--karte); color: var(--text); font: inherit; font-size: 15px;
           text-decoration: none; cursor: pointer; }
  .knopf:hover, button:hover { border-color: var(--akzent); }
  .haupt { background: var(--akzent); border-color: var(--akzent); color: var(--akzent-text); }
  .gefahr { color: var(--gefahr); }
  .meldung { padding: 10px 14px; border-radius: 8px; margin-bottom: 16px; border: 1px solid var(--linie); background: var(--karte); }
  .meldung.warnung { border-color: var(--alt); }
  .meldung.fehler { border-color: var(--fehler); color: var(--fehler); }
  .lauf { font-size: 14px; color: var(--leise); }
  .lauf.warnung { color: var(--alt); font-weight: 600; }

  .werkzeuge { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 12px; }
  .werkzeuge input[type=search], .werkzeuge select, .sammel select { min-height: 40px; padding: 6px 10px; font: inherit;
           border: 1px solid var(--linie); border-radius: 8px; background: var(--karte); color: var(--text); }
  .werkzeuge input[type=search] { flex: 1 1 220px; }
  .chip { padding: 6px 12px; border-radius: 999px; border: 1px solid var(--linie); background: var(--karte);
          color: var(--text); text-decoration: none; font-size: 15px; }
  .chip.an { background: var(--akzent); border-color: var(--akzent); color: var(--akzent-text); }
  .sammel { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 16px; font-size: 15px; color: var(--leise); }

  .raster { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 14px; }
  .karte { position: relative; display: flex; flex-direction: column; background: var(--karte);
           border: 1px solid var(--linie); border-radius: 12px; overflow: hidden; }
  .karte.inaktiv { opacity: .6; }
  .karte .vorschau { position: relative; display: block; aspect-ratio: 16 / 9; overflow: hidden; background: #000; }
  .karte .vorschau img { position: absolute; top: 0; left: 0; width: 100%; height: 100%; object-fit: cover; display: block; }
  .karte .leer { display: flex; align-items: center; justify-content: center; height: 100%; color: #aaa; font-size: 14px; }
  .karte .auswahl { position: absolute; top: 8px; left: 8px; width: 26px; height: 26px; }
  .karte .inhalt { padding: 10px 12px; flex: 1; }
  .karte h3 { font-size: 16px; margin: 0 0 2px; }
  .klein { font-size: 13px; color: var(--leise); word-break: break-all; }
  .karte .zeile { display: flex; gap: 8px; align-items: center; margin-top: 6px; font-size: 14px; flex-wrap: wrap; }
  .karte .hinweis { font-size: 13px; margin-top: 4px; }
  .karte .aktionen { display: flex; flex-wrap: wrap; gap: 6px; padding: 0 12px 12px; }
  .karte .aktionen .knopf, .karte .aktionen button { min-height: 34px; padding: 4px 10px; font-size: 14px; }
  .marke { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; color: #fff; }
  .marke.ok { background: var(--ok); } .marke.gleich { background: var(--gleich); }
  .marke.alt { background: var(--alt); } .marke.fehler { background: var(--fehler); }
  .marke.aus { background: var(--aus); } .marke.neu { background: var(--neu); }
  .fav { color: #e83e8c; }
  .hinweis.gut { color: var(--ok); font-weight: 600; }

  form.formular { max-width: 760px; background: var(--karte); border: 1px solid var(--linie); border-radius: 12px; padding: 20px; }
  .feld { margin-bottom: 16px; }
  .feld label { display: block; font-weight: 600; margin-bottom: 4px; }
  .feld input[type=text], .feld input[type=url], .feld input[type=password], .feld textarea, .feld select {
         width: 100%; min-height: 42px; padding: 8px 10px; font: inherit; border: 1px solid var(--linie);
         border-radius: 8px; background: var(--hg); color: var(--text); }
  .feld textarea { min-height: 70px; }
  .feld .klein { margin-top: 4px; }
  .typen { display: flex; flex-wrap: wrap; gap: 6px 18px; margin-top: 6px; font-weight: normal; }
  .typen label { font-weight: normal; display: inline-flex; gap: 6px; align-items: center; }
  .knoepfe { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
  #testergebnis { margin: 0 0 16px; padding: 12px; border-radius: 8px; border: 1px solid var(--linie); background: var(--hg); }
  #testergebnis:empty { display: none; }
  #testergebnis img { max-width: 100%; max-height: 300px; border-radius: 6px; display: block; margin-top: 8px; }
  .zuschnitt { position: relative; display: inline-block; margin-top: 8px; touch-action: none; cursor: crosshair; user-select: none; }
  .zuschnitt img { margin-top: 0 !important; -webkit-user-drag: none; }
  .zuschnitt .rahmen { position: absolute; border: 2px solid #ffd400; box-shadow: 0 0 0 9999px rgba(0,0,0,.55); pointer-events: none; }
  .zuschnitt { overflow: hidden; border-radius: 6px; }
  .verhaeltnisse { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-top: 10px; font-size: 14px; }
  .verhaeltnisse button { min-height: 30px; padding: 2px 10px; font-size: 14px; }
  .verhaeltnisse button.an { background: var(--akzent); border-color: var(--akzent); color: var(--akzent-text); }
  #testergebnis .gut { color: var(--ok); font-weight: 600; }
  #testergebnis .schlecht { color: var(--fehler); font-weight: 600; }
  #testergebnis .warn { color: var(--alt); font-weight: 600; }
  table { border-collapse: collapse; width: 100%; background: var(--karte); font-size: 14px; }
  th, td { text-align: left; padding: 6px 10px; border-bottom: 1px solid var(--linie); }
  pre { background: var(--karte); border: 1px solid var(--linie); border-radius: 8px; padding: 12px;
        overflow-x: auto; font-size: 13px; max-height: 60vh; }
  .anmelden { max-width: 380px; margin: 10vh auto; }
</style>
</head>
<body>
<header>
  <h1><a href="admin.php">📷 Webcam-Verwaltung</a></h1>
  <?php if ($navigation): ?>
    <a class="knopf haupt" href="admin.php?seite=neu">＋ Webcam hinzufügen</a>
    <a class="knopf" href="admin.php?seite=protokoll">Protokoll</a>
    <a class="knopf" href="admin.php?seite=einstellungen">Einstellungen</a>
    <a class="knopf" href="admin.php?export=1">Export</a>
    <a class="knopf" href="index.php">Slideshow</a>
    <form method="post" style="margin:0"><?= tokenFeld() ?><button name="aktion" value="abmelden">Abmelden</button></form>
  <?php endif; ?>
</header>
<main>
<?php
    if (!empty($_SESSION['meldung'])) {
        echo '<div class="meldung">' . h($_SESSION['meldung']) . '</div>';
        unset($_SESSION['meldung']);
    }
}

function fuss(): void
{
    ?>
</main>
<script>
  // Sicherheitsabfrage für Löschen & Co.
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-frage]');
    if (b && !confirm(b.getAttribute('data-frage'))) ev.preventDefault();
  });
</script>
</body>
</html>
<?php
}

// -----------------------------------------------------------------------------
// Datenbank verfügbar?
// -----------------------------------------------------------------------------

if ($fehlend = fehlendeErweiterungen()) {
    kopf('Einrichtung', false);
    echo '<div class="meldung fehler">Dem Webserver fehlen PHP-Erweiterungen.</div>'
       . '<p>Auf dem Server installieren und den Webserver neu starten:</p>'
       . '<pre>sudo apt install ' . h(implode(' ', $fehlend)) . "\n" . 'sudo systemctl restart apache2</pre>';
    fuss();
    exit;
}
try {
    db();
} catch (Throwable $e) {
    kopf('Einrichtung', false);
    echo '<div class="meldung fehler">' . h($e->getMessage()) . '</div>'
       . '<p>Die Datenbank liegt in <code>' . h(DATEN_VERZ) . '</code>. Einrichten auf dem Server:</p>'
       . '<pre>sudo apt install php-sqlite3 php-curl' . "\n"
       . 'sudo mkdir -p ' . h(DATEN_VERZ) . "\n" . 'sudo chown www-data: ' . h(DATEN_VERZ) . '</pre>';
    fuss();
    exit;
}

// -----------------------------------------------------------------------------
// Anmeldung
// -----------------------------------------------------------------------------

$aktion = (string) ($_POST['aktion'] ?? '');
$hash = einstellung('admin_passwort');
$anmeldeFehler = '';

if ($hash === null && $aktion === 'passwort_setzen') {
    pruefeToken();
    $pw = (string) ($_POST['passwort'] ?? '');
    if (strlen($pw) < 6) {
        $anmeldeFehler = 'Mindestens 6 Zeichen.';
    } elseif ($pw !== ($_POST['passwort2'] ?? '')) {
        $anmeldeFehler = 'Die Passwörter stimmen nicht überein.';
    } else {
        setzeEinstellung('admin_passwort', password_hash($pw, PASSWORD_DEFAULT));
        session_regenerate_id(true);
        $_SESSION['angemeldet'] = true;
        weiter('admin.php', 'Passwort gespeichert – willkommen!');
    }
}
if ($hash !== null && $aktion === 'anmelden') {
    pruefeToken();
    if (password_verify((string) ($_POST['passwort'] ?? ''), $hash)) {
        session_regenerate_id(true);
        $_SESSION['angemeldet'] = true;
        weiter('admin.php');
    }
    sleep(2);
    $anmeldeFehler = 'Falsches Passwort.';
}
if (empty($_SESSION['angemeldet'])) {
    kopf('Anmelden', false);
    $erstmal = $hash === null;
    ?>
    <form method="post" class="formular anmelden">
      <?= tokenFeld() ?>
      <h2><?= $erstmal ? 'Passwort festlegen' : 'Anmelden' ?></h2>
      <?php if ($erstmal): ?><p class="klein">Noch kein Passwort vergeben. Lege jetzt eins für die Verwaltung fest.</p><?php endif; ?>
      <?php if ($anmeldeFehler): ?><div class="meldung fehler"><?= h($anmeldeFehler) ?></div><?php endif; ?>
      <div class="feld"><label for="pw">Passwort</label>
        <input type="password" id="pw" name="passwort" required autofocus autocomplete="<?= $erstmal ? 'new-password' : 'current-password' ?>"></div>
      <?php if ($erstmal): ?>
      <div class="feld"><label for="pw2">Passwort wiederholen</label>
        <input type="password" id="pw2" name="passwort2" required autocomplete="new-password"></div>
      <?php endif; ?>
      <button class="haupt" name="aktion" value="<?= $erstmal ? 'passwort_setzen' : 'anmelden' ?>">
        <?= $erstmal ? 'Speichern' : 'Anmelden' ?></button>
    </form>
    <?php
    fuss();
    exit;
}

// -----------------------------------------------------------------------------
// Aktionen (alle per POST mit Token)
// -----------------------------------------------------------------------------

$formular = null;   // bei Fehlern: Formular mit Eingaben erneut zeigen

if ($aktion !== '') {
    pruefeToken();
    @set_time_limit(300);   // Downloads können länger dauern als die üblichen 30 s
    $zurueck = 'admin.php' . (isset($_POST['zurueck']) && preg_match('/^\?[\w=&%-]*$/', (string) $_POST['zurueck']) ? $_POST['zurueck'] : '');
    $ids = array_map('intval', (array) ($_POST['ids'] ?? []));

    switch ($aktion) {
        case 'abmelden':
            $_SESSION = [];
            session_destroy();
            weiter('admin.php');
            // no break
        case 'testen':
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(testFuerAnzeige(testeQuelle(quelleAusFormular($_POST))), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;

        case 'speichern':
            $id = (int) ($_POST['id'] ?? 0);
            $alt = $id ? webcamPerId($id) : null;
            if ($id && !$alt) {
                weiter('admin.php', 'Webcam nicht gefunden.');
            }
            $eingabe = $_POST;
            $eingabe['quelle'] = quelleAusFormular($_POST);
            [$d, $fehler] = pruefeEingaben($eingabe, $id);
            $test = null;
            // Neue Webcam oder geänderte URL: erst testen, nur bei Erfolg speichern
            if (!$fehler && (!$alt || $alt['quelle'] !== $d['quelle'])) {
                $test = testeQuelle($d['quelle']);
                if (isset($test['fehler'])) {
                    $fehler[] = 'Der Download-Test ist fehlgeschlagen: ' . $test['fehler'] . ' – nicht gespeichert.';
                } elseif ($test['veraltet'] && empty($_POST['trotzdem'])) {
                    $fehler[] = 'Das Bild ist veraltet. Wenn du die Webcam trotzdem eintragen möchtest, '
                              . 'setze unten das Häkchen „Trotzdem speichern“.';
                }
            }
            if ($fehler) {
                $formular = ['d' => $d, 'id' => $id, 'fehler' => $fehler, 'test' => $test ? testFuerAnzeige($test) : null,
                             'veraltet' => $test && empty($test['fehler']) && $test['veraltet']];
                break;
            }
            if ($alt) {
                aendere($alt, $d);
            } else {
                $id = legeAn($d);
            }
            $cam = webcamPerId($id);
            if ($test && $cam['aktiv']) {
                // Getestetes Bild gleich übernehmen → sofort in der Slideshow
                $test = schneideAus($test, $cam['ausschnitt']);
                $s = verarbeite($cam, $test, $test['start']) + ['breite' => $test['breite'], 'hoehe' => $test['hoehe']];
                speichereStatus($id, $s, $test['start']);
            } elseif ($alt && $cam['aktiv'] && $cam['ausschnitt'] !== $alt['ausschnitt']) {
                ladeWebcams([$cam]);                  // neuer Ausschnitt → gleich neu laden
            }
            weiter('admin.php#cam' . $id, ($alt ? 'Gespeichert: ' : 'Hinzugefügt: ') . $d['titel']);
            // no break
        case 'laden':
            if (!$ids) {
                weiter($zurueck, 'Bitte zuerst Webcams auswählen.');
            }
            // aktive Webcams laden, ausgeschaltete nur testen
            $cams = $aus = [];
            foreach ($ids as $id) {
                if ($c = webcamPerId($id)) {
                    if ($c['aktiv']) {
                        $cams[] = $c;
                    } else {
                        $aus[] = $c;
                    }
                }
            }
            $texte = [];
            $namen = array_column(array_merge($cams, $aus), 'titel', 'id');
            foreach (ladeWebcams($cams) as $id => $s) {
                $texte[] = $namen[$id] . ': ' . ['OK' => 'neues Bild geladen', 'GLEICH' => 'Bild unverändert',
                    'ALT' => $s['meldung'], 'FEHLER' => 'Fehler – ' . $s['meldung']][$s['status']];
            }
            pruefeAusgeschaltete($aus);
            foreach ($aus as $c) {
                $texte[] = $namen[$c['id']] . ' (ausgeschaltet): ' . webcamPerId($c['id'])['pruef_meldung'];
            }
            weiter($zurueck . (count($ids) === 1 ? '#cam' . $ids[0] : ''), implode(' · ', $texte) ?: 'Nichts zu laden.');
            // no break
        case 'darstellung':
            $wert = in_array($_POST['darstellung'] ?? '', ['ganz', 'fuellen'], true) ? $_POST['darstellung'] : '';
            if (!$ids) {
                weiter($zurueck, 'Bitte zuerst Webcams auswählen.');
            }
            foreach ($ids as $id) {
                db()->prepare('UPDATE webcams SET darstellung = ? WHERE id = ?')->execute([$wert, $id]);
            }
            weiter($zurueck, count($ids) . ' Webcams: Darstellung „' . DARSTELLUNGEN[$wert] . '“.');
            // no break
        case 'einstellungen':
            $thema = trim((string) ($_POST['ntfy_thema'] ?? ''));
            $server = rtrim(trim((string) ($_POST['ntfy_server'] ?? '')), '/') ?: 'https://ntfy.sh';
            if ($thema !== '' && !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $thema)) {
                weiter('admin.php?seite=einstellungen', 'Das Thema darf nur Buchstaben, Ziffern, „-“ und „_“ enthalten.');
            }
            if (!preg_match('#^https?://[^\s/]+(/[^\s]*)?$#', $server)) {
                weiter('admin.php?seite=einstellungen', 'Die Server-Adresse muss mit http:// oder https:// beginnen.');
            }
            setzeEinstellung('ntfy_thema', $thema);
            setzeEinstellung('ntfy_server', $server);
            weiter('admin.php?seite=einstellungen', $thema === '' ? 'Benachrichtigungen ausgeschaltet.' : 'Gespeichert.');
            // no break
        case 'testnachricht':
            weiter('admin.php?seite=einstellungen', benachrichtige('Test', 'Die Benachrichtigungen der Webcam-Slideshow funktionieren. 👍', 3, ['tada'])
                ? 'Testnachricht verschickt – sie sollte gleich auf dem Handy erscheinen.'
                : 'Senden fehlgeschlagen. Ist ein Thema eingetragen und der Server erreichbar?');
            // no break
        case 'sichern':
            try {
                $datei = basename(sichere());
                weiter('admin.php?seite=einstellungen', "Sicherung erstellt: $datei");
            } catch (Throwable $e) {
                weiter('admin.php?seite=einstellungen', 'Sicherung fehlgeschlagen: ' . $e->getMessage());
            }
            // no break
        case 'aus':
        case 'an':
        case 'loeschen':
            if (!$ids) {
                weiter($zurueck, 'Bitte zuerst Webcams auswählen.');
            }
            if ($aktion === 'loeschen') {
                foreach ($ids as $id) {
                    loesche($id);
                }
                weiter($zurueck, count($ids) . ' gelöscht.');
            }
            foreach ($ids as $id) {
                setzeAktiv($id, $aktion === 'an');
            }
            if ($aktion === 'an') {
                // gleich laden, damit die Bilder sofort in der Slideshow sind
                $cams = array_filter(array_map('webcamPerId', $ids));
                $ok = count(array_filter(ladeWebcams($cams), function (array $s): bool {
                    return in_array($s['status'], ['OK', 'GLEICH'], true);
                }));
                weiter($zurueck, count($ids) . " eingeschaltet, davon $ok mit aktuellem Bild in der Slideshow.");
            }
            weiter($zurueck, count($ids) . ' ausgeschaltet. Sie werden alle ' . AUS_PRUEFEN_TAGE . ' Tage automatisch getestet.');
            // no break
        case 'favorit':
            foreach ($ids as $id) {
                db()->prepare('UPDATE webcams SET favorit = 1 - favorit WHERE id = ?')->execute([$id]);
            }
            weiter($zurueck . (count($ids) === 1 ? '#cam' . $ids[0] : ''));
            // no break
        default:
            weiter('admin.php');
    }
}

if (isset($_GET['export'])) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="webcams-' . date('Y-m-d') . '.txt"');
    echo schreibeTextliste();
    exit;
}
if (isset($_GET['sicherung'])) {
    $datei = basename((string) $_GET['sicherung']);
    $pfad = SICHERUNG_VERZ . '/' . $datei;
    if (!preg_match('/^webcams-[0-9_-]+\.(sqlite|txt)$/', $datei) || !is_file($pfad)) {
        weiter('admin.php?seite=einstellungen', 'Sicherung nicht gefunden.');
    }
    header('Content-Type: ' . (substr($datei, -4) === '.txt' ? 'text/plain; charset=utf-8' : 'application/octet-stream'));
    header('Content-Disposition: attachment; filename="' . $datei . '"');
    header('Content-Length: ' . filesize($pfad));
    readfile($pfad);
    exit;
}

// -----------------------------------------------------------------------------
// Seiten
// -----------------------------------------------------------------------------

$seite = (string) ($_GET['seite'] ?? '');

if ($formular !== null || $seite === 'neu' || $seite === 'bearbeiten') {
    if ($formular === null) {
        $id = (int) ($_GET['id'] ?? 0);
        $cam = $seite === 'bearbeiten' ? webcamPerId($id) : null;
        if ($seite === 'bearbeiten' && !$cam) {
            weiter('admin.php', 'Webcam nicht gefunden.');
        }
        $formular = ['id' => $cam ? $id : 0, 'fehler' => [], 'test' => null, 'veraltet' => false,
                     'd' => $cam ?: ['titel' => '', 'name' => '', 'quelle' => '', 'gruppe' => (string) ($_GET['gruppe'] ?? ''),
                                     'notiz' => '', 'aktiv' => 1]];
    }
    $d = $formular['d'];
    [$typ, ] = zerlegeQuelle($d['quelle'] !== '' ? $d['quelle'] : 'x');
    $url = quelleOhnePrefix($d['quelle']);
    $gruppen = db()->query("SELECT DISTINCT gruppe FROM webcams WHERE gruppe <> '' ORDER BY gruppe")->fetchAll(PDO::FETCH_COLUMN);
    kopf($formular['id'] ? 'Bearbeiten' : 'Hinzufügen');
    ?>
    <h2><?= $formular['id'] ? 'Webcam bearbeiten' : 'Webcam hinzufügen' ?></h2>
    <?php foreach ($formular['fehler'] as $f): ?><div class="meldung fehler"><?= h($f) ?></div><?php endforeach; ?>
    <form method="post" class="formular" id="formular">
      <?= tokenFeld() ?>
      <input type="hidden" name="id" value="<?= (int) $formular['id'] ?>">

      <div class="feld">
        <label for="url">Bild-Adresse (URL)</label>
        <input type="url" id="url" name="url" value="<?= h($url) ?>" required placeholder="https://…/webcam.jpg" autocomplete="off">
        <div class="typen">
          <label><input type="radio" name="typ" value="bild" <?= $typ === 'bild' ? 'checked' : '' ?>> Bild</label>
          <label><input type="radio" name="typ" value="html" <?= $typ === 'html' ? 'checked' : '' ?>> Webseite (Bild darin suchen)</label>
          <label><input type="radio" name="typ" value="mjpeg" <?= $typ === 'mjpeg' ? 'checked' : '' ?>> MJPEG-Videostream</label>
        </div>
        <div class="klein">Platzhalter für Datum/Uhrzeit möglich, z. B. <code>{utc:%H}</code> für die aktuelle UTC-Stunde.</div>
      </div>

      <div class="knoepfe" style="margin-bottom:12px">
        <button type="button" id="testen">🔍 Testen</button>
        <span class="klein" id="teststatus"></span>
      </div>
      <div id="testergebnis"></div>

      <div class="feld">
        <label for="titel">Titel</label>
        <input type="text" id="titel" name="titel" value="<?= h($d['titel']) ?>" required placeholder="z. B. Görlitz – Obermarkt">
      </div>
      <div class="feld">
        <label for="name">Dateiname</label>
        <input type="text" id="name" name="name" value="<?= h($d['name']) ?>" pattern="[a-z0-9][a-z0-9_\-]*" placeholder="wird aus dem Titel gebildet">
        <div class="klein">Nur a–z, 0–9, „-“ und „_“. Wird zum Bildnamen, z. B. <code>goerlitz-obermarkt.jpg</code>.</div>
      </div>
      <div class="feld">
        <label for="gruppe">Gruppe</label>
        <input type="text" id="gruppe" name="gruppe" value="<?= h($d['gruppe']) ?>" list="gruppen" placeholder="z. B. Erzgebirge / Sachsen">
        <datalist id="gruppen"><?php foreach ($gruppen as $g): ?><option value="<?= h($g) ?>"><?php endforeach; ?></datalist>
      </div>
      <div class="feld">
        <label for="notiz">Notiz</label>
        <textarea id="notiz" name="notiz"><?= h($d['notiz']) ?></textarea>
      </div>
      <div class="feld">
        <label for="darstellung">Darstellung in der Slideshow</label>
        <select id="darstellung" name="darstellung">
          <?php foreach (DARSTELLUNGEN as $wert => $text): ?>
            <option value="<?= h($wert) ?>" <?= ($d['darstellung'] ?? '') === $wert ? 'selected' : '' ?>><?= h($text) ?></option>
          <?php endforeach; ?>
        </select>
        <div class="klein">„Ganzes Bild“ empfiehlt sich für Wetterkarten und Grafiken, deren Ränder nicht abgeschnitten werden dürfen.</div>
      </div>
      <div class="feld">
        <label for="ausschnitt">Ausschnitt</label>
        <input type="text" id="ausschnitt" name="ausschnitt" value="<?= h($d['ausschnitt'] ?? '') ?>" placeholder="leer = ganzes Bild" autocomplete="off">
        <div class="klein">Nur einen Teil des Bildes zeigen, z. B. bei 360°-Panoramen. Nach dem Testen den Bereich
          in der Vorschau mit der Maus oder dem Finger aufziehen – oder von Hand eintragen:
          <code>links,oben,rechts,unten</code> in Prozent, z. B. <code>35,10,70,100</code>.</div>
      </div>
      <div class="feld">
        <label><input type="checkbox" name="aktiv" value="1" <?= $d['aktiv'] ? 'checked' : '' ?>> In der Slideshow anzeigen (aktiv)</label>
      </div>
      <?php if ($formular['veraltet']): ?>
      <div class="feld"><label class="warn"><input type="checkbox" name="trotzdem" value="1"> Trotzdem speichern, obwohl das Bild veraltet ist</label></div>
      <?php endif; ?>
      <div class="knoepfe">
        <button class="haupt" name="aktion" value="speichern">Speichern</button>
        <a class="knopf" href="admin.php<?= $formular['id'] ? '#cam' . (int) $formular['id'] : '' ?>">Abbrechen</a>
      </div>
      <p class="klein">Beim Speichern einer neuen Webcam oder einer geänderten URL wird der Download automatisch geprüft.
         Nur wenn er klappt, wird gespeichert – und das Bild erscheint sofort in der Slideshow.</p>
    </form>
    <script>
    (function () {
      var f = document.getElementById('formular'), ergebnis = document.getElementById('testergebnis'),
          status = document.getElementById('teststatus'), titel = f.titel, name = f.name;
      var nameVonHand = name.value !== '';

      function slug(t) {
        return t.toLowerCase().replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss')
                .normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
      }
      titel.addEventListener('input', function () { if (!nameVonHand) name.value = slug(titel.value); });
      name.addEventListener('input', function () { nameVonHand = name.value !== ''; });

      function el(tag, klasse, text) {
        var e = document.createElement(tag);
        if (klasse) e.className = klasse;
        if (text) e.textContent = text;
        return e;
      }
      function zeige(r) {
        ergebnis.innerHTML = '';
        if (r.ok) {
          ergebnis.appendChild(el('div', 'gut', '✔ Bild lässt sich laden: ' + r.format));
          ergebnis.appendChild(el('div', '', 'Aufnahmezeit: ' + r.aufnahme));
          if (r.typ === 'html') ergebnis.appendChild(el('div', 'klein', 'Gefundenes Bild auf der Seite: ' + r.url));
          if (r.veraltet) ergebnis.appendChild(el('div', 'warn', '⚠ Das Bild ist veraltet – die Webcam ist vermutlich außer Betrieb.'));
          if (r.klein) ergebnis.appendChild(el('div', 'warn', 'Hinweis: geringe Auflösung – auf dem Tablet wird das Bild unscharf.'));
          var img = el('img'); img.src = r.vorschau; img.alt = 'Vorschau';
          var box = el('div', 'zuschnitt'); box.appendChild(img);
          ergebnis.appendChild(box);
          ergebnis.appendChild(el('div', 'klein', 'Ausschnitt: Bereich in der Vorschau aufziehen, zum Verschieben im Rahmen ziehen. '
            + 'Mit Seitenverhältnis füllt der Ausschnitt den Bildschirm ohne Beschneiden (16:10 = übliches Tablet).'));
          zuschnitt(box, img);
        } else {
          ergebnis.appendChild(el('div', 'schlecht', '✘ ' + r.fehler));
          ergebnis.appendChild(el('div', 'klein', r.url));
        }
        if (r.vorschlag) {
          var m = r.vorschlag.match(/^(html|mjpeg):(.*)$/);
          var zeile = el('div', '', m[1] === 'html'
            ? 'Die Adresse liefert eine Webseite mit einem Webcam-Bild darin' + (r.gefunden ? ': ' + r.gefunden : '') + '. '
            : 'Die Adresse liefert einen Videostream. ');
          var uebernehmen = function (typ, url, text) {
            var b = el('button', '', text);
            b.type = 'button';
            b.style.margin = '6px 8px 0 0';
            b.onclick = function () { f.querySelector('[name=typ][value=' + typ + ']').checked = true; f.url.value = url; teste(); };
            zeile.appendChild(el('br'));
            zeile.appendChild(b);
          };
          if (r.gefunden) uebernehmen('bild', r.gefunden, 'Bild-Adresse direkt verwenden und testen');
          uebernehmen(m[1], m[2], 'Als ' + (m[1] === 'html' ? 'Webseite' : 'MJPEG-Stream') + ' übernehmen und testen');
          if (r.gefunden) zeile.appendChild(el('div', 'klein',
            'Direkt: ein Download weniger. Als Webseite: funktioniert weiter, falls die Seite die Bild-Adresse ändert.'));
          ergebnis.appendChild(zeile);
        }
      }
      // Ausschnitt in der Vorschau aufziehen → Feld "ausschnitt" (Prozent)
      // Ausschnitt in der Vorschau aufziehen → Feld "ausschnitt" (Prozent).
      // Mit Seitenverhältnis (z. B. 16:10 wie das Tablet) bleibt der Rahmen in diesem Format.
      // Ziehen im Rahmen verschiebt ihn.
      var VERHAELTNISSE = [['frei', 0], ['16:10', 1.6], ['16:9', 16 / 9], ['4:3', 4 / 3], ['3:2', 1.5]];
      function zuschnitt(box, img) {
        var rahmen = el('div', 'rahmen'), feld = f.ausschnitt, w = null, zug = null;
        var verhaeltnis = Number(localStorage.getItem('webcamVerhaeltnis') || 0);
        var leiste = el('div', 'verhaeltnisse', 'Seitenverhältnis: ');
        // Höhe in % für eine Breite in %, damit das Pixelverhältnis stimmt
        function hoeheFuer(breite) { return breite * img.naturalWidth / (verhaeltnis * img.naturalHeight); }
        function rund(z) { return z < 1 ? 0 : z > 99 ? 100 : Math.round(z * 10) / 10; }   // Ränder einrasten
        function setze(neu, insFeld) {
          w = neu;
          if (!w) { rahmen.remove(); return; }
          rahmen.style.left = w[0] + '%'; rahmen.style.top = w[1] + '%';
          rahmen.style.width = (w[2] - w[0]) + '%'; rahmen.style.height = (w[3] - w[1]) + '%';
          box.appendChild(rahmen);
          if (insFeld) feld.value = w.map(function (z) { return Math.round(z * 10) / 10; }).join(',');
        }
        function ausFeld() {
          var z = feld.value.replace(/%/g, '').split(/[\s,;]+/).map(Number);
          setze(z.length === 4 && z.every(function (x) { return x >= 0 && x <= 100; }) && z[2] > z[0] && z[3] > z[1] ? z : null);
        }
        // Rahmen mit Mittelpunkt (mx, my) und Breite b ins Format bringen und ins Bild schieben
        function imFormat(mx, my, b) {
          var h = hoeheFuer(b);
          if (h > 100) { b = b * 100 / h; h = 100; }
          if (b > 100) { h = h * 100 / b; b = 100; }
          var l = Math.min(Math.max(mx - b / 2, 0), 100 - b), o = Math.min(Math.max(my - h / 2, 0), 100 - h);
          return [l, o, l + b, o + h];
        }
        function waehle(v) {
          verhaeltnis = v;
          localStorage.setItem('webcamVerhaeltnis', String(v));
          markiere();
          if (!v || !img.naturalWidth) return;
          // vorhandenen Rahmen ins Format bringen (Höhe behalten), sonst möglichst großer Rahmen in der Mitte
          var b = w ? (w[3] - w[1]) * verhaeltnis * img.naturalHeight / img.naturalWidth : 100;
          setze(w ? imFormat((w[0] + w[2]) / 2, (w[1] + w[3]) / 2, b) : imFormat(50, 50, 100), true);
        }
        function markiere() {
          [].forEach.call(leiste.querySelectorAll('button[data-v]'), function (k) { k.className = Number(k.dataset.v) === verhaeltnis ? 'an' : ''; });
        }
        VERHAELTNISSE.forEach(function (v) {
          var k = el('button', '', v[0]);
          k.type = 'button'; k.dataset.v = v[1];
          k.onclick = function () { waehle(v[1]); };
          leiste.appendChild(k);
        });
        var weg = el('button', '', '✕ ganzes Bild');
        weg.type = 'button';
        weg.onclick = function () { feld.value = ''; setze(null); };
        leiste.appendChild(weg);
        box.parentNode.insertBefore(leiste, box);
        function punkt(ev) {
          var r = box.getBoundingClientRect();
          return [Math.min(100, Math.max(0, (ev.clientX - r.left) / r.width * 100)),
                  Math.min(100, Math.max(0, (ev.clientY - r.top) / r.height * 100))];
        }
        box.addEventListener('pointerdown', function (ev) {
          ev.preventDefault();
          box.setPointerCapture(ev.pointerId);
          var p = punkt(ev);
          var drin = w && p[0] > w[0] && p[0] < w[2] && p[1] > w[1] && p[1] < w[3];
          zug = { start: p, verschieben: drin, alt: w && w.slice() };
        });
        box.addEventListener('pointermove', function (ev) {
          if (!zug) return;
          var p = punkt(ev), s = zug.start, n;
          if (zug.verschieben) {
            var a = zug.alt, b = a[2] - a[0], h = a[3] - a[1];
            var l = Math.min(Math.max(a[0] + p[0] - s[0], 0), 100 - b), o = Math.min(Math.max(a[1] + p[1] - s[1], 0), 100 - h);
            n = [l, o, l + b, o + h];
          } else if (verhaeltnis) {
            // Breite folgt der Maus, Höhe ergibt sich aus dem Format; an den Bildrändern begrenzen
            var rx = p[0] >= s[0] ? 1 : -1, ry = p[1] >= s[1] ? 1 : -1;
            var b2 = Math.max(Math.abs(p[0] - s[0]), Math.abs(p[1] - s[1]) * verhaeltnis * img.naturalHeight / img.naturalWidth);
            b2 = Math.min(b2, rx > 0 ? 100 - s[0] : s[0]);
            var h2 = hoeheFuer(b2), platz = ry > 0 ? 100 - s[1] : s[1];
            if (h2 > platz) { b2 = b2 * platz / h2; h2 = platz; }
            n = [rx > 0 ? s[0] : s[0] - b2, ry > 0 ? s[1] : s[1] - h2, 0, 0];
            n[2] = n[0] + b2; n[3] = n[1] + h2;
          } else {
            n = [Math.min(s[0], p[0]), Math.min(s[1], p[1]), Math.max(s[0], p[0]), Math.max(s[1], p[1])].map(rund);
          }
          if (n[2] - n[0] < 1 || n[3] - n[1] < 1) return;
          setze(n, true);
        });
        box.addEventListener('pointerup', function () { zug = null; });
        feld.addEventListener('input', ausFeld);
        ausFeld();
        markiere();
      }
      function teste() {
        if (!f.url.value) { f.url.focus(); return; }
        status.textContent = 'Lade … (bis zu <?= (int) TIMEOUT * 2 ?> Sekunden)';
        ergebnis.innerHTML = '';
        var daten = new FormData();
        daten.append('aktion', 'testen');
        daten.append('token', f.token.value);
        daten.append('url', f.url.value);
        daten.append('typ', f.querySelector('[name=typ]:checked').value);
        fetch('admin.php', { method: 'POST', body: daten, credentials: 'same-origin' })
          .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
          .then(function (r) { status.textContent = ''; zeige(r); })
          .catch(function (e) { status.textContent = 'Test fehlgeschlagen: ' + e.message; });
      }
      document.getElementById('testen').addEventListener('click', teste);
      <?php if ($formular['test']): ?>zeige(<?= json_encode($formular['test'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>);<?php endif; ?>
    })();
    </script>
    <?php
    fuss();
    exit;
}

if ($seite === 'protokoll') {
    kopf('Protokoll');
    $laeufe = db()->query('SELECT * FROM laeufe ORDER BY start DESC LIMIT 48')->fetchAll();
    $log = is_readable(DATEN_VERZ . '/download.log')
        ? array_slice(file(DATEN_VERZ . '/download.log', FILE_IGNORE_NEW_LINES), -300) : [];
    ?>
    <h2>Download-Läufe</h2>
    <?php if (!$laeufe): ?>
      <div class="meldung warnung">Noch kein Download-Lauf. Ist der Cron-Job eingerichtet? (siehe README)</div>
    <?php else: ?>
    <div style="overflow-x:auto"><table>
      <tr><th>Start</th><th>Dauer</th><th>Webcams</th><th>Aktualisiert</th><th>Unverändert</th><th>Veraltet</th><th>Fehler</th></tr>
      <?php foreach ($laeufe as $l): ?>
      <tr><td><?= h(zeitText((int) $l['start'])) ?></td><td><?= (int) $l['dauer'] ?> s</td><td><?= (int) $l['anzahl'] ?></td>
          <td><?= (int) $l['ok'] ?></td><td><?= (int) $l['gleich'] ?></td><td><?= (int) $l['veraltet'] ?></td><td><?= (int) $l['fehler'] ?></td></tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
    <h2>download.log</h2>
    <pre><?= h(implode("\n", array_reverse($log)) ?: '(leer)') ?></pre>
    <?php
    fuss();
    exit;
}

if ($seite === 'einstellungen') {
    kopf('Einstellungen');
    $thema = (string) einstellung('ntfy_thema', '');
    $server = (string) einstellung('ntfy_server', 'https://ntfy.sh');
    $vorschlag = 'webcam-' . bin2hex(random_bytes(6));
    $letzte = (int) einstellung('letzte_sicherung', '0');
    ?>
    <h2>Benachrichtigungen aufs Handy</h2>
    <form method="post" class="formular" style="margin-bottom:24px">
      <?= tokenFeld() ?>
      <p>Benachrichtigungen kommen über <a href="https://ntfy.sh" target="_blank" rel="noopener">ntfy</a> – eine kostenlose App
         für Android und iPhone, ohne Anmeldung. So geht's:</p>
      <ol>
        <li>App <b>ntfy</b> aus dem App Store bzw. Google Play installieren.</li>
        <li>Hier ein Thema eintragen und speichern. Der Name ist wie ein Passwort: Wer ihn kennt, kann mitlesen.
            Darum einen schwer zu erratenden Namen wählen, z. B. <code><?= h($vorschlag) ?></code>.</li>
        <li>In der App auf <b>+</b> tippen und genau dieses Thema abonnieren.</li>
        <li>„Testnachricht senden“ – sie sollte nach wenigen Sekunden auf dem Handy erscheinen.</li>
      </ol>
      <div class="feld">
        <label for="ntfy_thema">Thema</label>
        <input type="text" id="ntfy_thema" name="ntfy_thema" value="<?= h($thema) ?>" placeholder="<?= h($vorschlag) ?>" autocomplete="off">
        <div class="klein">Leer lassen, um Benachrichtigungen auszuschalten.</div>
      </div>
      <div class="feld">
        <label for="ntfy_server">Server</label>
        <input type="text" id="ntfy_server" name="ntfy_server" value="<?= h($server) ?>">
        <div class="klein">Nur ändern, wenn du einen eigenen ntfy-Server betreibst.</div>
      </div>
      <div class="knoepfe">
        <button class="haupt" name="aktion" value="einstellungen">Speichern</button>
        <?php if ($thema !== ''): ?><button name="aktion" value="testnachricht">Testnachricht senden</button><?php endif; ?>
      </div>
      <p class="klein" style="margin-top:16px">Gemeldet wird – jeweils einmal, mit Entwarnung, wenn's wieder läuft:</p>
      <ul class="klein">
        <li>Der Download läuft nicht: zwischen <?= UEBERWACHUNG_VON ?> und <?= UEBERWACHUNG_BIS ?> Uhr länger als
            <?= MAX_LUECKE_MIN ?> Minuten kein Lauf. Das prüft die Slideshow alle 5 Minuten – das Tablet muss dafür laufen.</li>
        <li>Mehr als die Hälfte der Webcams liefert keine Bilder (z. B. Internet gestört).</li>
        <li>Eine ausgeschaltete Webcam liefert wieder aktuelle Bilder.</li>
        <li>Die automatische Sicherung ist fehlgeschlagen.</li>
      </ul>
    </form>

    <h2>Sicherungen</h2>
    <form method="post" class="formular">
      <?= tokenFeld() ?>
      <p>Alle <?= SICHERUNG_TAGE ?> Tage wird automatisch gesichert: die komplette Datenbank (<code>.sqlite</code>,
         mit Status, Favoriten und Passwort) und die Webcam-Liste als Text (<code>.txt</code>).
         Die letzten <?= SICHERUNG_ANZAHL ?> werden aufbewahrt in <code><?= h(SICHERUNG_VERZ) ?></code>.
         Letzte Sicherung: <?= h(zeitText($letzte ?: null)) ?>.</p>
      <p class="klein">Tipp: Die Sicherungen liegen auf derselben SD-Karte wie die Datenbank. Lade gelegentlich eine
         herunter oder lege <code>SICHERUNG_VERZ</code> in <code>inc/konfig.local.php</code> auf einen USB-Stick oder ein
         Netzlaufwerk (siehe README).</p>
      <div class="knoepfe" style="margin-bottom:12px"><button name="aktion" value="sichern">Jetzt sichern</button></div>
      <?php if ($liste = sicherungen()): ?>
      <div style="overflow-x:auto"><table>
        <tr><th>Datei</th><th>Größe</th><th>Erstellt</th></tr>
        <?php foreach ($liste as $s): ?>
        <tr><td><a href="admin.php?sicherung=<?= rawurlencode($s['datei']) ?>"><?= h($s['datei']) ?></a></td>
            <td><?= max(1, intdiv($s['groesse'], 1024)) ?> KB</td><td><?= h(zeitText($s['zeit'])) ?></td></tr>
        <?php endforeach; ?>
      </table></div>
      <?php else: ?><p class="klein">Noch keine Sicherung vorhanden.</p><?php endif; ?>
    </form>

    <h2>Ausgeschaltete Webcams</h2>
    <p class="klein" style="max-width:760px">Ausgeschaltete Webcams werden alle <?= AUS_PRUEFEN_TAGE ?> Tage automatisch getestet.
       Als „wieder erreichbar“ gilt eine Webcam erst, wenn sie ein aktuelles Bild liefert, das sich vom Bild beim
       Ausschalten unterscheidet – ein gleichbleibendes Störungsbild löst also keine Meldung aus.</p>
    <?php
    fuss();
    exit;
}

// ---- Übersicht ----------------------------------------------------------------

try {
    pruefeDownloadLaeuft();
} catch (Throwable $e) {
    // Benachrichtigung ist Nebensache
}
$filter = (string) ($_GET['filter'] ?? 'alle');
$alle = alleWebcams();
$zahlen = ['alle' => count($alle), 'probleme' => 0, 'aus' => 0, 'favoriten' => 0, 'wieder' => 0];
foreach ($alle as $c) {
    $zahlen['probleme'] += istProblem($c) ? 1 : 0;
    $zahlen['aus'] += $c['aktiv'] ? 0 : 1;
    $zahlen['favoriten'] += $c['favorit'];
    $zahlen['wieder'] += !$c['aktiv'] && $c['pruef_status'] === 'LIEFERT' ? 1 : 0;
}
$liste = array_values(array_filter($alle, function (array $c) use ($filter): bool {
    switch ($filter) {
        case 'probleme':  return istProblem($c);
        case 'aus':       return !$c['aktiv'];
        case 'wieder':    return !$c['aktiv'] && $c['pruef_status'] === 'LIEFERT';
        case 'favoriten': return (bool) $c['favorit'];
        default:          return true;
    }
}));
if ($filter === 'probleme') {   // älteste zuerst
    usort($liste, function (array $a, array $b): int { return ($a['zuletzt_neu'] ?? 0) <=> ($b['zuletzt_neu'] ?? 0); });
}
$gruppen = array_values(array_unique(array_filter(array_column($alle, 'gruppe'))));
$lauf = letzterLauf();

kopf('Übersicht');
if (!$lauf): ?>
  <div class="meldung warnung">Es gab noch keinen Download-Lauf. Ist der Cron-Job eingerichtet? (siehe README)</div>
<?php else:
    $alt = time() - $lauf['start'] > 2 * 3600; ?>
  <p class="lauf<?= $alt ? ' warnung' : '' ?>">
    Letzter Download: <?= h(zeitText($lauf['start'])) ?> –
    <?= $lauf['ok'] ?> aktualisiert, <?= $lauf['gleich'] ?> unverändert, <?= $lauf['veraltet'] ?> veraltet, <?= $lauf['fehler'] ?> Fehler
    <?= $alt ? ' – länger als 2 Stunden her. Läuft der Cron-Job?' : '' ?>
    · <a href="admin.php?seite=protokoll">Protokoll</a>
  </p>
<?php endif; ?>
<?php if ($zahlen['wieder'] && $filter !== 'wieder'): ?>
  <div class="meldung warnung">📷 <?= $zahlen['wieder'] === 1 ? 'Eine ausgeschaltete Webcam liefert' : $zahlen['wieder'] . ' ausgeschaltete Webcams liefern' ?>
    wieder aktuelle Bilder. <a href="admin.php?filter=wieder">Ansehen und einschalten</a></div>
<?php endif; ?>

<div class="werkzeuge">
  <?php foreach (['alle' => 'Alle', 'probleme' => 'Probleme', 'aus' => 'Ausgeschaltet', 'favoriten' => '♥ Favoriten'] as $k => $t): ?>
    <a class="chip<?= $filter === $k ? ' an' : '' ?>" href="admin.php?filter=<?= $k ?>"><?= $t ?> (<?= $zahlen[$k] ?>)</a>
  <?php endforeach; ?>
  <input type="search" id="suche" placeholder="Suchen: Titel, Name, URL …" autocomplete="off">
  <select id="gruppenwahl"><option value="">Alle Gruppen</option>
    <?php foreach ($gruppen as $g): ?><option><?= h($g) ?></option><?php endforeach; ?></select>
</div>
<?php if ($filter === 'probleme'): ?>
  <p class="klein">Webcams mit Fehler, mit veraltetem Bild oder ohne neues Bild seit <?= DEFEKT_TAGE ?> Tagen – die ältesten zuerst.</p>
<?php elseif ($filter === 'wieder'): ?>
  <p class="klein">Ausgeschaltete Webcams, die beim letzten Test wieder ein aktuelles Bild geliefert haben. Prüfe die Vorschau und schalte sie mit „Ein“ wieder ein.</p>
<?php elseif ($filter === 'aus'): ?>
  <p class="klein">Ausgeschaltete Webcams werden alle <?= AUS_PRUEFEN_TAGE ?> Tage automatisch getestet. „⟳ Prüfen“ testet sofort.</p>
<?php endif; ?>

<form method="post" id="sammel" class="sammel">
  <?= tokenFeld() ?>
  <input type="hidden" name="zurueck" value="?filter=<?= h($filter) ?>">
  <label><input type="checkbox" id="alle-waehlen"> alle sichtbaren auswählen</label>
  <span id="anzahl-gewaehlt"></span>
  <button name="aktion" value="laden">Jetzt laden</button>
  <button name="aktion" value="aus">Ausschalten</button>
  <button name="aktion" value="an">Einschalten</button>
  <button name="aktion" value="loeschen" class="gefahr" data-frage="Ausgewählte Webcams wirklich löschen?">Löschen</button>
  <select name="darstellung" aria-label="Darstellung">
    <?php foreach (DARSTELLUNGEN as $wert => $t): ?><option value="<?= h($wert) ?>"><?= h($t) ?></option><?php endforeach; ?>
  </select>
  <button name="aktion" value="darstellung">Darstellung setzen</button>
</form>

<?php if (!$liste): ?>
  <p>Keine Webcams<?= $filter === 'probleme' ? ' mit Problemen 🎉' : '' ?>.</p>
<?php endif; ?>
<div class="raster">
<?php foreach ($liste as $c):
    [$klasse, $text] = statusAnzeige($c);
    // Vorschau: aktuelles Bild, bei ausgeschalteten Webcams das letzte Testbild
    $vorschau = $c['aktiv'] ? $c['datei'] : ($c['pruef_datei'] !== null ? PRUEF_VERZ . '/' . $c['pruef_datei'] : null);
    $bild = $vorschau !== null && is_file(BILD_VERZ . '/' . $vorschau);
    $bildUrl = $bild ? BILD_URL . '/' . implode('/', array_map('rawurlencode', explode('/', $vorschau)))
                       . '?v=' . filemtime(BILD_VERZ . '/' . $vorschau) : '';
    $suche = klein($c['titel'] . ' ' . $c['name'] . ' ' . $c['gruppe'] . ' ' . $c['quelle'] . ' ' . $c['notiz']);
    ?>
  <article class="karte<?= $c['aktiv'] ? '' : ' inaktiv' ?>" id="cam<?= $c['id'] ?>" data-suche="<?= h($suche) ?>" data-gruppe="<?= h($c['gruppe']) ?>">
    <a class="vorschau" href="<?= $bild ? h($bildUrl) : h(quelleOhnePrefix($c['quelle'])) ?>" target="_blank" rel="noopener">
      <?php if ($bild): ?><img src="<?= h($bildUrl) ?>" loading="lazy" alt=""><?php else: ?><span class="leer">kein aktuelles Bild</span><?php endif; ?>
    </a>
    <input type="checkbox" class="auswahl" name="ids[]" value="<?= $c['id'] ?>" form="sammel" aria-label="auswählen">
    <div class="inhalt">
      <h3><?= h($c['titel']) ?><?= $c['favorit'] ? ' <span class="fav">♥</span>' : '' ?></h3>
      <div class="klein"><?= h($c['name']) ?><?= $c['gruppe'] !== '' ? ' · ' . h($c['gruppe']) : '' ?></div>
      <div class="zeile">
        <span class="marke <?= $klasse ?>"><?= $text ?></span>
        <?php if ($c['zuletzt_neu']): ?><span>Aufnahme <?= h(alterText(time() - $c['zuletzt_neu'])) ?></span><?php endif; ?>
      </div>
      <?php if ($c['meldung'] !== '' && $c['status'] !== 'GLEICH'): ?><div class="hinweis"><?= h($c['meldung']) ?></div><?php endif; ?>
      <?php if (!$c['aktiv'] && $c['pruef_status'] !== ''): ?>
        <div class="hinweis<?= $c['pruef_status'] === 'LIEFERT' ? ' gut' : '' ?>">
          <?= $c['pruef_status'] === 'LIEFERT' ? '✔' : '✘' ?> Test <?= h(zeitText($c['pruef_zeit'])) ?>: <?= h($c['pruef_meldung']) ?></div>
      <?php endif; ?>
      <?php if (($c['ausschnitt'] ?? '') !== ''): ?><div class="hinweis klein">✂ Ausschnitt <?= h($c['ausschnitt']) ?> %</div><?php endif; ?>
      <?php if ($c['darstellung'] !== ''): ?><div class="hinweis klein">🖼 <?= h(DARSTELLUNGEN[$c['darstellung']] ?? '') ?></div><?php endif; ?>
      <?php if ($c['notiz'] !== ''): ?><div class="hinweis klein">📝 <?= h($c['notiz']) ?></div><?php endif; ?>
      <div class="klein" style="margin-top:4px">
        <?php if ($c['aktiv']): ?>geprüft: <?= h(zeitText($c['zuletzt_versuch'])) ?>
        <?php else: ?>nächster Test: <?= $c['pruef_zeit'] && AUS_PRUEFEN_TAGE > 0 ? h(date('d.m.', $c['pruef_zeit'] + AUS_PRUEFEN_TAGE * 86400)) : 'beim nächsten Download' ?><?php endif; ?>
      </div>
    </div>
    <form method="post" class="aktionen">
      <?= tokenFeld() ?>
      <input type="hidden" name="ids[]" value="<?= $c['id'] ?>">
      <input type="hidden" name="zurueck" value="?filter=<?= h($filter) ?>">
      <a class="knopf" href="admin.php?seite=bearbeiten&amp;id=<?= $c['id'] ?>">Bearbeiten</a>
      <?php if ($c['aktiv']): ?>
        <button name="aktion" value="laden" title="Jetzt neu laden">⟳ Laden</button>
        <button name="aktion" value="aus">Aus</button>
      <?php else: ?>
        <button name="aktion" value="laden" title="Jetzt testen, ohne einzuschalten">⟳ Prüfen</button>
        <button name="aktion" value="an">Ein</button>
      <?php endif; ?>
      <button name="aktion" value="favorit" title="Favorit"><?= $c['favorit'] ? '♥' : '♡' ?></button>
      <button name="aktion" value="loeschen" class="gefahr" data-frage="„<?= h($c['titel']) ?>“ wirklich löschen?">Löschen</button>
    </form>
  </article>
<?php endforeach; ?>
</div>

<script>
(function () {
  var suche = document.getElementById('suche'), gruppe = document.getElementById('gruppenwahl'),
      karten = [].slice.call(document.querySelectorAll('.karte')), alleWaehlen = document.getElementById('alle-waehlen');

  function filtern() {
    var q = suche.value.toLowerCase().trim(), g = gruppe.value;
    karten.forEach(function (k) {
      var sichtbar = (!q || k.getAttribute('data-suche').indexOf(q) >= 0) && (!g || k.getAttribute('data-gruppe') === g);
      k.style.display = sichtbar ? '' : 'none';
      if (!sichtbar) k.querySelector('.auswahl').checked = false;
    });
    zaehlen();
    try { sessionStorage.setItem('webcamSuche', JSON.stringify([suche.value, gruppe.value])); } catch (e) {}
  }
  function zaehlen() {
    var n = document.querySelectorAll('.auswahl:checked').length;
    document.getElementById('anzahl-gewaehlt').textContent = n ? n + ' ausgewählt:' : '';
  }
  try {
    var gemerkt = JSON.parse(sessionStorage.getItem('webcamSuche') || 'null');
    if (gemerkt) { suche.value = gemerkt[0]; gruppe.value = gemerkt[1]; }
  } catch (e) {}
  suche.addEventListener('input', filtern);
  gruppe.addEventListener('change', filtern);
  alleWaehlen.addEventListener('change', function () {
    karten.forEach(function (k) { if (k.style.display !== 'none') k.querySelector('.auswahl').checked = alleWaehlen.checked; });
    zaehlen();
  });
  document.addEventListener('change', function (e) { if (e.target.classList.contains('auswahl')) zaehlen(); });
  document.getElementById('sammel').addEventListener('submit', function (e) {
    if (!document.querySelectorAll('.auswahl:checked').length) { e.preventDefault(); alert('Bitte zuerst Webcams auswählen.'); }
  });
  filtern();
})();
</script>
<?php
fuss();
