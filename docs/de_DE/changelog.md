# Änderungsprotokoll Jeedom V4.7

## 4.7.0

>**WICHTIG**
>
>Erstellen Sie vor dem Update eine Sicherungskopie.\
>Jeedom 4.7 läuft unter Debian 11, 12 und 13. Da Debian 11 nicht mehr weiterentwickelt wird, empfehlen wir Ihnen, auf Debian 12 oder 13 umzusteigen.

### Neuheiten

- **Neue Anmeldeseite** mit einer Funktion für **vergessene Passwörter**: Ein Link zum Zurücksetzen des Passworts kann direkt über die Anmeldeseite angefordert werden
- **Audit-Protokoll**: Ein neues Protokoll zeichnet die von und an Benutzern durchgeführten Aktionen auf *(Anmeldungen, Abmeldungen, Änderungen von Passwörtern oder API-Schlüsseln, Anlegen und Löschen von Benutzern…)*
- **Registrierte Geräte**: Ihre Gültigkeitsdauer ist nun einstellbar
- **Debian-Sicherheitsupdates**: Diese können automatisch über „Einstellungen“ → „System“ → „Konfiguration“ → „OS/DB“ installiert werden.
- **Kompatibilität mit Debian 13** *(Trixie)*
- **Hintergrund**: Ein Speichermodus ermöglicht es, die bei einer Bestellung gespeicherten Werte zu reduzieren *(z. B. nur den letzten Tageswert für einen Strom-, Gas- oder Wasserzähler zu behalten)*
- **Grafiken**: neue Version der Grafikbibliothek und zuverlässigere Echtzeit-Aktualisierung *(Zoom beibehalten, Maßstab angepasst)*
- **Plugins**: Neues Fenster zum Hinzufügen von Plugins. Bei einem globalen Update sind die Plugins nicht mehr standardmäßig ausgewählt.
- **Update-Seite**: einheitliche Schaltflächen und Symbole, aktualisierte Update-Benachrichtigung nach jeder Aktion
- **Seite „Gesundheit“**: Überarbeitete Diagnosen und Warnung, falls die ausgewählte Core-Version nicht mehr existiert
- **Plugin-Abhängigkeiten**: Jeedom wartet auf den Abschluss der automatischen Systemaktualisierungen, anstatt einen Fehler zu melden. Bei einer Blockierung steht unter „Einstellungen“ → „System“ → „Konfiguration“ → „OS/DB“ die Schaltfläche „APT entsperren“ zur Verfügung.
- Neue Jeedom-Logos

### Was Sie vor dem Update wissen sollten

- **Text-Info-Widgets**: Der darin enthaltene HTML-Code wird aus Sicherheitsgründen nicht mehr interpretiert. Ein Widget, das formatierten Text anzeigte, kann nun anders aussehen.
- **Widgets mit Bildschaltflächen**: Die Bilder müssen echte Bilder sein, maximal 10 MB groß sein und sich in Jeedom oder unter einer Webadresse befinden
- **API**: Die Berechtigungen des Benutzerprofils gelten nun überall. Ein API-Zugriff mit einem eingeschränkten Profil kann nun dort verweigert werden, wo er zuvor noch zugelassen war.
- **Objekte**: Der Parameter „Anzuzeigender Name“ wurde entfernt
- **Designs**: Korrektur doppelter Widgets in den Hover- und Klickbereichen. Überprüfen Sie die Position Ihrer Widgets in diesen Bereichen
- **Batterie**: Die Statusmeldungen und Meldungen zum Akkustand wurden überarbeitet
- **Entfernt**: System- und Paket-Updates über Jeedom *(ersetzt durch Debian-Sicherheitsupdates)*, das Senden von Verlaufsdaten an InfluxDB und die Unterstützung des Webservers nginx
- **Passwörter**: Die Speicherung wurde verbessert. Die Umstellung erfolgt automatisch bei der nächsten Anmeldung, ohne dass Sie etwas tun müssen.

### Korrekturen

- **Updates**: Jeedom startet nach einem Update immer neu
- **Szenarien**: Eine ungültige Verzögerung in einem „In“-Block führt nicht mehr dazu, dass die Aktionen sofort ausgeführt werden. Korrektur bei Dezimalverzögerungen, beim Abbrechen geplanter Aktionen und bei Auslösern, auf die ein Leerzeichen folgt
- **Variablen und Zusammenfassungen**: Werte und Benachrichtigungen werden korrekt aktualisiert
- **Backups**: Große Cloud-Backups scheitern nicht mehr aus Platzmangel, und das aktuelle Backup wird nicht mehr gelöscht, wenn die maximale Größe erreicht ist
- **Plugin-Abhängigkeiten**: Keine Blockaden mehr, wenn ein Plugin ein anderes installiert oder wenn der Systemplaner angehalten wird
- **Serielle Anschlüsse**: Es werden nur die tatsächlich vorhandenen Geräte angezeigt
- **Externer Zugriff**: Nach der Aktivierung des Jeedom-DNS wird in der Adresse kein „http:“ mehr angezeigt
- **Zwei-Faktor-Authentifizierung**: Der QR-Code wird auf allen Boxen angezeigt
- **Geplante Aufgaben**: Diese werden bei bestimmten Installationen nicht mehr ignoriert
- **Start**: Jeedom startet ordnungsgemäß, auch wenn die Datenbank erst langsam einsatzbereit ist
- **Benutzeroberfläche**: Umfassende Symbolauswahl mit verbesserter Suchfunktion, Sprachnamen in der jeweiligen Landessprache, Dokumentation in Ihrer Sprache, korrekte Darstellung von Apostrophen in den Meldungen
- **Sicherheit**: Mehrere Sicherheitslücken behoben *(Zugriff auf Szenarien und sensible Einstellungen, Befehlsinjektionen, Benutzerdaten, PHP-Sicherheitslücken)*
- Zahlreiche weitere Korrekturen und Optimierungen

>**INFORMATION**
>
>Die vollständige Liste der Änderungen für Entwickler ist in den [Versionshinweise](https://github.com/jeedom/core/blob/master/docs/release-notes.md){:target="_blank"}.
