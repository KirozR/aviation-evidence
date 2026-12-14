# Design System: Aviation Evidence
**Project ID:** aviation-evidence (Laravel 13 · Blade · Tailwind via CDN)

## 1. Visual Theme & Atmosphere

Aviation Evidence is a **flight-operations evidence console**: dense with
operational detail, yet calm and precise under time pressure. It feels like
a dispatch desk meets a legal evidence room — every screen answers three
questions instantly: *what happened, where, and how do we know?*

The mood is **utilitarian but reassuring**: deep navy surfaces suggest a
cockpit at night; warm paper backgrounds keep long assessment sessions
readable; a single signal-blue drives every primary action. Colour is used
sparingly and semantically — red only ever means "extraordinary
circumstance", green only ever means "verified / clear". The interface
never shouts; evidence, dates and source links carry the weight.

**Key characteristics:**
- Evidence-first hierarchy: dates, airport/airline codes and source links
  are the typographic stars of every record
- Terminal-calm density: compact lists, generous targets, no decoration
  that does not earn its place
- Trust signals everywhere: Verified pills, source domains, audit trails
- One-thumb friendly on phones: sticky navy header, 44px+ touch targets

## 2. Color Palette & Roles

### Primary & Brand
- **Deep Flight Navy** (#0F2B46) – Brand anchor. Header/navigation bar in
  both themes, hero panels, primary headings on dark surfaces. Evokes a
  night flight deck: authoritative without being cold.
- **Signal Sky Blue** (#2563EB) – Primary actions and links ("Run EoC
  Assessment", "Prepare Submission Draft", source links). The only
  interactive accent; hover deepens toward navy.

### Surfaces (light mode)
- **Cloud Paper** (#F3F4F6) – Page background. Softens long sessions
  compared to stark white.
- **Clean Panel White** (#FFFFFF) – Cards, forms and tables. The evidence
  sheet on the desk.
- **Hairline Slate** (#E5E7EB) – Borders and dividers. Delicate definition
  instead of heavy boxes.

### Surfaces (dark mode — "Night Ops")
- **Night Ops Ink** (#0F172A) – Page background after dark; cockpit dimming
  for evening assessment work.
- **Panel Slate** (#1E293B) – Cards and inputs on dark.
- **Muted Steel** (#64748B / #94A3B8) – Secondary text and borders on dark.

### Takeoff Accents (AirHelp / Refly inspired, backgrounds only)
- **Takeoff Mint** (#00C389) – The single upbeat accent: hero primary CTA
  pill ("Live Event Search", "Sign In"), live-search gradient chips. Used
  sparingly so it keeps its "go" energy; never for legal-status meaning.
- **Horizon Sky** (#38BDF8) and **Sky Wash** (#EAF3FF) – Background-only
  tints: gradient stops in heroes, the sky-wash page fade behind content
  in light mode, decorative contour arcs and glow blobs. Decoration lives
  behind marketing/hero surfaces only — never behind evidence text.

### Functional States (reserved semantics — never decorative)
- **EoC Alert Red** (#EF4444) – Extraordinary-circumstance confirmed,
  EoC Events accents, destructive actions. Red always means "the event
  matters legally".
- **Verified Moss** (#059669) – Verified events, "No EoC" outcomes,
  approved drafts, connection-success feedback.
- **Hold Amber** (#D97706) – Drafts awaiting approval, coverage-gap and
  unverified warnings. Amber always means "a human still needs to look".
- **Charcoal Heading** (#1F2937) and **Soft Slate** (#6B7280) – Heading and
  secondary text hierarchy in light mode.

## 3. Typography Rules

**Primary Font Family:** System sans stack (Tailwind default) — renders
instantly everywhere, including low-powered office machines, and stays
legible at small sizes for dense evidence tables.

- **Page Titles (H2):** Bold (700), ~1.5rem. Claim references and section
  names lead; the record ID is the headline.
- **Section Headers (H3):** Semibold (600), ~1.125rem. Booking details,
  evidence, drafts.
- **Flight Legs & Records:** Medium weight flight numbers/codes; airport
  codes always uppercase, tabular where possible.
- **Body Text:** Regular (400), relaxed leading. Assessment narratives and
  draft letters must read like correspondence, not UI chrome.
- **Metadata (dates, sources, status):** Small (0.75–0.875rem), slate
  coloured, always paired with a semantic pill or link so state is never
  colour-alone.
- **Dates:** Always `DD/MM/YYYY` (or `DD-MM-YYYY` in inputs) — European
  formatting is a product feature, never ISO inside prose.

## 4. Component Stylings

### Buttons
- **Shape:** Subtly rounded corners (8px radius) — operational, not playful.
- **Primary:** Signal Sky Blue (#2563EB) fill, white text; Deep Flight Navy
  for hero-level calls to action. Hover: gentle darkening + 1px lift,
  200ms ease. Focus-visible: 2px sky outline offset.
- **Assess/Approve actions:** Semantic fills (sky to prepare, moss green to
  approve) so the human's intent is obvious before clicking.
- **Destructive:** Quiet text buttons (red text, no fill) until hover.

### Cards & Containers
- **Corner Style:** Gently rounded corners (12px radius).
- **Background:** Clean Panel White (light) / Panel Slate (dark).
- **Border:** 1px Hairline Slate; semantic left-border accents only for
  EoC (red) and Live Search (sky) entry cards.
- **Shadow Strategy:** Flat at rest; on hover a whisper-soft diffused
  shadow and a 2px upward drift (`translateY(-2px)`, 200ms) — cards are
  doors, and they should feel openable.
- **Internal Padding:** 1.5rem standard; evidence lists use divided rows
  rather than nested boxes.

### Status Pills & Signals
- **Verified:** Moss pill with check; **EoC Confirmed:** red pill;
  **No EoC:** moss pill; **Draft — awaiting approval:** amber-tinted card
  with the word "not sent" always visible. State is text + colour, never
  colour alone.
- **Source links:** Signal Sky, underlined on hover, always showing the
  publisher domain so trust can be judged at a glance.

### Navigation
- **Style:** Sticky Deep Flight Navy bar, white product wordmark with a
  small flight mark, business sections (Dashboard · Claims · EoC Events ·
  Live Search · Court Cases) as evenly spaced links.
- **Active State:** Soft white-translucent pill behind the current section.
- **Right Cluster:** User chip (name + role), theme toggle pill
  (Light/Dark), quiet Logout.

### Inputs & Forms
- **Stroke:** 1px Hairline Slate on white; Night Ops Ink on dark.
- **Focus:** Signal Sky border + soft outer glow; labels always visible
  (small slate labels above fields), placeholders in silver gray.
- **Filter bars:** Wrap-to-grid on mobile; airport/airline inputs
  uppercase-transformed; date hints show both accepted formats.

## 5. Layout Principles

### Grid & Structure
- **Max Content Width:** 72rem (1152px) — evidence work is line-length
  sensitive; wider wastes scanning effort.
- **Grid:** 12-column mental model via Tailwind `md:grid-cols-3` card
  grids, `grid-cols-2 md:grid-cols-4` metadata grids.
- **Breakpoints:** Mobile first (<768px single column), tablet 2-col,
  desktop 3-col cards. Header nav wraps/scrolls horizontally on phones.

### Whitespace Strategy
- **Base Unit:** 8px micro-spacing; 24px (1.5rem) between cards/sections.
- **Section Margins:** 2rem between major blocks (Booking → Legs →
  Evidence → Draft → Summary reads top-to-bottom like a case file).
- **Edge Padding:** 1.5rem page gutters on all breakpoints.

### Alignment & Reading Flow
- Left-aligned everything except hero headlines. Reading flow mirrors the
  assessor's job: identify booking → inspect legs → check evidence →
  decide → draft. Semantic colour (red/green/amber) guides the eye to the
  decision point on each screen.

### Responsive & Touch
- Minimum 44px touch targets on primary controls.
- Tables collapse into stacked cards/metadata grids on phones.
- The theme toggle remembers choice per browser and respects OS
  preference on first visit (Night Ops is a feature, not a skin).

## 6. Design System Notes for Generation

When creating new screens for Aviation Evidence, reference this language:

- **Atmosphere:** "Calm flight-operations console; evidence-first,
  utilitarian, trustworthy under time pressure"
- **Primary actions:** Deep Flight Navy (#0F2B46) / Signal Sky Blue
  (#2563EB), subtly rounded corners, whisper-soft shadow on hover
- **EoC semantics:** Alert Red (#EF4444) reserved for extraordinary
  circumstances; Verified Moss (#059669) for verified/clear; Hold Amber
  (#D97706) for human-attention-pending
- **Business voice:** displacements are shown as flight legs (code, route,
  date, delay minutes); trust is shown as publisher domains and Verified
  pills; the human always has the final, visible say ("not sent" until
  approved)

Incremental iteration: change ONE component family at a time (nav, then
cards, then forms), keep texts/routes stable, and verify in both themes.

## 7. Sky Backgrounds (AirHelp / Refly-inspired)

Consumer flight-compensation brands (AirHelp, and our own Refly) pair deep
navy skies with bright mint calls to action, soft contour arcs, dotted
flight paths and airy photography-free gradients. We borrow the *grammar*,
not the assets — everything is CSS/SVG, self-hostable, no external images:

- **Hero sky:** Deep Flight Navy → Signal Sky gradient at 120°, with
  low-opacity white contour circles (radar/route rings), one Takeoff Mint
  ambient glow, and a dashed flight-path arc ending in a paper-plane mark.
- **Page sky-wash (light mode):** Horizon Sky fading into Cloud Paper
  within the first viewport height, so content sits under open sky;
  Night Ops keeps its flat ink background with the navy header.
- **Pill hero CTAs:** Fully rounded Takeoff Mint pill with deep-green text
  for the single most important action per screen; secondary actions are
  white-outline pills on navy, Signal Sky pills on light surfaces.
- **Icon chips:** Small rounded squares with soft two-stop gradients
  (semantic hue per destination), white glyphs.
- **Restraint rule:** decoration opacity stays low (≤35%), sits behind
  content (`aria-hidden`, `pointer-events-none`), and disappears
  gracefully — evidence tables and claim documents remain flat and quiet.

## 8. Motion, Logos & Monograms

Motion communicates flight and progress — it is never decoration for its
own sake, and it always yields to `prefers-reduced-motion`.

- **Brand mark:** The paper-plane glyph is our logo. At rest it sits in a
  Signal Sky rounded square; on hover it lifts and banks slightly
  (translate + rotate, 350ms). In heroes it floats gently (5s ease loop)
  at the end of the dotted route.
- **Route animation:** The hero flight path's dashes drift continuously
  (1.2s linear loop) — the route feels alive without moving content.
- **Scroll reveals:** Cards and sections fade-and-rise once when they
  enter the viewport (IntersectionObserver, ≤60ms stagger between
  siblings, 500ms ease). Content below the fold must never be hidden if
  JavaScript fails — the reveal class only enhances.
- **Count-ups:** Dashboard statistics count from 0 to their verified
  totals over ~900ms on load (ease-out), reinforcing that the numbers are
  live database counts, not marketing figures.
- **Trusted-source marquee:** Publisher monograms (first letter of the
  domain in a deterministically coloured disc + domain wordmark) scroll
  in a seamless loop that pauses on hover/focus. Monograms are generated
  from our own trusted-domain data — no external logo artwork is fetched
  or hot-linked.
- **Airline badges:** Flight legs carry a circular badge with the
  operating airline's IATA prefix extracted from the flight number
  (e.g. **FR**, **BA**) — scannable at a glance, zero external assets.
- **Micro-interactions (≤300ms):** card hover lift + whisper shadow,
  button press scale/brightness, nav-pill state changes, focus rings.
  Ambient loops (float, marquee, route drift) run 5–32s and are the only
  perpetual motion on the page.
