# Parkplatzmanager

Kostenlose Web-App, mit der eine Wohngemeinschaft ihre Stellplätze untereinander freigibt, bucht und anfragt.
Jede Gemeinschaft betreibt die App auf ihrem **eigenen** Webspace; die Daten liegen nur dort.

*A free web app for sharing parking spaces within a residential community. → [English guide](README.en.md)*

**Funktionen:** Übersicht frei/belegt · Kalender · Buchen und Freigeben · Anfragen an einen Platz oder an alle ·
Push-Benachrichtigungen · optionaler grafischer Grundstücksplan · Deutsch/Englisch

**Herunterladen:** oben rechts auf **Code → Download ZIP**, dann entpacken.

---

## Installation (einmalig, für den Admin)

### Voraussetzungen
- Webspace mit PHP 8.1 oder neuer (`pdo_mysql`, `mbstring`; für Benachrichtigungen auch `openssl` und `curl`)
- eine MySQL- oder MariaDB-Datenbank
- ein SSL-Zertifikat: Die App läuft nur über `https://`
- Apache mit `.htaccess`. Bei anderen Servern musst du den Ordner `inc` und die Dateien `*.md` selbst sperren.

### Schritte
1. Beim Hoster eine **leere MySQL-Datenbank** anlegen und Server, Name, Benutzer und Passwort notieren.
2. Die App gehört in den Hauptordner einer eigenen (Sub-)Domain oder in einen Unterordner.
   **Alle** Dateien per FTP hochladen, auch die versteckten `.htaccess` (im Hauptordner und in `inc`).
3. `https://deine-adresse/install.php` öffnen und das Formular ausfüllen:
   Name der Gemeinschaft, Anzahl der Stellplätze, dein Name, Kontakt für den Datenschutzhinweis, Zeitzone, Datenbank-Daten.
4. Den angezeigten **Admin-Code** notieren (er wird nur einmal gezeigt) und in der App anmelden.
5. Kontrolle: `https://deine-adresse/inc/lib.php` muss „Forbidden“ (403) anzeigen.

### Danach in der App (Menü ☰ → Verwaltung)
1. Auf den eigenen Namen tippen und den eigenen Stellplatz zuordnen.
2. Stellplätze bei Bedarf umbenennen.
3. **Benutzer anlegen** (beliebig viele pro Stellplatz) und über **Einladung teilen** den Code verschicken.
4. Optional **Plan hinzufügen**: Bild wählen (JPG oder PNG, am besten Hochformat), jede Nummer auf ihren Stellplatz ziehen,
   speichern. Das Bild liegt in der Datenbank und ist nur nach der Anmeldung abrufbar.
5. Empfohlen: einen zweiten Admin ernennen.

---

## Verwendung (für alle Bewohner)

### Anmelden und installieren
Einladungslink öffnen oder den Code eingeben. Er gilt 14 Tage für bis zu 5 Geräte.

- **iPhone:** in Safari öffnen → Teilen → „Zum Home-Bildschirm“, dann in der neuen App noch einmal mit demselben Code anmelden.
- **Android:** Menü ☰ → „App installieren“, oder im Browser-Menü „App installieren“ / „Zum Startbildschirm hinzufügen“.

### Die Farben
| Zeichen | Bedeutung |
|---|---|
| grün ✓ | frei gemeldet |
| rot ✕ | belegt |
| orange ? | unbekannt (nicht freigegeben) |

### Eigenen Platz freigeben
„Meinen Platz freigeben“ antippen (oder den eigenen Platz), Zeitraum im Kalender wählen, Stunden auf der Leiste einstellen, **Freigeben**.

Ziehst du eine Freigabe zurück (Menü → Meine Einträge), werden Buchungen anderer in dieser Zeit **storniert** und die Betroffenen informiert.

### Einen Platz buchen oder anfragen
„Platz buchen“ oder einen Stellplatz antippen und den Zeitraum wählen.
- Ist ein Platz frei gemeldet, kannst du ihn sofort buchen (höchstens 31 Tage).
- Sonst kannst du den Besitzer oder alle fragen, auf Wunsch mit Nachricht.
  Wer seinen Platz gibt, tippt bei der Anfrage auf „Meinen Platz geben“ und kann ebenfalls eine Nachricht mitschicken.

Im **Kalender** siehst du die Woche je Stellplatz. Tippe auf einen Tag oder ziehe über mehrere.
Deine Buchungen, Freigaben und Anfragen stehen unter **Meine Einträge**.

### Benachrichtigungen
Jeder schaltet sie auf seinem Gerät unter **Einstellungen** ein; dort gibt es auch eine Testnachricht.
Am iPhone ab iOS 16.4 und nur in der App am Home-Bildschirm.

### Weiteres Gerät, Abmelden
Unter Einstellungen → „Weiteres Gerät“ bekommst du einen Code (24 Stunden gültig).
Beim Abmelden zeigt die App einen Code zum Wiederanmelden (14 Tage gültig).

---

## Betrieb

### Update
Neue Version herunterladen und alle Dateien überschreiben. **`inc/config.php` nicht löschen**, darin stehen die Zugangsdaten.
Diese Datei nie weitergeben oder veröffentlichen. Die Datenbank passt sich selbst an.

### Sicherung
Regelmäßig die Datenbank (beim Hoster, z. B. über phpMyAdmin) und die Datei `inc/config.php` sichern.

### Stellplatz verkauft
Verwaltung → beim Platz **Verkauft**: löscht dessen Benutzer samt Buchungen und Anfragen sowie alle Freigaben und
Buchungen auf dem Platz. Danach die neuen Benutzer anlegen.

### Kein Code mehr
Bewohner bekommen vom Admin einen neuen Code. Kann sich kein Admin mehr anmelden: auf der Anmeldeseite
„Code verloren?“ → „Notzugang öffnen“ und das Datenbank-Passwort eingeben.

### Es kommen keine Benachrichtigungen
Testnachricht in den Einstellungen senden, die Sperren im Handy prüfen und ins PHP-Fehlerprotokoll des Servers schauen.
Der Schlüssel dafür entsteht automatisch (Einträge `vapid_…` in der Tabelle `settings`, nicht löschen).

### Eigene Testversion (optional)
Beta und Live in getrennte Ordner legen und verschiedene Tabellen-Präfixe verwenden (z. B. `parkbeta_` und `park_`).
Liegt die Beta im Unterordner `beta` der Live-Version, kann `install.php` Stellplätze, Plan und Benutzer übernehmen.

---

## Datenschutz
Wer die App betreibt, ist für die Daten verantwortlich. Die eingebaute Datenschutzerklärung ist eine **Vorlage**;
bitte prüfen und ergänzen. Sie ersetzt keine Rechtsberatung. Die App kommt ohne fremde Bibliotheken, Werbung und Tracking aus.

## Lizenz und Autor
[MIT-Lizenz](LICENSE), ohne Gewähr. Entwickelt von [Christoph Puhl](https://www.puhl.ch), umgesetzt mit Claude.ai.
