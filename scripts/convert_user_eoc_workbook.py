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
import zipfile
import xml.etree.ElementTree as ET
from datetime import datetime
from urllib.parse import urlparse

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


def load_sheet_hyperlinks(z, sheet_name):
    """Return {(row, col_letter): url} for external hyperlinks in a sheet.

    CELL hyperlinks are stored as sheet relationships, invisible to
    openpyxl's value reading; the EOC DB/New EoC EVENT cells carry the
    source links this way.
    """
    ns = {
        "main": "http://schemas.openxmlformats.org/spreadsheetml/2006/main",
        "r": "http://schemas.openxmlformats.org/officeDocument/2006/relationships",
        "rel": "http://schemas.openxmlformats.org/package/2006/relationships",
    }
    wb_xml = ET.fromstring(z.read("xl/workbook.xml"))
    wb_rels = ET.fromstring(z.read("xl/_rels/workbook.xml.rels"))
    relmap = {rel.get("Id"): rel.get("Target") for rel in wb_rels.findall("rel:Relationship", ns)}
    path = None
    for sh in wb_xml.findall(".//main:sheet", ns):
        if sh.get("name") == sheet_name:
            target = relmap[sh.get(f"{{{ns['r']}}}id")]
            path = "xl/" + target.lstrip("/") if not target.startswith("xl/") else target
            break
    if not path:
        return {}
    try:
        rels_xml = ET.fromstring(z.read(path.replace("worksheets/", "worksheets/_rels/") + ".rels"))
        targets = {rel.get("Id"): rel.get("Target") for rel in rels_xml.findall("rel:Relationship", ns)}
    except KeyError:
        return {}

    out = {}
    sheet_xml = ET.fromstring(z.read(path))
    for h in sheet_xml.findall(".//main:hyperlink", ns):
        url = targets.get(h.get(f"{{{ns['r']}}}id") or "", "")
        m = re.match(r"^([A-Z]+)(\d+)", h.get("ref") or "")
        if url.startswith(("http://", "https://")) and m:
            out[(int(m.group(2)), m.group(1))] = url
    return out


def grade_for_url(url):
    if not url:
        return "reputable_reporting"  # workbook rows are verified by the team
    host = urlparse(url).netloc.lower()
    if re.search(r"(^|\.)gov(\.|$)|(^|\.)gouv(\.|$)|europa\.eu|eurocontrol", host):
        return "official_record"
    return "reputable_reporting"


def source_name_for(url):
    if not url:
        return "ReFly EoC DB (workbook import)"
    return urlparse(url).netloc.lower().removeprefix("www.")


def clean_location(raw):
    # Cells like "45365BER" (Excel serial concatenated with the airport code).
    m = re.search(r"([A-Z]{3})\s*$", str(raw).strip())
    return m.group(1) if m else str(raw).strip()


rows = []
rows_by_key = {}
unresolved = []


def add(scope, start, end, location, event, source_url=""):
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
    if key in rows_by_key:
        # Duplicate event from another sheet: enrich the kept row with
        # the attached source link if it has none yet.
        existing = rows_by_key[key]
        if source_url and not existing["source_url"]:
            existing["source_url"] = source_url
            existing["source_name"] = source_name_for(source_url)
            existing["grade"] = grade_for_url(source_url)
        return
    row = {
        "event_type": slug(event),
        "description": event,
        "start_date": start,
        "end_date": to_date(end),
        "airport_code": airport_code,
        "airline_code": "",
        "country_code": country_code,
        "scope": scope,
        "source_url": source_url,
        "source_name": source_name_for(source_url),
        # Per team decision: workbook EoC events are verified events.
        "grade": grade_for_url(source_url),
        "is_verified": "1",
    }
    rows_by_key[key] = row
    rows.append(row)


wb = openpyxl.load_workbook(SRC, read_only=True, data_only=True)
zipf = zipfile.ZipFile(SRC)

links_new_db = load_sheet_hyperlinks(zipf, "New EOC DB")
ws = wb["New EOC DB"]
for row_num, row in enumerate(ws.iter_rows(values_only=True), start=1):
    vals = ["" if c is None else c for c in row]
    if len(vals) < 5 or not str(vals[0]).strip() or str(vals[0]).strip() == "Type":
        continue
    typ = str(vals[0]).strip().lower()
    scope = {"airport": "airport", "country": "country", "world wide": "global", "worldwide": "global"}.get(typ, "global")
    add(scope, vals[1], vals[2], vals[3], vals[4], links_new_db.get((row_num, "E"), ""))

if "New EoC" in wb.sheetnames:
    links_new = load_sheet_hyperlinks(zipf, "New EoC")
    ws = wb["New EoC"]
    for row_num, row in enumerate(ws.iter_rows(values_only=True), start=1):
        vals = ["" if c is None else c for c in row]
        if len(vals) < 4 or not str(vals[1]).strip() or str(vals[1]).strip().upper() == "AIRPORTS":
            continue
        loc = str(vals[1]).strip()
        scope = "airport" if loc.upper() in AIRPORTS else "country"
        add(scope, vals[2], vals[2], loc, vals[3], links_new.get((row_num, "D"), ""))

# EOC DB sheet: wide layout with side-by-side blocks. Parsed after the
# tidy sheets above; duplicates (scope + date + location + event) are
# enriched with the EVENT cell's hyperlink instead of being dropped.
if "EOC DB" in wb.sheetnames:
    links_db = load_sheet_hyperlinks(zipf, "EOC DB")
    ws = wb["EOC DB"]
    for row_num, row in enumerate(ws.iter_rows(values_only=True), start=1):
        vals = ["" if c is None else c for c in row]

        def g(i):
            return vals[i] if i < len(vals) else ""

        # Ongoing issues block: Date | EVENT(B) | DECISION (global)
        if str(g(1)).strip() and str(g(0)).strip():
            add("global", g(0), g(0), "", g(1), links_db.get((row_num, "B"), ""))
        # Country-wide block 1: Start Date | Country Affected | EVENT(F) | DECISION
        if str(g(5)).strip() and str(g(3)).strip():
            add("country", g(3), g(3), g(4), g(5), links_db.get((row_num, "F"), ""))
        # Country-wide block 2: DATEAirport (serial+country) | Country | DATE | EVENT(K) | DECISION
        if str(g(10)).strip() and str(g(9)).strip():
            loc = str(g(8)).strip() or re.sub(r"^\d+", "", str(g(7)).strip())
            add("country", g(9), g(9), loc, g(10), links_db.get((row_num, "K"), ""))
        # Airport block: DATEAirport (serial+code) | Airport | DATE | EVENT(P) | DECISION
        if str(g(15)).strip() and str(g(14)).strip():
            add("airport", g(14), g(14), g(13), g(15), links_db.get((row_num, "P"), ""))

rows.sort(key=lambda r: (r["start_date"], r["scope"], r["airport_code"], r["country_code"], r["event_type"]))
os.makedirs(os.path.dirname(OUT), exist_ok=True)
with open(OUT, "w", newline="", encoding="utf-8") as f:
    w = csv.DictWriter(f, fieldnames=list(rows[0].keys()) if rows else [])
    w.writeheader()
    w.writerows(rows)

from collections import Counter

print(f"rows_written={len(rows)} unresolved={len(unresolved)}")
linked = [r for r in rows if r["source_url"]]
print(f"with_source_link={len(linked)} distinct_domains={len(set(urlparse(r['source_url']).netloc.lower().removeprefix('www.') for r in linked))}")
print("top_domains:", Counter(urlparse(r["source_url"]).netloc.lower().removeprefix("www.") for r in linked).most_common(15))
print("by_grade:", Counter(r["grade"] for r in rows))
print("by_scope:", Counter(r["scope"] for r in rows))
print("by_type_top:", Counter(r["event_type"] for r in rows).most_common(15))
print("top_airports:", Counter(r["airport_code"] for r in rows if r["airport_code"]).most_common(10))
print("top_countries:", Counter(r["country_code"] for r in rows if r["country_code"]).most_common(10))
if unresolved:
    print("UNRESOLVED_SAMPLE:", unresolved[:15])
print("out:", OUT)
