# zipextract

SeedDMS-Extension: packt ein ZIP-Dokument in einen Unterordner mit
dem Namen des ZIPs aus (`archiv.zip` im Ordner `Belege` →
`Belege/archiv/`). Jede Datei im ZIP wird ein eigenes Dokument,
jedes Verzeichnis ein Unterordner. Gegenstück zu
[folderzip](https://github.com/klpgo/FolderZip).

## Installation

`zipextract/` nach `<seeddms-webroot>/ext/` legen (oder das ZIP über
den Extension Manager hochladen), dann in
**Admin Tools → Extension Manager** aktivieren.

Voraussetzung ist die PHP-Erweiterung `zip` (ZipArchive). Sie wird
auch von folderzip gebraucht und ist im Image `usteinm/seeddms`
vorhanden.

## Benutzung

In der Ordneransicht steht bei jedem ZIP-Dokument in der
Aktionsspalte ein zusätzliches Archiv-Icon (neben Löschen,
Bearbeiten usw.). Es erscheint nur, wenn man im Ordner
Schreibrechte hat.

Ein Klick öffnet eine Vorschau:

- Ziel-Ordner, Anzahl Dateien, Gesamtgröße ausgepackt, Unterordner
  (und welche davon schon existieren)
- jede Datei mit dem Dokumentnamen, den sie bekommen wird
- Hinweis bei Namen, die es im Zielordner schon gibt
- was übersprungen wird und warum

Erst **Auspacken** legt die Dokumente an. Danach folgt eine
Ergebnisseite mit Link zurück in den Ordner. Die ZIP-Datei selbst
bleibt erhalten und kann danach normal gelöscht werden.

### Regeln

- **Zielordner**: Unterordner mit dem Dokumentnamen des ZIPs (ohne
  `.zip`) im Ordner des ZIPs. Gibt es ihn schon, wird er ergänzt.
  Enthält das ZIP selbst genau einen obersten Ordner mit diesem
  Namen (z. B. ein rekursiver Download aus folderzip), wird er
  nicht doppelt verschachtelt: aus `archiv.zip` mit `archiv/…` wird
  `Belege/archiv/…`, nicht `Belege/archiv/archiv/…`.

- **Dokumentname** = Dateiname ohne Endung (`Rechnung 2026-11.pdf` →
  `Rechnung 2026-11`). Das ist genau umgekehrt zu folderzip, ein
  mit folderzip heruntergeladenes ZIP ergibt also wieder dieselben
  Namen. Mit der Einstellung „Dateiendung im Dokumentnamen
  behalten“ bleibt die Endung im Namen.
- **Unterordner**: Verzeichnisse im ZIP werden zu Unterordnern.
  Gibt es einen gleichnamigen Unterordner schon, wird er
  weiterverwendet (sofern man darin Schreibrechte hat).
- **Gleiche Namen**: Sind doppelte Dokumentnamen in den
  SeedDMS-Einstellungen nicht erlaubt (Standard), werden Dateien,
  deren Dokumentname im Zielordner schon existiert, übersprungen –
  nichts wird überschrieben. Ein zweites Auspacken desselben ZIPs
  legt also nichts doppelt an.
- **Reihenfolge**: Die neuen Dokumente werden ans Ende des Ordners
  gestellt, alphabetisch nach Pfad.
- **Kommentar** jedes neuen Dokuments und Ordners:
  `Ausgepackt aus "archiv.zip"`.
- Dokumente werden **ohne Workflow** angelegt (Status freigegeben),
  wie beim normalen Hochladen ohne Prüfer/Freigeber.
- Dateinamen alter Windows-ZIPs (ohne UTF-8-Kennzeichen, z. B.
  `Übersicht.txt` aus dem Explorer) werden korrekt umgewandelt.

### Ausgelassen bzw. übersprungen

- Systemdateien: `__MACOSX/`, `.DS_Store`, `Thumbs.db`,
  `desktop.ini`, versteckte Dateien (`.xyz`) – ohne Nachfrage
- Einträge mit `..` im Pfad (Schutz vor „Zip Slip“)
- verschlüsselte Einträge
- Office-Dateien (`.docx`, `.xlsx` …) sind intern auch ZIPs, bekommen
  aber kein Auspacken-Icon: Entscheidend ist die Endung `.zip`.

## Einstellungen

Admin Tools → Extension Manager → zipextract → Zahnrad-Symbol:

- **Max. Anzahl Dateien pro ZIP** (Standard: 500)
- **Max. Gesamtgröße ausgepackt in MB** (Standard: 500). Wird auch
  beim Auspacken selbst überwacht, nicht nur anhand der Angaben im
  ZIP (Schutz vor „ZIP-Bomben“).
- **Ohne eigenen Unterordner direkt in den Ordner des ZIP
  auspacken** (Standard: aus) – das Verhalten von Version 1.0.0
- **Dateiendung im Dokumentnamen behalten** (Standard: aus)

## Details

- Volltextsuche: Die neuen Dokumente werden direkt in den
  Volltextindex aufgenommen. Klappt das nicht, holt der nächste
  Indexlauf sie nach (die Ergebnisseite weist dann darauf hin).
- Benachrichtigungen an Beobachter des Ordners werden nicht
  verschickt.
- Jedes Auspacken und jede übersprungene Datei steht im SeedDMS-Log
  (`zipextract: …`).
- Die Seite ist schlichtes HTML mit eigenem Stylesheet und ohne
  JavaScript (wie bei dropfolderdelete), damit die
  Content-Security-Policy von SeedDMS nicht im Weg steht.
- Entwickelt für SeedDMS 6.0.x im Docker-Image `usteinm/seeddms`,
  PHP 8.x.

## Lizenz

GPL-2.0, siehe `LICENSE`.
