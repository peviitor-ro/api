<?php
// Dedicated local Solr mock for the Solr-only qsearch endpoint.
header('Content-Type: application/json');
$file = getenv('QSEARCH_MOCK_STORE');
$log = getenv('QSEARCH_MOCK_LOG');
if (is_string($log)) { file_put_contents($log, $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND); }
$seed = [
    '88000002' => ['id' => '88000002', 'company' => 'ZIRA CUSTOM NAME', 'brand' => 'KEEP ME'],
    '88000003' => ['id' => '88000003', 'company' => 'ZIRA COM SRL'],
    '88300001' => ['id' => '88300001', 'company' => 'PEPPER EVENTS SRL'],
    '41522265' => ['id' => '41522265', 'company' => 'MARA LINES TRANSPORT S.R.L.'],
    '000123'   => ['id' => '000123',   'company' => 'COFICAB PLOIEȘTI SRL'],
];
$store = is_file($file) ? json_decode(file_get_contents($file), true) : $seed;
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/reset') {
    file_put_contents($file, json_encode($seed));
    echo '{}'; return;
}
if ($path === '/solr/company/get') {
    echo json_encode(['doc' => $store[$_GET['id']] ?? null]); return;
}
if ($path === '/solr/company/select') {
    $query = $_GET['q'] ?? '';
    if (!preg_match('/^company:\*(.*)\*$/', $query, $match)) {
        http_response_code(400); echo '{}'; return;
    }
    $term = preg_replace('/\\\\(.)/', '$1', $match[1]);
    $fold = fn(string $s) => strtr(mb_strtolower($s, 'UTF-8'), [
        'ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't',
    ]);
    $needle = $fold($term);
    $docs = array_values(array_filter($store, fn($doc) => str_contains($fold((string)($doc['company'] ?? '')), $needle)));
    echo json_encode(['response' => [
        'numFound' => count($docs),
        'docs' => array_slice($docs, (int)($_GET['start'] ?? 0), (int)($_GET['rows'] ?? 10)),
    ]]);
    return;
}
http_response_code(501);
echo '{"error":"Endpoint not modeled"}';
