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
try {
    $apiPort = qsearchPort(); $solrPort = qsearchPort();
    file_put_contents($temp . '/api.env', "SOLR_SERVER=127.0.0.1:$solrPort\nPROTOCOL=http\n");
    $env = getenv();
    $env['QSEARCH_MOCK_STORE'] = $temp . '/store.json';
    $env['QSEARCH_MOCK_LOG'] = $temp . '/solr-requests.log';
    $processes[] = qsearchStart([PHP_BINARY, '-S', "127.0.0.1:$solrPort", $root . '/tests/qsearch/solr-router.php'], $temp . '/solr.log', $root, $env);
    $processes[] = qsearchStart([PHP_BINARY, '-S', "127.0.0.1:$apiPort", '-t', $temp], $temp . '/api.log', $root);
    foreach ([$solrPort, $apiPort] as $port) {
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
        echo "Sandbox only: temporary API and Solr mock.\n";
        echo "Press Enter to stop the sandbox.\n";
        fgets(STDIN);
        return;
    }
    test('invalid input rejected', function () use ($base) {
        foreach (['', '?q=a', '?q[]=zira', '?q=%00zira', '?q=zira&page[]=1', '?q=zira&rows=no'] as $query) {
            assertEqual(400, qsearchCall($base . $query)[0]);
        }
        assertEqual(405, qsearchCall($base . '?q=zira', 'POST')[0]);
    });
    test('case-insensitive search returns stored uppercase companies with pagination', function () use ($base, $reset) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=zira');
        assertEqual(200, $status);
        assertTrue(!isset($body['import']));
        assertEqual(2, $body['pagination']['total']);
        assertEqual(2, count($body['docs']));
        assertEqual('KEEP ME', array_values(array_filter($body['docs'], fn($d) => $d['id'] === '88000002'))[0]['brand']);
        [$status, $body] = qsearchCall($base . '?q=zira&page=2&rows=1');
        assertEqual(200, $status);
        assertEqual(1, count($body['docs']));
        assertEqual(2, $body['pagination']['total']);
    });
    test('diacritics-insensitive search matches stored company', function () use ($base, $reset) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=coficab%20ploie' . rawurlencode('ș') . 'ti%20srl');
        assertEqual(200, $status);
        assertEqual(1, $body['pagination']['total']);
        assertEqual('000123', $body['docs'][0]['id']);
        [$status, $body] = qsearchCall($base . '?q=coficab%20ploiesti%20srl');
        assertEqual(200, $status);
        assertEqual(1, $body['pagination']['total']);
        assertEqual('000123', $body['docs'][0]['id']);
    });
    test('multiword name returns the stored company', function () use ($base, $reset) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=pepper%20events');
        assertEqual(200, $status);
        assertEqual(1, $body['pagination']['total']);
        assertEqual('88300001', $body['docs'][0]['id']);
    });
    test('CIF query returns exactly one company and preserves leading zeros', function () use ($base, $reset) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=RO%2041522265');
        assertEqual(200, $status);
        assertEqual(1, $body['pagination']['total']);
        assertEqual('41522265', $body['docs'][0]['id']);
        [$status, $body] = qsearchCall($base . '?q=000123');
        assertEqual(200, $status);
        assertEqual(1, $body['pagination']['total']);
        assertEqual('000123', $body['docs'][0]['id']);
    });
    test('no matches return an empty successful response', function () use ($base, $reset) {
        $reset(); [$status, $body] = qsearchCall($base . '?q=nonexistent');
        assertEqual(200, $status);
        assertEqual([], $body['docs']);
        assertEqual(0, $body['pagination']['total']);
    });
    test('only Solr was contacted (no external import requests)', function () use ($temp) {
        $log = file_get_contents($temp . '/solr-requests.log');
        assertTrue(str_contains($log, '/solr/company/select'));
        assertTrue(str_contains($log, '/solr/company/get'));
        assertTrue(!str_contains($log, 'cuiscan'));
    });
} catch (Throwable $e) {
    test('local test infrastructure', function () use ($e) { throw $e; });
} finally {
    foreach (array_reverse($processes) as $proc) { proc_terminate($proc); proc_close($proc); }
    fwrite(STDERR, "Isolated qsearch logs: $temp\n");
}
finish();
