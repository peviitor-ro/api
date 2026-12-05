# Company search and import (Solr first, dual source)

`GET /v1/firme/qsearch/?q=zira` returns the companies that match the query. It
queries the existing Solr `company` core **first**, then queries **cuiscan.ro**
and **cuifirma.ro**, creates the companies that are missing from Solr, and
returns the complete deduplicated list. No API key is required. This GET writes
data; responses use `Cache-Control: no-store`.

## Behavior

1. Reject non-GET requests and invalid input before configuration or network access.
2. Trim `q`, require 2–100 UTF-8 characters, reject control characters and arrays.
   PHP has already URL-decoded the input; do not decode it a second time.
3. **Query Solr first.**
   - A CIF query is looked up with Solr real-time `/get` by numeric id. Real-time
     get sees writes even before they are searchable.
   - A name query is searched with an escaped literal wildcard on `company`.
     Uppercase, cedilla and diacritics-folded variants are tried, because names
     are stored uppercase in Solr. This is what makes `zira` and `ZIRA` return
     the same companies.
4. **Query the external sources.** CUIscan (`/api.php?action=search&q=`) and
   cuifirma.ro (`/api/search?q=`) are queried for the same term. A CIF is sent to
   them as the bare digit string, so `RO 41522265` and `41522265` are equivalent.
   Each request is bounded to 2 MiB and 5 seconds; redirects are disabled.
5. **Create only missing companies.** Every source match is validated, then
   created with `_version_=-1` only when its CUI is absent. A concurrent create
   returns 409 and is counted as `existing`.
6. **Return everything that matched.** CIF queries return exactly one company
   (or none). Name queries return all matches, sorted by relevance (exact name,
   then prefix, then the rest), capped at 200 companies with a warning.

### CIF rules

- A CIF is **not normalized**: it can be any length and leading zeros are
  significant. Nothing is padded, truncated or stripped.
- An `RO` prefix only marks a VAT payer. It does not matter here, so it is
  ignored when detecting and querying a CIF; it is not part of the identifier.
- A CIF query returns **exactly one** company, identified by its numeric id.

### Existing Solr data always wins

Imports are **create-only**. An existing Solr document is never updated by this
endpoint. If a company is already stored with a `website`, a `status`, a
`brand`, scraper data or any other curated field, and a provider returns an
outdated name or an inactive status, the stored Solr document is returned and
left untouched. Provider data can only populate a company that does not exist
yet.

### Source failures

An external source failure (timeout, 429, invalid JSON/schema, malformed row) is
reported per source in `import.sources` and in `warnings`, but it does **not**
discard the Solr results and does **not** abort the response. Only a Solr/storage
failure returns an error status.

## Source capabilities and limitations

Checked against CUIscan's [official API documentation](https://cuiscan.ro/api-docs.html)
and [terms](https://cuiscan.ro/termeni.html). The public search is
`GET https://cuiscan.ro/api.php?action=search&q=zira`, without registration or an
API key. It supplies name, CUI, locality and county in one response.

The documentation says 30 companies, but live searches can return more (50 was
observed). No pagination is documented. This implementation imports all valid
name matches returned by the request, including responses above 30. At 30 or
more rows, `import.sources[].possibly_truncated` is true and a warning explains
the uncertainty. It does not invent page parameters or promise exhaustive
results.

cuifirma.ro exposes `GET https://cuifirma.ro/api/search?q=` returning
`{"results":[...]}` and caps at 10 results. It is also flagged
`possibly_truncated` at that limit.

CUIscan documents 100 requests/hour/IP, 10/second, and recommends at least 500ms
between calls. A file lock and rolling request budget enforce 100/hour and 500ms
spacing across PHP workers for this checkout. The limiter needs a writable PHP
temporary directory. Upstream 429 is respected without automatic retries.

## Request and response

`q` is required. `page` defaults to 1; `rows` defaults to 10 and is capped at 100.
Zero becomes 1. Non-numeric or array pagination values return 400.

Example (illustrative counts):

```json
{
  "pagination": {"page": 1, "rows": 2, "total": 2, "total_pages": 1},
  "docs": [
    {"id": "88000001", "company": "ZIRA TEST SRL", "location": ["Cluj-Napoca, Cluj"]},
    {"id": "88000006", "company": "ZIRA NEW FROM CUIFIRMA", "location": ["Cluj-Napoca, Cluj"]}
  ],
  "query": {"q": "zira", "type": "name", "cif": null},
  "import": {
    "received": 5,
    "matched": 3,
    "imported": 2,
    "existing": 1,
    "sources": {
      "cuiscan.ro": {
        "source": "cuiscan.ro", "received": 3, "matched": 2,
        "imported": 1, "existing": 1, "possibly_truncated": false
      },
      "cuifirma.ro": {
        "source": "cuifirma.ro", "received": 2, "matched": 2,
        "imported": 1, "existing": 0, "possibly_truncated": false
      }
    }
  },
  "warnings": ["cuifirma.ro returned at least its documented result limit; more matches may exist."]
}
```

`received` counts provider rows, `matched` counts unique valid matches,
`imported` counts acknowledged creates, and `existing` counts skipped IDs or
concurrent-create conflicts. Existing local companies can appear in `docs` even
when a source returns no results. With no local or source matches, `docs` is
empty and the total is zero. Source and database pagination are separate.

## Testing and Postman

From the repository root, with PHP 8.1+ available:

```sh
php tests/unit/TestCompanyQsearch.php
php tests/integration/TestCompanyQsearch.php
```

The second command starts the actual endpoint in a temporary directory with a
temporary `api.env` and local PHP HTTP mocks for Solr, CUIscan and cuifirma.
It exercises real HTTP requests and checks the success and failure scenarios,
including CIF lookups, multi-word names, case-insensitive names, dual-source
imports, source failures and preservation of existing Solr data.
It never reads production credentials or sends a request to a production service.
Logs and the fixture store remain in the printed temporary directory for diagnosis.
Servers are stopped when the runner exits.

For manual Postman requests:

1. Run `php tests/integration/TestCompanyQsearch.php --serve` and leave it running.
2. Import `qsearch.postman_collection.json` into Postman.
3. Set the collection's `baseUrl` to the exact localhost address printed by the
   runner.
4. Send **Search and import zira**, which calls
   `{{baseUrl}}/v1/firme/qsearch/?q=zira`.
5. Send **Repeat zira safely**. Expect `imported: 0`.
6. Press Enter in the terminal to stop the sandbox.

For an actual integration check, use a separate local/staging company core and
the default source URLs. Do not point mock scenarios or synthetic fixture data at
a production core. `CUISCAN_API_URL` and `CUIFIRMA_API_URL` in `api.env` are
operator-controlled overrides for local mocks; leave them unset in production.

## Errors and retry behavior

The endpoint is also documented under **Firme** in `v1/swagger.json`. Its
operation uses the server and v1 base path of the loaded Swagger document.
Swagger requests run the import, so use the sandbox specification URL for
synthetic tests.

| HTTP | Cause | Handling |
| --- | --- | --- |
| 400 | Missing/invalid q or pagination | JSON error; no external calls or writes |
| 405 | Method other than GET | JSON error and `Allow: GET` |
| 503 | Solr/configuration/storage failure | JSON error; `import` reports completed work when available |
| 500 | Unexpected internal failure | Generic JSON error; details logged server-side |

External source failures are **not** HTTP errors: they appear in
`import.sources[].status = "error"` and in `warnings`, while the Solr results are
still returned with HTTP 200.

Imports are individual creates, not a transaction. If Solr fails mid-import,
earlier successes remain and retry skips them. A write timeout can leave an
unacknowledged create in Solr, so `imported` counts acknowledged writes only;
retry safely resolves its ID through real-time get. No raw upstream response,
server credentials or internal URLs are returned in errors.
