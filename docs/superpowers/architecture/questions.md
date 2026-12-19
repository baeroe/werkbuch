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
- **Rückfragen: Agenten warten** (WEBU-246, Spec Zu tun 6.2, Ruling WEBU-246): Endet eine Session mit einer offenen Rückfrage eines Auftrags des Strangs an seinem Item, pausiert `AwaitAnswer` den Strang mit `pause_reason` `question` (`AwaitAnswer::REASON`); Item, Status und Zuweisung bleiben, kein Kommentar.
  `AnswerQuestion` und `WithdrawQuestion::write` rufen `AwaitAnswer::release` in ihrer Transaktion (Item gesperrt): der Strang ist wieder offen, ohne Auftrag.
  `question.answered` steht in `AgentConsumer::TYPES`; `FollowEvent::answered` weckt den fragenden Bot durch die Tür mit `{kind: answer, question_id}`, als `WokeBy::Person` (ein antwortender Bot als `Agent`); Fragen von Personen und von werkbuch wecken nichts; ohne Strang am eigenen Item läuft `answer` leicht wie `comment` (`WakeAgent::LIGHT`), und der Schlusstext wird Kommentar.
  `RunPrompts::answers` liest beim Claim jede beantwortete Rückfrage der Anlässe und zeigt Frage, Option, Eingabe (bei `input.variable` nur „Variable `X` gesetzt“) und Notiz als zitierte Daten.
  `pause_reason` `question` ist nicht `needs_person`: „Zu tun“ (WEBU-248) zeigt es nicht als zurückgegeben, die offene Rückfrage steht dort selbst.
  In einem archivierten Projekt bleibt der Strang wie jeder andere stehen; nach dem Wiederherstellen weckt die Antwort.
  Tests: `tests/Feature/Agents/QuestionWaitTest.php`, `tests/Integration/AnswerRaceTest.php`.
