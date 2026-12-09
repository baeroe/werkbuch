# Automatisierungen

Automatisierungen erledigen kleine, wiederkehrende Schritte in deinen Projekten für dich. Es gibt sechs, einmal für die ganze Organisation eingestellt: eine Einstellung gilt für jedes Projekt, auch für später angelegte, ohne Ausnahmen je Projekt. Fünf sind am Anfang aus, „Erwähnte Items verknüpfen“ ist an. Org-Admins schalten sie in den Einstellungen der Organisation unter **Automatisierungen** (`/settings/automations`); der Schalter wirkt sofort. Mitglieder lesen sie dort.

Sie handeln als Standard-Bot „Automation“, halten sich an die Übergänge, die der Workflow erlaubt, und stehen mit ihrem Grund in der History, etwa „Automatisierung: Auto-Archiv“.

![Die Automatisierungen der Organisation, alle sechs eingeschaltet](/screenshots/de/automations.png)

## Die sechs Automatisierungen

| Automatisierung | Was sie tut | Wann |
|---|---|---|
| Assignee beim Start | Eine Person, die ein Item ohne Assignee beginnt, wird sein Assignee. | Beim Statuswechsel des Items |
| Eltern schließen | Sind alle Kinder eines Items geschlossen, schließt auch das Eltern-Item. | Beim Statuswechsel eines Kinds |
| Auto-Archiv | Archiviert Items, die seit einer Zahl von Tagen geschlossen sind (Standard 30). | Jede Nacht |
| Auto-Close | Storniert Items, die seit einer Zahl von Tagen in Backlog oder Todo liegen (Standard 90), und sagt es in einem Kommentar. | Jede Nacht |
| Erwähnte Items verknüpfen | Verknüpft ein Item mit den Items, die seine Texte neu per `#` nennen. Standardmäßig an. | Nach dem Speichern |
| Kinder mit dem Epic aus dem Backlog holen | Verlässt ein Epic das Backlog, gehen seine Kinder im Backlog auf Todo. | Beim Statuswechsel des Epics |

## Assignee beim Start

Zieht eine Person ein Item ohne Assignee aus einem nicht begonnenen Status (Backlog, Unstarted oder ein geschlossener, wenn das Item wieder aufgeht) in einen Status der Kategorie Started, wird sie sein Assignee und beobachtet es. Das gilt auch, wenn jemand ein Item gleich in einem Started-Status anlegt.

- **Nur Personen.** Bots lösen es nie aus, auch kein Lauf einer [Vorlage](/de/concepts/templates).
- **Nur wer die Arbeit übernehmen darf:** ein Mitglied des Projekts oder eine Person, die Org-Admin ist.
- **Ein gewählter Assignee gewinnt.** Eine Änderung, die einen Assignee zusammen mit dem Status setzt (etwa eine Mehrfachbearbeitung), behält diesen Assignee, auch „Niemand“ (über die API `assignee_id: null` im selben Patch wie der Status).
- Die Person bekommt über sich selbst keine Benachrichtigung „Zugewiesen“.

## Eltern schließen

Kommt ein Kind in einen Status der Kategorie Completed oder Canceled, sieht werkbuch alle Kinder seines Eltern-Items an, auch archivierte. Sind alle geschlossen und mindestens eins davon Completed, geht das Eltern-Item in den ersten Completed-Status seines Workflows (in dessen Reihenfolge), den der Übergang erlaubt. Ist keiner erlaubt, bleibt das Eltern-Item offen. Wurden alle Kinder storniert, bleibt es ebenfalls offen: Erledigt wurde nichts. Ein Kind, das gleich in einem geschlossenen Status angelegt wird, zählt genauso.

Das Eltern-Item wechselt im selben Moment wie das Kind; die History zeigt beides. Ein archiviertes Eltern-Item bleibt, wie es ist. Die Regel arbeitet sich nach oben, höchstens fünf Ebenen; mit [zwei Ebenen](/de/concepts/work-items#eltern-und-kinder) von Items ist das heute ein Schritt.

## Kinder mit dem Epic aus dem Backlog holen

Du kannst ein Epic samt Kindern im Backlog planen. Geht das Epic aus einem Backlog-Status in einen Status der Kategorie Unstarted (Todo) oder Started, geht jedes seiner Kinder, das in einem Backlog-Status steht, in den ersten Unstarted-Status des Workflows (in dessen Reihenfolge), den der Übergang erlaubt. Ein Kind ohne einen solchen Übergang bleibt im Backlog; die anderen Kinder und das Epic wechseln trotzdem.

- **Nur aus dem Backlog.** Kinder in Todo, begonnene oder geschlossene bleiben, wo sie sind, ebenso archivierte.
- **Nur in einen offenen Status.** Ein Epic, das aus dem Backlog gleich auf Done oder Canceled geht, nimmt kein Kind mit.
- **Nicht zurück.** Geht das Epic wieder ins Backlog, bleiben seine Kinder, wo sie sind.
- **Kein Agent startet.** Der Wechsel gehört dem Standard-Bot, ein Agent, dem ein Kind zugewiesen ist, startet davon nicht. Ein Agent, der [das Epic leitet](/de/concepts/agents#epics), startet seine Kinder selbst, in der Reihenfolge ihrer Blocker.

## Auto-Archiv

Jede Nacht archiviert Auto-Archiv die Items jedes Projekts, die seit mindestens der eingestellten Zahl von Tagen (1 bis 3650) in einem Status der Kategorie Completed oder Canceled sind, gezählt ab dem Schließen. Archivierte Items bleiben lesbar und auffindbar; **Wiederherstellen** holt ein Item zurück.

## Auto-Close

Jede Nacht zieht Auto-Close die Items in Backlog oder Unstarted (Todo), an denen seit der eingestellten Zahl von Tagen (1 bis 3650) nichts passiert ist, in den ersten Canceled-Status des Workflows ihres Projekts (in der Reihenfolge des Workflows) und schreibt als Standard-Bot einen Kommentar: „Automatisch geschlossen: seit 90 Tagen keine Aktivität.“ (in der Sprache der Organisation).

- **Aktivität** ist die letzte Änderung des Items oder sein letzter Kommentar, je nachdem, was später war. Ein Item mit laufender Diskussion wird nicht geschlossen.
- **Ein zurückgestelltes Item wartet mit Absicht.** Auto-Close übergeht ein Item, solange es [zurückgestellt](/de/concepts/work-items#zuruckstellen) ist. Das Ende der Zurückstellung an seinem Tag ist eine Änderung des Items und zählt als Aktivität, Auto-Close schließt es also nicht in der Nacht danach.
- **Der Übergang entscheidet.** Erlaubt der Workflow den Wechsel aus dem Status des Items in diesen Canceled-Status nicht, überspringt Auto-Close das Item und schreibt keinen Kommentar.
- **Ein Canceled-Status ist nötig.** Projekte, deren Workflow keinen Status der Kategorie Canceled hat, werden übergangen; Org-Admins können dem Workflow einen anlegen. Wechselt ein Projekt den Workflow, braucht es sonst nichts: Auto-Close nimmt den ersten Canceled-Status des neuen.

## Erwähnte Items verknüpfen

Nennt eine Beschreibung, ein Rich-Text-Feld oder ein Kommentar eines Items ein anderes Item neu per `#`, verknüpft werkbuch beide mit dem eingebauten Relationstyp „verwandt“ (er liest sich „verwandt mit“). Die Automatisierung ist **standardmäßig an**, in jedem Projekt; in den Einstellungen der Organisation schaltest du sie für alle aus.

- **Neu genannt** heißt: Bei der Beschreibung und den Rich-Text-Feldern stand der Verweis vorher in keinem von ihnen (sie zählen zusammen: Ein Verweis, den die Beschreibung schon hat, verknüpft nichts, wenn er in ein Rich-Text-Feld kommt); bei einem Kommentar stand er vorher nicht in diesem Kommentar. Denselben Text noch einmal zu speichern oder einen Text, der einen schon vorhandenen Verweis behält, verknüpft nichts. Sind zwei Items mit dem eingebauten Typ schon verknüpft, in einer der beiden Richtungen, entsteht keine zweite Relation. Eine Relation, die du von Hand entfernt hast, kommt durch erneutes Speichern des Texts nicht zurück.
- **Was zählt:** die Beschreibung, die Rich-Text-Felder und die Kommentare (neue und bearbeitete) eines Items. Wiki-Seiten verknüpfen nichts, und ein Item verknüpft sich nie mit sich selbst.
- **Wer verknüpft:** nur eine Person, die das Item mit dem Text ändern darf (das Recht, Items zu bearbeiten, dasselbe wie für eine Relation von Hand). Ein Viewer oder jemand außerhalb eines öffentlichen Projekts, der in einem Kommentar ein Item nennt, verknüpft nichts. Ein Kommentar eines Bots (etwa ein Agent, der ein Review oder ein Log zitiert) verknüpft nie. Das andere Item darf in einem anderen Projekt liegen, soweit die Person, die den Text schrieb, es sieht.
- **Vorlagen:** Jeder Lauf einer Vorlage, deren Texte ein Item nennen, verknüpft das neue Item mit ihm. Ein Lauf von Hand prüft die Rechte der Person, die ihn startete, ein geplanter Lauf die des Standard-Bots „Automation“.
- **Wird der Verweis entfernt, bleibt die Relation.** Die Relation selbst entfernst du bei den Relationen des Items.
- **Ein archiviertes Item** darf das andere Ende sein. Ein archiviertes Item oder ein Item in einem archivierten Projekt verknüpft über seine eigenen Texte nichts.
- **Nach dem Speichern.** Die Relation entsteht einen Augenblick nach dem Speichern, nicht mit ihm; die Item-Seite lädt sie von selbst nach.
- **Benachrichtigungen** folgen den üblichen Regeln: Beobachter beider Items hören, dass sich die Relationen geändert haben; die Person, die den Text schrieb, nicht. Beobachter des Items mit dem Text hören es zweimal: von der Änderung des Texts und von der neuen Relation.

## In der Nacht

Auto-Archiv und Auto-Close laufen jede Nacht um 03:00 in der Zeitzone der Organisation, auch in den Nächten der Zeitumstellung. „Seit 30 Tagen“ heißt 30 × 24 Stunden vor dem Lauf. Fiel eine Nacht aus (Wartung), erledigt die nächste die Arbeit: Die Items erfüllen die Schwelle weiter.

- **Archivierte Projekte** und Projekte in Löschung bleiben außen vor.
- **Niemand wird benachrichtigt.** Weder der Statuswechsel noch der Kommentar der Nacht schreiben eine Benachrichtigung, auch nicht ein Eltern-Item, das der Statuswechsel über „Eltern schließen“ schließt; die History des Items zeigt alles.
- `php artisan app:run-automations --now` führt beide sofort aus, etwa nach einer Wartung; `--project=<ULID>` grenzt auf ein Projekt ein.

## In der History

Jeder Schritt einer Automatisierung ist ein Eintrag des Standard-Bots „Automation“ mit seinem Grund: „Automatisierung: Assignee beim Start“, „Automatisierung: Eltern schließen“, „Automatisierung: Auto-Archiv“, „Automatisierung: Auto-Close“, „Automatisierung: Erwähnte Items verknüpfen“ oder „Automatisierung: Kinder mit dem Epic aus dem Backlog holen“. Über die API hat der History-Eintrag `via` `automation` und den Grund als Schlüssel in `reason` (`assign_on_start`, `close_parent`, `auto_archive`, `auto_close`, `link_references`, `children_from_backlog`). Die Relation von „Erwähnte Items verknüpfen“ steht in der History beider Items als Relation, die der Standard-Bot hinzufügte; der Eintrag nennt die Person, die den Text schrieb, nicht. Die Person, deren Statuswechsel einen Schritt auslöste (Assignee beim Start, Eltern schließen, Kinder aus dem Backlog holen), wird darüber nicht benachrichtigt.

## Rechte

- **Org-Admins** schalten Automatisierungen und ändern ihre Einstellungen; eine Einstellung gilt für jedes Projekt.
- **Alle anderen** lesen sie.

## REST

Lesen braucht ein Token mit `read`, Ändern eins mit `write`. Die Liste hat immer alle sechs Automatisierungen; eine, die nie gespeichert wurde, liest sich, wie ihr Schlüssel startet: aus mit ihren Standardwerten, `link_references` an.

| Anfrage | Antwort |
|---|---|
| `GET /api/v1/automations` | Die sechs Automatisierungen der Organisation. |
| `PUT /api/v1/automations/{key}` | `200` mit der Automatisierung; `enabled` (Pflicht) und `settings`. |

Die Schlüssel heißen `assign_on_start`, `close_parent`, `auto_archive`, `auto_close`, `link_references` und `children_from_backlog` (die letzten beiden ohne Einstellungen). `link_references` ohne gespeicherte Zeile einzuschalten ändert nichts, es auszuschalten speichert eine Zeile. `settings` hält `days` für Auto-Archiv und Auto-Close (eine ganze Zahl von 1 bis 3650, als JSON-Zahl); Auto-Close nimmt den ersten Canceled-Status des Workflows jedes Projekts. Eine Einstellung, die du nicht schickst, behält ihren Wert; andere Schlüssel werden übergangen.

```bash
curl -X PUT https://werkbuch.example.com/api/v1/automations/auto_close \
  -H "Authorization: Bearer <token>" \
  -H "Content-Type: application/json" \
  -d '{"enabled": true, "settings": {"days": 60}}'
```

```json
{
  "data": {
    "id": "01m6d5k2h3j4k5n6m7n8p9q0rs",
    "key": "auto_close",
    "enabled": true,
    "settings": { "days": 60 }
  }
}
```

Ein unbekannter Schlüssel ist ein `404`; wer kein Org-Admin ist, bekommt `403` mit „Automatisierungen ändern nur Org-Admins.“; eine falsche Einstellung ist ein `422` an `settings.days`, und `settings` muss ein Objekt sein. Eine Änderung schreibt das Event `automation.updated`; dieselben Werte noch einmal gespeichert ändern nichts.
