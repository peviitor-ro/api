<?php
namespace Peviitor\CompanySearch;

class SearchFailure extends \RuntimeException
{
    public ?array $import = null;
}

class HttpFailure extends \RuntimeException {}

/** Bounded transport. Never follow redirects or send Solr credentials to external sources. */
class JsonHttp
{
    /** Per-request ceiling. Two external providers run sequentially, so keep the total bounded. */
    public const TIMEOUT = 5;

    public function request(string $method, string $url, ?array $body = null, string $user = '', string $pass = '', bool $expectList = false): array
    {
        $headers = ['Accept: application/json', 'Connection: close'];
        if ($user !== '') { $headers[] = 'Authorization: Basic ' . base64_encode("$user:$pass"); }
        if ($body !== null) { $headers[] = 'Content-Type: application/json'; }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers),
            'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
            'timeout' => self::TIMEOUT, 'ignore_errors' => true, 'follow_location' => 0,
        ]]);
        $started = microtime(true);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            throw new HttpFailure('External connection failed', microtime(true) - $started >= self::TIMEOUT - 0.5 ? 504 : 502);
        }
        try {
            $data = @stream_get_contents($stream, 2097153);
            $meta = stream_get_meta_data($stream);
        } finally { fclose($stream); }
        if ($meta['timed_out'] ?? false) { throw new HttpFailure('External request timed out', 504); }
        $status = 0;
        foreach ($meta['wrapper_data'] ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $match)) { $status = (int)$match[1]; }
        }
        if ($status < 200 || $status >= 300) {
            throw new HttpFailure('External service returned an error', $status ?: 502);
        }
        if ($data === false || strlen($data) > 2097152) { throw new HttpFailure('External response exceeded the size limit', 502); }
        if ($expectList && substr(ltrim($data), 0, 1) !== '[') {
            throw new HttpFailure('External service did not return a JSON list', 502);
        }
        try { $json = json_decode($data, true, 64, JSON_THROW_ON_ERROR); }
        catch (\JsonException $e) { throw new HttpFailure('External service returned invalid JSON', 502); }
        if (!is_array($json)) { throw new HttpFailure('External service returned an invalid response', 502); }
        return $json;
    }
}

/** Number of companies returned to the caller. Keeps a generic query from dumping the whole core. */
const MAX_RESULTS = 200;

/**
 * Extract the CIF digits from a query. A CIF is kept exactly as written: any
 * length is valid and leading zeros are significant, so nothing is padded,
 * truncated or stripped. "RO" only marks a VAT payer, which does not matter
 * here, so it is ignored rather than treated as part of the identifier.
 */
function cifDigits(string $value): ?string
{
    $value = preg_replace('/^RO\s*/i', '', trim($value));
    $value = preg_replace('/\s+/', '', (string)$value);
    if (!preg_match('/^\d+$/D', (string)$value)) { return null; }
    return (string)$value;
}

function isCifQuery(string $query): bool
{
    return cifDigits($query) !== null;
}

/** Case- and diacritics-insensitive text used only to compare/filter local results. */
function foldText(string $value): string
{
    $value = mb_strtolower($value, 'UTF-8');
    return strtr($value, [
        'ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't',
    ]);
}

/** Uppercase query variants that match how company names are stored in Solr. */
function nameVariants(string $query): array
{
    $upper = mb_strtoupper(trim($query), 'UTF-8');
    return array_values(array_unique([
        $upper,
        strtr($upper, ['Ș' => 'Ş', 'Ț' => 'Ţ']),
        strtr($upper, ['Ă' => 'A', 'Â' => 'A', 'Î' => 'I', 'Ș' => 'S', 'Ş' => 'S', 'Ț' => 'T', 'Ţ' => 'T']),
    ]));
}

function validateInput(array $params): array
{
    $query = $params['q'] ?? null;
    if (!is_string($query) || preg_match('//u', $query) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $query)) {
        throw new SearchFailure('q must be a UTF-8 search string', 400);
    }
    $query = preg_replace('/^\s+|\s+$/u', '', $query);
    $length = preg_match_all('/./u', $query);
    if ($length < 2 || $length > 100) { throw new SearchFailure('q must contain between 2 and 100 characters', 400); }
    $numbers = [];
    foreach (['page' => 1, 'rows' => 10] as $key => $default) {
        $value = $params[$key] ?? (string)$default;
        if (!is_scalar($value) || !preg_match('/^\d{1,7}$/D', (string)$value)) {
            throw new SearchFailure("$key must be a non-negative integer", 400);
        }
        $numbers[$key] = max(1, (int)$value);
    }
    $numbers['rows'] = min(100, $numbers['rows']);
    return ['q' => $query] + $numbers;
}

/** Shared across this checkout's workers: 100 calls/rolling hour, 500ms spacing. */
function reserveCuiscanRequest(): void
{
    $path = sys_get_temp_dir() . '/peviitor-cuiscan-' . hash('sha256', __DIR__) . '.json';
    $fp = @fopen($path, 'c+');
    if (!$fp) { throw new SearchFailure('CUIscan rate limiter unavailable', 503); }
    try {
        if (!flock($fp, LOCK_EX | LOCK_NB)) { throw new SearchFailure('CUIscan request in progress; retry later', 503); }
        $times = json_decode(stream_get_contents($fp), true);
        $times = is_array($times) ? $times : [];
        $now = microtime(true);
        $times = array_values(array_filter($times, fn($time) => is_numeric($time) && $time > $now - 3600));
        if (count($times) >= 100) { throw new SearchFailure('CUIscan hourly request budget exhausted; retry later', 503); }
        $last = $times ? max($times) : 0;
        $delay = max(0, 0.5 - ($now - $last));
        if ($delay > 0) { usleep((int)ceil($delay * 1000000)); }
        $times[] = microtime(true);
        rewind($fp);
        if (!ftruncate($fp, 0) || fwrite($fp, json_encode($times)) === false || !fflush($fp)) {
            throw new SearchFailure('CUIscan rate limiter unavailable', 503);
        }
    } finally { flock($fp, LOCK_UN); fclose($fp); }
}

/**
 * Turn one provider row into a Solr document, or null when the row is invalid.
 * Validation is strict: a malformed row fails the whole response before writes.
 */
function normalizeProviderCompany(array $row, string $nameField, string $cuiField): array
{
    $cui = $row[$cuiField] ?? null;
    if (!(is_int($cui) || is_string($cui))) {
        throw new SearchFailure('Provider returned invalid company data', 502);
    }
    if (!is_string($row[$nameField] ?? null) || trim($row[$nameField]) === '') {
        throw new SearchFailure('Provider returned invalid company data', 502);
    }
    $id = cifDigits((string)$cui);
    if ($id === null) { throw new SearchFailure('Provider returned an invalid CUI', 502); }
    $location = [];
    foreach (['locality', 'county'] as $field) {
        if (isset($row[$field]) && !is_string($row[$field])) {
            throw new SearchFailure('Provider returned invalid location data', 502);
        }
        if (trim($row[$field] ?? '') !== '') { $location[] = trim($row[$field]); }
    }
    $doc = ['id' => $id, 'company' => trim($row[$nameField])];
    if ($location) { $doc['location'] = [implode(', ', array_unique($location))]; }
    return $doc;
}

class CuiscanClient
{
    private JsonHttp $http;
    private string $url;
    public function __construct(JsonHttp $http, string $url = 'https://cuiscan.ro/api.php')
    {
        $this->http = $http;
        $this->url = $url;
    }

    public function search(string $query, bool $isCif = false): array
    {
        reserveCuiscanRequest();
        try {
            $rows = $this->http->request('GET', $this->url . '?' . http_build_query(
                ['action' => 'search', 'q' => $query], '', '&', PHP_QUERY_RFC3986
            ), null, '', '', true);
        } catch (HttpFailure $e) {
            $status = $e->getCode() === 504 ? 504 : ($e->getCode() === 429 ? 503 : 502);
            throw new SearchFailure($status === 503 ? 'CUIscan rate limit reached; retry later' :
                ($status === 504 ? 'CUIscan request timed out' : 'CUIscan search unavailable'), $status);
        }
        // The documentation says 30, but live searches can return 50 or more.
        // Validate the shape, not the documented count; the HTTP size bound still applies.
        if (!array_is_list($rows)) { throw new SearchFailure('CUIscan returned an unsupported search response', 502); }
        $cif = $isCif ? cifDigits($query) : null;
        $needle = $isCif ? '' : foldText($query);
        // Validate every company before the first database write.
        $companies = [];
        foreach ($rows as $row) {
            if (!is_array($row)) { throw new SearchFailure('CUIscan returned invalid company data', 502); }
            $doc = normalizeProviderCompany($row, 'name', 'cui');
            // The provider also accepts CUI searches; name searches must really contain the term.
            if ($isCif) {
                if ($cif === null || $doc['id'] !== $cif) { continue; }
            } elseif (str_contains(foldText($doc['company']), $needle) === false) { continue; }
            $companies[$doc['id']] = $doc;
        }
        return [
            'companies' => array_values($companies),
            'stats' => [
                'source' => 'cuiscan.ro',
                'received' => count($rows),
                'matched' => count($companies),
                'possibly_truncated' => count($rows) >= 30,
            ],
        ];
    }
}

class CuifirmaClient
{
    private JsonHttp $http;
    private string $url;
    public function __construct(JsonHttp $http, string $url = 'https://cuifirma.ro/api/search')
    {
        $this->http = $http;
        $this->url = $url;
    }

    public function search(string $query, bool $isCif = false): array
    {
        try {
            $payload = $this->http->request('GET', $this->url . '?' . http_build_query(
                ['q' => $query], '', '&', PHP_QUERY_RFC3986
            ));
        } catch (HttpFailure $e) {
            $status = $e->getCode() === 504 ? 504 : ($e->getCode() === 429 ? 503 : 502);
            throw new SearchFailure($status === 503 ? 'cuifirma.ro rate limit reached; retry later' :
                ($status === 504 ? 'cuifirma.ro request timed out' : 'cuifirma.ro search unavailable'), $status);
        }
        $rows = $payload['results'] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new SearchFailure('cuifirma.ro returned an unsupported search response', 502);
        }
        $cif = $isCif ? cifDigits($query) : null;
        $needle = $isCif ? '' : foldText($query);
        $companies = [];
        foreach ($rows as $row) {
            if (!is_array($row)) { throw new SearchFailure('cuifirma.ro returned invalid company data', 502); }
            $doc = normalizeProviderCompany($row, 'name', 'cui');
            if ($isCif) {
                if ($cif === null || $doc['id'] !== $cif) { continue; }
            } elseif (str_contains(foldText($doc['company']), $needle) === false) { continue; }
            $companies[$doc['id']] = $doc;
        }
        // The public endpoint returns at most 10 companies and documents no pagination.
        return [
            'companies' => array_values($companies),
            'stats' => [
                'source' => 'cuifirma.ro',
                'received' => count($rows),
                'matched' => count($companies),
                'possibly_truncated' => count($rows) >= 10,
            ],
        ];
    }
}

class CompanyRepository
{
    private JsonHttp $http;
    private string $base;
    private string $user;
    private string $pass;
    public function __construct(JsonHttp $http, string $base, string $user = '', string $pass = '')
    {
        $this->http = $http; $this->base = $base; $this->user = $user; $this->pass = $pass;
    }
    private function request(string $method, string $path, ?array $body = null): array
    {
        return $this->http->request($method, $this->base . $path, $body, $this->user, $this->pass);
    }
    /**
     * Create a company only when the CUI is absent. Never updates an existing
     * document, so provider data cannot overwrite curated Solr fields.
     */
    public function createIfAbsent(array $company): bool
    {
        try {
            // Real-time get sees writes even before they are searchable.
            $found = $this->request('GET', '/get?wt=json&id=' . rawurlencode($company['id']));
            if (!array_key_exists('doc', $found)) { throw new HttpFailure('Invalid Solr get response', 502); }
            if ($found['doc'] !== null) { return false; }
            // Optimistic concurrency: -1 requires that the ID does not exist.
            $result = $this->request('POST', '/update?wt=json&commit=true', [$company + ['_version_' => -1]]);
            if (($result['responseHeader']['status'] ?? null) !== 0) { throw new HttpFailure('Invalid Solr update response', 502); }
            return true;
        } catch (HttpFailure $e) {
            if ($e->getCode() === 409) { return false; }
            throw new SearchFailure('Company storage unavailable; earlier imports may have succeeded', 503);
        }
    }

    /** Real-time lookup by CUI; unaffected by case analysis or commits. */
    public function findById(string $id): ?array
    {
        try { $result = $this->request('GET', '/get?wt=json&id=' . rawurlencode($id)); }
        catch (HttpFailure $e) { throw new SearchFailure('Failed to retrieve the company from Solr', 503); }
        if (!array_key_exists('doc', $result)) { throw new SearchFailure('Invalid company response from Solr', 503); }
        if ($result['doc'] === null) { return null; }
        if (!is_array($result['doc'])) { throw new SearchFailure('Invalid company response from Solr', 503); }
        unset($result['doc']['_version_'], $result['doc']['_root_']);
        return $result['doc'];
    }

    /** Return every Solr match for one already-normalized uppercase name query. */
    public function searchByName(string $query, int $limit): array
    {
        // Literal substring: user Solr operators cannot become query syntax.
        // Spaces are escaped too, so "MARA LINES" matches the stored string field
        // directly. The previous complexphrase parser returned no rows for names
        // with spaces on the production core.
        $literal = preg_replace('/([+\-&|!(){}\[\]^"~*?:\\\\\/\s])/', '\\\\$1', $query);
        $solrQuery = 'company:*' . $literal . '*';
        $params = ['q' => $solrQuery, 'wt' => 'json', 'start' => 0, 'rows' => $limit, 'omitHeader' => 'true'];
        try { $result = $this->request('GET', '/select?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986)); }
        catch (HttpFailure $e) { throw new SearchFailure('Failed to retrieve companies from Solr', 503); }
        if (!isset($result['response']['docs'], $result['response']['numFound']) ||
            !is_array($result['response']['docs']) || !is_int($result['response']['numFound'])) {
            throw new SearchFailure('Invalid company search response from Solr', 503);
        }
        $docs = array_map(function ($doc) { unset($doc['_version_'], $doc['_root_']); return $doc; }, $result['response']['docs']);
        return ['numFound' => $result['response']['numFound'], 'docs' => $docs];
    }
}

/** Sort exact matches first, then prefix matches, then the rest. */
function sortByNameMatch(array $docs, string $query): array
{
    $needle = foldText($query);
    usort($docs, function ($a, $b) use ($needle) {
        $score = function ($doc) use ($needle) {
            $name = foldText((string)($doc['company'] ?? ''));
            if ($name === $needle) { return 0; }
            if (str_starts_with($name, $needle)) { return 1; }
            return 2;
        };
        return $score($a) <=> $score($b) ?: strcmp((string)($a['company'] ?? ''), (string)($b['company'] ?? ''));
    });
    return $docs;
}

function searchAndImport(array $input, CuiscanClient $cuiscan, CuifirmaClient $cuifirma, CompanyRepository $repository): array
{
    $query = $input['q'];
    $cif = cifDigits($query);
    $isCif = $cif !== null;
    $warnings = [];

    // 1. Solr first: whatever is already stored is the base result.
    $solrDocs = [];
    $solrTotal = 0;
    if ($isCif) {
        $doc = $repository->findById($cif);
        if ($doc !== null) { $solrDocs[] = $doc; $solrTotal = 1; }
    } else {
        foreach (nameVariants($query) as $variant) {
            $found = $repository->searchByName($variant, MAX_RESULTS + 1);
            foreach ($found['docs'] as $doc) {
                if (isset($doc['id'])) { $solrDocs[$doc['id']] = $doc; }
            }
            $solrTotal = max($solrTotal, $found['numFound']);
        }
        $solrDocs = array_values($solrDocs);
    }

    // 2. External sources: each failure is reported but does not discard Solr results.
    $merged = [];
    foreach ($solrDocs as $doc) { $merged[$doc['id']] = $doc; }
    $sourceStats = [];
    $sourceCompanies = [];
    // Query a CIF as the bare normalized number: providers accept it and it keeps
    // "RO 41522265" equivalent to "41522265" for both of them.
    $providerQuery = $isCif ? $cif : $query;
    foreach (['cuiscan.ro' => $cuiscan, 'cuifirma.ro' => $cuifirma] as $sourceName => $client) {
        try {
            $source = $client->search($providerQuery, $isCif);
            $stats = $source['stats'];
            foreach ($source['companies'] as $company) {
                if (!isset($sourceCompanies[$company['id']])) {
                    $sourceCompanies[$company['id']] = ['doc' => $company, 'origin' => $sourceName];
                }
            }
            $stats['imported'] = 0;
            $stats['existing'] = 0;
            $sourceStats[$sourceName] = $stats;
            if ($stats['possibly_truncated']) {
                $warnings[] = $sourceName . ' returned at least its documented result limit; more matches may exist.';
            }
        } catch (SearchFailure $e) {
            $sourceStats[$sourceName] = [
                'source' => $sourceName, 'received' => 0, 'matched' => 0,
                'imported' => 0, 'existing' => 0, 'status' => 'error', 'error' => $e->getMessage(),
            ];
            $warnings[] = $sourceName . ' unavailable: ' . $e->getMessage();
        }
    }

    // 3. Import every source match that is not in Solr yet.
    // createIfAbsent() is deliberately create-only: an existing Solr document is
    // never updated. A provider that reports an older name, a different status or
    // no website must not erase data already curated in Solr (website, status,
    // brand, scraper, etc.). The stored document always wins for existing CUIs.
    $imported = 0;
    $existing = 0;
    try {
        foreach ($sourceCompanies as $id => $entry) {
            $created = $repository->createIfAbsent($entry['doc']);
            $key = $created ? 'imported' : 'existing';
            $sourceStats[$entry['origin']][$key]++;
            $created ? $imported++ : $existing++;
            if (!isset($merged[$id])) {
                // A concurrent create means the stored document is authoritative.
                $stored = $created ? null : $repository->findById($id);
                $merged[$id] = $stored ?? $entry['doc'];
            }
        }
    } catch (SearchFailure $e) {
        $e->import = [
            'received' => array_sum(array_column($sourceStats, 'received')),
            'matched' => count($sourceCompanies),
            'imported' => $imported,
            'existing' => $existing,
            'sources' => $sourceStats,
        ];
        throw $e;
    }

    // 4. Return everything we matched: Solr hits first, then source-only hits.
    if ($isCif) {
        $docs = isset($merged[$cif]) ? [$merged[$cif]] : [];
    } else {
        $docs = sortByNameMatch(array_values($merged), $query);
        if (count($docs) > MAX_RESULTS) {
            $docs = array_slice($docs, 0, MAX_RESULTS);
            $warnings[] = 'Results were limited to ' . MAX_RESULTS . ' companies; refine the query for a shorter list.';
        }
        if ($solrTotal > MAX_RESULTS) {
            $warnings[] = 'Solr reports more matches than the ' . MAX_RESULTS . ' returned.';
        }
    }

    $total = count($docs);
    $result = [
        'pagination' => [
            'page' => 1, 'rows' => $total, 'total' => $total,
            'total_pages' => $total > 0 ? 1 : 0,
        ],
        'docs' => $docs,
        'query' => ['q' => $query, 'type' => $isCif ? 'cif' : 'name', 'cif' => $isCif ? $cif : null],
        'import' => [
            'received' => array_sum(array_column($sourceStats, 'received')),
            'matched' => count($sourceCompanies),
            'imported' => $imported,
            'existing' => $existing,
            'sources' => $sourceStats,
        ],
    ];
    if ($warnings) { $result['warnings'] = array_values(array_unique($warnings)); }
    return $result;
}
