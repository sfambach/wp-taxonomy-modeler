# `Taxmod\Core\Code` — two-dimensional codes

What lives here: the QR code (ISO/IEC 18004, byte mode, level M, versions 1–10) as a grid of modules, with its Reed-Solomon
error correction. Moved here from the label module (`wp_tax_label`) so that every module draws the same code without a copy:
the record head shows a QR code that leads to the picture upload of the record (Stefan 2026-12-28), and labels print it.

Must not depend on: WordPress, the database, or any stored model. Drawing a grid as SVG or into a PDF is the caller's work.

Concept: [D-1032](../../../docs/NewConcept/90-decision-log.md) (label codes).
