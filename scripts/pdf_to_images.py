#!/usr/bin/env python3
"""Render PDF pages to PNG images for Nemotron OCR.

Invoked by App\\Services\\Research\\NemotronOcrService with:
    python scripts/pdf_to_images.py <file.pdf> --out-dir <dir> [--dpi 200] [--max-pages 20]

Output: single JSON object on stdout:
    {"status": "completed"|"error", "pages": [".../page-001.png", ...],
     "page_count": N, "error": null|string}

Requires: pip install PyMuPDF

Licence note (Step 2): PyMuPDF is dual-licensed (AGPL / commercial).
Its use stays isolated behind this script boundary; a licence review
and possible replacement (e.g. pypdfium2, licence to verify) are
deferred — see docs/local-ocr.md.
"""

import argparse
import json
import os
import sys


def emit(payload):
    print(json.dumps(payload))
    return 0 if payload.get("status") == "completed" else 1


def main():
    parser = argparse.ArgumentParser(description="Render PDF pages to PNG images")
    parser.add_argument("pdf", help="Path to the PDF file")
    parser.add_argument("--out-dir", required=True, help="Directory for PNG output")
    parser.add_argument("--dpi", type=int, default=200)
    parser.add_argument("--max-pages", type=int, default=20)
    args = parser.parse_args()

    try:
        import pymupdf
    except ImportError:
        try:
            import fitz as pymupdf  # older module name
        except ImportError:
            return emit({"status": "error", "pages": [], "page_count": 0,
                         "error": "PyMuPDF is not installed. Run: pip install PyMuPDF"})

    if not os.path.isfile(args.pdf):
        return emit({"status": "error", "pages": [], "page_count": 0,
                     "error": f"PDF file not found: {args.pdf}"})

    os.makedirs(args.out_dir, exist_ok=True)

    try:
        doc = pymupdf.open(args.pdf)
    except Exception as exc:
        return emit({"status": "error", "pages": [], "page_count": 0,
                     "error": f"Could not open PDF: {exc}"})

    total = len(doc)
    limit = max(1, min(args.max_pages, total))
    pages = []
    zoom = args.dpi / 72.0
    matrix = pymupdf.Matrix(zoom, zoom)

    for i in range(limit):
        page = doc.load_page(i)
        pix = page.get_pixmap(matrix=matrix, alpha=False)
        out_path = os.path.join(args.out_dir, f"page-{i + 1:03d}.png")
        pix.save(out_path)
        pages.append(out_path)

    doc.close()

    return emit({
        "status": "completed",
        "pages": pages,
        "page_count": total,
        "rendered_pages": len(pages),
        "error": None,
    })


if __name__ == "__main__":
    sys.exit(main())
