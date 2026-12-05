<?php
// Standalone isolated HTTP integration test: php tests/integration/TestCompanyAdd.php
require_once __DIR__ . '/../helpers.php';
registerTestFile(__FILE__);
$root = dirname(__DIR__, 2);
$temp = sys_get_temp_dir() . '/peviitor-company-add-' . bin2hex(random_bytes(8));
$files = [
    'v1/firme/company/add/index.php',
    'v1/firme/company/index.php',
    'v1/firme/search/index.php',
    'v1/companies/index.php',
    'util/loadEnv.php',
    'util/http.php',
];
foreach ($files as $path) {
    $target = $temp . '/' . $path;
    if (!is_dir(dirname($target))) {
        mkdir(dirname($target), 0777, true);
    }
    copy($root . '/' . $path, $target);
}
$processes = [];
function companyAddPort(): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    return $port;
}
function companyAddStart(array $command, string $log, string $cwd, ?array $env = null) {
    $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $cwd, $env);
    if (!is_resource($proc)) { throw new RuntimeException('Could not start local test server'); }
    fclose($pipes[0]);
    return $proc;
}
function companyAddCall(string $url, string $method = 'GET', ?string $body = null): array {
    $options = ['method' => $method, 'ignore_errors' => true, 'timeout' => 15];
    if ($body !== null) {
        $options['header'] = "Content-Type: application/json";
        $options['content'] = $body;
    }
    $raw = @file_get_contents($url, false, stream_context_create(['http' => $options]));
    preg_match('#^HTTP/\S+\s+(\d{3})#', $http_response_header[0] ?? '', $match);
    return [(int)($match[1] ?? 0), json_decode($raw ?: '', true), $raw];
}
function companyAddStore(string $file): array {
    return is_file($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];
}
try {
    $apiPort = companyAddPort();
    $solrPort = companyAddPort();
    $storeFile = $temp . '/store.json';
    file_put_contents($temp . '/api.env', "SOLR_SERVER=127.0.0.1:$solrPort\nPROTOCOL=http\n");
    $env = getenv();
    $env['COMPANY_MOCK_STORE'] = $storeFile;
    $processes[] = companyAddStart([PHP_BINARY, '-S', "127.0.0.1:$solrPort", $root . '/tests/company-add/solr-router.php'], $temp . '/solr.log', $root, $env);
    $processes[] = companyAddStart([PHP_BINARY, '-S', "127.0.0.1:$apiPort", '-t', $temp], $temp . '/api.log', $root);
    foreach ([$solrPort, $apiPort] as $port) {
        $ready = false;
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket) { fclose($socket); $ready = true; break; }
            usleep(100000);
        }
        if (!$ready) { throw new RuntimeException("Test server $port failed. Logs: $temp"); }
    }
    $base = "http://127.0.0.1:$apiPort";
    $addUrl = $base . '/v1/firme/company/add/';
    $reset = fn() => companyAddCall("http://127.0.0.1:$solrPort/reset", 'POST');

    test('rejects invalid bodies, missing fields and unsupported methods', function () use ($addUrl) {
        assertEqual(400, companyAddCall($addUrl, 'PUT', '{}')[0]);
        assertEqual(400, companyAddCall($addUrl, 'PUT', '[]')[0]);
        assertEqual(400, companyAddCall($addUrl, 'PUT', '{"id":"11111111"}')[0]);
        assertEqual(400, companyAddCall($addUrl, 'PUT', '{"company":"X SRL"}')[0]);
        assertEqual(400, companyAddCall($addUrl, 'PUT', '{"id":"11111111","shouldScrape":"nope"}')[0]);
        assertEqual(400, companyAddCall($addUrl, 'PUT', '{"id":"11111111","company":"X SRL","shouldScrape":"nope"}')[0]);
        assertEqual(400, companyAddCall($addUrl, 'PUT', '{"id":"abc","shouldScrape":false}')[0]);
        assertEqual(405, companyAddCall($addUrl, 'GET')[0]);
        assertEqual(200, companyAddCall($addUrl, 'OPTIONS')[0]);
    });

    test('partial update changes only shouldScrape and keeps every other field', function () use ($addUrl, $storeFile, $reset) {
        $reset();
        [$status, $body] = companyAddCall($addUrl, 'PUT', '{"id":"11111111","shouldScrape":false}');
        assertEqual(200, $status);
        assertEqual(false, $body['shouldScrape']);
        $doc = companyAddStore($storeFile)['11111111'];
        assertEqual(false, $doc['shouldScrape']);
        assertEqual('ALPHA SRL', $doc['company']);
        assertEqual('KEEP ME', $doc['brand']);
        assertEqual(['https://alpha.test'], $doc['website']);
        assertEqual(2, $doc['_version_']);
    });

    test('partial update for a missing company returns 404 and writes nothing', function () use ($addUrl, $storeFile, $reset) {
        $reset();
        $before = companyAddStore($storeFile);
        assertEqual(404, companyAddCall($addUrl, 'PUT', '{"id":"99999999","shouldScrape":false}')[0]);
        assertEqual($before, companyAddStore($storeFile));
    });

    test('partial update can re-enable scraping', function () use ($addUrl, $storeFile, $reset) {
        $reset();
        assertEqual(200, companyAddCall($addUrl, 'PUT', '{"id":"22222222","shouldScrape":true}')[0]);
        assertEqual(true, companyAddStore($storeFile)['22222222']['shouldScrape']);
    });

    test('full upsert accepts and persists shouldScrape for a new company', function () use ($addUrl, $storeFile, $reset) {
        $reset();
        [$status, $body] = companyAddCall($addUrl, 'PUT', '{"id":"55555555","company":"EPSILON SRL","shouldScrape":false}');
        assertEqual(200, $status);
        assertEqual(false, $body['shouldScrape']);
        $doc = companyAddStore($storeFile)['55555555'];
        assertEqual(false, $doc['shouldScrape']);
        assertEqual('EPSILON SRL', $doc['company']);
    });

    test('full upsert without the flag preserves an existing opt-out', function () use ($addUrl, $storeFile, $reset) {
        $reset();
        assertEqual(200, companyAddCall($addUrl, 'PUT', '{"id":"22222222","shouldScrape":false}')[0]);
        assertEqual(200, companyAddCall($addUrl, 'PUT', '{"id":"22222222","company":"BETA RENAMED"}')[0]);
        $doc = companyAddStore($storeFile)['22222222'];
        assertEqual('BETA RENAMED', $doc['company']);
        assertEqual(false, $doc['shouldScrape']);
    });

    test('optimistic-concurrency conflict is retried once', function () use ($addUrl, $storeFile, $reset) {
        $reset();
        [$status, $body] = companyAddCall($addUrl, 'PUT', '{"id":"66666666","shouldScrape":false}');
        assertEqual(200, $status);
        assertEqual(false, $body['shouldScrape']);
        assertEqual(false, companyAddStore($storeFile)['66666666']['shouldScrape']);
        assertEqual(2, companyAddStore($storeFile)['66666666']['_version_']);
    });

    test('company detail and search expose shouldScrape with true as default', function () use ($base, $reset) {
        $reset();
        [$status, $docs] = companyAddCall($base . '/v1/firme/search/?id=22222222');
        assertEqual(200, $status);
        assertEqual(false, $docs[0]['shouldScrape']);

        [$status, $docs] = companyAddCall($base . '/v1/firme/search/?id=33333333');
        assertEqual(200, $status);
        assertEqual(true, $docs[0]['shouldScrape']);

        // A string value stored by an older/looser writer is normalized too.
        [$status, $docs] = companyAddCall($base . '/v1/firme/search/?id=44444444');
        assertEqual(200, $status);
        assertEqual(false, $docs[0]['shouldScrape']);

        [$status, $body] = companyAddCall($base . '/v1/firme/company/?cif=22222222');
        assertEqual(200, $status);
        assertEqual(false, $body['data'][0]['shouldScrape']);
    });

    test('companies list exposes shouldScrape for every company', function () use ($base, $reset) {
        $reset();
        [$status, $body] = companyAddCall($base . '/v1/companies/?page=1&rows=20');
        assertEqual(200, $status);
        assertEqual(5, $body['total']);
        $byId = [];
        foreach ($body['companies'] as $company) {
            $byId[$company['id']] = $company;
        }
        assertEqual(false, $byId['22222222']['shouldScrape']);
        assertEqual(true, $byId['33333333']['shouldScrape']);
        assertEqual(false, $byId['44444444']['shouldScrape']);
        assertEqual(true, $byId['11111111']['shouldScrape']);
    });
} catch (Throwable $e) {
    test('local test infrastructure', function () use ($e) { throw $e; });
} finally {
    foreach (array_reverse($processes) as $proc) { proc_terminate($proc); proc_close($proc); }
    fwrite(STDERR, "Isolated company/add logs: $temp\n");
}
finish();
