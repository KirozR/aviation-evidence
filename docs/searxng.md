# SearXNG for Live Event Search

[Aviation Evidence on GitHub](https://github.com/KirozR/aviation-evidence) uses a
self-hosted [SearXNG](https://github.com/searxng/searxng) instance (AGPL-3.0) as
one optional Live Search engine, alongside Google News (default) and Brave
Search. Google Programmable Search is deprecated (closed to new customers;
existing customers can use it only until 1 January 2027). Every candidate from
any engine still passes the same Official / Reputable / Local verification.

## Run the included instance

Requires Docker (local machine or a GitHub Codespace):

```bash
docker compose -f docker-compose.searxng.yml up -d
```

Then check it in the browser: <http://127.0.0.1:8080>

Configuration lives in `deploy/searxng/settings.yml`. Two things matter:

- `search.formats` includes `json` — SearXNG disables the JSON API by default,
  and `LiveSearchService` queries `?format=json`.
- `server.secret_key` must be changed to a long random value before the
  instance is reachable from anywhere beyond localhost.

## Connect the Laravel app

`.env` is empty by default, so fresh installs use Google News only. To opt in,
run the instance and add:

```env
SEARXNG_URL=http://127.0.0.1:8080
```

After changing `.env`, run `php artisan optimize:clear`. With the variable set,
Live Search queries SearXNG in addition to Google News and reports it as the
`SearXNG` engine; leave it empty to disable. Enabling or disabling engines
changes the cache key, so stale single-engine results are not reused. Optional
engines are searched within the same 15-second hard budget; if an engine fails
or is skipped because the deadline was reached, the error is listed in the
results rather than hidden.

## Useful commands

```bash
docker compose -f docker-compose.searxng.yml logs -f searxng   # follow logs
docker compose -f docker-compose.searxng.yml down              # stop it
curl "http://127.0.0.1:8080/search?q=Heathrow+Airport+strike&format=json" | head
```
