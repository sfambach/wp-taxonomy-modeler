# Audit: Mensch, KI oder Prozess (D-1698)

Idealbild «Ehrliche Automatik», P0 Audit ([D-1690](../../NewConcept/90-decision-log.md)); Befund gap-B S3/S4, gap-G G24.
Beschluss: [D-1698](../../NewConcept/90-decision-log.md) (Prüftor 04.12.). Freigabe unter Bedingung: eigener Grenzlauf auf Earth (Strecke 3) grün, erst dann Version und Release.

## Wer steht hinter einer Änderung

```mermaid
flowchart TD
  R["Anfrage"] --> J{"Cron oder WP-CLI?"}
  J -->|ja| P["process · Cron-Hook / CLI-Befehl"]
  J -->|nein| A{"REST-Route eines KI-Adapters?"}
  A -->|ja| K["ai · Adapter · Ability"]
  A -->|nein| W{"Anwendungspasswort?"}
  W -->|ja| P2["process · Name des Passworts"]
  W -->|nein| U{"angemeldeter Mensch?"}
  U -->|ja| H["human"]
  U -->|nein| P3["process · Route"]
```

Jede Zeile im Änderungsbuch trägt seit Schema 61 `actor_kind` (human · ai · process), `actor_via` (der Weg) und
`confirmed_by` (wer übernahm). Alte Zeilen bleiben leer und heißen auf der Seite «Nicht erfasst» — geraten wird nicht ([D-296](../../NewConcept/90-decision-log.md)).
Die Seite «Änderungen» zeigt die Spalte «Akteur» und filtert danach.

## Einstellungen im selben Buch

```mermaid
flowchart LR
  F["Einstellungsformular (admin-post / options.php)"] --> O["update_option taxmod_ / taxmail_ / taxebay_ / taxship_"]
  O --> J["Zeile je Option, vorher/nachher, ein Akt je Anfrage"]
  J --> U["Rückgängig: alter Wert zurück, als neuer Akt"]
```

Eine Stelle für alle Module: das Protokoll hört auf `updated_option` / `added_option` / `delete_option`, nur während ein Mensch ein
Formular abschickt. Dieselbe Option, von Cron oder Seitenaufruf geschrieben, ist Zustand und bleibt draußen. Geheimes (Name oder
Schlüssel mit pass/secret/token/key/credential/auth) steht ohne Wert drin; sein Rückgängig wird mit Grund verweigert ([D-1611](../../NewConcept/90-decision-log.md)).

## Angenommen, was der Plan nicht sagte

- **KI am Weg, nicht am Benutzer erkannt.** Gemessen 04.12. live: der Connector meldet sich per OAuth (Easy MCP AI) **als Benutzer 1**
  an, kein Anwendungspasswort, kein eigener Benutzer. Eine Benutzermeta «KI» (Brief Punkt 2) hätte jeden Klick des Eigentümers zur
  KI gemacht. Erkannt wird deshalb die REST-Route des Adapters (`/easy-mcp-ai/`, `/mcp/`, Filter `taxmod_ai_routes`).
- **Anwendungspasswort = Prozess** (ein Skript, kein Mensch am Bildschirm), benannt nach dem Passwort.
- **Modell der KI** nicht erfasst: der Adapter sagt es nicht. `actor_via` nennt Adapter und Ability.
- **`confirmed_by`** wird nur gesetzt, wo ein Mensch eine KI-Änderung übernimmt (`ChangeActor::confirming()`); heute gibt es
  diesen Schritt noch nicht (kommt mit G17/G24). Bis dahin zeigt die Seite «von keinem Menschen bestätigt».
- **Je Zeile gestempelt** wie `by_user_id`, nicht nur an der ersten Zeile des Akts — eine Abfrage weniger beim Lesen.
- **Aufbewahrung** nicht entschieden (INF-130).

Wächter: `scripts/dev/change-actor-check.php`.
