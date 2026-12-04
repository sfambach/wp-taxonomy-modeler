# Nummernkreise: Präfix je Objektart (D-1703)

**Entscheidung:** [D-1703](../../NewConcept/90-decision-log.md) (W2-14), ergänzt [D-1032](../../NewConcept/90-decision-log.md) und [D-1223](../../NewConcept/90-decision-log.md); Präfix-Form «kurz wie die Etiketten (M-12345)», Stefan 04.12.2026 06:39 UTC auf der Karte.
**Grundlage:** Idealbild «Nummernkreise je Objektart mit Präfix (z. B. MAT-, CH-, WE-, FA-, SN-), lückenlos und eindeutig, vom Core vergeben, auch unter Mehrbenutzerbetrieb kollisionsfrei»; Abgleich `/mnt/project-files/idealbild/nummernkreise-vorschlag.md`.
**Wächter:** `scripts/dev/object-number-check.php`, Kerntest `tests/Core/ScannedCodeTest.php`.

```mermaid
flowchart LR
  L["Lager: O · K · M · E · P · W · B"] -->|taxmod_label_kinds| T["eine Tabelle<br/>Buchstabe → Wort"]
  F["Fertigung: F"] -->|taxmod_label_kinds| T
  V["Verkauf: V"] -->|taxmod_label_kinds| T
  T --> N["ObjectNumber: «M-12345» als Link"]
  T --> S["Scanner: ScannedCode"]
  T --> E["Etiketten: LabelKinds::isCode"]
```

Die Nummer eines Objekts ist seine Satz-Id ([D-995](../../NewConcept/90-decision-log.md)); davor steht der Buchstabe seiner Art. Es wird nichts umnummeriert ([D-340](../../NewConcept/90-decision-log.md)). Die Buchstaben stehen an **einer** Stelle je Modul und laufen über **einen** Filter zusammen; Bildschirm, Etikett und Scan lesen dieselbe Tabelle.

| Buchstabe | Art | Meldet | Scan öffnet |
|---|---|---|---|
| O | Lagerort | Lager | Lagerstruktur |
| K | Box | Lager | Lagerstruktur |
| M | Material | Lager | Bestand des Materials |
| E | Exemplar | Lager | — |
| P | Posten (Charge) | Lager | Bestand des Materials |
| W | Wareneingang (Bestellung) | Lager | Bestellung im Wareneingang |
| B | Kauf | Lager | Bestellung im Wareneingang, an der Zeile des Kaufs |
| F | Fertigungsauftrag | Fertigung | der Auftrag |
| V | Verkauf | Verkauf | Verkäufe › Alle |

## Was gebaut ist

- **Baustein `ObjectNumber`** (Modeller, `src/WordPress/Admin/ObjectNumber.php`): `text(Art, Id)` gibt `M-12345`, bei einem Buchstaben, den kein Modul gemeldet hat, die bloße Id; `link(Art, Id, Adresse)` dasselbe als Link nach der einen Link-Regel ([D-1680](../../NewConcept/90-decision-log.md), [D-1682](../../NewConcept/90-decision-log.md)), das Wort der Art als Tooltip.
- **Scan** (`ScannedCode`): Buchstabe + Id wie bisher; reine Ziffern mit 8, 12, 13 oder 14 Stellen **und** richtiger GS1-Prüfziffer sind eine EAN des Herstellers, alle anderen Ziffern bleiben die Satz-Id ([D-1206](../../NewConcept/90-decision-log.md)). Die Scanner-Seite sagt bei einer EAN, dass es keine Taxmod-Nummer ist; das Nachschlagen eines Materials über die EAN kommt mit der globalen Suche (W2-11).
- **Lager:** `LabelKind` ist die eine Stelle der Buchstaben des Moduls; `LABEL_PREFIXES` und die von Hand geschriebenen `'P-' .` lesen sie jetzt.
- **Wächter gegen Id-Vergleiche über Räume:** Knoten und Kanten zählen ihre Ids getrennt ([D-164](../../NewConcept/90-decision-log.md), [D-579](../../NewConcept/90-decision-log.md)). Der Besitzer einer Einstellung (`fromOwnerId`) darf nur mit 0 verglichen werden; «hier gesetzt» sagt `setHere` (Lehre aus Modeller 0.2.334). Und kein Modul schreibt einen Artbuchstaben von Hand vor eine Id.

## Liste «Nummernkreise» (Stammdaten, [D-1705](../../NewConcept/90-decision-log.md))

Stefan 04.12. 09:33: «hätte ich erwartet, dass man die Nummernkreise ablegt irgendwo … bei den schon vergebenen … einen Flag setzen, dass sie nicht änderbar sind»; 09:39 «Ja, mach 1» (Liste mit allen Kreisen, Objektart, «fest»).

Logistik › Stammdaten › Nummernkreise (`Printing\NumberRangesPage`, Modeller) zeigt je gemeldetem Buchstaben eine Zeile: Buchstabe, Art, Beispiel, Nummer (Satz-Id), Etikett ja/nein, Modul, Status 🔒 «fest». Die Zeilen kommen aus `taxmod_label_kinds` und `taxmod_label_kind_details` (Modul, Etikett) — nichts wird getippt oder doppelt gespeichert, die Liste kann also nicht von Etikett, Anzeige und Scan abweichen. Anlegen eigener Kreise mit Zähler kommt mit dem ersten echten Fall (Rechnungsnummer).

## Bewusst nicht

- **Lückenlos je Art:** braucht einen eigenen Zähler mit Sperre auf dem Schreibweg, genau das hat [D-164](../../NewConcept/90-decision-log.md) verworfen («a single row behind a lock, sitting on the hottest write path in the system»). Lückenlos ist fachlich nur für Rechnungen nötig; die Rechnungsnummer kommt als eigener Kreis mit dem eigenen Shop (Welle 3).
- **Präfix-Tabelle als Einstellung im Modeller:** der Plan sah sie als Einstellung an der Rolle des Knotens vor. [D-1632](../../NewConcept/90-decision-log.md) hat die Etikettenarten aber eben aus dem Modeller in die Module gezogen («Etikettenarten (`LabelPrefix`)» unter den umzuziehenden Beständen; [umzug.md](../etikettenarten/umzug.md): «Der Modeller kennt keine Etikettenart mehr»). Die eine Tabelle ist darum der Filter `taxmod_label_kinds`, gespeist von je einer Stelle im Modul; der Modeller liest ihn nur. Ein Buchstabe als änderbare Einstellung hätte zudem gedruckte Etiketten ungültig machen können.

## Angenommen (nicht im Beschluss)

- **A1** W = die Bestellung des Wareneingangs (sie trägt «Eingegangen am»; einen eigenen Wareneingangsbeleg gibt es nicht), B = der Kauf (eine Zeile der Bestellung).
- **A2** W, B, F und V werden nur gezeigt und gescannt, nicht als Etikett gedruckt: `taxmod_label_for` liefert für sie nichts, ein Druck wird abgewiesen wie bisher bei E.
- **A3** Ein Verkauf hat keine eigene Ansicht; sein Scan öffnet Verkäufe › Alle.
- **A4** Ab 8-stelligen Satz-Ids würde jede zehnte bloße Id als EAN gelesen; heute haben sie 6 Stellen. Etiketten tragen ohnehin den Buchstaben.

## Noch offen (Folgepaket)

- Die Module zeigen ihre Nummern noch in ihrer alten Form («Kauf #39855», «Auftrag #12»). Umstellen auf `ObjectNumber` in Köpfen, Tabellen und Meldungen ist das nächste Paket; es hebt `MIN_MODELLER` der Module auf das Release mit `ObjectNumber`.
- Etiketten: `LabelTemplate::PURPOSE_OF_PREFIX` bleibt — es ist Druckwissen des Etiketten-Moduls (welcher Zweck zu welchem Buchstaben startet, [umzug.md](../etikettenarten/umzug.md) E1), keine zweite Tabelle der Buchstaben.

## Rückweg

Modeller-Release zurück: der Scanner liest Ziffern wieder nur als Satz-Id, `ObjectNumber` fehlt (noch ruft es kein Modul). Modul-Releases zurück: W, B, F, V sind nicht mehr gemeldet, Scans dieser Codes werden als «kein Taxmod-Code» abgewiesen. Daten ändern sich nicht.
