# Benachrichtigungen

werkbuch sagt Personen Bescheid, wenn sich etwas an ihrer Arbeit tut: im **Verlauf** der App und, wenn gewünscht, **per Mail**. Listen, Item-Seiten und der Verlauf folgen außerdem den Änderungen anderer **live**, ohne Neuladen. Über die API sind Benachrichtigungen und Einstellungen `GET /api/v1/notifications` und `GET /api/v1/notification-preferences`.

## Wer benachrichtigt wird

| Ereignis | Wer davon erfährt | Mail standardmäßig |
|---|---|---|
| Zugewiesen | Die Person, der das Item jetzt zugewiesen ist, auch wenn das Item zugewiesen angelegt wird | an |
| Erwähnt | Wer in einer Beschreibung, einer Rich-Text-Property oder einem Kommentar neu erwähnt wird, auch beim Bearbeiten eines Kommentars | an |
| Neuer Kommentar | Die Beobachter des Items | an |
| Statuswechsel | Die Beobachter des Items | aus |
| Sonstige Änderungen | Die Beobachter des Items: Titel, Beschreibung, Priorität, Daten, Labels, Properties, Typ, Eltern-Item, Relationen, Dateien und eine Zuweisung an jemand anderen | aus |
| Fällig oder überfällig | Die Person, der ein Item zugewiesen ist, jeden Morgen (siehe [Erinnerungen](#erinnerungen)) | an |
| Zurückstellung beendet | Einmal, am Morgen seines Tages, die Person, der ein [zurückgestelltes Item](/de/concepts/work-items#zuruckstellen) zugewiesen ist; ohne Assignee, oder wenn er ein Bot ist, wer es angelegt hat | aus |
| Neues Item im Projekt | Nur der Lead des Projekts | aus |
| Vorlage fehlgeschlagen | Der Lead des Projekts und wer die Vorlage angelegt hat, wenn ein Lauf nach Zeitplan oder mit **Jetzt ausführen** scheitert (siehe [Vorlagen](/de/concepts/templates#fehler-und-protokoll)) | aus |
| Webhook abgeschaltet | Jede aktive Person mit Org-Rolle Admin, wenn das System einen [Webhook](/de/webhooks#abgeschaltet-und-wieder-an) abschaltet, der 24 Stunden lang gescheitert ist | aus |
| Eigenmächtiger Merge | Jede aktive Person mit Org-Rolle Admin, wenn die GitHub-App den Basis-Branch eines Projekts außerhalb eines Merges von werkbuch ändert (alle Stränge des Projekts pausieren, bis ein Admin des Projekts bestätigt) | an |

Wer ein Item beobachtet, steht unter [Work Items](/de/concepts/work-items#beobachten). Dazu gilt:

- **Der Lead** eines Projekts zählt als Beobachter jedes Items des Projekts, außer er hat dieses Item abbestellt.
- **Wer ein Item abbestellt hat,** erfährt davon nur, wenn er darin erwähnt wird oder es ihm zugewiesen wird.
- **Nie die Person, die die Änderung gemacht hat**, auch nicht über eine Erwähnung oder Zuweisung an sich selbst, und nicht die Person, deren Statuswechsel eine [Automatisierung](/de/concepts/automations) auslöste oder die bei einer Vorlage **Jetzt ausführen** gedrückt hat. Nie Bots, deaktivierte Konten oder Konten, die das Projekt nicht mehr sehen.
- **Ein Eintrag je Person und Änderung.** Treffen mehrere Ereignisse zusammen (du wirst in einem Kommentar zu einem Item erwähnt, das du beobachtest), bekommst du das stärkste: erwähnt, dann zugewiesen, dann Kommentar, Statuswechsel, sonstige Änderungen, fällig, neues Item. Sind für das stärkste bei dir beide Kanäle aus, zählt das nächste.
- **Keine Benachrichtigung** für Archivieren, Wiederherstellen oder Löschen eines Items, für Beobachten, Reaktionen, einen gelöschten Kommentar oder eine Änderung der manuellen Reihenfolge, und keine für das Zurückstellen eines Items oder das Aufheben: der Tag, an dem es endet, hat eine eigene Benachrichtigung. Bekommen Items durch einen Workflow-Wechsel einen anderen Status, wird auch niemand benachrichtigt; die History des Items zeigt den Zug. Ebenso bei den nächtlichen Automatisierungen (Auto-Archiv, Auto-Close und sein Kommentar, auch ein Eltern-Item, das Auto-Close über „Eltern schließen“ schließt). [Wiki-Seiten](/de/concepts/wiki) benachrichtigen niemanden, auch keine Person, die in ihnen erwähnt wird.

Der Zugriff wird dreimal geprüft: wenn die Benachrichtigung entsteht, wenn du sie liest und wenn eine Mail rausgeht. Wer den Zugriff auf ein Projekt verliert, sieht ab dann keine seiner Benachrichtigungen mehr, auch die alten nicht; mit dem Zugriff kommen sie zurück. Eine Benachrichtigung geht mit ihrem Item und ihrem Projekt, wenn sie gelöscht werden.

## Kanäle und Standardwerte

Jede Person wählt je Ereignis, wo sie davon erfährt, in ihren persönlichen Einstellungen unter **Benachrichtigungen** (`/me/notifications`): **In-App** (der Verlauf) und **E-Mail**. In-App ist für jedes Ereignis an, Mail für zugewiesen, erwähnt, neuer Kommentar sowie fällig oder überfällig. **Standardwerte** stellt alles zurück. Hat die Instanz keinen Mailserver, ist die Spalte **E-Mail** gesperrt, und die gespeicherte Wahl bleibt für später stehen.

Bots haben keinen Verlauf und keine Einstellungen; sie bekommen nie Benachrichtigungen.

## Dashboard

Das Dashboard ist die Startseite (`/`, <kbd>G</kbd> <kbd>D</kbd>). Es zeigt zwei Blöcke nebeneinander.

- **Zu tun** listet, wo du gerade etwas aufhältst: die offenen Rückfragen an dich, dann deine offenen Items, die ein Agent von dir an dich zurückgegeben hat, jeweils die ältesten zuerst; hat die Organisation einen [Manager](/de/bots#der-manager), gehen sie zuerst an ihn, und du bekommst nur eine Rückfrage, wenn er sie nicht neu starten darf. Eine Rückfrage beantwortest du direkt dort, mit denselben Buttons und Eingaben wie an ihrem Item; danach verschwindet der Eintrag. Ein zurückgegebenes Item zeigt den Grund, den sein Agent im letzten Kommentar geschrieben hat. Das Badge neben **Dashboard** in der Seitenleiste zählt diese Einträge. Änderungen an Feldern, Kommentare ohne Rückfrage und Erwähnungen stehen nicht darin, sondern im Verlauf. Dieselbe Liste liefern `GET /api/v1/todo` und das MCP-Tool `todo`.
- **Agenten** zeigt je Bot die Aufträge auf einem Runner (Item, Schritt, Dauer, Runner), wie viele Aufträge in der Warteschlange stehen die Pull Requests seiner Stränge, die auf die CI oder den Merge warten, und die Stränge, die auf die Antwort auf eine Rückfrage warten. Es zeigt nur, was in den Projekten passiert, die du siehst.
  Beim Manager sehen Org-Admins dazu, wann seine nächste Runde kommt oder dass eine läuft, und was seine Runden heute getan haben: wie oft sie ein Ticket angestoßen, welche Bugs sie angelegt und welche Tickets sie verteilt haben, jeweils mit Link auf das Ticket.

Beide Blöcke folgen den Änderungen live: eine neue Rückfrage, eine Antwort, ein Auftrag, der startet oder endet.

![Das Dashboard mit zwei Rückfragen, einem zurückgegebenen Item und einem laufenden Agenten](/screenshots/de/dashboard.png)

## Verlauf

Der Verlauf (`/history`, <kbd>G</kbd> <kbd>I</kbd>; früher `/inbox`, das dorthin leitet) gruppiert die Benachrichtigungen nach Item, die neuesten zuerst, und zeigt die neuesten 50; ältere rücken nach, sobald du neuere löschst. Jede Zeile sagt, wer was getan hat, mit einem kurzen Auszug aus dem Kommentar oder der Beschreibung, in der du erwähnt wurdest, und wann. Er ist ein ruhiges Protokoll: die Seitenleiste zeigt dafür keine Zahl und kein Badge. Was dich braucht, steht unter **Zu tun** im Dashboard.

- **Filter:** **Ungelesen** und **Erwähnungen**, auch zusammen; sie stehen in der Adresse.
- **Öffnen liest.** Ein Klick auf eine Zeile oder <kbd>↵</kbd> öffnet das Item in der Vorschau und markiert die Benachrichtigung als gelesen; ein Klick mit <kbd>⌘ / Strg</kbd> oder der mittleren Taste öffnet es in einem neuen Tab und liest sie ebenfalls. Eine Benachrichtigung ohne Item öffnet ihre Seite. **Als ungelesen markieren** (<kbd>U</kbd>) nimmt das zurück.
- **Alle als gelesen markieren** (<kbd>⇧E</kbd>) liest, was der Filter **Erwähnungen** übrig lässt: mit dem Filter nur die Erwähnungen.
- **Löschen** (<kbd>#</kbd>) entfernt eine Benachrichtigung; 5 Sekunden lang holt **Rückgängig** (<kbd>⌘ / Strg</kbd>+<kbd>Z</kbd>) sie zurück.
- **Tasten:** <kbd>J</kbd> und <kbd>K</kbd> (oder <kbd>↓</kbd> und <kbd>↑</kbd>) wandern zwischen den Zeilen, <kbd>E</kbd> markiert als gelesen, <kbd>U</kbd> als ungelesen, die <kbd>Leertaste</kbd> öffnet die Vorschau. Alle Tasten stehen auf der [Tastatur-Seite](/de/keyboard). Auf einem Touchscreen hat jede Zeile ein Menü mit denselben Aktionen.

Ein Auszug kommt immer aus dem aktuellen Text: ein bearbeiteter Kommentar zeigt seine neue Fassung, ein gelöschter keine. Ein Verweis auf ein Item, das du nicht siehst, liest sich als verborgen. Gibt es das Item einer Benachrichtigung nicht mehr, sagt ihre Karte „Nicht mehr verfügbar“.

![Der Verlauf mit drei ungelesenen Benachrichtigungen, nach Work Item gruppiert](/screenshots/de/inbox.png)

## Mail

- **Gesammelt.** Benachrichtigungen zu einem Item werden `NOTIFICATION_MAIL_DELAY` Minuten gesammelt (standardmäßig 5) und gehen dann als eine Mail je Person und Item raus, die älteste zuerst. Der Betreff ist `[WEB-47] Titel des Items`, der Fuß verlinkt die Einstellungen der Benachrichtigungen. Gescheiterte Läufe einer Vorlage werden stattdessen je Vorlage gesammelt: Der Betreff nennt Projekt und Vorlage, der Knopf führt zur Vorlage. Ein abgeschalteter Webhook hat eine eigene Mail (Betreff `Webhook „…“ abgeschaltet`), deren Knopf zu seinen Zustellungen führt; im Verlauf führt die Zeile ebenfalls dorthin. Ein eigenmächtiger Merge hat eine Mail je Projekt (Betreff `[WEB] Eigenmächtiger Merge: die Stränge pausieren`), deren Knopf und Zeile im Verlauf zu den Einstellungen des Projekts führen.
- **In deiner Sprache,** der Sprache deines Profils, sonst der der Organisation; Zeiten in deiner Zeitzone.
- **Kommentare und Erwähnungen** kommen mit ihrem aktuellen Text. Links bleiben Links, Bilder und Dateien erscheinen als Links zu werkbuch; eine Mail hat nie Anhänge oder eingebettete Bilder. Ein langer Text wird mit **Weiterlesen** gekürzt.
- **Beim Senden geprüft.** Kurz bevor die Mail rausgeht, prüft werkbuch jede Zeile noch einmal: das Konto ist aktiv, es sieht das Projekt noch, das Item gibt es, die Benachrichtigung ist noch ungelesen und Mail ist für das Ereignis noch an. Was du inzwischen im Verlauf gelesen hast, wird nicht gemailt. Bleibt nichts übrig, geht keine Mail raus.
- **Ohne Mailserver** (`MAIL_MAILER` `log` oder `array`) gibt es keine Benachrichtigungsmails, nur den Verlauf, und es kommen auch keine nach, wenn später ein Mailserver eingerichtet wird.
- **Scheitert der Mailserver,** versucht werkbuch es erneut (nach 1, 5, 15 und 30 Minuten, und der Scheduler gibt eine Mail erst erneut an die Queue, wenn 35 Minuten lang nichts sie versucht hat: ihr Job ging verloren). Eine Mail, die 24 Stunden nach ihrer Fälligkeit noch scheitert, wird aufgegeben und im Log gemeldet. Ein Absturz genau zwischen Mailserver und Datenbank kann eine Mail doppelt schicken; verloren geht so keine.

`php artisan app:send-notification-mails --now` schickt jede offene Sammlung sofort, etwa vor einer Wartung. Scheitert eine Mail, steht sie im Log, die übrigen gehen trotzdem raus; der Befehl endet dann mit einem Fehler. Ohne die Option gibt er höchstens 500 verlorene Mails je Minute an die Queue.

## Erinnerungen

Jeden Morgen um 08:00 in deiner Zeitzone (der deines Profils, sonst der der Organisation) erinnert werkbuch an jedes dir zugewiesene Item, dessen Due-Date heute (**fällig**) oder früher (**überfällig**) ist, gezählt in deinem eigenen Kalender. Das geschieht jeden Tag, solange das Item offen ist. Geschlossene und archivierte Items, [zurückgestellte Items](/de/concepts/work-items#zuruckstellen) und Items archivierter Projekte bleiben außen vor. Jedes Item ist eine Benachrichtigung im Verlauf; die Mail fasst alle Erinnerungen des Tages in einer Mail zusammen („Deine fälligen und überfälligen Items“).

Der Scheduler startet die Erinnerungen jede Stunde, für alle, bei denen es gerade 08:00 ist, auch in Zeitzonen mit halben Stunden und an den Tagen der Zeitumstellung.

Derselbe Lauf beendet vorher die Zurückstellungen, deren Tag gekommen ist: ab 08:00 dieses Tages in der Zeitzone der Person, die davon erfährt (sein Assignee, sonst wer das Item angelegt hat), leert werkbuch das Feld und schreibt einmal eine Benachrichtigung **Zurückstellung beendet**. Ein Lauf nach einem Ausfall des Servers holt das nach. Ihre Mail, wenn du sie einschaltest, kommt zu den Erinnerungen des Tages.

## Aufräumen

Gelesene Benachrichtigungen werden nach 90 Tagen gelöscht; ungelesene bleiben. Gesammelte Mails werden 90 Tage nach dem Versand gelöscht; Benachrichtigungen, die du nur per Mail bekommst, zwei Tage nach ihrer Mail. Eine Erinnerungs-Stunde, die mehr als einen Tag zurückliegt, erinnert niemanden. Der Scheduler räumt stündlich auf.

## Live-Updates

Listen, Boards, Tabellen und Timelines, die Item-Seite und die Vorschau (Felder, Kommentare, Reaktionen, History), die Projekte, die du siehst, und ihre Mitglieder, das Wiki (Baum und Seiten), die Vorlagen eines Projekts mit ihren Protokollen, die Automatisierungen, das Dashboard mit seinem Badge sowie der Verlauf folgen den Änderungen anderer live. Eine Nachricht sagt nur, was sich geändert hat (IDs und die Art der Änderung, nie einen Titel, einen Text oder einen Wert); der Browser lädt den neuen Stand dann über die API, die deinen Zugriff prüft. Ein Projekt, das neu ist oder öffentlich wird, erreicht alle, die es jetzt sehen dürfen, ob Mitglied oder nicht (ein privates seine Mitglieder und die Org-Admins). Änderungen an Katalogen, Views, Konten und Favoriten erscheinen, wenn eine Seite das nächste Mal lädt. Ändert sich deine Org-Rolle, übernimmt die Seite deine neuen Rechte sofort. Eine Item-Seite oder Vorschau eines gelöschten Items sagt, dass es gelöscht wurde.

- **Eigene Änderungen** werden nicht doppelt angewendet: der Tab, der eine Änderung gemacht hat, bekommt sie nicht zurück, deine anderen Tabs schon.
- **Zugriff verloren heißt getrennt.** Wirst du aus einem Projekt entfernt, wird ein Projekt privat, geht deine Org-Rolle von Admin zu Member oder wird dein Konto deaktiviert, schließt werkbuch deine Live-Verbindungen. Der Browser verbindet neu und fragt jeden Kanal neu an; ein Projekt, das du nicht mehr siehst, wird abgelehnt, und seine Listen und Seiten laden neu und zeigen, was du noch sehen darfst.
- **Keine Verbindung.** Hat der Browser 3 Sekunden lang keine Verbindung, sagt ein Banner „Live-Updates pausiert“ mit **Neu laden**. Kommt die Verbindung zurück, laden die Seiten, was sie verpasst haben.

Live-Updates laufen über [Reverb](https://reverb.laravel.com) mit WebSockets. Der Browser verbindet sich mit der Adresse, die er zur Laufzeit von der Seite bekommt, gebildet aus `APP_URL` oder `REVERB_PUBLIC_HOST`, `REVERB_PUBLIC_PORT` und `REVERB_PUBLIC_SCHEME` ([Einrichtung](/de/setup)); die App schickt ihre Nachrichten an `REVERB_HOST`, `REVERB_PORT` und `REVERB_SCHEME`; Reverb selbst hört auf `REVERB_SERVER_HOST` und `REVERB_SERVER_PORT`. Ein Reverse Proxy vor werkbuch muss WebSockets durchlassen (in Nginx Proxy Manager der Schalter „Websockets Support“), sonst bleibt das Banner. Ein Queue-Worker muss auf die Queue `live` hören. Erreicht eine Meldung Reverb nicht, schickt werkbuch 30 Sekunden lang keine und versucht es nicht erneut (das Log bekommt den Fehler höchstens alle 10 Minuten); die Browser laden nach, was sie verpasst haben, sobald sie wieder verbunden sind. Ohne Reverb (`BROADCAST_CONNECTION` nicht `reverb`) verbindet der Browser nicht und zeigt kein Banner; Seiten ziehen dann nach, wenn sie das nächste Mal laden. Live-Updates gehören zur Sitzung der Oberfläche; REST- und MCP-Clients erfahren von Änderungen über [Webhooks](/de/webhooks).

## REST

Benachrichtigungen und Einstellungen gehören dem Konto des Tokens: Lesen braucht `read`, alles andere `write`.

| Endpunkt | Bedeutung |
|---|---|
| `GET /api/v1/notifications` | Die Benachrichtigungen, die neuesten zuerst, in Seiten (`cursor`, `per_page` 1–100). `filter[unread]=1` behält die ungelesenen, `filter[event]=mentioned` die Erwähnungen (mehrere Arten mit Komma getrennt). |
| `POST /api/v1/notifications/read` | `{"ids": [...]}` (1 bis 100) oder `{"all": true}`, mit `"mentions_only": true` nur die Erwähnungen. Antwortet `{"updated": n}`. |
| `POST /api/v1/notifications/unread` | `{"ids": [...]}`; antwortet `{"updated": n}`. |
| `DELETE /api/v1/notifications/{id}` | Löscht eine Benachrichtigung; `204`. |
| `GET /api/v1/notification-preferences` | Die Einstellungen: je Ereignis erst `inbox`, dann `mail`. |
| `PUT /api/v1/notification-preferences` | `{"preferences": [{"event", "channel", "enabled"}, ...]}`; ausgelassene Zeilen bleiben. Antwortet mit der ganzen Liste. |

```bash
curl -H "Authorization: Bearer <token>" \
  "https://werkbuch.example.com/api/v1/notifications?filter[unread]=1&per_page=20"
```

```json
{
  "data": [
    {
      "id": "01m6b2q7k9x3c5v8n1r4t6y0wz",
      "user_id": "01m6akw3f8p2d7s9q4h6j1k5mn",
      "event": "mentioned",
      "event_id": "01m6b2q7h2m8d4f6g9k1p3s5tv",
      "project_id": "01m6akx0c4e7h2j5m8n1q3s6vw",
      "work_item_id": "01m6akyecnp503vn6jmb8sp249",
      "actor_id": "01m6akw3g1r5t8v2x4z7b9d3fh",
      "data": { "source": "comment", "comment_id": "01m6b2q7g5k8n2q4s7v9x1z3bd" },
      "excerpt": "@Mara Lindqvist kannst du das zweite Absenden im dunklen Theme prüfen?",
      "read_at": null,
      "mailed_at": null,
      "created_at": "2026-11-04T08:12:31.204517Z",
      "item": { "id": "01m6akyecnp503vn6jmb8sp249", "key": "WEB-47", "title": "Kontaktformular sendet doppelt", "…": "…" }
    }
  ],
  "links": { "…": "…" },
  "meta": { "per_page": 20, "next_cursor": null, "total": 1, "…": "…" }
}
```

`event` ist eins von `assigned`, `mentioned`, `comment`, `state_changed`, `item_changed`, `due`, `deferral_ended`, `item_created`, `template_run_failed`, `webhook_disabled`, `merge_guard_detected`. `data` enthält nur IDs und Namen von Feldern: `{source, comment_id}` bei einer Erwähnung, `{comment_id}` bei einem Kommentar, `{from, to}` (die Status, wie sie damals hießen) bei einem Statuswechsel, `{fields}` bei sonstigen Änderungen, `{due_date, overdue}` bei einer Erinnerung, `{deferred_until}` bei einer beendeten Zurückstellung, `{template_id, error}` bei einer fehlgeschlagenen Vorlage (ihr `item` ist `null`), `{webhook_id, name}` bei einem abgeschalteten Webhook (ohne Projekt und Item), `{sha, branch, deleted, item_ids}` bei einem eigenmächtigen Merge (ohne Item). `mailed_at` ist der Zeitpunkt, zu dem die Mail mit dieser Benachrichtigung rausging, `item` das Item in der kurzen Form der Listen.

Eine Benachrichtigung als gelesen markieren, oder alle Erwähnungen auf einmal:

```bash
curl -X POST -H "Authorization: Bearer <token>" -H "Content-Type: application/json" \
  -d '{"ids": ["01m6b2q7k9x3c5v8n1r4t6y0wz"]}' \
  https://werkbuch.example.com/api/v1/notifications/read

curl -X POST -H "Authorization: Bearer <token>" -H "Content-Type: application/json" \
  -d '{"all": true, "mentions_only": true}' \
  https://werkbuch.example.com/api/v1/notifications/read
```

Die Mails zu neuen Kommentaren ausschalten:

```bash
curl -X PUT -H "Authorization: Bearer <token>" -H "Content-Type: application/json" \
  -d '{"preferences": [{"event": "comment", "channel": "mail", "enabled": false}]}' \
  https://werkbuch.example.com/api/v1/notification-preferences
```

IDs anderer Konten, Benachrichtigungen, die du nicht mehr siehst, und unbekannte IDs werden übergangen (`updated` zählt nur, was sich geändert hat); eine davon zu löschen ist ein `404`. `ids` und `all` zusammen, `mentions_only` neben `ids` oder eine Zeile mit unbekanntem `event` oder `channel` sind ein `422` mit allen Fehlern auf einmal. Bots lesen keine Benachrichtigungen und leere Einstellungen; Einstellungen ändern ist für sie ein `403`. Lesen, Markieren und Löschen schreiben keine History.

## System-Seite

Org-Admins finden den Zustand der Instanz in den Einstellungen der Organisation unter **System** (`/settings/system`):

- **Version** von werkbuch.
- **Queues:** der Rückstand je Queue und seit wann ihr ältester Job wartet (ein Job, dessen Worker stehen blieb, zählt als wartend; eine Queue, die werkbuch nicht kennt, steht am Ende). Jobs, die erst später laufen sollen, etwa gesammelte Mails, zählen getrennt als geplant und sind kein Rückstand.
- **Fehlgeschlagene Jobs:** die neuesten 50 mit Queue, Job, Fehler und Zeit; **Alle erneut versuchen** legt sie zurück in ihre Queue, je 500 auf einmal.
- **Suche:** ob Meilisearch antwortet, mit den offenen Aufgaben und den in den letzten 24 Stunden gescheiterten.
- **E-Mail:** ob ein Mailserver eingerichtet ist, und eine **Testmail** an deine eigene Adresse, die sofort rausgeht und den Fehler des Mailservers zeigt, wenn sie scheitert.
- **Live-Updates:** läuft, nicht erreichbar oder aus.

Über die API: `GET /api/v1/system`, `POST /api/v1/system/failed-jobs/retry` (optional `{"ids": [...]}`, antwortet `{"retried": n}`) und `POST /api/v1/system/test-mail` (antwortet `{"sent_to": "…"}`; `409` mit `reason: mail_not_configured` ohne Mailserver, `503` mit `reason: mail_failed`, wenn der Server ablehnt; sechs Testmails je Minute und Konto, mehr antworten `429`). Auf einen Mailserver, der nicht antwortet, wartet werkbuch 20 Sekunden (`MAIL_TIMEOUT`). Members und Bots bekommen ein `403`.
