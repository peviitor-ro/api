<?php
namespace Peviitor\CompanySearch;

class SearchFailure extends \RuntimeException {}

class HttpFailure extends \RuntimeException {}

/** Bounded transport for Solr requests. */
class JsonHttp
{
    public function request(string $method, string $url, ?array $body = null, string $user = '', string $pass = '', bool $expectList = false): array
    {
        $headers = ['Accept: application/json', 'Connection: close'];
        if ($user !== '') { $headers[] = 'Authorization: Basic ' . base64_encode("$user:$pass"); }
        if ($body !== null) { $headers[] = 'Content-Type: application/json'; }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers),
            'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
            'timeout' => 8, 'ignore_errors' => true, 'follow_location' => 0,
        ]]);
        $started = microtime(true);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            throw new HttpFailure('External connection failed', microtime(true) - $started >= 7.5 ? 504 : 502);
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

/** Limit for a generic name query so one request cannot dump the whole core. */
const MAX_RESULTS = 200;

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

/** CIF digits are kept exactly as written; "RO" only marks a VAT payer. */
function cifDigits(string $value): ?string
{
    $value = trim($value);
    if (preg_match('/^RO\s*/i', $value)) { $value = trim(substr($value, 2)); }
    $value = preg_replace('/\s+/', '', (string)$value);
    if (!preg_match('/^\d+$/D', (string)$value)) { return null; }
    return (string)$value;
}

/** Case- and diacritics-insensitive comparison for local sorting. */
function foldText(string $value): string
{
    return strtr(mb_strtolower($value, 'UTF-8'), [
        'ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't',
    ]);
}

/** Uppercase variants matching how company names are stored in Solr. */
function nameVariants(string $query): array
{
    $upper = mb_strtoupper(trim($query), 'UTF-8');
    return array_values(array_unique([
        $upper,
        strtr($upper, ['Ș' => 'Ş', 'Ț' => 'Ţ']),
        strtr($upper, ['Ă' => 'A', 'Â' => 'A', 'Î' => 'I', 'Ș' => 'S', 'Ş' => 'S', 'Ț' => 'T', 'Ţ' => 'T']),
    ]));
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
    private function request(string $method, string $path): array
    {
        return $this->http->request($method, $this->base . $path, null, $this->user, $this->pass);
    }
    /** Real-time lookup by CUI; unaffected by text analysis or commits. */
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
    /** Escaped literal substring: user input cannot become Solr query syntax. */
    public function searchByName(string $query, int $limit): array
    {
        $literal = preg_replace('/([+\-&|!(){}\[\]^"~*?:\\\\\/\s])/', '\\\\$1', $query);
        $params = ['q' => 'company:*' . $literal . '*', 'wt' => 'json', 'start' => 0, 'rows' => $limit, 'omitHeader' => 'true'];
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

/** Solr-only company search: no external providers, no imports. */
function searchCompanies(array $input, CompanyRepository $repository): array
{
    $query = $input['q'];
    $cif = cifDigits($query);
    if ($cif !== null) {
        $doc = $repository->findById($cif);
        $docs = $doc === null ? [] : [$doc];
    } else {
        $matches = [];
        foreach (nameVariants($query) as $variant) {
            $found = $repository->searchByName($variant, MAX_RESULTS + 1);
            foreach ($found['docs'] as $doc) {
                if (isset($doc['id'])) { $matches[$doc['id']] = $doc; }
            }
        }
        $docs = array_slice(sortByNameMatch(array_values($matches), $query), 0, MAX_RESULTS);
    }
    $total = count($docs);
    $offset = ($input['page'] - 1) * $input['rows'];
    return [
        'pagination' => [
            'page' => $input['page'], 'rows' => $input['rows'], 'total' => $total,
            'total_pages' => $total > 0 ? (int)ceil($total / $input['rows']) : 0,
        ],
        'docs' => array_slice($docs, $offset, $input['rows']),
    ];
}
