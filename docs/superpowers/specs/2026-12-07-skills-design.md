# Skills für Agenten: Design

Stand 2026-12-07. Richtung von Rafael am 2026-12-07 im Gespräch festgelegt. *(Rafael)* heißt: von Rafael entschieden. *(Claude)* heißt: Vorschlag von Claude, gilt mit der Freigabe dieser Spec.

Baut auf `2026-12-03-mcp-server-design.md` auf: derselbe Aufbau (Katalog der Organisation, Haken im Projekt), aber ohne Geheimnisse und ohne Änderung am Runner.

## 1. Warum

Ein Agent lernt heute nichts dazu. Hat er ein Vorgehen gefunden, das gut funktioniert, ist es mit dem Auftrag weg, und der nächste Auftrag erfindet es neu oder macht es anders. Die Arbeitsregeln der Organisation sind dafür der falsche Ort: sie stehen ganz in jedem Prompt und sollen kurz bleiben.

Ein Skill ist ein Vorgehen mit Namen: wann man es braucht und wie es geht. Der Agent sieht in jedem Auftrag nur Name und Beschreibung und liest den Text, wenn die Arbeit dazu passt.

## 2. Ziele, Nicht-Ziele, Anti-Ziele

**Ziele**
- Skills einmal in der Organisation pflegen, je Projekt einschalten, wie die MCP-Server *(Rafael)*.
- Jede Änderung ist eine Version, alte bleiben lesbar und lassen sich wiederherstellen, wie im Wiki *(Rafael)*.
- Ein Agent kann einen Skill oder eine Änderung vorschlagen. Wirksam wird der Vorschlag erst, wenn ein Org-Admin ihn freigibt *(Rafael)*.
- Ein Weg für jedes CLI: nichts hängt an Claude-Plugins oder an etwas, das nur ein CLI kann *(Rafael)*.

**Nicht-Ziele**
- Git, ein Repository in werkbuch, Abgleich mit Skills auf einem Rechner *(Rafael)*.
- Skripte, Bilder und Beidateien: ein Skill ist Text *(Rafael, für die erste Fassung)*.
- Vergleich zweier Versionen Zeile für Zeile. Wie im Wiki liest man eine Version *(Claude)*.
- Eine eigene Benachrichtigung für Vorschläge. Der Agent kommentiert an seinem Ticket *(Claude)*.
- Mitgelieferte Skills, Skills je Bot oder je Art des Auftrags, Vorschläge von Personen ohne Org-Admin-Recht *(Claude)*.

**Anti-Ziele**
- Ein Text, den ein Agent in einem Auftrag geschrieben hat, steuert einen späteren Auftrag, ohne dass ein Org-Admin ihn freigegeben hat.
- Ein Skill setzt den Basisvertrag oder die Arbeitsregeln außer Kraft.

## 3. Ansätze

- **A: Git-Repo als Quelle, werkbuch hält Repo und Commit, der Runner holt den Stand.** Eine Quelle für Rechner und Agenten, Skripte gingen mit. Verworfen *(Rafael)*: Vorschläge wären Pull Requests in einem zweiten Repo, und lokal braucht die Skills niemand.
- **B: Ein Git-Repository in werkbuch selbst.** Verworfen *(Claude)*: ein Git-Server mit Protokoll, Rechten und Speicher für etwas, das eine Versionstabelle leistet.
- **C: Skills als Text in werkbuch, Versionen wie im Wiki. Gewählt** *(Rafael)*.

Für die Auslieferung gab es zwei Wege. Der Runner könnte die Texte als Dateien ablegen, je CLI an anderer Stelle. Gewählt ist der andere *(Claude)*: der Prompt nennt Name und Beschreibung, den Text liest der Agent über `werkbuch-run`. Das geht mit jedem CLI gleich, braucht keinen neuen Runner und keine Dateien, die nach dem Auftrag aufzuräumen sind.

## 4. Der Katalog der Organisation

Einstellungen → Organisation → **Skills**: Liste, Anlegen, Bearbeiten, Löschen, Versionen, Vorschläge.

| Feld | Regel |
|---|---|
| Name | `[a-z0-9-]`, eindeutig. So nennt ihn der Prompt. Nach dem Anlegen fest. |
| Beschreibung | Wann der Agent den Skill braucht, höchstens 1 000 Zeichen. Sie steht in jedem Auftrag der Projekte mit Haken, der Text nicht. |
| Text | Markdown, höchstens 20 000 Zeichen. |
| Aktiv | Schalter, gilt ab dem nächsten Auftrag. |

**Versionen.** Jedes Speichern von Beschreibung oder Text durch einen Org-Admin ist eine neue Version mit Nummer, Autor und Zeit. Es gilt immer die neueste. Eine alte Version lässt sich lesen und wiederherstellen. Wiederherstellen macht eine neue Version mit dem alten Inhalt, wie im Wiki.

**Rechte** *(Claude, nach dem Vorbild von WEBU-145)*: Org-Admins lesen und schreiben, in der Sitzung und mit einem persönlichen Token. Wer ein Projekt sieht, liest die Skills, die dort eingeschaltet sind.

## 5. Vorschläge

Ein Agent mit einem Auftrag der Art Arbeit kann vorschlagen: einen neuen Skill (Name, Beschreibung, Text) oder eine neue Fassung eines bestehenden (Beschreibung, Text). Dazu gehört immer der Anlass in ein bis zwei Sätzen. Ein Review kann nichts vorschlagen, es schreibt nichts.

- Ein Vorschlag ändert nichts an dem, was Agenten bekommen. Ein vorgeschlagener neuer Skill steht im Katalog als „vorgeschlagen“ und wird nicht ausgeliefert.
- Der Vorschlag merkt sich Auftrag und Ticket, aus dem er kommt. Der Agent nennt ihn in einem Kommentar an diesem Ticket.
- Je Skill gibt es höchstens einen offenen Vorschlag. Ein neuer ersetzt den offenen.
- Ein Org-Admin **gibt frei** (der Vorschlag wird die neue Version, Autor bleibt der Agent, freigegeben von der Person), **übernimmt mit Änderungen** (der Editor öffnet mit dem Vorschlag, Speichern macht die neue Version und schließt den Vorschlag) oder **lehnt ab**, mit einem Grund. Der Grund steht als Kommentar am Ticket des Vorschlags, damit der Agent ihn im nächsten Auftrag lesen kann.
- Ein freigegebener neuer Skill ist aktiv und im Projekt des Auftrags eingeschaltet *(Claude)*.

Mit einem Run-Token geht nur das Vorschlagen. Anlegen, Ändern, Freigeben, Ablehnen, Löschen und der Haken im Projekt sind 403 `agent_forbidden`.

## 6. Im Projekt

Projekteinstellungen → Agenten → **Skills**: je aktivem Skill ein Haken, Standard aus. Den Haken setzen Org-Admins und die Admins des Projekts *(Claude)*: anders als bei MCP-Servern hängt an einem Skill kein Zugang, und sein Text ist von einem Org-Admin freigegeben.

Der Haken gilt für alle Aufträge aller Agenten im Projekt, Arbeit und Review. Es zählt das Projekt des Auftrags.

## 7. Der Auftrag

**Prompt.** Hat das Projekt aktive Skills mit Haken, bekommt der Prompt einen eigenen Abschnitt nach den Arbeitsregeln: je Skill Name und Beschreibung, dazu der genaue Aufruf, mit dem der Agent den Text liest. Der Abschnitt sagt: Passt die Beschreibung auf das, was du gleich tust, lies den Skill vorher und folge ihm. Vertrag und Arbeitsregeln gehen vor. Ohne Skills fehlt der Abschnitt.

**Lesen.** Der Agent liest den gültigen Text über `werkbuch-run`, in Arbeit und Review. Er bekommt nur Skills, die im Projekt seines Auftrags eingeschaltet und aktiv sind. Einen offenen Vorschlag zu einem Skill kann er lesen, damit er nicht denselben zweimal macht.

**Vorschlagen.** Der Basisvertrag der Art Arbeit nennt in einem Satz, dass der Agent ein bewährtes Vorgehen als Skill vorschlagen kann und dass der Vorschlag erst nach Freigabe gilt. Die Standard-Arbeitsregel (`resources/agents/rules/`) sagt, wann sich das lohnt: wenn er dasselbe Vorgehen zum zweiten Mal von Hand baut.

**Runner.** Unverändert. Die Protokollversion bleibt.

**Protokoll des Auftrags.** Bleibt, wie es ist: der Aufruf zum Lesen steht dort wie jeder andere.

## 8. REST, MCP, Events, Doku

- REST unter `/api/v1` mit OpenAPI, Vertrag und Rechte-Matrix (Spalte `run_token` wie bei den MCP-Servern).
- MCP: Lesen und Schreiben für Org-Admins, Lesen und Vorschlagen für Run-Tokens. Die Aktionen bekommen eigene Tools und werden nicht in `agents` und `manage-agents` gequetscht: `manage-agents` steht bei 11 342 von 12 288 Bytes. Der Platz in `tools/list` hängt an WEBU-164.
- Events für Anlegen, Ändern, Vorschlagen, Freigeben, Ablehnen, Löschen und den Haken: Name und Versionsnummer, nie der Text (wie `page.updated`).
- Doku in `docs/{en,de}`: Abschnitt in `agents.md`, `mcp.md`, `upgrading.md`, Screenshots, a11y-Einträge. Beispiele nur fiktiv.

## 9. Reihenfolge

1. Katalog mit Versionen: Daten, Regeln, REST, MCP für Org-Admins, Events
2. Haken im Projekt, Abschnitt im Prompt, Lesen im Auftrag
3. Vorschlagen, Freigeben, Ablehnen
4. Oberfläche, Doku, Screenshots
5. Abnahme am laufenden Betrieb durch Rafael

## 10. Abnahme

- Auftrag in einem Projekt mit Haken: der Prompt nennt Name und Beschreibung des Skills, der Agent kann den Text lesen. Ohne Haken, inaktiv, nur vorgeschlagen oder anderes Projekt: der Prompt nennt ihn nicht, und Lesen wird abgelehnt.
- Arbeit und Review bekommen dieselben Skills.
- Ein Vorschlag ändert nicht, was der nächste Auftrag bekommt. Nach der Freigabe bekommt der nächste Auftrag die neue Fassung.
- Mit einem Run-Token ist alles außer Lesen und Vorschlagen 403. Ein Review kann nicht vorschlagen.
- Nach einer Ablehnung steht der Grund als Kommentar am Ticket, aus dem der Vorschlag kam.
- Jede gespeicherte Änderung ist eine Version. Eine wiederhergestellte Version gilt ab dem nächsten Auftrag.
- Kein Event trägt den Text eines Skills.
- Ein Runner von vor dieser Änderung arbeitet ohne Update mit Skills.
- Ein echter Lauf: Der Agent schlägt in einem Auftrag einen Skill vor, Rafael gibt ihn frei, ein zweiter Auftrag liest ihn und hält sich daran.

## 11. Dem Umsetzenden überlassen

Tabellen und Namen, Problem-Codes, Namen der Tools und Aktionen, Texte der Oberfläche, Wortlaut des Abschnitts im Prompt, Schnitt der Pull Requests.

## Änderungen vom 2026-12-08

- Ein Run-Token liest keine offenen Vorschläge (Abschnitt 7, „Lesen“): ihr Text stammt von einem anderen Agenten und ist nicht freigegeben. Ein neuer Vorschlag ersetzt den offenen desselben Skills ohnehin (WEBU-168).
- Auch Org-Admins können vorschlagen, ohne Auftrag; ihr neuer Skill wird bei der Freigabe in keinem Projekt eingeschaltet (WEBU-168).
- „Im Katalog als vorgeschlagen“ ist die Liste `GET /skill-proposals`; die Oberfläche (WEBU-169) stellt sie neben die Skills.

## Änderungen vom 2026-12-22

- Das Token jedes Auftrags listet den Katalog der Organisation ohne Text (`GET /skills`, MCP `skills` `list`): Name, Beschreibung und ob er aktiv ist, auch Skills, die sein Projekt nicht eingeschaltet hat. Den Text liest es weiter nur für Skills seines Projekts (Abschnitt 7, WEBU-310).
- Das Token jedes Auftrags listet die Vorschläge (`GET /skill-proposals`, MCP `skills` `proposals`), aber nur mit `id`, `skill_id`, `name`, `status` und den Zeiten; Beschreibung, Text, Anlass und Grund einer Entscheidung nicht. Einen einzelnen Vorschlag liest es weiter nicht. Das ersetzt den ersten Punkt vom 2026-12-08 (WEBU-310).
- Die Standard-Arbeitsregel sagt, vor einem Vorschlag beide Listen zu lesen. Passt ein Skill, den das Projekt nicht eingeschaltet hat, nennt der Agent ihn am Ticket, statt vorzuschlagen: eine neue Fassung geht nur für Skills seines Projekts (WEBU-310).
- Abschnitt 5, Prüfung durch den Manager (WEBU-311): Den Text offener Vorschläge bekommt außer Org-Admins nur die Runde des Managers, über ihre Lage, nie über ein Recht der API. Sie prüft jeden Vorschlag einmal und fragt einen Org-Admin an einem eigenen Ticket. Die Optionen geben frei (`approve_skill`, wie vorgeschlagen oder in ihrer Fassung, eingeschaltet in den dort genannten Projekten) oder lehnen ab (`reject_skill`, Grund aus der Notiz der Antwort, sonst aus der Option).
- Ausgeführt wird mit dem Recht der antwortenden Person, nur ein Org-Admin wählt diese Optionen; die Runde selbst entscheidet nichts. Wer in den Einstellungen entscheidet, einen Vorschlag ersetzt oder seinen Skill löscht, zieht damit die offene Rückfrage dazu zurück. Fragen mit diesen Optionen darf nur eine Person oder die Runde, kein anderer Auftrag; die Fassung an einer Option liest nur eine Person, und die Karte zeigt sie samt Projekten an der Option (WEBU-311).
