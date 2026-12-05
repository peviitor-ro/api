<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../../../util/loadEnv.php';
require_once __DIR__ . '/../../../util/http.php';
loadEnv(__DIR__ . '/../../../api.env');

$SOLR_SERVER = trim(getenv('SOLR_SERVER') ?: '');
$PROTOCOL = trim(getenv('PROTOCOL') ?: '');
$SOLR_USER = trim(getenv('SOLR_USER') ?: '');
$SOLR_PASS = trim(getenv('SOLR_PASS') ?: '');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(["error" => "Only GET method allowed"]);
    exit;
}

try {
    if (!$SOLR_SERVER) {
        throw new Exception("SOLR_SERVER not set");
    }

    $cif = isset($_GET['cif']) ? trim($_GET['cif']) : null;
    $name = isset($_GET['name']) ? trim($_GET['name']) : null;
    $rows = isset($_GET['rows']) ? min((int)$_GET['rows'], 50) : 10;
    $start = isset($_GET['start']) ? max((int)$_GET['start'], 0) : 0;

    if (!$cif && !$name) {
        http_response_code(400);
        echo json_encode(["error" => "Missing query parameter: cif or name"]);
        exit;
    }

    $core = 'company';
    $fl = 'id,company,brand,group,status,location,website,career,lastScraped,scraperFile,shouldScrape';

    if ($cif) {
        $cif = preg_replace('/[^0-9]/', '', $cif);
        $q = "id:" . urlencode($cif);
        $defType = 'edismax';
    } else {
        $escaped = SolrEscape($name);
        $q = "$escaped";
        $defType = 'edismax';
    }

    $params = http_build_query([
        'q'       => $q,
        'defType' => $defType,
        'fl'      => $fl,
        'rows'    => $rows,
        'start'   => $start,
        'wt'      => 'json'
    ]);

    $url = "$PROTOCOL://$SOLR_SERVER/solr/$core/select?$params";

    $response = fetchJson($url, $SOLR_USER, $SOLR_PASS);

    $docs = $response['response']['docs'] ?? [];
    $total = $response['response']['numFound'] ?? 0;
    $docs = array_map(function ($doc) {
        // Absent means the default (scraping allowed).
        $doc['shouldScrape'] = normalizeShouldScrape($doc['shouldScrape'] ?? true);
        return $doc;
    }, $docs);

    echo json_encode([
        "success" => true,
        "total"   => $total,
        "count"   => count($docs),
        "data"    => $docs
    ]);

} catch (Exception $e) {
    error_log("COMPANY SEARCH FAILED: " . $e->getMessage());
    http_response_code(503);
    echo json_encode([
        'error'   => 'Company search unavailable',
        'details' => $e->getMessage()
    ]);
}

function SolrEscape(string $query): string {
    $chars = ['+', '-', '&&', '||', '!', '(', ')', '{', '}', '[', ']', '^', '"', '~', '*', '?', ':', '\\', '/'];
    foreach ($chars as $char) {
        $query = str_replace($char, '\\' . $char, $query);
    }
    return $query;
}

function normalizeShouldScrape($value): bool {
    if (is_array($value)) {
        return empty($value) ? true : normalizeShouldScrape(reset($value));
    }
    if (is_bool($value)) return $value;
    if (is_int($value) || is_float($value)) return $value != 0;
    if (is_string($value)) {
        return !in_array(strtolower(trim($value)), ['', '0', 'false', 'no', 'off'], true);
    }
    return true;
}
