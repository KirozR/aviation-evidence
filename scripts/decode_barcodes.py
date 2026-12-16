#!/usr/bin/env python3
"""Decode 2D barcodes (Aztec/QR/PDF417/DataMatrix) from boarding-pass images.

Invoked by App\\Services\\Attachments\\BoardingPassExtractor with:
    python scripts/decode_barcodes.py <image1> [image2 ...]

Output: single JSON object on stdout:
    {"status": "completed"|"error",
     "results": [{"file": "...", "format": "Aztec", "text": "M1..."}, ...],
     "error": null|string}

Requires: pip install zxing-cpp pillow
"""

import argparse
import json
import os
import sys


def emit(payload):
    print(json.dumps(payload))
    return 0 if payload.get("status") == "completed" else 1


def main():
    parser = argparse.ArgumentParser(description="Decode barcodes in images")
    parser.add_argument("images", nargs="+", help="Image files to decode")
    args = parser.parse_args()

    try:
        import zxingcpp
        from PIL import Image
    except ImportError:
        return emit({"status": "error", "results": [],
                     "error": "zxing-cpp/Pillow not installed. Run: pip install zxing-cpp pillow"})

    results = []
    errors = []
    for path in args.images:
        if not os.path.isfile(path):
            errors.append(f"File not found: {path}")
            continue
        try:
            image = Image.open(path)
            if image.mode not in ("L", "RGB"):
                image = image.convert("RGB")
        except Exception as exc:
            errors.append(f"Could not open {os.path.basename(path)}: {exc}")
            continue

        try:
            found = zxingcpp.read_barcodes(image)
        except Exception as exc:
            errors.append(f"Decode failed for {os.path.basename(path)}: {exc}")
            continue

        for item in found or []:
            text = getattr(item, "text", "") or ""
            if text:
                results.append({
                    "file": os.path.basename(path),
                    "format": str(getattr(item, "format", "")),
                    "text": text,
                })

    return emit({
        "status": "completed" if results or not errors else "error",
        "results": results,
        "error": "; ".join(errors) if errors else None,
    })


if __name__ == "__main__":
    sys.exit(main())
