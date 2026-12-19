# Rückfragen

- **Rückfragen: Datenmodell und Rechte** (WEBU-244, Spec `2026-12-18-zu-tun-und-klaus-design.md` 6.1, 6.4): Tabelle `questions` am Item (cascade), `asked_by` (null = werkbuch), `addressee_id`, `run_id` (aus dem Run-Token, nie aus der Eingabe), `summary` (≤ 500), `background` (Tiptap JSON).
  Die Antwortform sind `options` (`[{id, label}]`, 0–6) und `input` (`{kind, label}`, bei `secret` dazu `variable`), der Zustand `state` `open`/`answered`/`withdrawn`, die Antwort `option_id`, `value`, `note`, `answered_by`, `answered_at`, dazu `withdrawn_at`.
  Zeiten mit Mikrosekunden wie Kommentare, damit die Aktivität sie mit Events mischen kann.
  `Question::openFor($user)` ist die Abfrage der offenen Rückfragen an eine Person (für „Zu tun“); ob sie das Item noch sieht, prüft der Aufrufer.
  `QuestionPolicy`: sehen wie das Item, fragen mit `item.edit`, beantworten die adressierte Person oder ein Org-Admin, zurückziehen nur der Fragende; das Run-Token darf `create` und `withdraw` (`RunTokenGuard::ALLOWED`), nie `answer`.
  Die Absage von `answer` trägt ihren Grund als Code der `Response` (`question_addressee_only`, `question_secret_forbidden`); `Authorize::check` nimmt ihn als `reason` des 403, `GetQuestion::loaded` als `answer_refusal` der Ressource (Ruling WEBU-245).
- **Rückfragen: Geheimnisse** (WEBU-245, Spec 6.3): `input.kind` `secret` (`AskQuestion::SECRET`) braucht `input.variable`, einen Namen, den `SetProjectVariables` nimmt (`NAME`, `RESERVED`); andere Arten nehmen keinen.
  Ein `secret` steht ohne Optionen (422 `options`), damit „beantwortet“ immer „Variable gesetzt“ heißt; die Antwort braucht dann einen Wert.
  Beantworten braucht zusätzlich `manageAgentSettings` am Projekt; die Antwort sperrt Organisation, Projekt (`ProjectLock`), dann das Item und setzt den Wert über `SetProjectVariables::put` (Event `project.variables_updated`, kein Webhook).
  `value` der Rückfrage bleibt bei `secret` immer `null`; den Wert enthalten weder Rückfrage, Events, Webhook-Zustellungen noch Logs (`tests/Feature/Questions/SecretQuestionsTest.php` durchsucht alle Tabellen).
- **Rückfragen: Actions und Events**: `AskQuestion` (Adressat aktive Person, die das Projekt sieht, sonst 422 `addressee_id`; mindestens Optionen oder Eingabe, sonst 422 `options`; geschlossenes Item 409 `item_closed`), `AnswerQuestion`, `WithdrawQuestion`, `ListQuestions`, `GetQuestion` (`GetQuestion::loaded` lädt die Namen des Hintergrunds).
  Beantworten und Zurückziehen sperren das Item (`ItemLock`) und dann die Zeile; ein archiviertes Projekt ist 409 `project_archived` (`ItemLock::refuseArchived`), nicht mehr offen 409 `question_not_open`.
  `WithdrawQuestion::openOf($actor, $locked, $reason)` zieht alle offenen eines gesperrten Items zurück: aus `TransitionWorkItem::move` (geschlossen, `item_closed`), `RemapStates`, `ArchiveWorkItem::apply` (`item_archived`) und `DeleteWorkItem` (`item_deleted`, vor dem Löschen).
  Events `question.asked|answered|withdrawn` am Item mit `meta.question_id` (dazu `addressee_id` bzw. `option_id`), nie mit `value`; Webhook-Gruppe `question.*` (`EventData` schickt die Rückfrage samt Item kurz), live an `private-work-item.{item}`.
- **Rückfragen: REST und MCP**: `GET|POST /work-items/{item}/questions`, `GET /questions/{question}`, `POST /questions/{question}/answer|withdraw`; Bodies `ContentSchemas::question()` und `answer()`, Ressource `QuestionResource`.
  MCP `questions` (`list`, `get`) und `manage-questions` (`ask`, `answer`, `withdraw`).
  Tests: `tests/Feature/Questions/QuestionsApiTest.php`, Zeilen in `tests/Feature/Access/matrix.php`, `tests/Feature/Api/routes.php`, `tests/Feature/Mcp/tools.php`.
- **Rückfragen im Browser** (WEBU-247): `features/questions/QuestionCard({ question, onSettled? })` ist die offene Rückfrage mit ihrem Formular und braucht nur die Ressource, nicht das Item (für das Dashboard, WEBU-249).
  Jeder Button sendet `{option_id, note}`, eine Eingabe sendet mit „Senden“ oder Enter `{value, note}`; ein `secret` ist ein Passwortfeld (`autoComplete` `new-password`).
  Ist `answer_refusal` gesetzt, steht statt des Formulars der Grund aus `problem.reason.<code>`; die Regel baut der Browser nicht nach.
  „Zurückziehen“ zeigt die Karte nur dem Fragenden; nach Antwort oder Zurückziehen ruft sie `onSettled`, das Item-Detail gibt damit den Fokus an `[data-item-title]`.
  Daten: `api/questions.ts`, `hooks/questions.ts` (`useItemQuestions`, `useAskQuestion`, `useAnswerQuestion`, `useWithdrawQuestion`) unter `qk.questions`; jede Mutation macht `qk.questions` und `qk.activity` ungültig, `question.*` live ebenso (`hooks/live.ts`).
  Im Item-Detail stehen die offenen in `features/item-detail/Questions.tsx` am Ende des Kopfs, über der Beschreibung; beantwortete und zurückgezogene zeigt die Aktivität unter ihrer Zeile mit `QuestionAnswer` (Lage, gewählte Option, Text oder „Variable X gesetzt“, Notiz; `PhraseContext.questions`).
  Stellen: `components/fields/AskQuestionDialog` über `askQuestionAt(item)` im `ItemDialogsHost`, aus dem `ItemMenu` (offenes Item mit Änderungsrecht) und der Palette (`item.ask`, ohne eigene Taste, ebenso nur an offenen Items); Buttons eine je Zeile mit den IDs `o1` bis `o6`.
  Tests: `features/questions/questions.test.tsx`, `detail.test.tsx` („questions at the item“), `activity.test.tsx`, `hooks/live.test.tsx`, `e2e/tests/questions.spec.ts`, drei Zustände in `e2e/a11y-pages.ts` (der nicht beantwortbare als Lene, `person: 'lene'`).
- **Rückfragen: Agenten warten** (WEBU-246, Spec Zu tun 6.2, Ruling WEBU-246): Endet eine Session mit einer offenen Rückfrage eines Auftrags des Strangs an seinem Item, pausiert `AwaitAnswer` den Strang mit `pause_reason` `question` (`AwaitAnswer::REASON`); Item, Status und Zuweisung bleiben, kein Kommentar.
  `AnswerQuestion` und `WithdrawQuestion::write` rufen `AwaitAnswer::release` in ihrer Transaktion (Item gesperrt): der Strang ist wieder offen, ohne Auftrag.
  `question.answered` steht in `AgentConsumer::TYPES`; `FollowEvent::answered` weckt den fragenden Bot durch die Tür mit `{kind: answer, question_id}`, als `WokeBy::Person` (ein antwortender Bot als `Agent`); Fragen von Personen und von werkbuch wecken nichts; ohne Strang am eigenen Item läuft `answer` leicht wie `comment` (`WakeAgent::LIGHT`), und der Schlusstext wird Kommentar.
  `RunPrompts::answers` liest beim Claim jede beantwortete Rückfrage der Anlässe und zeigt Frage, Option, Eingabe (bei `input.variable` nur „Variable `X` gesetzt“) und Notiz als zitierte Daten.
  `pause_reason` `question` ist nicht `needs_person`: „Zu tun“ (WEBU-248) zeigt es nicht als zurückgegeben, die offene Rückfrage steht dort selbst.
  In einem archivierten Projekt bleibt der Strang wie jeder andere stehen; nach dem Wiederherstellen weckt die Antwort.
  Tests: `tests/Feature/Agents/QuestionWaitTest.php`, `tests/Integration/AnswerRaceTest.php`.
- **Zu tun: Abfrage, REST und MCP** (WEBU-248, Spec Zu tun 7.1, 7.4, Ruling WEBU-248): `ListTodo::run($actor)` ist die eine Abfrage für REST, MCP und das Dashboard; sie speichert nichts und gibt eine Liste ohne Seiten.
  Einträge `question` (offene Rückfragen an den Leser, `Question::openFor`) vor `returned` (offene, ihm zugewiesene Items, deren Strang mit `needs_person` und `pause_kind` `person` hält; ein gestoppter oder von einer Person übernommener Strang nicht), je die älteste zuerst (zurückgegebene nach `paused_at`); ein Strang mit `pause_reason` `question` (WEBU-246) ist kein `returned`.
  Nur Items in Projekten, die der Leser sieht und die nicht archiviert sind; ein Bot hat eine leere Liste.
  Der Grund ist der letzte Kommentar des Bots am Item als Markdown, `null` ohne einen; die Rückfrage kommt als `QuestionResource`.
  `GET /todo` (`TodoController`, `TodoEntryResource`), MCP `todo` (eine Aktion `list`); beantwortet wird über `POST /questions/{question}/answer`.
  Tests: `tests/Feature/Todo/TodoApiTest.php`, Zeilen in `matrix.php`, `routes.php`, `tools.php`, `McpLeakTest`.
