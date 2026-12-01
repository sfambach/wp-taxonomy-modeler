# Etikettenarten ziehen in die Module

**Entscheidung:** [D-1632](../../NewConcept/90-decision-log.md) (Modeller = Datenhaltung + Renderer; Punkt 3: Etikettenarten `LabelPrefix` umziehen), [D-1032](../../NewConcept/90-decision-log.md) (Etikettencode mit Buchstabe), [D-1223](../../NewConcept/90-decision-log.md) (Posten «P»).
**Wächter:** `scripts/dev/label-kinds-check.php` (Modeller, Module nebenan, mit WordPress-Pfad der Filter), `scripts/dev/design-guard.php` G19 (Ausnahme für `ScannerTab.php` gestrichen).

```mermaid
flowchart LR
  L["Lager: LabelKind<br/>O Lagerort · K Box · M Material · E Exemplar · P Posten"] -->|taxmod_label_kinds| F["Buchstabe → Wort"]
  F --> S["Modeller: Scanner<br/>ScannedCode::read(typed, letters)"]
  F --> E["Etiketten: LabelKinds::isCode"]
```

Der Modeller kennt keine Etikettenart mehr. Das Lager meldet seine Buchstaben mit dem Wort dafür über den Filter `taxmod_label_kinds`; der Scanner liest nur gemeldete Buchstaben und nennt das gemeldete Wort, das Etiketten-Modul nimmt nur Codes mit gemeldetem Buchstaben an. Codes, Etiketten und Druck bleiben wie bisher — auf der Website ändert sich nichts.

| Was | Wo jetzt |
|---|---|
| Buchstaben O, K, M, E, P und ihr Wort | Lager (`TaxmodStock\Core\LabelKind`, Filter in `Plugin::labelKinds`) |
| Prüfen, ob ein Code ein Etikettencode ist | Etiketten (`TaxmodLabel\WordPress\LabelKinds`) |
| Scanner lesen, Filter lesen | Modeller (`ScannedCode`, `Printing\LabelKinds`) — generisch |

## Reihenfolge beim Einspielen

Erst Lager und Etiketten zusammen, dann der Modeller. Die neuen Module laufen auch auf dem alten Modeller. Ein alter Lager-Stand auf dem neuen Modeller bräche an der fehlenden Klasse `LabelPrefix`; ein neues Etiketten-Modul ohne neues Lager nähme keinen Code an. `label-kinds-check` meldet jedes Modul nebenan, das die Klasse noch nennt.

**Rückweg:** Modeller-Release zurück auf den Vorgänger — er kennt die Buchstaben wieder selbst und ignoriert den Filter; Lager und Etiketten laufen weiter. Daten ändern sich nicht.

## Angenommen (nicht im Beschluss)

- **E1** Das Etiketten-Modul behält sein Start-Format je Buchstabe (`DEFAULT_FORMAT`); ein Buchstabe, den es nicht kennt, startet als Material-Etikett. Das ist Druckwissen und gehört dem Etiketten-Modul.
- **E2** Ohne Lager-Modul nimmt der Scanner nur bloße Satz-IDs an und sagt, dass kein Modul eine Etikettenart gemeldet hat.
- **E3** Die Wörter der Arten stehen deutsch in der Textdomäne des Lagers («Lagerort», «Box», «Material», «Exemplar», «Posten»); der Scanner zeigte vorher «Lagerplatz» für O.
