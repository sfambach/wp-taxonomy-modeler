# Modul-Einstellungen ziehen nach Logistik › Einstellungen

**Entscheidung:** D-1741 (Nummer vergibt das Prüftor). Stefan 09.12.2026: *«Sollen die API-Zugangsdaten (z. B. eBay) aus der Modeller-Konfiguration nach Logistik › Einstellungen umziehen? → ja»*. Grundlage [D-1632](../../NewConcept/90-decision-log.md) (Modeller = Datenhaltung + Renderer). Überholt teilweise [D-945](../../NewConcept/90-decision-log.md) (Adresse `page=taxmod-settings&tab=<slug>`) und [D-981](../../NewConcept/90-decision-log.md) (Ort; Ordnung der Teile bleibt).
**Wächter:** `scripts/dev/config-tabs-check.php` (Modeller), `scripts/dev/module-settings-check.php` (Lager), Design-Crawl ohne Ausnahme `taxmod-settings`.

```mermaid
flowchart LR
  M["Modul: taxmod_config_tabs<br/>(unverändert)"] --> S["SettingsScreen::moduleTab()"]
  L["Lager: taxmod_config_tab_url<br/>→ page=taxmod-lager-modul&module=einstellungen-&lt;slug&gt;"] --> S
  S --> P["Logistik › Einstellungen › Module › &lt;Modul&gt;"]
  A["alte Adresse taxmod-settings&tab=&lt;slug&gt;"] -->|load-Hook, Rest der Adresse bleibt| P
```

- Nur die **Adresse** zieht um. Formular, Speichern (`admin-post` `taxmod_settings`), Rechte (`configure`) und jede Option bleiben, wie sie waren — kein Umbenennen, keine Migration, nichts geht verloren.
- Der Modeller zeichnet den Reiter weiter (Renderer), entscheidet aber nicht mehr, wo er steht: Filter `taxmod_config_tab_url` (Slug → Adresse). Unbeantwortet bleibt alles auf «Configuration».
- Eigene Modeller-Reiter bleiben auf «Configuration»: Import, Druck, Scanner, Datenschlüssel.
- Die alte Adresse leitet um (nach `admin_init`, also nach den eigenen Handlern der Module) und nimmt den Rest der Adresse mit — die bei eBay hinterlegte «Auth declined URL» und Lesezeichen bleiben gültig.
- Module fragen `SettingsScreen::tabUrl()` für ihre Links und `SettingsScreen::shows()` für Formulare nach der Seite (DHL-Prüfknöpfe, Amazon-Upload, Mail-Export), jeweils mit Rückfall auf die alte Adresse.

## Rückweg

Lager-Release zurück (oder Filter-Antwort entfernen) → alle Reiter stehen wieder auf «Configuration». Daten unberührt.

## Reihenfolge beim Einspielen

Erst Modeller, dann die Module (eBay, DHL, Amazon, Mail, JLCPCB), zuletzt Lager. Jede Stufe läuft mit dem alten Stand der anderen: der Modeller ohne Antwort ändert nichts, die Module fallen ohne neue Methoden auf die alte Adresse zurück, das Lager antwortet nur, wenn der Modeller `moduleTab()` kennt.
