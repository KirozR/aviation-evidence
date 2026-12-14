#!/usr/bin/env python3
"""Convert the 'Airline DB' sheet of the user operations workbook into
database/seeders/data/airline_submission_profiles.csv.

Sanitized by design: the Remarks column is NOT extracted (it contains an
internal credential on two rows). Only the airline's public submission
channel data is kept: main email, webform link, way of submission,
PNR/ticket requirement flags and stated requirements.

Usage: python scripts/convert_airline_db.py [path-to.xlsx]
Default: C:\\Users\\ACER\\OneDrive - refly.org\\Desktop\\EOC data.xlsx
"""
import csv
import os
import re
import sys

import openpyxl

SRC = sys.argv[1] if len(sys.argv) > 1 else r"C:\Users\ACER\OneDrive - refly.org\Desktop\EOC data.xlsx"
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, "database", "seeders", "data", "airline_submission_profiles.csv")

EMAIL_RE = re.compile(r"[\w\.-]+@[\w\.-]+\.\w+")
URL_RE = re.compile(r"https?://[^\s,;\"']+")
CODE_RE = re.compile(r"^(.*?)\s*\(([A-Z0-9]{2})\)\s*$")


def cell(row, idx):
    value = row[idx] if idx < len(row) else None
    return "" if value is None else str(value).strip()


def scrub(text):
    """Remove credential fragments (log-in usernames/passwords) that also
    appear inside requirement/method cells. Keeps the legitimate
    requirement wording around them, e.g. 'ID, Boarding (…)'."""
    if not text:
        return ""
    s = re.sub(r"\([^)]*?(?:password|log\s*in|login|pass\b|username)[^)]*\)", "[credential removed]", text, flags=re.I)
    # Credential keyword ... : <token> forms, incl. "Log in details: <user>",
    # "Pass: <secret>", "Username: <user>", "Password for log in website: <secret>".
    # The colon requirement preserves legitimate wording like "Boarding Pass copy".
    # Runs before the internal-email replacement so tokens like
    # "Log in details: user@refly.org" are removed whole.
    cred = r"(?:log\s*in|login|username|user\s*name|pass(?:word|code)?|credentials?)"
    s = re.sub(rf"(?i)\b{cred}\b[^,;()\n]*?:\s*[^\s,;()]+", "[credential removed]", s)
    # Bare "Password <token>" / "Passcode <token>" without a colon.
    s = re.sub(r"(?i)\b(?:password|passcode)\b\s+\S+", "[credential removed]", s)
    s = re.sub(r"(?i)[\w\.-]+@refly\.org", "[internal email removed]", s)
    return re.sub(r"\s+", " ", s).strip()


def normalize_method(raw):
    s = re.sub(r"\s+", " ", raw.strip().lower())
    if not s:
        return "unknown"
    if "webform" in s or "web form" in s or s == "form":
        if "w/o" in s or "without" in s:
            return "webform_without_attachment"
        if "w/" in s or "with attach" in s:
            return "webform_with_attachment"
        return "webform"
    if "e-mail" in s or "email" in s:
        return "email"
    if s == "post" or "by post" in s or "postal" in s:
        return "post"
    return "other"


wb = openpyxl.load_workbook(SRC, read_only=True, data_only=True)
ws = wb["Airline DB"]

rows = []
seen = set()
for row in ws.iter_rows(values_only=True):
    name_raw = cell(row, 0)
    if not name_raw or name_raw.lower() == "airline name":
        continue
    m = CODE_RE.match(name_raw)
    bare_name = m.group(1).strip() if m else name_raw
    iata_code = m.group(2) if m else ""
    if name_raw in seen:
        continue
    seen.add(name_raw)

    emails = EMAIL_RE.findall(scrub(cell(row, 2)))
    urls = URL_RE.findall(scrub(cell(row, 5)))
    pnr_note = scrub(cell(row, 4))
    rows.append({
        "airline_name_raw": name_raw,
        "airline_name_bare": bare_name,
        "iata_code": iata_code,
        "submission_method": normalize_method(scrub(cell(row, 3))),
        "submission_raw": scrub(cell(row, 3)),
        "main_email": emails[0] if emails else "",
        "webform_url": urls[0].rstrip(").,") if urls else "",
        "submission_link": scrub(cell(row, 5)),
        "requires_pnr": "1" if "pnr" in pnr_note.lower() else "0",
        "requires_ticket": "1" if "ticket" in pnr_note.lower() else "0",
        "pnr_ticket_note": pnr_note,
        "requirements": scrub(cell(row, 6)),
        "other_links": scrub(cell(row, 7)),
        # Column 8 'Remarks' deliberately omitted (contains a credential),
        # and scrub() removes credential fragments from the other columns.
    })

rows.sort(key=lambda r: r["airline_name_raw"].lower())
os.makedirs(os.path.dirname(OUT), exist_ok=True)
with open(OUT, "w", newline="", encoding="utf-8") as f:
    writer = csv.DictWriter(f, fieldnames=list(rows[0].keys()))
    writer.writeheader()
    writer.writerows(rows)

from collections import Counter

text = open(OUT, encoding="utf-8").read().lower()
assert "password" not in text, "sanitization failed: password text leaked into CSV"

print(f"rows_written={len(rows)}")
print("by_method:", Counter(r["submission_method"] for r in rows))
print("with_email:", sum(1 for r in rows if r["main_email"]))
print("with_webform_url:", sum(1 for r in rows if r["webform_url"]))
print("with_iata_code:", sum(1 for r in rows if r["iata_code"]))
print("requires_pnr:", sum(1 for r in rows if r["requires_pnr"] == "1"))
print("requires_ticket:", sum(1 for r in rows if r["requires_ticket"] == "1"))
print("out:", OUT)
