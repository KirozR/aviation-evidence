---
name: agents-md
description: >-
  PARKED FOR LATER PHASE. Use when the user asks to build automation agents
  for this platform, or to write/update AGENTS.md instruction files for
  coding/automation agents. Based on the official AGENTS.md open format
  (agentsmd/agents.md): a predictable README-for-agents giving an agent
  project context, setup/test commands and guardrails. Do NOT start building
  agents from this skill until the user explicitly says to begin that phase.
---

# AGENTS.md — automation-agent instructions (later phase)

## Status

Installed 2026-12-14 at the user's request, to be used **later** when we
build the agents that handle automation for this aviation evidence platform.
Until the user explicitly begins that phase: leave this skill dormant.
Do not create agent automations, schedulers or sub-agents from it.

## What AGENTS.md is (official format)

Source: https://github.com/agentsmd/agents.md (MIT) and https://agents.md

AGENTS.md is a simple, open format for guiding coding agents — "a README
for agents": a dedicated, predictable place to provide context and
instructions so an AI coding agent can work on a project correctly.

Key properties:

- Plain Markdown, no required schema. Headings are free-form; keep it
  short, human-readable and actionable.
- One root `AGENTS.md` plus optional **nested** files in subdirectories;
  the file closest to the code being changed wins.
- Complements (does not replace) README.md for humans and linter/formatter
  configs for machines.
- Typical sections: **Dev environment tips** (exact setup commands),
  **Testing instructions** (exact commands, what must pass before commit),
  **PR instructions** (title format, checks before committing).
- Good AGENTS.md content: setup/run/test commands that actually work,
  architecture pointers, code-style conventions, where things live.
  Bad content: duplicating the whole README, vague advice, secrets,
  stale commands that were never run.

## Workflow when the later phase begins

1. **Define one agent job at a time.** For each automation agent decide:
   trigger (manual button / schedule / queue job), inputs, outputs,
   tools/APIs it may use, and — critically — what it must never do.
2. **Write the root `AGENTS.md`** for the repo (project overview, stack,
   commands, testing, conventions) and **nested AGENTS.md files** per
   domain only where rules differ (e.g. claim assessment, live search,
   submission drafts).
3. **Encode our platform guardrails in every agent file** (see below).
4. **Implement the agent as ordinary Laravel code first** (service class +
   queued job + audit logging), config-gated and disabled by default;
   the AGENTS.md describes how a *coding* agent should build/operate it.
5. **Verify**: run `php artisan test`, exercise the agent in the test
   database, confirm audit-log entries, then enable for the user.

## Non-negotiable guardrails for our automation agents

These come from agreed product decisions — encode them verbatim:

- **Human decides, system only recommends.** No agent may close, reject,
  send or submit anything to an airline (or claimant) automatically.
  Agents prepare drafts/evidence; a human approves and sends through the
  airline's recorded channel (see `airline_submission_profiles`).
- **Zero paid services.** Free/open sources only; no paid API keys.
  Coverage gaps must stay visible, never silently filled.
- **RBAC + audit.** Agent actions run server-side under scoped roles
  (Admin/Agent) and every consequential action writes an `AuditLog`.
- **Verified sources only for evidence.** Live search trusts official /
  reputable / learned `trusted_domains`; workshop/workbook-derived data
  is sanitised (no ticket-level rows, no credentials, ever).
- **Dates** accept `DD/MM/YYYY` or `DD-MM-YYYY` (ISO for shared links).

## This project's commands (for future AGENTS.md files)

```bash
php -v                                   # PHP 8.5.x, Composer 2.8.x (Windows: refresh PATH first)
php artisan test                         # full suite must pass before commit
php artisan migrate --force
php artisan db:seed --class=EocEventsSeeder --force          # EoC events (dedupes/upgrades)
php artisan db:seed --class=AirlineSubmissionProfilesSeeder --force
php artisan serve --host=127.0.0.1 --port=8000               # local dev
python scripts/convert_user_eoc_workbook.py                  # workbook -> EoC seed CSV
python scripts/convert_airline_db.py                         # Airline DB -> submission profiles CSV
python scripts/generate_reference_data.py                    # countries/airports/airlines CSVs
```

Stack: Laravel 13.46, PHP 8.5, PostgreSQL in production / SQLite for tests
and local dev. Reference data: OurAirports (public domain) + OpenFlights
(ODbL). Login defaults (dev only): `kirollosadelshaker@gmail.com` /
`agent@aviation-evidence.local`, password from `ADMIN_PASSWORD` /
`AGENT_PASSWORD` env or the `ChangeMe123!` fallback.

## AGENTS.md skeleton for a future agent domain

```markdown
# <Domain> automation agent

## Purpose
<One paragraph: job, trigger, inputs, outputs. Human-in-the-loop statement.>

## Guardrails (do not violate)
- Never <send/close/submit/delete> automatically; prepare + await approval.
- Free sources only; surface coverage gaps.
- Write an AuditLog entry for every consequential action.

## Commands
<exact setup/run/test commands that were executed and verified>

## Testing instructions
<php artisan test [--filter=...]; what must be green before commit>

## PR instructions
- <title format, checks, review expectations>
```

## Notes

- The repo-root `AGENTS.md` currently contains Laravel Boost bootstrap
  guidelines — when the automation phase begins, merge/extend it rather
  than blindly overwriting (Boost rules + agent-domain rules can coexist,
  or split into nested files).
- Keep each AGENTS.md short enough that an agent actually reads it fully.
