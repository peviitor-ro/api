<?php
// Standalone isolated HTTP integration test: php tests/integration/TestCompanyQsearch.php
require_once __DIR__ . '/../helpers.php';
registerTestFile(__FILE__);
$root = dirname(__DIR__, 2);
$temp = sys_get_temp_dir() . '/peviitor-qsearch-' . bin2hex(random_bytes(8));
mkdir($temp . '/v1/firme/qsearch/lib', 0777, true);
mkdir($temp . '/util');
foreach (['v1/firme/qsearch/index.php', 'v1/firme/qsearch/lib/search.php', 'v1/swagger.json', 'util/loadEnv.php'] as $path) {
    copy($root . '/' . $path, $temp . '/' . $path);
}
$processes = [];
function qsearchPort(): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket); return $port;
}
function qsearchCall(string $url, string $method = 'GET'): array {
    $body = @file_get_contents($url, false, stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 15]]));
    preg_match('/\s(\d{3})\s/', $http_response_header[0] ?? '', $match);
    return [(int)($match[1] ?? 0), json_decode($body ?: '', true)];
}
function qsearchStart(array $command, string $log, string $cwd, ?array $env = null) {
    $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $cwd, $env);
    if (!is_resource($proc)) { throw new RuntimeException('Could not start local test server'); }
    fclose($pipes[0]); return $proc;
}
function qsearchDoc(array $body, string $id): ?array {
    foreach ($body['docs'] ?? [] as $doc) { if (($doc['id'] ?? null) === $id) { return $doc; } }
    return null;
}
try {
    $apiPort = qsearchPort(); $cuiscanPort = qsearchPort(); $cuifirmaPort = qsearchPort(); $solrPort = qsearchPort();
    file_put_contents($temp . '/api.env',
        "SOLR_SERVER=127.0.0.1:$solrPort\nPROTOCOL=http\n" .
        "CUISCAN_API_URL=http://127.0.0.1:$cuiscanPort/api.php\n" .
        "CUIFIRMA_API_URL=http://127.0.0.1:$cuifirmaPort/api/search\n");
    $env = getenv();
    $env['QSEARCH_MOCK_STORE'] = $temp . '/store.json';
    $env['QSEARCH_MOCK_LOG'] = $temp . '/provider-requests.ndjson';
    $processes[] = qsearchStart([PHP_BINARY, '-S', "127.0.0.1:$cuiscanPort", $root . '/tests/qsearch/cuiscan-router.php'], $temp . '/cuiscan.log', $root, $env);
    $processes[] = qsearchStart([PHP_BINARY, '-S', "127.0.0.1:$cuifirmaPort", $root . '/tests/qsearch/cuifirma-router.php'], $temp . '/cuifirma.log', $root, $env);
    $processes[] = qsearchStart([PHP_BINARY, '-S', "127.0.0.1:$solrPort", $root . '/tests/qsearch/solr-router.php'], $temp . '/solr.log', $root, $env);
    $processes[] = qsearchStart([PHP_BINARY, '-S', "127.0.0.1:$apiPort", '-t', $temp], $temp . '/api.log', $root);
    foreach ([$cuiscanPort, $cuifirmaPort, $solrPort, $apiPort] as $port) {
        $ready = false;
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket) { fclose($socket); $ready = true; break; }
            usleep(100000);
        }
        if (!$ready) { throw new RuntimeException("Test server $port failed. Logs: $temp"); }
    }
    $base = "http://127.0.0.1:$apiPort/v1/firme/qsearch/";
    $reset = fn() => qsearchCall("http://127.0.0.1:$solrPort/reset", 'POST');
    if (in_array('--serve', $argv, true)) {
        $reset();
        echo "Postman baseUrl: http://127.0.0.1:$apiPort\n";
        echo "Swagger specification: http://127.0.0.1:$apiPort/v1/swagger.json\n";
        echo "Sandbox only: temporary API and database; provider responses are mocked.\n";
        echo "Press Enter to stop the sandbox.\n";
        fgets(STDIN);
        return;
    }
    test('invalid input rejected before external calls', function () use ($base) {
        foreach (['', '?q=a', '?q[]=zira', '?q=%00zira', '?q=zira&page[]=1', '?q=zira&rows=no'] as $query) {
            assertEqual(400, qsearchCall($base . $query)[0]);
        }
        assertEqual(405, qsearchCall($base . '?q=zira', 'POST')[0]);
    });
    test('searches Solr first, imports from both providers and returns the full list', function () use ($base, $reset, $solrPort) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=zira');
        assertEqual(200, $status, json_encode($body));
        assertEqual(3, count($body['docs']));
        assertEqual(3, $body['pagination']['total']);
        assertEqual(3, $body['pagination']['rows']);
        assertEqual(2, $body['import']['imported']);
        assertEqual(1, $body['import']['existing']);
        assertEqual(2, $body['import']['sources']['cuiscan.ro']['matched']);
        assertEqual(1, $body['import']['sources']['cuiscan.ro']['imported']);
        assertEqual(1, $body['import']['sources']['cuiscan.ro']['existing']);
        assertEqual(2, $body['import']['sources']['cuifirma.ro']['matched']);
        assertEqual(1, $body['import']['sources']['cuifirma.ro']['imported']);
        // An existing, curated company must win over the provider's stale/inactive view.
        $existing = qsearchDoc($body, '88000002');
        assertEqual('KEEP ME', $existing['brand']);
        assertEqual('ZIRA CUSTOM NAME', $existing['company']);
        assertEqual('activ', $existing['status']);
        assertEqual(['https://example.test'], $existing['website']);
        assertTrue(!isset($existing['_version_']));
        // ...and a provider import must not have touched the stored document.
        $stored = qsearchCall("http://127.0.0.1:$solrPort/solr/company/get?id=88000002")[1]['doc'];
        assertEqual('ZIRA CUSTOM NAME', $stored['company']);
        assertEqual('activ', $stored['status']);
        assertEqual(['https://example.test'], $stored['website']);
        assertEqual('KEEP ME', $stored['brand']);
        assertEqual('ZIRA NEW FROM CUIFIRMA', qsearchDoc($body, '88000006')['company']);
        [$status, $body] = qsearchCall($base . '?q=ZIRA');
        assertEqual(200, $status);
        assertEqual(0, $body['import']['imported']);
        assertEqual(3, $body['import']['existing']);
        assertEqual(3, count($body['docs']));
    });
    test('lowercase and uppercase queries return the same companies', function () use ($base, $reset) {
        $reset();
        [, $lower] = qsearchCall($base . '?q=zira');
        $reset();
        [, $upper] = qsearchCall($base . '?q=ZIRA');
        assertEqual(array_column($upper['docs'], 'id'), array_column($lower['docs'], 'id'));
    });
    test('CIF lookup returns exactly one company and imports it when missing', function () use ($base, $reset) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=41522265');
        assertEqual(200, $status, json_encode($body));
        assertEqual('cif', $body['query']['type']);
        assertEqual(1, count($body['docs']));
        assertEqual('41522265', $body['docs'][0]['id']);
        assertEqual(1, $body['import']['imported']);
        [$status, $body] = qsearchCall($base . '?q=RO%2041522265');
        assertEqual(200, $status);
        assertEqual(1, count($body['docs']));
        assertEqual(0, $body['import']['imported']);
        assertEqual(1, $body['import']['existing']);
    });
    test('multiword name is found in Solr after the first import', function () use ($base, $reset) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=mara%20lines');
        assertEqual(200, $status, json_encode($body));
        assertEqual(1, count($body['docs']));
        assertEqual('41522265', $body['docs'][0]['id']);
        assertEqual(1, $body['import']['imported']);
        [$status, $body] = qsearchCall($base . '?q=MARA%20LINES');
        assertEqual(200, $status, json_encode($body));
        assertEqual(1, count($body['docs']));
        assertEqual('41522265', $body['docs'][0]['id']);
        assertEqual(0, $body['import']['imported']);
        assertEqual(1, $body['import']['existing']);
    });
    test('no matches return an empty successful response', function () use ($base, $reset) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=empty');
        assertEqual(200, $status); assertEqual([], $body['docs']); assertEqual(0, $body['import']['imported']);
    });
    test('unrelated provider matches are not imported', function () use ($base, $reset) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=nomatch');
        assertEqual(200, $status); assertEqual(0, $body['import']['matched']);
        assertEqual(0, $body['import']['imported']); assertEqual([], $body['docs']);
    });
    test('concurrent create conflict preserves the stored company', function () use ($base, $reset, $solrPort) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=race');
        assertEqual(200, $status);
        assertEqual(0, $body['import']['imported']);
        assertEqual(1, $body['import']['existing']);
        $doc = qsearchCall("http://127.0.0.1:$solrPort/solr/company/get?id=88000003")[1]['doc'];
        assertEqual('PRESERVED', $doc['brand']);
        assertEqual('RACE WINNER', qsearchDoc($body, '88000003')['company']);
    });
    test('provider errors are reported without discarding Solr results or writing', function () use ($base, $reset, $temp) {
        foreach (['failure', 'ratelimit', 'invalid', 'objectempty', 'malformed', 'badrow'] as $q) {
            $reset(); $before = file_get_contents($temp . '/store.json');
            [$status, $body] = qsearchCall($base . '?q=' . $q);
            assertEqual(200, $status, $q . ': ' . json_encode($body));
            assertTrue(isset($body['warnings']), $q . ' should warn');
            assertEqual('error', $body['import']['sources']['cuiscan.ro']['status'] ?? null, $q);
            assertEqual($before, file_get_contents($temp . '/store.json'));
        }
    });
    test('provider timeout is bounded and keeps the response', function () use ($base, $reset, $temp) {
        $reset(); $before = file_get_contents($temp . '/store.json'); $start = microtime(true);
        [$status, $body] = qsearchCall($base . '?q=timeout');
        assertEqual(200, $status); assertTrue(isset($body['warnings']));
        assertTrue(microtime(true) - $start < 12); assertEqual($before, file_get_contents($temp . '/store.json'));
    });
    test('source cap is explicit and every match is returned', function () use ($base, $reset) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=limit&rows=2');
        assertEqual(200, $status, json_encode($body));
        assertEqual(30, $body['import']['imported']);
        assertEqual(30, count($body['docs']));
        assertEqual(30, $body['pagination']['total']);
        assertTrue($body['import']['sources']['cuiscan.ro']['possibly_truncated']);
        assertTrue(isset($body['warnings']));
    });
    test('software response above documented limit imports all 50 and retries safely', function () use ($base, $reset) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=software&rows=10');
        assertEqual(200, $status, json_encode($body));
        assertEqual(50, $body['import']['sources']['cuiscan.ro']['received']);
        assertEqual(50, $body['import']['imported']);
        assertEqual(50, count($body['docs']));
        assertTrue($body['import']['sources']['cuiscan.ro']['possibly_truncated']);
        [$status, $body] = qsearchCall($base . '?q=software');
        assertEqual(200, $status); assertEqual(0, $body['import']['imported']);
        assertEqual(50, $body['import']['existing']);
    });
    test('storage failure reports completed imports and retry remains safe', function () use ($base, $reset) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=partial');
        assertEqual(503, $status); assertEqual(1, $body['import']['imported']);
        [$status, $body] = qsearchCall($base . '?q=partial');
        assertEqual(503, $status); assertEqual(0, $body['import']['imported']);
        assertEqual(1, $body['import']['existing']);
    });
    test('request log confirms real HTTP requests reached both provider mocks', function () use ($temp) {
        $log = file_get_contents($temp . '/provider-requests.ndjson');
        assertTrue(str_contains($log, '"provider":"cuiscan"'));
        assertTrue(str_contains($log, '"provider":"cuifirma"'));
    });
} catch (Throwable $e) {
    test('local test infrastructure', function () use ($e) { throw $e; });
} finally {
    foreach (array_reverse($processes) as $proc) { proc_terminate($proc); proc_close($proc); }
    // Logs and fixtures are retained for failure diagnosis; never touches project api.env.
    fwrite(STDERR, "Isolated qsearch logs: $temp\n");
}
finish();
