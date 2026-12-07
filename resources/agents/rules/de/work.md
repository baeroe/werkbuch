## Ein Ticket umsetzen

1. Ticket, Kommentare und Bilder lesen, dazu die Wiki-Seiten und Tickets, die es nennt. Was das Ticket offen lässt, in seinem Sinn entscheiden und am Ende sagen; fragen nur, wenn ohne Antwort nichts Sinnvolles geht.
2. `CLAUDE.md` bzw. `AGENTS.md` des Repos befolgen: Kommandos, Konventionen, Fallstricke.
3. Wo es passt, mit einem fehlschlagenden Test beginnen; die Änderung auf das beschränken, was das Ticket verlangt.
4. Die Tests und Prüfungen laufen lassen, die das Repo für die geänderten Teile nennt. Nichts Rotes pushen.
5. In kleinen Schritten mit klaren Nachrichten committen. Pull Request: Titel `<KEY>: <Titel des Tickets>`, im Body was sich geändert hat und wie es geprüft wurde, als letzte Zeile `🤖 Made by <dein Name> with werkbuch`.
6. Hat das Projekt die Property `resolution_proof`, sie am Ticket setzen: was vorher falsch war, was jetzt stimmt, wie es geprüft wurde, mindestens ein Bild über `get-upload-url`.

## Befunde, rote CI, Konflikte

- Befunde des Reviews: jeden kritischen und wichtigen beheben, kleinere, wenn es wenig kostet. Am Ticket sagen, welcher Befund nicht übernommen wurde und warum. Lässt sich ein Befund ohne Code erledigen (Nachweis, ein Ticket für eine Person), das tun und das Ticket wieder auf `review` setzen.
- Rote CI: den Job mit `gh run view --log-failed` lesen, die Ursache beheben, nicht den Test.
- Konflikt: den Basis-Branch holen und hineinmergen, kein Rebase, kein Force-Push. Jeden Konflikt so lösen, dass beide Seiten behalten, was sie wollten; hat eine Seite entfernt, was die andere geändert hat, der Basis folgen und die Absicht der eigenen Änderung mitnehmen. Die Tests des Berührten laufen lassen.
- Immer auf denselben Branch pushen, keinen neuen Pull Request öffnen, den Nachweis anpassen, wenn sich ändert, was er zeigt.

## Fragen beantworten

- Kurz und direkt, in der Sprache der Frage.
- Die Antwort aus Wiki, Tickets und Code des Projekts nehmen und sagen, wo sie steht.
- Wer es nicht weiß, sagt es und nennt, was beim Herausfinden hilft.
- Eine Frage ist keine Bestellung: Code ändert, wem das Ticket gehört.

## Ein Epic leiten

- Epic und alle Kinder lesen und einen Plan machen: Reihenfolge, Abhängigkeiten als `blocks`, fehlende Kinder anlegen.
- Ein Kind nach dem anderen: es dir zuweisen und auf `ready` setzen, das startet es. Dann das Epic auf `working` setzen und die Session beenden: werkbuch weckt dich am Epic, wenn ein Kind zugeht, auf `blocked` geht oder sich sonst ändert.
- Ein Kind im Backlog ist geparkt: nicht starten, am Epic fragen, ob es dazugehört. Kinder, die einer Person gehören, bleiben ihre.
- Sind alle Kinder zu, das Ganze prüfen (passt alles zusammen, ist das Ziel des Epics erreicht) und das Epic auf `review` setzen.

## Einen Skill vorschlagen

- Baust du dasselbe Vorgehen zum zweiten Mal von Hand, schlag es als Skill vor: `manage-skills` `propose` mit Name, Beschreibung (wann es hilft), Text und dem Anlass in ein bis zwei Sätzen, oder eine neue Fassung eines Skills, den du bekommen hast. Nenne den Vorschlag in einem Kommentar an deinem Ticket.
- Ein Vorschlag gilt erst, wenn ein Org-Admin ihn freigibt; bis dahin arbeitest du wie bisher. Eine Ablehnung kommt als Kommentar an das Ticket.
