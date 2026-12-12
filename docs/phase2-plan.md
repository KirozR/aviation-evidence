# Aviation Evidence — Phase 2: Reference Data + Search MVP

## Phase 2 Scope (with your notes applied)

### 2.1 Reference Data Module
- Airports table (IATA → country, city, region, lat/lon)
- Countries table
- Airlines table (name, IATA code, country)
- EOC events database (imported from your existing sheets: EOC DB, Countries DB, Airlines DB, Airports DB)

### 2.2 Disruption Search Module
- **Airport tab:** search by IATA code OR country + specific date
- **Airline tab:** search by airline name + **month/year** (not specific day) — broader timeframe for better results
- **Country-reach checkbox:** "Did this event affect other airports?" → triggers secondary search
- **Impact Summary** block above sources: nationwide / specific airports / unresolved

### 2.3 Evidence Grading
- Per-finding grade: `official_record` / `reputable_reporting` / `unverified_lead`
- Passenger posts always labeled as leads only

### 2.4 Evidence Export
- Download as **PDF** (not Markdown) — lawyer-ready bundle with timeline, graded sources, excerpts, snapshots

### 2.5 Source Adapters (free only)
- FAA live feed (US)
- Avinor flight delays (Norway)
- NOAA / METAR weather
- Reputable news search (public, no API key)

---

## Implementation order

1. Reference data migrations + models + seeders
2. EOC events database import
3. Source adapter classes
4. Search controller + routes
5. Evidence grading service
6. Impact Summary service (already built in Phase 1)
7. Evidence export service (PDF)
8. Blade views for search tabs
9. Tests

---

Let me now build the files.
