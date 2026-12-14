# Webcam-Slideshow

Lädt regelmäßig Webcam-Bilder herunter, zeigt sie als Vollbild-Slideshow auf einem Tablet
und lässt sich komplett im Browser verwalten.

| Datei | Zweck |
|---|---|
| `index.php` | Slideshow fürs Tablet |
| `admin.php` | Verwaltung im Browser: hinzufügen (mit Download-Test), bearbeiten, ein-/ausschalten, löschen, Probleme aufräumen, Protokoll |
| `webcam-cli.php` | Download per Cron; Import/Export, Test und Passwort auf der Kommandozeile |
| `inc/webcam.php` | gemeinsamer Kern: Einstellungen, Datenbank, Download |
| `webcams.txt` | Startliste für den ersten Import |

Webcams, Status und Favoriten liegen in einer SQLite-Datenbank (`/var/lib/webcam/webcams.sqlite`).
Sie verträgt gleichzeitige Zugriffe von Slideshow, Verwaltung und Cron-Download, braucht keinen
Datenbankserver und besteht aus einer einzigen Datei. Als Sicherung oder zum Bearbeiten im Editor
lässt sich alles jederzeit als Textliste exportieren und wieder importieren.

## Umstieg von der Version mit bash-Skripten

```sh
# 1. Pakete (php-sqlite3 und php-curl werden neu gebraucht, php-gd nur für Ausschnitte)
sudo apt install php-cli php-sqlite3 php-curl php-gd ffmpeg
sudo systemctl restart apache2          # wichtig: erst danach kennt der Webserver die neuen Pakete
                                        # (bzw. php-fpm neu starten, je nach Webserver)

# 2. Aktuelle Liste und Favoriten sichern – nach /tmp, denn dort darf www-data sie
#    lesen (ins Home-Verzeichnis von pi darf www-data nicht hineinschauen)
cd /var/www/html/webcam
cp webcams.txt /tmp/webcams-alt.txt
cp favorites.txt /tmp/favorites-alt.txt      # falls vorhanden
chmod a+r /tmp/webcams-alt.txt /tmp/favorites-alt.txt

# 3. Neue Dateien holen (git pull oder kopieren): index.php, admin.php, webcam-cli.php, inc/

# 4. Datenverzeichnis anlegen; Bilder gehören künftig dem Webserver-Benutzer
sudo mkdir -p /var/lib/webcam
sudo chown www-data: /var/lib/webcam
sudo chown -R www-data: bilder

# 5. Liste und Favoriten übernehmen
sudo -u www-data php webcam-cli.php import /tmp/webcams-alt.txt /tmp/favorites-alt.txt

# 6. Cron umstellen: alten Eintrag (webcam-download.sh) mit "crontab -e" löschen, dann:
echo '*/30 6-20 * * * www-data php /var/www/html/webcam/webcam-cli.php download >/dev/null 2>&1' \
  | sudo tee /etc/cron.d/webcam

# 7. Erster Lauf von Hand
sudo -u www-data php webcam-cli.php download

# 8. Alte Dateien entfernen (erst, wenn die Slideshow wieder Bilder zeigt)
cd /var/www/html/webcam
rm -f webcam-download.sh webcam-verwalten.sh webcam-funktionen.sh webcams.status webcams.txt.bak favorites.txt
sudo rm -f bilder/titel.tsv /var/log/webcam-download.log
rm -f /tmp/webcams-alt.txt /tmp/favorites-alt.txt
```

Wer stattdessen neu geklont und die alte Installation umbenannt hat (z. B. nach `webcam-alt`),
löscht in Schritt 8 nur `bilder/titel.tsv`, das Log und die Kopien in `/tmp`, und danach das alte
Verzeichnis komplett: `sudo rm -rf /var/www/html/webcam-alt`.

Danach `http://<server>/webcam/admin.php` öffnen und beim ersten Aufruf ein Passwort festlegen.
`/var/log/webcam-download.log` wird nicht mehr gebraucht. Das Protokoll steht jetzt in
`/var/lib/webcam/download.log` und in der Verwaltung unter „Protokoll“.

**Wichtig:** `webcam-cli.php` immer als `www-data` aufrufen (`sudo -u www-data php …`). Als root
verweigert das Skript den Start. Sonst gehörten Datenbank und Bilder root, und Webserver bzw.
Cron-Job dürften sie nicht mehr ändern.

## Verwaltung im Browser (`admin.php`)

* **Hinzufügen:** URL eintragen und „Testen“ drücken. Angezeigt werden eine Vorschau, Format,
  Auflösung und Aufnahmezeit. Liefert die Adresse eine Webseite oder einen Videostream, schlägt der
  Test die passende Einstellung vor und übernimmt sie per Klick. Der Dateiname entsteht automatisch
  aus dem Titel. Beim Speichern wird der Download **immer** geprüft. Nur wenn er klappt, wird die
  Webcam eingetragen, und ihr Bild erscheint sofort in der Slideshow. Bei veralteten Bildern ist
  eine ausdrückliche Bestätigung nötig.
* **Probleme:** Webcams mit Fehler, mit veraltetem Bild oder ohne neues Bild seit 2 Tagen,
  die ältesten zuerst. Mit „alle auswählen“ → „Ausschalten“ oder „Löschen“ lassen sie sich in einem
  Rutsch aufräumen.
* **Ausgeschaltet** bleiben Webcams gespeichert und lassen sich mit „Ein“ zurückholen.
* Suche und Gruppenfilter, „⟳ Laden“ für einen sofortigen Download, ♥ für Favoriten.
* **Protokoll:** die letzten Download-Läufe und `download.log`. Ist der letzte Lauf länger als
  2 Stunden her, warnt die Übersicht („Läuft der Cron-Job?“).
* **Export** lädt alle Webcams als Textliste herunter (Sicherung).
* **Darstellung pro Webcam:** „Wie am Tablet eingestellt“, „Immer ganzes Bild (nie beschneiden)“
  oder „Immer bildschirmfüllend“. Für Wetterkarten empfiehlt sich „ganzes Bild“, damit Legende und
  Ränder nicht abgeschnitten werden. Für viele Webcams auf einmal: Gruppe wählen → „alle sichtbaren
  auswählen“ → „Darstellung setzen“.
* **Ausschnitt pro Webcam:** nur einen Teil des Bildes zeigen, z. B. bei 360°-Panoramen. Nach
  „Testen“ den Bereich in der Vorschau aufziehen (im Rahmen ziehen verschiebt ihn). Mit einem
  Seitenverhältnis wie 16:10 (übliches Tablet) behält der Rahmen dieses Format und füllt den
  Bildschirm später ohne Beschneiden. Gespeichert wird `links,oben,rechts,unten` in
  Prozent. Der Ausschnitt wird beim Download zugeschnitten. Braucht die PHP-Erweiterung GD:
  `sudo apt install php-gd`, danach den Webserver neu starten.
* **Ausgeschaltete Webcams** werden alle 7 Tage automatisch getestet. „⟳ Prüfen“ testet sofort.
  Beim Ausschalten wird das letzte Bild als Vergleich aufbewahrt. „Wieder erreichbar“ gilt nur bei
  einem aktuellen Bild, das sich davon unterscheidet; ein gleichbleibendes Störungsbild zählt nicht.
  Die Übersicht weist auf solche Webcams hin, mit Vorschau. „Ein“ schaltet sie ein und lädt sofort
  das aktuelle Bild.

## Benachrichtigungen aufs Handy

Unter **Einstellungen** in der Verwaltung lässt sich [ntfy](https://ntfy.sh) einrichten: kostenlose App
für Android und iPhone, ohne Konto. Gemeldet wird jeweils einmal, mit Entwarnung, wenn es wieder läuft:

* **Der Download läuft nicht:** zwischen 8 und 21 Uhr länger als 2 Stunden kein Lauf. Ein
  ausgefallener Cron-Job kann sich nicht selbst melden. Deshalb prüft das die Slideshow bei ihrer
  Abfrage alle 5 Minuten, und das Tablet muss dafür laufen.
* **Viele Webcams ausgefallen:** mehr als die Hälfte liefert keine Bilder, z. B. weil das Internet
  gestört ist.
* **Webcam wieder erreichbar:** eine ausgeschaltete Webcam liefert wieder aktuelle Bilder.
* **Sicherung fehlgeschlagen.**

Uhrzeiten und Grenze anpassen (passend zum Cron-Zeitplan) in `inc/konfig.local.php`:
`UEBERWACHUNG_VON`, `UEBERWACHUNG_BIS`, `MAX_LUECKE_MIN`.

## Sicherungen

Alle 7 Tage legt der Download-Lauf automatisch eine Sicherung an: eine vollständige Kopie der
Datenbank (`.sqlite`, mit Status, Favoriten, Einstellungen und Passwort) und die Webcam-Liste als
Text (`.txt`). Die letzten 8 bleiben erhalten, standardmäßig in `/var/lib/webcam/sicherungen`. Unter
**Einstellungen** gibt es „Jetzt sichern“ und die Sicherungen zum Herunterladen.

Weil die Sicherungen sonst auf derselben SD-Karte liegen, lohnt sich ein anderer Speicherort,
z. B. ein USB-Stick:

```php
// inc/konfig.local.php
define('SICHERUNG_VERZ', '/media/usbstick/webcam-sicherungen');   // www-data braucht Schreibrechte
```

**Wiederherstellen** einer Datenbank-Sicherung:

```sh
sudo cp /var/lib/webcam/sicherungen/webcams-JJJJ-MM-TT_HHMMSS.sqlite /var/lib/webcam/webcams.sqlite
sudo rm -f /var/lib/webcam/webcams.sqlite-wal /var/lib/webcam/webcams.sqlite-shm
sudo chown www-data: /var/lib/webcam/webcams.sqlite
```

Eine Text-Sicherung lässt sich in eine leere Datenbank importieren:
`sudo -u www-data php webcam-cli.php import DATEI` (siehe Kommandozeile).

## Kommandozeile

```sh
sudo -u www-data php webcam-cli.php download             # alle aktiven Webcams laden (Cron)
sudo -u www-data php webcam-cli.php test URL             # Download testen
sudo -u www-data php webcam-cli.php export > sicherung.txt
sudo -u www-data php webcam-cli.php import sicherung.txt # vorhandene Namen werden übersprungen
sudo -u www-data php webcam-cli.php passwort             # Passwort der Verwaltung neu setzen
```

Textformat: eine Webcam pro Zeile, `name  quelle  Titel`. `# --- Gruppe ---` beginnt eine
Gruppe, `#aus DATUM …` markiert ausgeschaltete Webcams, Kommentarzeilen direkt darüber werden zur
Notiz. Quellen mit `html:` (Bild aus Webseite) oder `mjpeg:` (Videostream) davor sind möglich,
ebenso Platzhalter wie `{utc:%H}` für die aktuelle UTC-Stunde.

## Veraltete und defekte Webcams

Bei jedem Download wird die Aufnahmezeit ermittelt: aus dem `Last-Modified`-Datum des Servers,
ersatzweise aus den EXIF-Daten. Aufnahmen, die älter als 24 Stunden sind, kommen nicht in die
Slideshow. Ändert sich ein Bild trotz alter Zeitangabe zwischen zwei Läufen, geht nur die Uhr der
Kamera falsch, und das Bild wird normal gezeigt. Bilder, die sich 24 Stunden nicht ändern,
verschwinden ebenfalls aus der Slideshow. In der Slideshow zeigt „Stand“ die echte Aufnahmezeit.

## Slideshow (`index.php`)

* Tippen rechts/links oder Wischen: nächstes/vorheriges Bild
* Tippen in die Mitte: Steuerung (Pause, ♥ Merken, ★ nur Favoriten, Darstellung, Neu mischen,
  Vollbild, ⚙ Verwaltung)
* Darstellung **Auto**: Das Bild füllt den Bildschirm, wenn dabei höchstens 10 % abgeschnitten
  würden. Sonst wird es ganz und maximal groß gezeigt, mit unscharfem Bildhintergrund an den
  Rändern. Alternativ fest **Ganzes Bild** oder **Füllen**.
* Keine Wiederholungen: Jedes Bild kommt pro Durchlauf genau einmal, in zufälliger Reihenfolge.
  Beim Wechsel zum nächsten Durchlauf stehen die zuletzt gezeigten Bilder nicht am Anfang. Ein Bild
  kommt frühestens nach `WIEDERHOLUNG_MIN` Minuten (Standard 60) wieder, höchstens aber mit einem
  Drittel Durchlauf Abstand, damit die Reihenfolge abwechslungsreich bleibt. Bei 180 Webcams und
  20 Sekunden pro Bild dauert ein Durchlauf eine Stunde, und dazwischen liegen mindestens
  20 Minuten.

## Einstellungen

Standardwerte stehen oben in `inc/webcam.php`. Eigene Werte gehören in `inc/konfig.local.php`
(wird von Updates nicht überschrieben), z. B.:

```php
<?php
define('ANZEIGE_SEKUNDEN', 30);   // Anzeigedauer pro Bild
define('WIEDERHOLUNG_MIN', 60);   // Bild frühestens nach 60 Minuten wieder zeigen
define('MAX_ALTER_MIN', 720);     // Bilder schon nach 12 Stunden als veraltet behandeln
define('DEFEKT_TAGE', 3);         // erst nach 3 Tagen ohne neues Bild unter „Probleme“
define('AUS_PRUEFEN_TAGE', 7);    // ausgeschaltete Webcams so oft testen (0 = nie)
define('SICHERUNG_TAGE', 7);      // automatische Sicherung so oft (0 = nie)
define('SICHERUNG_ANZAHL', 8);    // so viele Sicherungen aufbewahren
```
