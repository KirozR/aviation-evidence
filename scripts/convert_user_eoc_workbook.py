#!/usr/bin/env python3
"""Convert the EoC sheets of a user operations workbook (.xlsx) into
database/seeders/data/eoc_events_user.csv (our EoC import schema).

Only event data is extracted (no claim/ticket/contact sheets).
Usage: python scripts/convert_user_eoc_workbook.py [path-to.xlsx]
Default path: C:\\D\\Kiro\\Project\\EOC data.xlsx
"""
import csv
import os
import re
import sys
from datetime import datetime

import openpyxl

SRC = sys.argv[1] if len(sys.argv) > 1 else r"C:\Users\ACER\OneDrive - refly.org\Desktop\EOC data.xlsx"
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, "database", "seeders", "data", "eoc_events_user.csv")

# Reference lookups from the bundled seed CSVs (codes that exist in the DB).
def load_ref():
    airports = set()
    with open(os.path.join(ROOT, "database/seeders/data/airports.csv"), encoding="utf-8") as f:
        for row in csv.DictReader(f):
            airports.add(row["iata_code"].strip().upper())
    countries = {}
    with open(os.path.join(ROOT, "database/seeders/data/countries.csv"), encoding="utf-8") as f:
        for row in csv.DictReader(f):
            countries[row["name"].strip().lower()] = row["code"].strip().upper()
            countries[row["code"].strip().lower()] = row["code"].strip().upper()
    return airports, countries


AIRPORTS, COUNTRIES = load_ref()
GENERIC = {"airport", "international", "the", "de", "da", "do", "del", "la", "le", "von", "am", "an", "and", "of"}


def slug(text):
    s = re.sub(r"[^a-z0-9]+", "_", str(text).strip().lower()).strip("_")
    return s or "event"


def to_date(value):
    if value is None or (isinstance(value, str) and value.strip() == ""):
        return ""
    if isinstance(value, (datetime,)):
        return value.strftime("%Y-%m-%d")
    s = str(value).strip()
    # Excel serial numbers leaked into text cells in this workbook.
    if re.fullmatch(r"\d{4,6}", s):
        return openpyxl.utils.datetime.from_excel(float(s)).strftime("%Y-%m-%d")
    for fmt in ("%Y-%m-%d %H:%M:%S", "%Y-%m-%d", "%d-%m-%Y", "%d/%m/%Y", "%d-%m-%y"):
        try:
            return datetime.strptime(s, fmt).strftime("%Y-%m-%d")
        except ValueError:
            continue
    return ""


def clean_location(raw):
    # Cells like "45365BER" (Excel serial concatenated with the airport code).
    m = re.search(r"([A-Z]{3})\s*$", str(raw).strip())
    return m.group(1) if m else str(raw).strip()


rows = []
seen = set()
unresolved = []


def add(scope, start, end, location, event):
    event = str(event).strip()
    start = to_date(start)
    if not event or not start:
        return
    airport_code = airline_code = country_code = ""
    loc = clean_location(location)
    if scope == "airport":
        if loc.upper() in AIRPORTS:
            airport_code = loc.upper()
        elif loc.lower() in COUNTRIES:
            country_code = COUNTRIES[loc.lower()]
            scope = "country"
        else:
            unresolved.append((scope, location, event, start))
            return
    elif scope == "country":
        code = COUNTRIES.get(loc.lower())
        if not code and loc.upper() in AIRPORTS:
            airport_code = loc.upper()
            scope = "airport"
        elif code:
            country_code = code
        else:
            unresolved.append((scope, location, event, start))
            return
    key = (scope, start, airport_code, country_code, slug(event))
    if key in seen:
        return
    seen.add(key)
    rows.append({
        "event_type": slug(event),
        "description": event,
        "start_date": start,
        "end_date": to_date(end),
        "airport_code": airport_code,
        "airline_code": "",
        "country_code": country_code,
        "scope": scope,
        "source_url": "",
        "source_name": "ReFly EoC DB (workbook import)",
        "grade": "unverified_lead",
        "is_verified": "0",
    })


wb = openpyxl.load_workbook(SRC, read_only=True, data_only=True)

ws = wb["New EOC DB"]
for row in ws.iter_rows(values_only=True):
    vals = ["" if c is None else c for c in row]
    if len(vals) < 5 or not str(vals[0]).strip() or str(vals[0]).strip() == "Type":
        continue
    typ = str(vals[0]).strip().lower()
    scope = {"airport": "airport", "country": "country", "world wide": "global", "worldwide": "global"}.get(typ, "global")
    add(scope, vals[1], vals[2], vals[3], vals[4])

if "New EoC" in wb.sheetnames:
    ws = wb["New EoC"]
    for row in ws.iter_rows(values_only=True):
        vals = ["" if c is None else c for c in row]
        if len(vals) < 4 or not str(vals[1]).strip() or str(vals[1]).strip().upper() == "AIRPORTS":
            continue
        loc = str(vals[1]).strip()
        scope = "airport" if loc.upper() in AIRPORTS else "country"
        add(scope, vals[2], vals[2], loc, vals[3])

# EOC DB sheet: wide layout with side-by-side blocks. Parsed after the
# tidy sheets above; the shared `seen` set dedupes exact repeats
# (scope + date + location + event), so anything already imported from
# New EOC DB / New EoC is not added twice.
if "EOC DB" in wb.sheetnames:
    ws = wb["EOC DB"]
    for row in ws.iter_rows(values_only=True):
        vals = ["" if c is None else c for c in row]

        def g(i):
            return vals[i] if i < len(vals) else ""

        # Ongoing issues block: Date | EVENT | DECISION (global)
        if str(g(1)).strip() and str(g(0)).strip():
            add("global", g(0), g(0), "", g(1))
        # Country-wide block 1: Start Date | Country Affected | EVENT | DECISION
        if str(g(5)).strip() and str(g(3)).strip():
            add("country", g(3), g(3), g(4), g(5))
        # Country-wide block 2: DATEAirport (serial+country) | Country | DATE | EVENT | DECISION
        if str(g(10)).strip() and str(g(9)).strip():
            loc = str(g(8)).strip() or re.sub(r"^\d+", "", str(g(7)).strip())
            add("country", g(9), g(9), loc, g(10))
        # Airport block: DATEAirport (serial+code) | Airport | DATE | EVENT | DECISION
        if str(g(15)).strip() and str(g(14)).strip():
            add("airport", g(14), g(14), g(13), g(15))

rows.sort(key=lambda r: (r["start_date"], r["scope"], r["airport_code"], r["country_code"], r["event_type"]))
os.makedirs(os.path.dirname(OUT), exist_ok=True)
with open(OUT, "w", newline="", encoding="utf-8") as f:
    w = csv.DictWriter(f, fieldnames=list(rows[0].keys()) if rows else [])
    w.writeheader()
    w.writerows(rows)

from collections import Counter

print(f"rows_written={len(rows)} unresolved={len(unresolved)}")
print("by_scope:", Counter(r["scope"] for r in rows))
print("by_type_top:", Counter(r["event_type"] for r in rows).most_common(15))
print("top_airports:", Counter(r["airport_code"] for r in rows if r["airport_code"]).most_common(10))
print("top_countries:", Counter(r["country_code"] for r in rows if r["country_code"]).most_common(10))
if unresolved:
    print("UNRESOLVED_SAMPLE:", unresolved[:15])
print("out:", OUT)
