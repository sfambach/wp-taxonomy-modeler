# barcode-detector (vendored)

Camera fallback for browsers without a native `BarcodeDetector` (Firefox, Safari, desktop Chrome on Windows/Linux).

| File | From | Licence |
|---|---|---|
| `ponyfill.js` | npm `barcode-detector` 3.2.6, `dist/iife/ponyfill.js` | MIT (`LICENSE-barcode-detector`) |
| `zxing_reader.wasm` | npm `zxing-wasm` 3.1.9, `dist/reader/zxing_reader.wasm` | MIT (`LICENSE-zxing-wasm`); ZXing-C++ Apache-2.0 |

Loaded only on the first camera scan in such a browser (`assets/scan.js`); the wasm is served from this plugin, never a CDN.
Update both together: the ponyfill expects exactly its zxing-wasm version.
