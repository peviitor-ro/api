<?php
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../../v1/firme/qsearch/lib/search.php';
registerTestFile(__FILE__);

use Peviitor\CompanySearch\JsonHttp;
use Peviitor\CompanySearch\CompanyRepository;
use function Peviitor\CompanySearch\validateInput;
use function Peviitor\CompanySearch\cifDigits;
use function Peviitor\CompanySearch\nameVariants;
use function Peviitor\CompanySearch\sortByNameMatch;
use function Peviitor\CompanySearch\searchCompanies;

class QsearchRecordingHttp extends JsonHttp {
    public array $calls = [];
    public array $answers = [];
    public function request(string $method, string $url, ?array $body = null, string $user = '', string $pass = '', bool $expectList = false): array {
        $this->calls[] = compact('method', 'url', 'body', 'user', 'pass');
        $answer = array_shift($this->answers);
        if ($answer instanceof Throwable) { throw $answer; }
        return $answer;
    }
}

test('validates Unicode length, trims whitespace and does not double-decode input', function () {
    assertEqual('zi%26ra', validateInput(['q' => ' zi%26ra '])['q']);
    assertEqual('ȘȚ', validateInput(['q' => 'ȘȚ'])['q']);
    foreach ([null, [], ' ', 'a', str_repeat('a', 101), "\xffbad", "zi\nra"] as $q) {
        assertThrows(fn() => validateInput(['q' => $q]));
    }
    assertEqual(100, validateInput(['q' => 'zira', 'rows' => '999'])['rows']);
});

test('extracts a CUI/CIF exactly as written, without normalizing it', function () {
    assertEqual('41522265', cifDigits('RO 41522265'));
    assertEqual('41522265', cifDigits('RO41522265'));
    assertEqual('41522265', cifDigits(' 41522265 '));
    assertEqual('000123', cifDigits('000123'));
    assertEqual(null, cifDigits('MARA LINES'));
    assertEqual(null, cifDigits('RO'));
});

test('uppercase name variants cover plain, cedilla and folded diacritics', function () {
    assertEqual(['ZIRA'], nameVariants('zira'));
    assertEqual(['RĂDULESCU', 'RADULESCU'], nameVariants('rădulescu'));
    assertEqual(['COFICAB PLOIEȘTI SRL', 'COFICAB PLOIEŞTI SRL', 'COFICAB PLOIESTI SRL'], nameVariants('coficab ploiești srl'));
});

test('Solr metacharacters remain a literal company substring', function () {
    $http = new QsearchRecordingHttp();
    $http->answers = [['response' => ['numFound' => 0, 'docs' => []]]];
    $repo = new CompanyRepository($http, 'http://example.test/solr/company');
    $repo->searchByName('A"*:*', 5);
    parse_str(parse_url($http->calls[0]['url'], PHP_URL_QUERY), $params);
    assertEqual('company:*A\\"\\*\\:\\**', $params['q']);
    assertEqual('5', $params['rows']);
});

test('multiword names use one escaped literal wildcard, not complexphrase', function () {
    $http = new QsearchRecordingHttp();
    $http->answers = [['response' => ['numFound' => 0, 'docs' => []]]];
    $repo = new CompanyRepository($http, 'http://example.test/solr/company');
    $repo->searchByName('MARA LINES', 20);
    parse_str(parse_url($http->calls[0]['url'], PHP_URL_QUERY), $params);
    assertEqual('company:*MARA\\ LINES*', $params['q']);
});

test('findById returns a Solr document without internal fields', function () {
    $http = new QsearchRecordingHttp();
    $http->answers = [['doc' => ['id' => '41522265', 'company' => 'MARA LINES TRANSPORT S.R.L.', '_version_' => 7]]];
    $repo = new CompanyRepository($http, 'http://example.test/solr/company');
    $doc = $repo->findById('41522265');
    assertEqual('41522265', $doc['id']);
    assertTrue(!isset($doc['_version_']));
    assertTrue(str_contains($http->calls[0]['url'], '/get?wt=json&id=41522265'));
});

test('findById returns null when the company is absent', function () {
    $http = new QsearchRecordingHttp();
    $http->answers = [['doc' => null]];
    $repo = new CompanyRepository($http, 'http://example.test/solr/company');
    assertEqual(null, $repo->findById('41522265'));
});

test('sortByNameMatch puts exact matches first, then prefixes', function () {
    $docs = [
        ['id' => '1', 'company' => 'ZZZ X'],
        ['id' => '2', 'company' => 'ZIRA COM SRL'],
        ['id' => '3', 'company' => 'ZIRA'],
    ];
    assertEqual(['3', '2', '1'], array_column(sortByNameMatch($docs, 'zira'), 'id'));
});

test('CIF query uses one real-time get and never calls an external provider', function () {
    $http = new QsearchRecordingHttp();
    $http->answers = [['doc' => ['id' => '41522265', 'company' => 'MARA LINES SRL']]];
    $repo = new CompanyRepository($http, 'http://example.test/solr/company');
    $result = searchCompanies(validateInput(['q' => 'RO 41522265']), $repo);
    assertEqual(1, count($http->calls));
    assertTrue(str_contains($http->calls[0]['url'], '/get?wt=json&id=41522265'));
    assertEqual(1, $result['pagination']['total']);
    assertEqual('41522265', $result['docs'][0]['id']);
});

test('name query uses only Solr select and paginates sorted results', function () {
    $http = new QsearchRecordingHttp();
    $http->answers = [[
        'response' => ['numFound' => 2, 'docs' => [
            ['id' => '2', 'company' => 'ZIRA COM SRL'],
            ['id' => '1', 'company' => 'ZIRA'],
        ]],
    ]];
    $repo = new CompanyRepository($http, 'http://example.test/solr/company');
    $result = searchCompanies(validateInput(['q' => 'zira', 'page' => '1', 'rows' => '10']), $repo);
    assertEqual(1, count($http->calls));
    assertTrue(str_contains($http->calls[0]['url'], '/select?'));
    assertEqual(['1', '2'], array_column($result['docs'], 'id'));
    assertEqual(2, $result['pagination']['total']);
    assertEqual(1, $result['pagination']['total_pages']);
});
finish();
