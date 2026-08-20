# Werkstatt-Mailbox

Übungsumgebung für den Beruf Medientechnolog:in Druck: Die Lernenden gründen eine
fiktive Druckerei und bearbeiten die Posten der Werkstatt über ein simuliertes
Mailprogramm. Die Gegenüber (Kundinnen, Lieferanten, Maschinenvertreter) antworten
per Gemini-API.

* `index.html` – Anwendung für die Lernenden
* `admin.html` – **Backend für die Lehrperson**: Klassen-IDs anlegen und die
  Aufgabentexte/Prompts der Posten anpassen
* `api/` – PHP-Schnittstelle (PHP 8.1+, SQLite, keine weiteren Abhängigkeiten)
* `content/` – Standardinhalte: Mailvorlagen, Personen, Maschinen, Papierpreise
* `db/` – SQLite-Datenbank (wird beim ersten Aufruf automatisch angelegt)

## Installation

1. Alle Dateien auf einen Webspace mit PHP 8.1+ und aktiviertem SQLite laden.
2. Sicherstellen, dass `db/` und `uploads/` vom Webserver beschreibbar sind.
3. `admin.html` im Browser öffnen und **sofort das Backend-Passwort setzen** –
   solange keines gesetzt ist, könnte es jemand anderes tun.
4. Erste Klasse anlegen (siehe unten).
5. Prüfen, dass `db/werkstatt.db` nicht über den Browser abrufbar ist. Die
   mitgelieferte `db/.htaccess` erledigt das auf Apache; bei anderen Servern
   entsprechend in der Serverkonfiguration sperren.

Alternativ lässt sich das Backend-Passwort fix hinterlegen. Dazu im Wurzelverzeichnis
eine `config.local.php` anlegen (wird nicht ins Git-Repo eingecheckt):

```php
<?php
define('ADMIN_PASSWORD', 'ein-langes-passwort');
```

Ist diese Konstante gesetzt, hat sie Vorrang und die Passwortänderung im Backend
ist deaktiviert.

## Backend für Lehrpersonen (`admin.html`)

### Klassen

Beim Anlegen einer Klasse werden festgelegt:

| Feld | Bedeutung |
|---|---|
| Klassen-ID | Erhalten die Lernenden zum Anmelden, z. B. `BBZB-MT-2026A`. 3–32 Zeichen (Buchstaben, Ziffern, `.`, `-`, `_`) |
| Name der Lehrperson | Erscheint in der Klassenansicht |
| Passwort | Für die Klassenansicht (`teacher-view`), mindestens 8 Zeichen |
| Gemini-API-Key | Pro Klasse. Ohne Key erhalten die Lernenden beim Absenden einen Hinweis, dass kein KI-Zugang hinterlegt ist |

Der API-Key wird nie an den Browser zurückgegeben. Beim Bearbeiten bleibt das Feld
leer: leer speichern entfernt den Key, ein neuer Wert ersetzt ihn.

Beim Löschen einer Klasse werden auch alle Lernenden, Mailverläufe und
Aufgabenanpassungen dieser Klasse entfernt. Zur Sicherheit muss die Klassen-ID
eingetippt werden.

### Wartezeit auf Antworten

Antworten der Figuren treffen nicht sofort ein, sondern nach einer zufälligen
Zeitspanne – standardmässig 20 bis 60 Sekunden. Das Postfach wirkt dadurch wie ein
echtes: Die Lernenden schicken eine Mail weg und arbeiten weiter, statt auf eine
Antwort in zwei Sekunden zu starren. Im Mailverlauf steht solange «… schreibt –
die Antwort trifft in Kürze ein», und das Postfach aktualisiert sich von selbst.

Die Spanne ist im Backend einstellbar (0 und 0 stellt sofort zu). Aufgabenmails
beim Starten eines Postens kommen weiterhin ohne Verzögerung.

### Aufgaben & Prompts

Pro Klasse lassen sich die Texte jedes Postens anpassen:

* **Betreff und Starttext** der Mail, welche die Lernenden erhalten
* **Hinweis für Lernende** bei Posten, in denen sie selbst eine Mail schreiben (4, 9)
* **KI-Prompt der Persona** – Rolle und Verhalten der antwortenden Figur
* **KI-Prompt für Rückfragen** – gilt, wenn die erste Antwort aus einer festen
  Liste stammt (Maschinendaten, Papierpreise)
* **Maximale Antworten der KI** – danach wird der Mailverlauf geschlossen
* Bei Posten 12 zusätzlich beide **Varianten** (je nach Hauptmaschine der Lernenden)

In Texten stehen Platzhalter zur Verfügung, die pro lernender Person ersetzt werden:
`{vorname}`, `{nachname}`, `{firmenname}`, `{standort}`. Die Schaltfläche
*Vorschau* zeigt das Ergebnis mit Beispieldaten.

Ausgangspunkt ist immer `content/mailthreads.json`. Gespeichert wird nur, was von
diesem Standard abweicht – *Ganzen Posten auf Standard zurücksetzen* entfernt die
Anpassungen wieder. Die Anpassungen gelten je Klasse; mit *Von anderer Klasse
übernehmen* lassen sie sich in eine neue Klasse kopieren.

Änderungen wirken auf Mails, die **danach** erzeugt werden. Bereits verschickte
Mails bleiben unverändert.

Nicht veränderbar sind Auslöser, Personenzuordnung und Auswertungslogik der Posten
(z. B. die Preisprüfung in Posten 6) – damit der Ablauf der Werkstatt intakt bleibt.

### Hilfe holen: Martin Kipfer

Kommen Lernende mit einer Mail nicht weiter, leiten sie den Mailverlauf über
*An Martin Kipfer weiterleiten* an einen Berufskollegen weiter: Martin Kipfer hat
die Weiterbildung gemeinsam mit ihnen besucht, führt seit über zehn Jahren die
Kipfer Print Solutions AG und hat entsprechend mehr Erfahrung.

Daraus entsteht ein eigener Mailverlauf («WG: …») mit der Frage und dem zitierten
Original – der ursprüngliche Verlauf bleibt unberührt, insbesondere seine
Antwortrunden. Martin antwortet per KI und kennt den fachlichen Hintergrund des
betreffenden Postens. Sein Auftrag ist Hilfe zur Selbsthilfe: einordnen, den
nächsten Schritt zeigen, nachfragen – aber weder Offerte noch Antwortmail
fertig ausformulieren.

Im Prompt-Editor erscheint er als Eintrag *Weiterleitung an Martin Kipfer*. Dort
lassen sich sein Verhalten und sein Wissen zu jedem Posten anpassen – so bestimmen
Sie selbst, wie viel Hilfestellung er gibt.

## API

Alle Aufrufe gehen als POST mit JSON-Body an `api/api.php?action=<aktion>`.

**Lernende:** `login`, `setup`, `upload-logo`, `get-mails`, `send-mail`,
`escalate`, `start-posten`, `teacher-view`

**Backend** (alle ausser `status`, `setup` und `login` mit `admin_token`):
`admin/status`, `admin/setup`, `admin/login`, `admin/logout`,
`admin/change-password`, `admin/classes`, `admin/create-class`,
`admin/update-class`, `admin/delete-class`, `admin/settings`,
`admin/save-settings`, `admin/prompts`, `admin/save-prompts`,
`admin/reset-prompts`, `admin/copy-prompts`

Eine Backend-Anmeldung ist 12 Stunden gültig.
