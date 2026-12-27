# WBCE Watchdog

Admin-Tool für [WBCE CMS](https://wbce.org): prüft die eigene Installation im Hintergrund und meldet sich per Push-Nachricht oder E-Mail, wenn etwas auffällt. Ausgelöst wird es durch normale Seitenaufrufe, ein Cron-Job ist nicht nötig.

*English summary [below](#english).*

**Version:** 0.8.0 · **WBCE:** 1.5+ (getestet mit 1.5.4, 1.6.10 und 1.7.0-DEV) · **Lizenz:** GPL-2.0-or-later

## Was geprüft wird

Jede Prüfung lässt sich einzeln abschalten.

- **Core-Updates:** installierte Version gegen das aktuelle WBCE-Release auf GitHub
- **RSS-Feeds:** neue Beiträge, voreingestellt sind die Sicherheitshinweise im WBCE-Forum
- **Errorlog:** neue Einträge, nach Schweregrad gefiltert; sensible Inhalte werden geschwärzt
- **Benutzergruppen:** geänderte Mitglieder, bei kritischen Gruppen (voreingestellt: Administratoren) mit Sofortmeldung

## Benachrichtigung

- **[ntfy](https://ntfy.sh):** Push aufs Handy, über ntfy.sh oder einen eigenen Server
- **E-Mail:** über die in WBCE eingestellte Mailfunktion

## Mehrere Installationen (Federation)

Eine Installation kann als **Hub** andere als **Satelliten** abfragen und deren Ereignisse gesammelt melden. Der Reiter „Satelliten“ zeigt Zustand, Verlauf (48 Stunden bis 1 Jahr), Verfügbarkeit und Ausfälle, dazu einen Link zur Anmeldeseite jedes Satelliten. Forumsbeiträge meldet der Hub nur einmal, auch wenn mehrere Satelliten sie finden.

Der Verlauf ist so fein wie das Abfrage-Intervall und ersetzt keine minutengenaue Erreichbarkeitsmessung.

## Installation

1. `wbce_watchdog_0.8.0.zip` aus dem [aktuellen Release](https://github.com/Beachbone/wbce_watchdog/releases/latest) laden. Bitte nicht „Source code (zip)“ verwenden: Dort liegen die Dateien in einem Unterordner.
2. Im Backend unter *Erweiterungen → Module* hochladen.
3. *Admin-Tools → WBCE Watchdog* öffnen, unter *Einstellungen* einen Benachrichtigungskanal einrichten und im Reiter *Status* eine Testnachricht senden.

Updates laufen auf demselben Weg. Eine ausführliche Anleitung liegt dem Modul bei (`docs/watchdog-guide.html`, im Tool über den Hilfe-Knopf erreichbar).

## Voraussetzungen

- ausgehende Verbindungen per cURL oder `allow_url_fopen`
- PHP-Erweiterung SimpleXML für die RSS-Feeds
- Core-Modul `errorlogger` für die Errorlog-Prüfung

## Gut zu wissen

- Geprüft wird nur, wenn die Website aufgerufen wird. Ohne Besucher entstehen Lücken.
- Externe Verbindungen: GitHub-API, die eingetragenen Feeds, der ntfy-Server (falls aktiviert) sowie Hub und Satelliten untereinander.
- Wer ein ntfy-Topic kennt, kann mitlesen. Deshalb einen langen, zufälligen Namen wählen oder das Topic mit Zugangs-Token schützen.

## Fehler und Wünsche

Bitte als [Issue](https://github.com/Beachbone/wbce_watchdog/issues) melden.

---

## English

Admin tool for WBCE CMS that checks an installation in the background, triggered by normal page views (no cron job), and notifies you via ntfy and/or e-mail about:

- available core updates
- new posts in RSS feeds (default: WBCE security advisories)
- new errorlog entries (filtered by severity, sensitive content redacted)
- changes to critical user groups

One installation can act as a **hub** and monitor others as **satellites**, including status history and availability.

**Install:** download `wbce_watchdog_0.8.0.zip` from the [latest release](https://github.com/Beachbone/wbce_watchdog/releases/latest) (not "Source code") and upload it under *Add-ons → Modules*. The backend is available in German and English, the bundled guide in German only.

## Lizenz / License

WBCE Watchdog – Copyright (C) 2026 Jürgen Auerbach

This program is free software; you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation; either version 2 of the License, or (at your option) any later version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.

Vollständiger Lizenztext / full license text: [LICENSE.txt](LICENSE.txt)
