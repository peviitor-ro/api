# Company search (Solr-only)

`GET /v1/firme/qsearch/?q=zira` searches the Solr `company` core directly. No API
key is required, no external provider is contacted and no data is written;
responses use `Cache-Control: no-store`.

All companies are already imported into the `company` core, so CUIscan/cuifirma
imports were removed (see #1217).

## Search behavior

- `q` (required): 2–100 UTF-8 characters, trimmed; control characters rejected.
- **Name search**: case- and diacritics-insensitive literal substring, so
  multi-word names (`MARA LINES`) and special characters work as plain text,
  not Solr query syntax. Exact matches come first, then prefix matches. Generic
  name queries return at most 200 matches.
- **CIF/CUI lookup**: digits only (optional `RO` prefix and spaces are ignored,
  leading zeros preserved), e.g. `?q=RO%2041522265` or `?q=000123`, returns
  exactly one company via real-time Solr `/get`, or an empty `docs` list.
- `page` (default 1) and `rows` (default 10, max 100) paginate the results.

## Response

```json
{
  "pagination": { "page": 1, "rows": 10, "total": 1, "total_pages": 1 },
  "docs": [{ "id": "88000002", "company": "ZIRA CUSTOM NAME", "brand": "KEEP ME" }]
}
```

Errors (`400` invalid input, `405` method not allowed, `503` Solr unavailable)
return `{"error": "..."}`.

## Local testing

```bash
php tests/unit/TestCompanyQsearch.php
bash tests/run.sh
```

The integration test starts an isolated PHP built-in server and a local Solr
mock (`tests/qsearch/solr-router.php`); it never touches `api.env` or real data.
