# Local OCR (Step 2)

Attachment OCR runs locally by default. No API key is required and no
document leaves the machine unless `OCR_PROVIDER=nvidia` is explicitly
configured.

## Providers

| `OCR_PROVIDER` | Behaviour |
|---|---|
| `local` (default) | Tesseract binary on this machine, then local PII redaction |
| `nvidia` | Delegates to the existing Nemotron OCR service (external, opt-in) |
| `disabled` | Pipeline records `disabled` and does nothing |

## Install Tesseract

Windows (any one option):

```powershell
winget install --id UB-Mannheim.TesseractOCR
# or: choco install tesseract
# or: scoop install tesseract
```

Then verify in a new terminal: `tesseract --version`. If it is installed
outside `PATH`, set `OCR_TESSERACT_BINARY` to the full path, e.g.
`C:\Program Files\Tesseract-OCR\tesseract.exe` in your local `.env`
(never commit a filled `.env`).

Linux server:

```bash
sudo apt-get update && sudo apt-get install -y tesseract-ocr tesseract-ocr-eng
```

## Configuration (names only — see `.env.example`)

- `OCR_PROVIDER`, `OCR_TESSERACT_BINARY`, `OCR_TESSERACT_LANG` (default `eng`)
- `OCR_TIMEOUT_SECONDS`, `OCR_MAX_FILE_MB`, `OCR_PDF_MAX_PAGES`
- `OCR_PDF_PYTHON`, `OCR_PDF_SCRIPT`

If Tesseract is missing, attachments report **unavailable** with these
instructions in the OCR error field — nothing crashes and no external
OCR call is made.

## PDF rendering licence note (deferred)

PDF pages are rendered by `scripts/pdf_to_images.py` behind that script
boundary. The sidecar currently uses PyMuPDF, which is dual-licensed
(AGPL / commercial). A licence review, and a possible replacement with
a more permissive renderer such as `pypdfium2` (licence to verify at
adoption time), are **deferred** — no replacement was made blindly in
Step 2. Keep the renderer isolated behind the script so it can be
swapped without touching callers.
