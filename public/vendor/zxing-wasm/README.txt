FamilyWell hosts the ZXing-C++ reader and writer WebAssembly binaries locally.

Package: zxing-wasm 3.1.9 (MIT)
Files: zxing_reader.wasm, zxing_writer.wasm
The reader loads after the user starts a camera or image scan, via /vendor/zxing-wasm/zxing_reader.wasm.
The writer loads when Wallet draws a card code, via /vendor/zxing-wasm/zxing_writer.wasm.
The default zxing-wasm locateFile points at a public CDN; FamilyWell overrides that path.
Do not replace these files with a CDN URL.
