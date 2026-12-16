# `Taxmod\WordPress\Import` — the import inbox at the boundary

What lives here: the WordPress side of the shared part of the import modules — the vault keyed with the auth salt
(D-951), the inbox table, the «Inbox» page, the «Import» configuration tab, the hourly schedule and the gateway to the
abilities (D-952, D-953). A module registers its source through the filter `taxmod_import_sources`.

A module checks `class_exists(\Taxmod\WordPress\Import\Vault::class)` and `Vault::API` before it relies on it.

Concept: [`docs/pakete/import/konzept.md`](../../../docs/pakete/import/konzept.md).

`AwinFeedClient` + `AwinFeedTab`: a shop module's Awin feed — download over the limited port (D-1713) every night at 04:00
(D-1780) and when asked while older than a day, the slim list in `wp-content/taxmod-awin/<shop>.tsv` (closed to the web), the offers for
`taxmod_supplier_offers` and the shop's settings tab (joined to a mail tab of the same key). The module gives name, guide, version.
