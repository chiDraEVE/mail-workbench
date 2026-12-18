# Trello-Integration

**Sprachen:** [English](trello-integration.md) · Deutsch · [Deutsche README](../README.de.md)

Die Übersicht liest inzwischen Listen und Karten des konfigurierten Trello-
Boards. Das Übertragen ausgewählter Jobs an Trello muss noch implementiert
werden. Zugangsdaten gehören in die von Git ignorierte `.env`-Datei im
Projektverzeichnis, niemals in den Quellcode oder ins Git-Repository.

## API-Key und Token erstellen

1. Melde dich mit dem Trello-Konto an, das die Integration verwenden soll.
2. Öffne die [Trello-App-Verwaltung](https://trello.com/apps/admin) und lege
   eine App für dieses Projekt an. Wähle **My app doesn't use Power-Up
   capabilities**. Dieser App-Typ benötigt keine iframe-Connector-URL und
   unterstützt trotzdem den API-Zugriff. Atlassians Anleitung
   [Managing Apps](https://developer.atlassian.com/cloud/trello/guides/power-ups/managing-apps/)
   beschreibt die Auswahl.
3. Öffne im API-Key/Auth-Bereich der App die Funktion zum Erzeugen eines
   API-Keys. Der Tab heißt je nach Oberfläche **API Key** oder **Trello Auth**.
4. Verwende den **Token**-Link neben dem Key oder folge Atlassians
   [Autorisierungsanleitung](https://developer.atlassian.com/cloud/trello/guides/rest-api/authorization/),
   um für diesen Key ein Token zu erzeugen. Erlaube nur die benötigten Rechte
   `read` und `write`, um das Ziel-Board beziehungsweise die Zielliste zu finden
   und Karten anzulegen. Das Recht `account` wird nicht benötigt. Wähle eine
   passende Laufzeit; nach Ablauf kannst du ein neues Token erstellen.
5. Trage Key und Token in deine lokale `.env`-Datei ein. Behandle das Token wie
   ein Passwort: Es erlaubt Zugriff auf Trello-Daten und Aktionen des
   autorisierenden Kontos. Widerrufe es in Trello, falls es bekannt wird.

Der API-Key identifiziert das Power-Up und reicht allein nicht für den Zugriff
auf ein Konto. Das Token gewährt diesen Zugriff und muss geheim bleiben.
Siehe Atlassians [API-Einführung](https://developer.atlassian.com/cloud/trello/guides/rest-api/api-introduction/)
und [Autorisierungsreferenz](https://developer.atlassian.com/cloud/trello/guides/rest-api/authorization/).

## Lokale Einstellungen speichern

Die Datei `.env.example` im Repository führt die für Phase 5 vorgesehenen
Einstellungen auf:

```dotenv
TRELLO_API_KEY=
TRELLO_API_TOKEN=
TRELLO_BOARD_ID=
```

Falls noch nicht vorhanden, kopiere `.env.example` nach `.env` und trage die
Werte in `.env` ein. Lasse die Beispielwerte leer und committe niemals deine
lokale `.env`-Datei. Python lädt sie bereits mit `python-dotenv`. Die PHP-Seite
verwendet zuerst Apache-Umgebungsvariablen und liest `.env` nur ersatzweise,
wenn der Webserver-Benutzer darauf zugreifen darf. Wenn `.env` privat bleiben
soll, ergänze die drei `TRELLO_*`-Werte mit `SetEnv` in der Apache-vHost-Datei,
wie bereits für die Datenbank. Die PHP-Seite liest diese Einstellungen und
ruft die Listen des Boards dynamisch über die API ab; eine Listen-ID muss
nicht gespeichert werden. Die Board-ID ist Konfiguration, keine Zugangsdaten.

## Kurzer API-Überblick

Die REST-API von Trello verwendet die Basis-URL `https://api.trello.com/1`.
Für die Integration wird voraussichtlich nur ein kleiner Teil davon benötigt:

| Zweck | Methode und Endpunkt |
|---|---|
| Boards des autorisierten Kontos auflisten | `GET /members/me/boards` |
| Ziellisten eines Boards auflisten | `GET /boards/{boardId}/lists` |
| Karte in einer Liste anlegen | `POST /cards` mit `idList`, `name` und `desc` |
| Original-Link zur Stellenanzeige an die Karte hängen | `POST /cards/{cardId}/attachments` mit `url` |
| Karten samt Anhängen aus einer Liste lesen | `GET /lists/{listId}/cards` mit `attachments=true` |

Die Board-ID steht in `.env`; der Listen-Endpunkt liefert die Listen-IDs, die
beim Erstellen einer Karte benötigt werden. So kann die Integration mit
mehreren Listen des Boards arbeiten. Beim Anlegen einer Karte liefert Trello
deren ID und URL zurück. Die
[API-Einführung](https://developer.atlassian.com/cloud/trello/guides/rest-api/api-introduction/)
erläutert Boards, Listen und Karten. Details zu Parametern und Rückgaben stehen
in der offiziellen [Boards API](https://developer.atlassian.com/cloud/trello/rest/api-group-boards/)
und [Cards API](https://developer.atlassian.com/cloud/trello/rest/api-group-cards/).

Beim klassischen API-Key-/Token-Verfahren akzeptiert Trello Key und Token als
Request-Parameter oder in einem OAuth-Autorisierungsheader. Schreibe keine
authentifizierten Request-URLs oder Tokens in Logs. Der Client in Phase 5 soll
die Requests auf ausdrücklich ausgewählte Jobs und die konfigurierte Zielliste
beschränken.

## Geplanter Ablauf im Projekt

Die Job-Übersicht zeigt Listen und Karten des konfigurierten Boards an und
vergleicht Anhang-URLs mit normalisierten Anzeigen-URLs in der Datenbank.
Karten ohne URL-Treffer werden als nicht zugeordnet markiert, aber noch nicht
importiert. Archivierte Listen und Karten sind standardmäßig ausgeblendet und
können über die Archiv-Option eingeblendet werden. Als Nächstes sollst du einen
Job ausdrücklich auswählen können. Die Integration
erstellt daraus eine Trello-Karte mit Titel und relevanten Angaben, hängt den
ursprünglichen Anzeigen-Link an und speichert die zurückgegebene Trello-
Karten-ID, damit derselbe Job später wiedererkannt werden kann. Das Übertragen
von Karten und die nötigen Datenbankänderungen müssen noch umgesetzt werden.
## Karten über Link zuordnen

Im Feld für eine vorhandene Karte kann die vollständige URL wie
`https://trello.com/c/jMgjm9f6/389-software-engineer-thryve-darmstadt`
eingefügt werden. `jMgjm9f6` ist der Trello-Shortlink der Karte; `389` ist die
laufende Kartennummer innerhalb des Boards und nicht die API-Karten-ID. Die
Anwendung löst den Shortlink über die Trello-API auf. Eine API-Karten-ID kann
weiterhin direkt eingegeben werden.

## Aktueller Arbeitsablauf

Die Webseite zeigt Datenbank-Jobs, die noch keiner Trello-Karte zugeordnet
sind. Sie stellt die Karten oder Listen des Boards nicht als Board-Übersicht
dar. Für die Formulare eines Jobs werden offene Listen und Board-Labels von
Trello geladen. Archivierte Karten werden im Hintergrund beim URL-Abgleich
berücksichtigt, damit Jobs mit einer archivierten Karte nicht erneut in der
offenen Zuordnungsliste landen.

Pro Job kann entweder eine vorhandene Karten-ID eingegeben oder eine neue Karte
in einer ausgewählten offenen Liste erstellt werden. Mehrere Datenbank-Jobs
können derselben Trello-Karte zugeordnet sein. Beim Erstellen werden der Jobtitel
als Kartenname, Unternehmen, Ort und Arbeitsmodell als Beschreibung sowie die
bekannten Anzeigen-URLs als Anhänge übernommen. Das Label `möglich` ist
ist optional und standardmäßig nicht ausgewählt; auch alle anderen Labels sind
standardmäßig abgewählt. Die Karte wird direkt in der gewählten Liste
erstellt. Eine Butler-Regel, die beim Hinzufügen einer Karte zur Liste
`Stellenanzeige` ausgelöst wird, sollte daher weiterhin greifen. Das ausgewählte
Label wird außerdem direkt über die API gesetzt und hängt nicht allein von
Butler ab.

Beim Seitenaufruf werden Anhang-URLs der Board-Karten normalisiert und mit den
Anzeigen-URLs in der Datenbank verglichen. Eine automatische Zuordnung erfolgt
nur, wenn alle passenden Anhänge eindeutig auf genau eine Trello-Karte zeigen.
Bei mehreren passenden Karten bleibt der Job zur manuellen Entscheidung offen.
Titel-/Firmen- oder Beschreibungsähnlichkeit wird noch nicht zur Zusammenführung
von Datenbank-Jobs verwendet.

Führe bei einer bestehenden Datenbank einmal
`database/migrations/004_job_trello_cards.sql` aus, bevor du die Zuordnung
verwendest. Bei einer Neuinstallation ist die Tabelle bereits in
`database/schema.sql` enthalten.
## Anzeigen-Links beim Zuordnen

Beim Zuordnen zu einer bestehenden Karte werden die Anzeigen-URLs des Jobs nach
Normalisierung mit den Kartenanhängen verglichen. Fehlende URLs werden ergänzt;
vorhandene Anhänge bleiben zur manuellen Prüfung und Bereinigung bestehen.
Der vorgesehene Kartentitel besteht aus Berufsbezeichnung, Unternehmen und Ort
(leere Angaben werden ausgelassen und die Teile mit „ – “ verbunden). Weicht
dieser Titel vom aktuellen Kartentitel ab, zeigt die Oberfläche beide Titel an
und fragt vor der Zuordnung nach einer Bestätigung. Danach wird der vollständige
vorgesehene Titel auf die Karte gesetzt.

