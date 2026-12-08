# Variablen je Projekt für die Befehle des Worktrees: Design

Stand 2026-12-07. Von Rafael am 2026-12-07 in Auftrag gegeben („pflegbare Secrets pro Projekt, ähnlich wie MCPs“). *(Rafael)* heißt: von Rafael entschieden. *(Claude)* heißt: Vorschlag von Claude, gültig, solange Rafael nicht widerspricht.

Erster Schnitt aus WEBU-53 („Secrets für Agenten“). Ergänzt `2026-11-23-runner-design.md`, Abschnitt 8.4 (Setup- und Teardown-Befehle) und 10.3 (Einstellungen des Projekts). Lehnt sich an `2026-12-03-mcp-server-design.md` an: Speicher, Übergabe im Claim und Schwärzen funktionieren wie bei den Umgebungsvariablen eines lokalen MCP-Servers.

## 1. Warum

Die App eines Strangs braucht Werte, die nicht im Repo stehen. Bei KRIM-43 war der Code fertig, aber in der `.env` des Worktrees waren alle Stripe-Werte leer, und der Agent konnte den Testkauf für den Nachweis nicht machen (KRIM-47). Eine Person hat die Schlüssel per SSH auf dem Worker eingetragen. Das gilt nur für diesen einen Worktree: der nächste Strang beginnt wieder leer, und der Agent weiß vorher nicht, ob die Werte da sind.

## 2. Ziele, Nicht-Ziele, Anti-Ziele

**Ziele**
- Name und Wert je Projekt in werkbuch pflegen *(Rafael)*.
- Setup- und Stop-Befehl des Projekts sehen die Variablen in ihrer Umgebung. Der Setup-Befehl entscheidet, was damit geschieht (bei krimischmaus: in die `.env` des Worktrees schreiben) *(Claude)*.
- Der Agent weiß aus dem Auftrag, welche Namen es gibt *(Claude)*.

**Nicht-Ziele** *(Claude)*: Variablen in der Umgebung des Agenten-CLI selbst (siehe 3; seine Shell bekommt sie seit WEBU-192, siehe 10); Variablen der Organisation oder ein Katalog mit Haken; Variablen je Bot oder je Art des Auftrags; Beschränkung auf Hosts; ein Protokoll der Nutzung; der Teardown-Befehl (läuft Tage später ohne Auftrag); Dateien als Wert. Das bleibt in WEBU-53.

**Anti-Ziele**
- Ein Wert in einer Antwort der API, in Event, Log oder Protokoll oder auf einer Befehlszeile.
- Der Runner selbst legt einen Wert auf der Platte ab oder behält ihn nach dem Auftrag.

## 3. Ansätze

- **A: Datei auf dem Worker, die der Setup-Befehl einliest.** Geht heute ohne Code. Verworfen: nichts davon pflegt man in werkbuch, jede Maschine braucht die Datei, und der Agent sieht nicht, was es gibt.
- **B: Variablen am Projekt, im Claim an den Runner, nur für die Befehle des Projekts. Gewählt** *(Claude)*.
- **C: wie B, dazu in der Umgebung des Agenten-CLI.** Verworfen *(Claude)*: Namen der App stoßen mit denen des CLI zusammen. Ein `ANTHROPIC_API_KEY` der App würde Claude Code vom Login auf diesen Schlüssel umstellen. Der Agent kommt bei B trotzdem an die Werte, wenn der Setup-Befehl sie in den Worktree schreibt.
- **D: Katalog der Organisation mit Haken je Projekt, wie bei den MCP-Servern.** Verworfen *(Claude)*: ein Stripe-Testschlüssel gehört zu genau einem Projekt.

## 4. Im Projekt

Projekteinstellungen → Agenten, bei den Befehlen des Worktrees: **Variablen**. Liste aus Name und Wert, Anlegen, Wert ersetzen, Löschen.

| Feld | Regel |
|---|---|
| Name | `[A-Za-z_][A-Za-z0-9_]*`, höchstens 64 Zeichen, eindeutig im Projekt. Nicht `WERKBUCH_…` und nicht `GIT_…`: die setzt der Runner selbst. |
| Wert | 1 bis 8000 Zeichen, auch mehrzeilig, ohne NUL. Nach dem Speichern zeigt werkbuch nur den Namen. Ein leer gelassener Wert behält den gespeicherten Wert desselben Namens. Ein neuer Name ohne Wert ist 422. |
| Anzahl | höchstens 30 je Projekt |

Pflegen darf, wer die Befehle des Worktrees ändern darf (`project.manage`) *(Claude)*: wer den Setup-Befehl schreibt, bestimmt ohnehin, was auf dem Runner läuft. Die Namen sieht, wer die Agenten-Einstellungen des Projekts sieht.

Die Werte liegen verschlüsselt mit `APP_KEY` (wie die Umgebungsvariablen eines MCP-Servers) und stehen nie in `toArray()`.

Der Hilfetext sagt: Setup- und Stop-Befehl sehen diese Variablen. Was der Setup-Befehl in den Worktree schreibt, etwa in eine `.env`, kann der Agent lesen. Nimm Test- oder Leseschlüssel, nie einen Live-Schlüssel mit vollen Rechten.

## 5. Der Auftrag

**Claim:** Er nennt die Variablen mit Name und Wert, bei jedem Auftrag, der die Befehle des Projekts ausführt. Aufträge ohne Schreibplatz bekommen sie nicht. Nur die Antwort des Claims trägt die Werte. Lassen sie sich nicht entschlüsseln (neuer `APP_KEY`), fehlen sie, werkbuch meldet den Fehler ohne Werte, und der Auftrag läuft. Ein älterer Runner übergeht das Feld; die Protokollversion bleibt, die Doku nennt die nötige Runner-Version.

**Runner:**
- Setup- und Stop-Befehl bekommen die Variablen in ihre Umgebung, neben `WERKBUCH_WORKTREE` und `WERKBUCH_STRAND`. Der Setup-Befehl läuft bei jedem Auftrag mit Schreibplatz neu: ein geänderter Wert gilt ab dem nächsten Auftrag, auch in bestehenden Worktrees.
- Das Agenten-CLI selbst, die MCP-Server und der Teardown-Befehl bekommen sie nicht. Die Shell-Befehle eines Agenten mit Claude Code bekommen sie seit WEBU-192 (siehe 10).
- Der Runner schreibt die Werte in keine Datei, die den Auftrag überlebt, auch nicht in die Notiz neben dem Worktree.
- **Schwärzen:** `redact.Hold` für jeden Wert, `Release` am Ende. Die Ausgabe der Befehle im Protokoll des Auftrags ist damit geschwärzt. `Hold` übergeht Werte unter acht Zeichen.

**Prompt:** Der Basisvertrag nennt bei Aufträgen mit Schreibplatz die Namen in einem Satz: Setup- und Stop-Befehl des Projekts kennen sie, und ihre Werte gehören in keinen Commit, Kommentar, Pull Request oder Nachweis. Ohne Variablen fehlt der Satz.

## 6. REST, MCP, Events, Doku

- REST unter `/api/v1` mit OpenAPI, Vertrag und Rechte-Matrix. Lesen gibt die Namen. Schreiben in der Sitzung und mit persönlichem Token (Fähigkeit `write`), wie bei den MCP-Servern seit WEBU-145.
- MCP: Namen lesen und Variablen setzen als Aktionen von `agents` und `manage-agents`, soweit das Budget reicht.
- Run-Tokens lesen und schreiben nichts davon (403 `agent_forbidden`).
- Änderungen schreiben ein Event am Projekt, das nur Namen nennt: dazugekommen, Wert ersetzt, entfernt.
- Doku: Abschnitte in `agents.md` und `runner.md` (`docs/{en,de}`) mit einem Beispiel für einen Setup-Befehl, der Variablen in eine `.env` schreibt, `upgrading.md`, Screenshot, a11y-Einträge. Beispiele nur fiktiv.

## 7. Reihenfolge

1. Daten, Regeln, REST, MCP, Events
2. Claim, Basisvertrag, Runner mit Schwärzen
3. Oberfläche, Doku, Screenshot

## 8. Abnahme

- Auftrag mit Schreibplatz in einem Projekt mit Variablen: Setup- und Stop-Befehl sehen sie (`echo "$NAME"` in eine Datei zeigt den Wert). Im anderen Projekt und im Auftrag ohne Schreibplatz: nicht.
- Die Umgebung des Agenten-CLI und des Teardown-Befehls enthält sie nicht (die Shell des Agenten mit Claude Code schon, siehe 10).
- Gibt der Setup-Befehl einen Wert aus, steht im Protokoll des Auftrags der geschwärzte Text.
- Kein Wert in einer Antwort (außer dem Claim), keinem Event, keinem Log, auf keiner Befehlszeile, in keiner Datei des Runners.
- Speichern mit leerem Wert behält den alten. Neuer Name ohne Wert, Name mit `WERKBUCH_` oder `GIT_`, doppelter Name, 31 Variablen: 422.
- Mitglied ohne `project.manage` und Run-Token: kein Schreiben. Run-Token: auch kein Lesen.
- Der Basisvertrag nennt die Namen, ohne Variablen keinen Satz.
- Ein echter Lauf mit Claude Code: der Setup-Befehl schreibt eine Variable in eine `.env`, der Agent liest sie dort.

Rafael prüft nach dem Release mit krimischmaus: Stripe-Testwerte als Variablen, der Setup-Befehl schreibt sie in die `.env`, ein neuer Strang macht den Testkauf ohne Handarbeit auf dem Worker.

## 9. Dem Umsetzenden überlassen

Tabellen und Namen, eigener Endpunkt oder Schlüssel der Agenten-Einstellungen, Problem-Codes, Texte der Oberfläche, Name des Events.

## 10. Änderungen vom 2026-12-08 (WEBU-192)

Anlass: SCHATZ-44, der Agent konnte einen eingetragenen `ANTHROPIC_API_KEY` nicht prüfen. *(Rafael)*: Agenten in Aufträgen mit Schreibplatz bekommen die Variablen in ihrer Shell; das CLI selbst weiterhin nicht (der Grund gegen Ansatz C bleibt).

- **Claude Code:** Der Runner schreibt die Variablen als `export NAME='wert'` in eine Datei seines privaten Ordners des Auftrags (`0600`, neben der MCP-Konfiguration) und setzt `CLAUDE_ENV_FILE` auf sie. Claude Code liest die Datei vor jedem Bash-Befehl, auch in neuen Worktrees und ohne Setup-Befehl. Die Datei geht mit dem Ordner am Ende des Auftrags. Geprüft mit Claude Code 2.1.332: ein Dummy-`ANTHROPIC_API_KEY` in der Datei ist in der Shell gesetzt, der Lauf rechnet über das Abo ab *(Claude)*.
- **Codex:** bekommt sie nicht in der Shell. Codex kennt keinen Weg, Werte nur an seine Befehle zu geben, ohne sie auf die Befehlszeile (`-c shell_environment_policy.set…`) oder in seine eigene Umgebung zu legen, wo Namen wie `OPENAI_BASE_URL` oder `CODEX_API_KEY` das CLI umstellen würden *(Claude)*. Offen in WEBU-193.
- **Basisvertrag:** Bei Claude Code sagt der Satz, dass Shell-Befehle sowie Setup- und Stop-Befehl die Variablen in ihrer Umgebung haben und dass der Agent keinen Wert ausgibt; bei Codex bleibt der Satz aus 5.
- **Schwärzen:** unverändert, jede Zeile des Protokolls geht durch `redact.String`; gibt ein Shell-Befehl einen Wert aus, steht dort der geschwärzte Text.
- Aufträge ohne Schreibplatz und ein älterer Runner: keine Variablen in der Shell. Nötige Runner-Version: 0.8.0.
