#!/usr/bin/env python3
"""Generate bundled reference-data CSVs for the seeders.

Sources (free / open):
  - OurAirports airports + countries (public domain):
      https://davidmegginson.github.io/ourairports-data/
  - OpenFlights airlines.dat (ODbL):
      https://github.com/jpatokal/openflights (mirror of openflights.org data)

Outputs (committed to the repo, used offline by the seeders):
  database/seeders/data/countries.csv   code,name,region
  database/seeders/data/airports.csv    iata_code,name,city,country_code,region,latitude,longitude
  database/seeders/data/airlines.csv    name,iata_code,country_code

Re-run:  python3 scripts/generate_reference_data.py
"""
import csv
import io
import os
import urllib.request
from collections import Counter

AIRPORTS_URL = "https://davidmegginson.github.io/ourairports-data/airports.csv"
COUNTRIES_URL = "https://davidmegginson.github.io/ourairports-data/countries.csv"
AIRLINES_URL = "https://raw.githubusercontent.com/jpatokal/openflights/master/data/airlines.dat"

OUT_DIR = os.path.join(os.path.dirname(__file__), "..", "database", "seeders", "data")
TYPE_RANK = {"large_airport": 0, "medium_airport": 1, "small_airport": 2}


def fetch(url: str) -> str:
    print(f"Downloading {url} ...", flush=True)
    # Prefer curl (available on Windows 10+ and Linux): urllib can stall
    # behind some proxies/TLS setups.
    try:
        import subprocess

        out = subprocess.run(
            ["curl", "-L", "-s", "--fail", url],
            check=True, capture_output=True, timeout=600,
        ).stdout
        return out.decode("utf-8", errors="replace")
    except Exception:
        req = urllib.request.Request(url, headers={"User-Agent": "aviation-evidence-seed/1.0"})
        with urllib.request.urlopen(req, timeout=120) as resp:
            return resp.read().decode("utf-8", errors="replace")


def main() -> None:
    countries_raw = list(csv.DictReader(io.StringIO(fetch(COUNTRIES_URL))))
    airports_raw = list(csv.DictReader(io.StringIO(fetch(AIRPORTS_URL))))
    airlines_raw = list(csv.reader(io.StringIO(fetch(AIRLINES_URL))))

    country_name = {}
    country_region = {}
    for row in countries_raw:
        code = (row.get("code") or "").strip()
        if len(code) == 2:
            country_name[code] = (row.get("name") or code).strip()
            country_region[code] = (row.get("continent") or "").strip() or None

    # --- Airports: scheduled passenger airports with an IATA code, deduped by IATA.
    best_by_iata = {}
    for row in airports_raw:
        iata = (row.get("iata_code") or "").strip().upper()
        if len(iata) != 3 or not iata.isalnum():
            continue
        if row.get("type") not in TYPE_RANK:
            continue
        if (row.get("scheduled_service") or "").strip() != "yes":
            continue
        prev = best_by_iata.get(iata)
        if prev is None or TYPE_RANK[row["type"]] < TYPE_RANK[prev["type"]]:
            best_by_iata[iata] = row

    airports = sorted(best_by_iata.values(), key=lambda r: (r.get("iso_country") or "", r["iata_code"]))
    used_country_codes = {(r.get("iso_country") or "").strip() for r in airports}

    # --- Airlines: active carriers with a 2-letter IATA code, deduped by code.
    country_code_by_name = {name.lower(): code for code, name in country_name.items()}
    # IATA codes are reused worldwide; prefer EC261/UK261-relevant carriers
    # (EU/UK/EFTA + major connecting hubs) when codes collide (e.g. VY=Vueling,
    # not a defunct namesake elsewhere).
    primary = {
        "AT", "BE", "BG", "HR", "CY", "CZ", "DK", "EE", "FI", "FR", "DE", "GR",
        "HU", "IE", "IT", "LV", "LT", "LU", "MT", "NL", "PL", "PT", "RO", "SK",
        "SI", "ES", "SE", "GB", "CH", "NO", "IS", "LI", "US", "CA", "TR", "IL",
        "AE", "QA", "SA", "EG", "MA", "TN", "DZ",
    }
    best_airline = {}
    for idx, row in enumerate(airlines_raw):
        if len(row) < 8:
            continue
        _id, name, _alias, iata, _icao, _callsign, country, active = row[:8]
        iata = (iata or "").strip().upper()
        if active != "Y" or len(iata) != 2 or not iata.isalnum() or not name.strip():
            continue
        code = country_code_by_name.get((country or "").strip().lower(), "")
        rank = (0 if code in primary else 1, idx)
        if iata not in best_airline or rank < best_airline[iata][0]:
            best_airline[iata] = (rank, {
                "name": name.strip(),
                "iata_code": iata,
                "country_code": code,
            })
    airlines = sorted((v[1] for v in best_airline.values()), key=lambda r: r["iata_code"])
    used_country_codes.update(a["country_code"] for a in airlines if a["country_code"])

    os.makedirs(OUT_DIR, exist_ok=True)

    with open(os.path.join(OUT_DIR, "countries.csv"), "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(["code", "name", "region"])
        for code in sorted(used_country_codes):
            if code:
                w.writerow([code, country_name.get(code, code), country_region.get(code) or ""])

    with open(os.path.join(OUT_DIR, "airports.csv"), "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(["iata_code", "name", "city", "country_code", "region", "latitude", "longitude"])
        for r in airports:
            w.writerow([
                r["iata_code"].strip().upper(),
                (r.get("name") or "").strip(),
                (r.get("municipality") or "").strip(),
                (r.get("iso_country") or "").strip(),
                (r.get("continent") or "").strip(),
                (r.get("latitude_deg") or "").strip(),
                (r.get("longitude_deg") or "").strip(),
            ])

    with open(os.path.join(OUT_DIR, "airlines.csv"), "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(["name", "iata_code", "country_code"])
        for a in airlines:
            w.writerow([a["name"], a["iata_code"], a["country_code"]])

    print(f"countries: {len([c for c in used_country_codes if c])}, "
          f"airports: {len(airports)}, airlines: {len(airlines)} -> {os.path.normpath(OUT_DIR)}")


if __name__ == "__main__":
    main()
