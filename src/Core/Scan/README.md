# `Taxmod\Core\Scan` — the scan engine

What lives here: the engine that decides what a scanned code is (Stefan 2026-12-18, «Scan-Engine»). `ScanEngine` asks its
readers in turn; the first that understands the text answers with a `ScanReading` — a record named by a label code, or
identifiers (EAN, manufacturer part, distributor part) with quantity and order. Shipped readers: label code / record link
(`LabelCodeReader`, via `ScannedCode`), EAN (`GtinReader`), distributor DataMatrix after ISO/IEC 15434 + ANSI MH10.8.2 — Mouser,
DigiKey, Farnell, TME (`Iso15434Reader`) — and the LCSC QR (`LcscReader`). A text nobody understands is looked up as it stands.

Extending: a module implements `ScanReader` and adds it through the filter `taxmod_scan_readers`; it is asked after the label code
and the EAN and before the shipped distributor readers. The core is not changed for a new format.

Looking up is not done here: `Taxmod\WordPress\Printing\ScanLookup` turns a reading into records (exact value in the fields marked
`scan` in the field catalogue).

Must not depend on: WordPress, the database, or any stored model.

Concept: [D-1032](../../../docs/NewConcept/90-decision-log.md) (label codes), [D-1206](../../../docs/NewConcept/90-decision-log.md)
(scanner page, scan links), [D-1703](../../../docs/NewConcept/90-decision-log.md) (code M-123, EAN).
