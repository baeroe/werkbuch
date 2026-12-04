# Workflows

Ein Workflow ist die Menge der Status, die ein Item durchläuft, samt den Regeln, wie es zwischen ihnen wechselt. Workflows gehören der Organisation: Org-Admins pflegen sie unter **Einstellungen → Workflows**, alle anderen können sie dort lesen. Jedes Projekt nutzt genau einen Workflow, und mehrere Projekte können sich einen teilen.

## Status

Ein Status hat einen Namen (bis 40 Zeichen), eine von sieben Icon-Formen und eine Kategorie. Die Reihenfolge der Status ist die, die du ihnen im Editor gibst; Boards und Listen zeigen sie so. Ein Workflow hat höchstens 30 Status.

Die Formen sind: gestrichelter Kreis, Kreis, halb gefüllt, dreiviertel gefüllt, Pause, Haken und Kreuz. Die Farbe des Icons folgt der Kategorie, so sieht ein Status immer nach dem aus, was er bedeutet.

### Kategorien

Die Kategorie sagt werkbuch, was ein Status bedeutet, egal wie er heißt. Offen oder geschlossen, Fortschritt, Resolutions und Filter richten sich nach der Kategorie, nicht nach dem Namen.

| Kategorie | Bedeutung |
|---|---|
| Backlog | Noch nicht eingeplant. Das Item ist offen. |
| Unstarted | Eingeplant, aber nicht begonnen. Offen. |
| Started | In Arbeit. Offen. |
| Completed | Erledigt. Schließt das Item, es bekommt eine Resolution. |
| Canceled | Abgebrochen. Schließt das Item, es bekommt eine Resolution. |

## Regeln beim Speichern

werkbuch prüft einen Workflow bei jedem Speichern und lehnt ihn ab, wenn er eine Regel bricht:

- Er hat genau einen **Startstatus**. Neue Items starten dort.
- Er hat **mindestens einen Status der Kategorie Completed**, damit sich Arbeit abschließen lässt.
- Jeder Status ist **vom Startstatus aus erreichbar**. Ein Status, zu dem niemand kommt, sammelt nichts.

Der Editor prüft dieselben Regeln schon während der Arbeit. Er listet jeden Befund mit einem Weg, ihn zu beheben, markiert die betroffenen Zeilen mit „Nicht erreichbar“ und schickt einen Workflow mit Befunden gar nicht erst ab.

Ein Beispiel aus den Demo-Daten: Der Workflow „Agentur-Freigabe“ führt von Backlog über Todo, In Progress, Review und Kundenfreigabe zu Done und aus den meisten Status nach Cancelled. Nimmst du den Übergang In Progress → Review aus der Matrix, ist Review vom Startstatus aus nicht mehr erreichbar, und damit auch Kundenfreigabe und Done nicht. werkbuch nennt alle drei und lässt den Workflow, wie er war.

## Frei oder Matrix

Ein Workflow ist entweder frei oder hat eine Übergangsmatrix.

- **Frei:** Jeder Status darf auf jeden anderen folgen. Der Standard-Workflow ist frei.
- **Matrix:** Nur die Paare, die du erlaubst (von → nach), sind möglich. Der Editor zeigt ein Raster mit einer Zeile je „von“-Status und einer Spalte je „nach“-Status; jede Zelle ist ein Übergang. Schaltest du **Freie Übergänge** aus, beginnt die Matrix mit allen Paaren erlaubt, und du nimmst nur weg, was du nicht willst.

Im selben Status bleiben ist immer erlaubt. Die Regel gilt überall gleich: in der Oberfläche und über die REST-API, für [Automatisierungen](/de/concepts/automations) und Läufe von [Vorlagen](/de/concepts/templates), auch über [MCP](/de/mcp). Wer ein Item direkt in einem anderen Status anlegt, durchläuft dieselbe Prüfung wie ein Übergang vom Startstatus dorthin.

![Der Editor eines Workflows mit seinen Status und der Matrix der erlaubten Übergänge](/screenshots/de/settings-workflow.png)

## Der Standard-Workflow

Genau ein Workflow ist der Standard. Ein neues Projekt bekommt ihn, wenn du keinen anderen wählst. werkbuch liefert den Workflow „Standard“ als Standard mit: frei, mit Backlog (Backlog), Todo (Unstarted), In Progress und Pending (beide Started), Done (Completed) und Cancelled (Canceled), Start in Backlog.

Um einen anderen Workflow zum Standard zu machen, schaltest du in seinem Editor **Standard-Workflow** ein; der bisherige verliert die Marke. Einfach ausschalten geht nicht, denn ein Workflow ist immer der Standard.

## Benutzte Workflows ändern

Neue Status und neue Übergänge gelten sofort, in jedem Projekt, das den Workflow nutzt. **Duplizieren** beginnt einen neuen Workflow als Kopie eines bestehenden, mit neuen Status-IDs; die Kopie ist nie der Standard.

## Der Workflow eines Projekts

Projekt-Admins wechseln den Workflow ihres Projekts unter **Projekteinstellungen → Workflow**: neuen Workflow wählen, dann **Workflow wechseln …** und bestätigen.

Ohne Items ist das eine einfache Bestätigung. Sonst nennt der Dialog jeden Status, der Items hat, mit ihrer Zahl und einem Vorschlag (der Status gleichen Namens, sonst der erste gleicher Kategorie), und sagt, was der Wechsel mit ihnen macht: Geschlossene Items, die in einem offenen Status landen, verlieren ihre Resolution, offene, die in einem geschlossenen landen, bekommen dessen Standard. Bestätigen kannst du, sobald jeder Status sein Ziel hat. Dieselbe Frage kommt, wenn du einen Workflow ohne einen Status speicherst, der noch Items hat (**Status ersetzen**): Ziele sind die bleibenden und die neuen Status. werkbuch schreibt die Items sofort um, bewusst ohne Übergangsregeln, und ihre History nennt die Person, die es ausgelöst hat. Benachrichtigt wird darüber niemand. [Auto-Close](/de/concepts/automations#auto-close) nimmt danach den ersten Canceled-Status des neuen Workflows.

## Schritte der Agenten

Ein Workflow nennt den Status, den jeder Schritt der Agenten setzt, und jedes Projekt des Workflows nutzt ihn, auch für Pull Requests von Personen:

| Schritt | Kategorie | Beispiel |
|---|---|---|
| `working` (In Arbeit) | Started | In Progress |
| `review` (In Review) | Started | ein eigener Status „In Review“ (im Standard-Workflow: Pending) |
| `correction` (Korrektur) | Backlog oder Unstarted | Todo |
| `merged` (Gemergt) | Completed | Done |
| `ready` (Bereit, optional) | Unstarted | Todo |
| `blocked` (Pending, optional) | Started | Pending, in einem Workflow mit eigenem Review-Status |

Org-Admins setzen sie im Workflow-Editor, Abschnitt **Agenten** (**Vorschlag übernehmen** füllt die leeren Schritte nach Name und Kategorie der Status), oder über REST und MCP (`agent_states` des Workflows, Schritt → ID eines Status). Die Agenten-Einstellungen eines Projekts zeigen die Schritte zum Lesen, und der Workflow-Wechsel eines Projekts sagt vorher, ob die Agenten an bleiben. Fehlen sie beim Speichern, bleiben die Schritte. Ein Schritt auf einem Status anderer Kategorie ist ein `422` am Schritt, und In Arbeit und In Review brauchen zwei verschiedene Status; ein Status, den ein Schritt nennt, behält seine Kategorie (`422` am Status). Geht ein Status, folgt sein Schritt dem Status, der seine Items übernimmt (`state_mapping`), wenn der passt, sonst ist der Schritt leer. Nur ein Workflow mit den ersten vier Schritten lässt Pull Requests Items bewegen. `ready` ist optional: mit ihm beginnt ein Agent ein Item erst, wenn es in diesem Status steht (nicht im Backlog), siehe [Beginnen](/de/concepts/agents#beginnen-in-todo); er braucht einen eigenen Status, nicht den von `correction`. Auch `blocked` ist optional und braucht einen anderen Status als `working` und `review`: Warten auf eine Person ist keine Bitte zu mergen. Ohne ihn gibt ein Agent das Item stattdessen einer Person.

### Status, die Agenten setzen dürfen

Die Status der Schritte `ready`, `working`, `review`, `blocked` und `merged` und den Startstatus des Workflows darf ein Agent immer setzen, so hält ihn kein Workflow vom Arbeiten ab. Unter den Schritten nennt **Agenten dürfen diesen Status setzen** jeden Status: diese sind angehakt und gesperrt, die anderen hakst du an, wenn Agenten sie auch setzen dürfen, etwa Cancelled für ein Item, das sich erledigt hat; ohne Haken bleibt Cancelled für Agenten zu. Über REST und MCP sind die Haken `agent_extra_states` des Workflows, eine Liste von Status-IDs; fehlen sie beim Speichern, bleiben sie, und ein Status, der geht, nimmt seinen Haken mit (der Status, der seine Items übernimmt, bekommt ihn nicht). Die Liste gilt auch für den Startstatus eines Items, das ein Agent anlegt, und die Übergänge des Workflows gelten zusätzlich wie für alle. Personen bindet sie nicht.

### Pull Requests

Ein Pull Request im Repo eines Projekts verknüpft sich mit den Items, die er nennt: in Titel oder Beschreibung (nicht in Code) nach `fix`, `fixes`, `fixed`, `fixing`, `close`, `closes`, `closed`, `closing`, `resolve`, `resolves`, `resolved` oder `resolving` schließt er sie beim Merge; nach `ref`, `refs`, `references`, `part of`, `relates to` oder `related to` und als Key ohne Wort im Text oder im Branch-Namen verknüpft er sie nur; `skip` oder `ignore` vor einem Key hebt eine Verknüpfung auf. Ein Wort darf einen Doppelpunkt haben, mehrere Keys gehen per Komma oder `and`: `Fixes: WEB-12, WEB-13 and WEB-14`. Es zählen nur Keys des Projekts, auch frühere Kennungen.

Was ein Pull Request einer Person auslöst: ein Entwurf nichts. Geöffnet oder bereit zum Review, setzt er jedes seiner Items in einem Backlog- oder Unstarted-Status auf den Schritt `review`; Items, die schon begonnen haben oder geschlossen sind, bleiben. In den Basis-Branch des Projekts gemergt, setzt er die Items, die er schließt, auf den Schritt `merged`, außer am Item hängt noch ein anderer offener Pull Request (auch ein Entwurf); schließt der ohne Merge, folgt das Item dann. Zustellungen, die GitHub spät oder doppelt schickt, machen einen neueren Stand nie rückgängig. Erlaubt der Workflow einen Wechsel nicht, bleibt der Status, und ein Kommentar am Item sagt es. Die App schreibt einen Kommentar am Pull Request, der seine Items nennt, und hält ihn aktuell. `GET /work-items/{item}?include=links` liest die Pull Requests eines Items mit ihren Checks; wer das Item liest, liest sie, Leser eines öffentlichen Projekts sehen also Titel, Branches und Autor eines Pull Requests auch aus einem privaten Repo.

## Löschen

Ein Workflow lässt sich nur löschen, solange kein Projekt ihn nutzt; archivierte Projekte zählen mit, ebenso ein Projekt, das gerade gelöscht wird, bis es endgültig weg ist. Der Standard-Workflow lässt sich nie löschen. Die Oberfläche sagt, welche Projekte einen Workflow noch nutzen, und die API antwortet `409` mit `reason: in_use` und ihren Kennungen in `projects`; ihr `detail` kennzeichnet ein Projekt, das gerade gelöscht wird.

## REST

Lesen braucht ein Token mit `read`, Ändern eines mit `write`. Lesen darf jedes Konto; anlegen, ändern und löschen nur Org-Admins.

| Anfrage | Antwort |
|---|---|
| `GET /api/v1/workflows` | Die Liste, mit Status und Übergängen. |
| `GET /api/v1/workflows/{id}` | Ein Workflow mit Status und Übergängen. |
| `POST /api/v1/workflows` | `201` mit dem neuen Workflow. |
| `PUT /api/v1/workflows/{id}` | `200` mit dem Workflow. |
| `DELETE /api/v1/workflows/{id}` | `204`. |
| `PUT /api/v1/projects/{project}/workflow` | `200` mit dem Projekt. |
| `GET /api/v1/state-usage?project={project}` oder `?workflow={id}` | Wie viele Items in jedem Status stehen. |

### Workflow anlegen

`POST` und `PUT` nehmen den ganzen Workflow; ein fehlendes Feld ist ein `422` an diesem Feld. Die Status kommen in ihrer Reihenfolge. Ein neuer Status trägt eine ID, die du wählst (beliebiger Text bis 64 Zeichen, etwa `draft`, aber nicht mit `new:` am Anfang, das werkbuch für Status ohne ID verwendet), und `initial_state_id` und `transitions` verweisen auf sie. werkbuch gibt jedem neuen Status eine ULID und antwortet mit diesen.

```bash
curl -X POST https://werkbuch.example.com/api/v1/workflows \
  -H "Authorization: Bearer <token>" \
  -H "Content-Type: application/json" \
  -d @workflow.json
```

```json
{
  "name": "Content",
  "description": "Entwurf, Prüfung, veröffentlicht.",
  "is_default": false,
  "is_free": false,
  "initial_state_id": "draft",
  "states": [
    { "id": "draft", "name": "Entwurf", "icon": "dashed", "category": "backlog" },
    { "id": "review", "name": "Prüfung", "icon": "three-quarter", "category": "started" },
    { "id": "published", "name": "Veröffentlicht", "icon": "check", "category": "completed" },
    { "id": "dropped", "name": "Verworfen", "icon": "cross", "category": "canceled" }
  ],
  "transitions": [
    ["draft", "review"], ["review", "draft"], ["review", "published"],
    ["draft", "dropped"], ["review", "dropped"]
  ]
}
```

Die Antwort (`201`, gekürzt):

```json
{
  "data": {
    "id": "01m68z8s6ma9xexr0yx9p6b91v",
    "name": "Content",
    "is_default": false,
    "is_free": false,
    "initial_state_id": "01m68z8s6ng75dykjw0x6tgc6n",
    "states": [
      { "id": "01m68z8s6ng75dykjw0x6tgc6n", "name": "Entwurf", "icon": "dashed", "category": "backlog", "position": 0 },
      { "id": "01m68z8s6ng75dykjw0x6tgc6p", "name": "Prüfung", "icon": "three-quarter", "category": "started", "position": 1 }
    ],
    "transitions": [
      ["01m68z8s6ng75dykjw0x6tgc6n", "01m68z8s6ng75dykjw0x6tgc6p"]
    ]
  }
}
```

Zum Ändern schickst du den Workflow ganz per `PUT`. Status, die ihre ULID behalten, bleiben mit ihren Items, weggelassene werden entfernt, und ein Status mit einer anderen ID ist ein neuer. Die Icon-Formen heißen `dashed`, `circle`, `half`, `three-quarter`, `pause`, `check` und `cross`.

### Ein Workflow, der sich nicht speichern lässt

Ein Workflow, der eine Regel bricht, wird mit `422` und `reason: invalid_workflow` abgelehnt, und nichts wird gespeichert. `errors` hat je Befund einen Satz unter seinem Code, `issues` nennt die Status mit den IDs, die du geschickt hast. Die Codes sind `no_initial_state`, `no_completed_state` und `unreachable_state`.

```json
{
  "type": "urn:werkbuch:problem:invalid_workflow",
  "title": "Validierung fehlgeschlagen",
  "status": 422,
  "detail": "Der Workflow lässt sich so nicht speichern.",
  "reason": "invalid_workflow",
  "errors": {
    "no_completed_state": ["Der Workflow braucht mindestens einen Status der Kategorie Completed."],
    "unreachable_state": ["Prüfung ist vom Startstatus aus nicht erreichbar."]
  },
  "issues": [
    { "code": "no_completed_state" },
    { "code": "unreachable_state", "state_id": "review" }
  ]
}
```

### Einen Status mit Items entfernen

Ein `PUT`, der einen Status weglässt, in dem noch Items stehen (in irgendeinem Projekt des Workflows, archivierte Items und Projekte eingeschlossen), braucht dafür ein Ziel in `state_mapping`: `{"<ULID des entfernten Status>": "<Ziel>"}`. Ziel ist ein Status der Eingabe, so genannt wie in der Eingabe: die ULID eines bleibenden Status oder die ID, die du einem neuen gegeben hast. Ohne Ziel antwortet werkbuch `409` mit `reason: state_in_use` und den betroffenen Status in `states`, und nichts wird gespeichert:

```json
{
  "type": "urn:werkbuch:problem:state_in_use",
  "title": "Konflikt",
  "status": 409,
  "detail": "Für entfernte Status mit Items fehlt ein neuer Status.",
  "reason": "state_in_use",
  "states": [
    { "state_id": "01m6akx71dkvjjrrvepyrpwdtc", "name": "Kundenfreigabe", "items": 1 }
  ]
}
```

Mit Ziel speichert werkbuch den Workflow und schreibt die Items in derselben Anfrage um, ohne die Übergangsregeln. Ein geschlossenes Item, das in einem offenen Status landet, verliert seine Resolution, ein offenes, das in einem geschlossenen landet, bekommt den Standard der Kategorie; ein archiviertes Item bleibt archiviert. Jedes Item bekommt ein `work_item.state_changed` in seine History, mit dem Grund `state_removed` und den Namen beider Status. `state_mapping` nimmt nur entfernte Status: Ein Schlüssel, der ein bleibender Status oder gar kein Status des Workflows ist, ist ein `422` an `state_mapping.<ID>`, ebenso ein Ziel, das nicht in der Eingabe steht.

### Items je Status

`GET /api/v1/state-usage?project=WEB` zählt die Items eines Projekts je Status, `?workflow=<id>` die aller Projekte des Workflows, die du siehst. Archivierte Items zählen mit; Status ohne Items fehlen. Die Oberfläche fragt das, bevor sie die Zuordnung anbietet.

```json
{
  "data": [
    { "state_id": "01m6akx71bcm10xw328kxkw7ak", "items": 4 },
    { "state_id": "01m6akx71dkvjjrrvepyrpwdtc", "items": 1 }
  ]
}
```

### Workflow eines Projekts wechseln

Das Projekt sprichst du über seine Kennung oder seine ULID an. `mapping` ordnet Status des alten Workflows Status des neuen zu (`{"<alte Status-ID>": "<neue Status-ID>"}`). Jeder Status, in dem Items des Projekts stehen (archivierte eingeschlossen), braucht ein Ziel; einer ohne ist ein `422` an `mapping.<Status-ID>`, und `states` nennt die Status ohne Ziel mit ihren Items. Ein Schlüssel, der kein Status des alten Workflows ist, oder ein Ziel, das kein Status des neuen ist, ist ebenfalls ein `422`. Ein Projekt ohne Items nimmt eine leere Zuordnung. Die Items wandern in derselben Anfrage, wie oben, mit dem Grund `workflow_changed`.

```bash
curl -X PUT https://werkbuch.example.com/api/v1/projects/WEB/workflow \
  -H "Authorization: Bearer <token>" \
  -H "Content-Type: application/json" \
  -d '{"workflow_id": "01m68z8s6ma9xexr0yx9p6b91v", "mapping": {}}'
```

`PATCH /api/v1/projects/{project}` wechselt den Workflow nicht: Ein anderes `workflow_id` ist dort ein `422`. Zum Wechseln braucht es die Rechte eines Projekt-Admins.
