# Rechte «Stornieren» und «Massenänderung» (D-1693)

Idealbild «Sicherheit, Rollen, Audit-Trail» ([D-1690](../../NewConcept/90-decision-log.md)): Rechte fein genug für lesen, buchen,
**stornieren**, Stammdaten, **Massenänderung**, Einstellungen; Massenänderungen nur **mit Vorschau**, Protokoll und Rückweg.

```mermaid
flowchart LR
  B["Sammelaktionsleiste (Bar::bulk)"] -->|"Recht «sehen»"| S[gezeichnet]
  B -->|"sonst"| Q{taxmod_bulk?}
  Q -->|ja| S
  Q -->|nein| N[nicht gezeichnet]
  P["admin-post mit Leisten-Marke"] --> G["Bar::refuseWithoutRight"]
  G -->|"Wahl in signierter Sehen-Liste oder Recht"| H[Handler des Moduls]
  G -->|sonst| X[403]
```

| Recht | Wo | Grundrolle |
|---|---|---|
| `taxmod_bulk` «Mehrere Sätze auf einmal ändern» | Modeller (Datenrecht) | keine — Sonderrolle `taxmod_mass_change` (sehen + Massenänderung), stapelbar |
| `taxmod_stock_cancel` | Lager: Storno Umbuchung, Verbrauch, Inventur, Reservierung, Sammelstorno | Lager |
| `taxmod_manufacture_cancel` | Fertigung: Ausschuss- und Nachbestückungs-Storno | Fertigung |
| `taxmod_sell_cancel` | Verkauf: «Buchung zurücknehmen» | Versand/Verkauf |

- **Sammelaktion = Massenänderung**, auch bei einer Zeile. Ausnahme: eine Aktion mit Recht «sehen» (`[Label, Rights::VIEW]`, ein Dialog mit `Rights::VIEW` an vierter Stelle — Drucken).
- **Server**: Die Leiste trägt die Marke `taxmod_bulk_form` und die Liste ihrer Sehen-Aktionen, signiert für die Person. `Bar::refuseWithoutRight()` (auf `admin_init`) lässt ohne `taxmod_bulk` nur diese Wahl durch; ein Zeilenknopf, der durch das Leistenformular schickt (`bulk` leer), geht durch.
- **Sammelstorno** braucht beide Rechte (Lager `StockRights::mayCancelMany()`, Fertigung `ManufacturingRights::mayCancelMany()`). Die Module nennen `taxmod_bulk` als Zeichenkette und bieten es auch über `taxmod_rights` an, damit sie vor dem Modeller eingespielt laufen (Auflage 1).
- **Vorschau**: Der Bestätigungsdialog zeigt Aktion, den Satz «Was passiert» (drittes Element der Aktion, vom Modul) und die betroffenen Zeilen (Text der Zeile oder `data-taxmod-label` am Haken), bis 20, dann «… und k weitere».
- **Upgrade**: `Rights::ensureRoles()` gibt den bestehenden Grundrollen ihr Storno-Recht beim nächsten `admin_init` (Hash der Rollen ändert sich), Benutzer bleiben unberührt (Auflage 2).

**Wächter**: `scripts/dev/rights-check.php` (Modeller, Lager, Fertigung, Verkauf).

**Annahmen**: Die Nachbestückungen der Fertigung lassen sich nur über Haken stornieren — ohne `taxmod_bulk` gibt es dort keinen Storno; ein Zeilenknopf wäre ein Folgeschritt. Status-Rückschritte und «Auftrag abbrechen» bleiben beim Recht des Schritts.
