<?php
// Isolated Solr mock for the company/add tests. Never reads api.env and never
// connects to a real Solr server.
header('Content-Type: application/json');
$file = getenv('COMPANY_MOCK_STORE');
$conflictMarker = $file . '.conflict';
$store = is_file($file) ? json_decode(file_get_contents($file), true) : [];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/reset') {
    $store = [
        '11111111' => ['id' => '11111111', 'company' => 'ALPHA SRL', 'brand' => 'KEEP ME', 'website' => ['https://alpha.test'], '_version_' => 1],
        '22222222' => ['id' => '22222222', 'company' => 'BETA SRL', 'shouldScrape' => false, '_version_' => 1],
        '33333333' => ['id' => '33333333', 'company' => 'GAMMA SRL', '_version_' => 1],
        // Stored as a string on purpose: readers must normalize it to a boolean.
        '44444444' => ['id' => '44444444', 'company' => 'DELTA SRL', 'shouldScrape' => 'false', '_version_' => 1],
        '66666666' => ['id' => '66666666', 'company' => 'CONFLICT SRL', '_version_' => 1],
    ];
    file_put_contents($file, json_encode($store));
    @unlink($conflictMarker);
    echo '{}';
    return true;
}

if ($path === '/solr/company/get') {
    echo json_encode(['doc' => $store[$_GET['id'] ?? ''] ?? null]);
    return true;
}

if ($path === '/solr/company/update' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $docs = json_decode(file_get_contents('php://input'), true) ?: [];
    foreach ($docs as $doc) {
        $id = (string)$doc['id'];

        // Force one optimistic-concurrency conflict so the endpoint's retry path
        // is exercised. The write is not stored and gets retried by the client.
        if ($id === '66666666' && !is_file($conflictMarker)) {
            file_put_contents($conflictMarker, '1');
            http_response_code(409);
            echo json_encode(['error' => ['msg' => 'version conflict', 'code' => 409]]);
            return true;
        }

        $existing = $store[$id] ?? null;
        if ($existing !== null && isset($doc['_version_']) && (int)$doc['_version_'] !== (int)$existing['_version_']) {
            http_response_code(409);
            echo json_encode(['error' => ['msg' => 'version conflict', 'code' => 409]]);
            return true;
        }

        $doc['_version_'] = $existing === null ? 1 : ((int)$existing['_version_'] + 1);
        $store[$id] = $doc;
    }
    file_put_contents($file, json_encode($store));
    echo json_encode(['responseHeader' => ['status' => 0]]);
    return true;
}

if ($path === '/solr/company/select') {
    $q = $_GET['q'] ?? '';
    if ($q === '*:*') {
        $docs = array_values($store);
    } elseif (preg_match('/^id:("?)([^"]+)\1$/', $q, $match)) {
        $id = $match[2];
        $docs = isset($store[$id]) ? [$store[$id]] : [];
    } else {
        http_response_code(400);
        echo json_encode(['error' => ['msg' => 'query not modeled', 'code' => 400]]);
        return true;
    }
    $start = (int)($_GET['start'] ?? 0);
    $rows = (int)($_GET['rows'] ?? 10);
    echo json_encode([
        'response' => [
            'numFound' => count($docs),
            'start' => $start,
            'docs' => array_slice($docs, $start, $rows),
        ],
    ]);
    return true;
}

http_response_code(501);
echo json_encode(['error' => 'Endpoint not modeled']);
return true;
