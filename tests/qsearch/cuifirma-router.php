<?php
// Local HTTP fixtures for the cuifirma.ro public search endpoint.
// Synthetic company data only; never connects to cuifirma.ro or Solr.
header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$query = $_GET['q'] ?? '';
$log = getenv('QSEARCH_MOCK_LOG');
if ($log) {
    file_put_contents($log, json_encode([
        'event' => 'request', 'provider' => 'cuifirma',
        'method' => $_SERVER['REQUEST_METHOD'], 'path' => $path, 'q' => $query,
    ]) . PHP_EOL, FILE_APPEND | LOCK_EX);
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET' || $path !== '/api/search') {
    http_response_code(501);
    echo json_encode(['error' => 'Endpoint not modeled']);
    return;
}
$row = fn($cui, string $name = 'ZIRA TEST SRL') => [
    'cui' => (string)$cui, 'name' => $name, 'locality' => 'Cluj-Napoca', 'county' => 'Cluj',
];
$results = function (array $rows): void {
    echo json_encode(['results' => $rows]);
};
switch ($query) {
    case 'failure':
        http_response_code(500);
        header('Content-Type: text/html');
        echo '<html>Unavailable</html>';
        return;
    case 'ratelimit':
        http_response_code(429);
        echo json_encode(['error' => 'Too many requests']);
        return;
    case 'timeout':
        usleep(9500000);
        $results([]);
        return;
    case 'invalid':
        echo json_encode(['unexpected' => []]);
        return;
    case 'malformed':
        echo '{broken';
        return;
    case 'badrow':
        $results([$row(88000001), ['cui' => 'x', 'name' => 'BAD']]);
        return;
    case 'empty':
        $results([]);
        return;
    case 'zira':
    case 'ZIRA':
        $results([$row(88000001), $row(88000006, 'ZIRA NEW FROM CUIFIRMA')]);
        return;
    case 'mara lines':
    case 'MARA LINES':
    case '41522265':
        $results([$row(41522265, 'MARA LINES TRANSPORT S.R.L.')]);
        return;
    default:
        $results([]);
        return;
}
