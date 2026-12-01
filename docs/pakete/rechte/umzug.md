# Fachrechte und Rollen ziehen in die Module

**Entscheidungen:** [D-1632](../../NewConcept/90-decision-log.md) (Modeller = Datenhaltung + Renderer; Punkt 3: Rechte/Rollen umziehen), [D-1585](../../NewConcept/90-decision-log.md) (Rechte, Rollen), [D-1586](../../NewConcept/90-decision-log.md) (nur sichtbar, was erlaubt ist).
**Wächter:** `scripts/dev/rights-check.php` (Modeller und je Modul), `scripts/dev/design-guard.php` G19 (Ausnahme für `Rights.php` gestrichen).

```mermaid
flowchart LR
  M["Modeller: Rights::table()<br/>view · write_data · model · configure · app_only"] --> A["alle Rechte"]
  L["Lager: stock_book, purchase<br/>Rollen Lager, Einkauf"] -->|taxmod_rights / taxmod_user_roles| A
  F["Fertigung: manufacture<br/>Rolle Fertigung"] -->|taxmod_rights / taxmod_user_roles| A
  V["Versand: ship"] -->|taxmod_rights| A
  S["Verkauf: sell<br/>Rolle Versand/Verkauf"] -->|taxmod_rights / taxmod_user_roles| A
  A --> E["ensureRoles auf admin_init"]
```

Der Modeller kennt nur noch die Rechte der Daten. Jedes Prozessrecht und die Rolle, die es trägt, liefert sein Modul über zwei Filter: `taxmod_rights` (Recht mit Beschriftung, gab es schon) und neu `taxmod_user_roles` (Rolle mit Rechten). Rechte und Rollen heissen wie bisher, auf der Website ändert sich nichts an Benutzern oder Rollen.

| Recht / Rolle | Modul |
|---|---|
| `taxmod_stock_book`, `taxmod_purchase`; Rollen `taxmod_stock`, `taxmod_purchase` | Lager (`StockRights`) |
| `taxmod_manufacture`; Rolle `taxmod_manufacture` | Fertigung (`ManufacturingRights`) |
| `taxmod_ship` | Versand (`ShippingRights`) |
| `taxmod_sell`; Rolle `taxmod_sales` (sell + ship) | Verkauf (`SalesRights`) |
| `taxmod_read_only`, Datenschreiber | bleiben im Modeller |

Ein Modul, das das Recht eines anderen fragt (eBay → `taxmod_ship`, JLCPCB → `taxmod_purchase`, Lager → Fertigung/Verkauf/Versand), nennt es als Zeichenkette, wie es Filternamen nennt — keine Klasse eines anderen Moduls.

## Reihenfolge beim Einspielen

Erst alle Module, dann der Modeller. Die neuen Module laufen auch auf dem alten Modeller (der die Rechte dann noch selbst kennt); ein alter Modul-Stand auf dem neuen Modeller bräche an der fehlenden Klassenkonstante. Der Wächter `rights-check` meldet jedes Modul nebenan, das noch eine entfernte Konstante nennt.

**Rückweg:** Modeller-Release zurück auf den Vorgänger — er kennt die Rechte und Rollen wieder selbst; die neuen Module laufen weiter. Rollen werden nie gelöscht, an Benutzern ändert sich nichts.

## Angenommen (nicht im Beschluss)

- **U1** Der Posteingang im Modeller (Eingang, [D-952](../../NewConcept/90-decision-log.md)) fragt weiter `taxmod_purchase`, jetzt über `Import\InboxRights` — das Recht selbst nennt das Lager. Ohne Lager-Modul sieht auch der Administrator den Posteingang nicht. Fällt mit dem Umzug des Eingangs.
- **U2** Die Rolle «Versand/Verkauf» trägt `taxmod_ship`, das Recht des Versand-Moduls; sie kommt mit dem Verkauf. Eine Modul-Rolle darf darum Rechte nennen, die gerade kein Modul anmeldet — nur `taxmod_`-Rechte, nie «nur Taxmod», und keine Rolle des Modellers überschreiben.
- **U3** `ensureRoles` läuft auf `admin_init` statt einmal je Modeller-Release, damit eine Rolle eines neuen Modul-Stands ohne Modeller-Release steht. Unverändert kostet es eine gespeicherte Option.
- **U4** Die Beschriftungen der Prozessrechte und Rollen stehen deutsch in der Textdomäne ihres Moduls; bestehende Rollen behalten ihren gespeicherten Namen.
