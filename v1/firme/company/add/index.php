<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: PUT, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

require_once __DIR__ . '/../../../../util/loadEnv.php';
loadEnv(__DIR__ . '/../../../../api.env');

$SOLR_SERVER = trim(getenv('SOLR_SERVER') ?: '');
$PROTOCOL = trim(getenv('PROTOCOL') ?: '');
$SOLR_USER = trim(getenv('SOLR_USER') ?: '');
$SOLR_PASS = trim(getenv('SOLR_PASS') ?: '');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'PUT') {
    http_response_code(405);
    echo json_encode(["error" => "Only PUT method allowed"]);
    exit;
}

function getJson(string $url, ?string $user = null, ?string $pass = null): array {
    $headers = [];
    if ($user && $pass) {
        $headers[] = "Authorization: Basic " . base64_encode("$user:$pass");
    }
    $headers[] = "Accept: application/json";
    $context = stream_context_create([
        'http' => [
            'method'  => 'GET',
            'header'  => implode("\r\n", $headers),
            'timeout' => 10
        ]
    ]);
    $data = @file_get_contents($url, false, $context);
    if ($data === false) {
        $err = error_get_last()['message'] ?? 'Unknown error';
        throw new Exception("FETCH FAILED: $url | $err");
    }
    $json = json_decode($data, true);
    if (!is_array($json)) {
        throw new Exception("Invalid JSON response");
    }
    return $json;
}

function postJson(string $url, string $payload, ?string $user = null, ?string $pass = null): array {
    $headers = [];
    if ($user && $pass) {
        $headers[] = "Authorization: Basic " . base64_encode("$user:$pass");
    }
    $headers[] = "Content-Type: application/json";
    $context = stream_context_create([
        'http' => [
            'method'  => 'POST',
            'header'  => implode("\r\n", $headers),
            'content' => $payload,
            'timeout' => 10
        ]
    ]);
    $data = @file_get_contents($url, false, $context);
    if ($data === false) {
        $err = error_get_last()['message'] ?? 'Unknown error';
        throw new Exception("FETCH FAILED: $url | $err");
    }
    $json = json_decode($data, true);
    if (!is_array($json)) {
        throw new Exception("Invalid JSON response");
    }
    return $json;
}

function normalizeToArray($value): array {
    if (is_array($value)) return $value;
    if (is_string($value) && trim($value) !== '') return [trim($value)];
    return [];
}

function isValidCif(string $cif): bool {
    return preg_match('/^\d{2,13}$/', $cif) === 1;
}

function isValidUrl(string $url): bool {
    return filter_var($url, FILTER_VALIDATE_URL) !== false;
}

$ALLOWED_STATUSES = ['activ', 'suspendat', 'inactiv', 'radiat'];

$ALLOWED_YES_NO = ['yes', 'no'];

try {
    if (!$SOLR_SERVER) {
        throw new Exception("SOLR_SERVER not set");
    }

    $raw_data = file_get_contents("php://input");
    $data = json_decode($raw_data);

    if (!$data) {
        http_response_code(400);
        echo json_encode(["error" => "Invalid or empty JSON body"]);
        exit;
    }

    $id = isset($data->id) ? trim((string)$data->id) : '';
    $company = isset($data->company) ? htmlspecialchars(trim((string)$data->company), ENT_QUOTES, 'UTF-8') : '';
    $brand = isset($data->brand) ? htmlspecialchars(trim((string)$data->brand), ENT_QUOTES, 'UTF-8') : null;
    $group = isset($data->group) ? htmlspecialchars(trim((string)$data->group), ENT_QUOTES, 'UTF-8') : null;
    $status = isset($data->status) ? trim((string)$data->status) : null;
    $location = $data->location ?? null;
    $website = $data->website ?? null;
    $career = $data->career ?? null;
    $lastScraped = isset($data->lastScraped) ? trim((string)$data->lastScraped) : null;
    $scraperFile = isset($data->scraperFile) ? trim((string)$data->scraperFile) : null;
    $blocked = isset($data->blocked) ? trim((string)$data->blocked) : null;
    $noscraper = isset($data->noscraper) ? trim((string)$data->noscraper) : null;

    if ($id === '' || $company === '') {
        http_response_code(400);
        echo json_encode([
            "error" => "Missing required fields: id, company",
            "code" => 400
        ]);
        exit;
    }

    if (!isValidCif($id)) {
        http_response_code(400);
        echo json_encode([
            "error" => "Field 'id' must be a valid CIF/CUI string (2-13 digits, e.g. '24415960')",
            "code" => 400
        ]);
        exit;
    }

    if ($status !== null && !in_array($status, $ALLOWED_STATUSES, true)) {
        http_response_code(400);
        echo json_encode([
            "error" => "Field 'status' must be one of: " . implode(', ', $ALLOWED_STATUSES),
            "code" => 400
        ]);
        exit;
    }

    if ($blocked !== null && !in_array($blocked, $ALLOWED_YES_NO, true)) {
        http_response_code(400);
        echo json_encode([
            "error" => "Field 'blocked' must be one of: " . implode(', ', $ALLOWED_YES_NO),
            "code" => 400
        ]);
        exit;
    }

    if ($noscraper !== null && !in_array($noscraper, $ALLOWED_YES_NO, true)) {
        http_response_code(400);
        echo json_encode([
            "error" => "Field 'noscraper' must be one of: " . implode(', ', $ALLOWED_YES_NO),
            "code" => 400
        ]);
        exit;
    }

    $locationArr = normalizeToArray($location);
    $websiteArr = normalizeToArray($website);
    $careerArr = normalizeToArray($career);

    foreach ($websiteArr as $url) {
        if (!isValidUrl($url)) {
            http_response_code(400);
            echo json_encode(["error" => "Invalid website URL: $url"]);
            exit;
        }
    }
    foreach ($careerArr as $url) {
        if (!isValidUrl($url)) {
            http_response_code(400);
            echo json_encode(["error" => "Invalid career URL: $url"]);
            exit;
        }
    }

    $core = 'company';
    $base = "$PROTOCOL://$SOLR_SERVER/solr/$core";

    // Preserve existing fields on partial updates (avoid full-doc overwrite).
    $exists = false;
    try {
        $existing = getJson($base . "/get?wt=json&id=" . rawurlencode($id), $SOLR_USER, $SOLR_PASS);
        $exists = isset($existing['doc']) && is_array($existing['doc']);
    } catch (Exception $e) {
        // If existence check fails, fall back to previous upsert behavior.
        $exists = false;
    }

    $item = new stdClass();
    $item->id = $id;

    if ($exists) {
        $item->company = ['set' => $company];
        if ($brand !== null && $brand !== '') $item->brand = ['set' => $brand];
        if ($group !== null && $group !== '') $item->group = ['set' => $group];
        if ($status !== null) $item->status = ['set' => $status];
        if (!empty($locationArr)) $item->location = ['set' => $locationArr];
        if (!empty($websiteArr)) $item->website = ['set' => $websiteArr];
        if (!empty($careerArr)) $item->career = ['set' => $careerArr];
        if ($lastScraped !== null && $lastScraped !== '') $item->lastScraped = ['set' => $lastScraped];
        if ($scraperFile !== null && $scraperFile !== '') $item->scraperFile = ['set' => $scraperFile];
        if ($blocked !== null) $item->blocked = ['set' => $blocked];
        if ($noscraper !== null) $item->noscraper = ['set' => $noscraper];
        $url = $base . "/update?commitWithin=1000&wt=json";
    } else {
        $item->company = $company;
        if ($brand !== null && $brand !== '') $item->brand = $brand;
        if ($group !== null && $group !== '') $item->group = $group;
        if ($status !== null) $item->status = $status;
        if (!empty($locationArr)) $item->location = $locationArr;
        if (!empty($websiteArr)) $item->website = $websiteArr;
        if (!empty($careerArr)) $item->career = $careerArr;
        if ($lastScraped !== null && $lastScraped !== '') $item->lastScraped = $lastScraped;
        if ($scraperFile !== null && $scraperFile !== '') $item->scraperFile = $scraperFile;
        if ($blocked !== null) $item->blocked = $blocked;
        if ($noscraper !== null) $item->noscraper = $noscraper;
        $url = $base . "/update?commitWithin=1000&overwrite=true&wt=json";
    }
    $payload = json_encode([$item]);

    error_log("COMPANY ADD: CIF=$id company=" . preg_replace('/[\r\n]/', '', $company));

    $response = postJson($url, $payload, $SOLR_USER, $SOLR_PASS);

    echo json_encode([
        "success" => true,
        "id" => $id,
        "message" => "Company '$company' ($id) upserted to company core"
    ]);

} catch (Exception $e) {
    error_log("COMPANY ADD FAILED: " . $e->getMessage());
    http_response_code(503);
    echo json_encode([
        'error' => 'Company core unavailable',
        'details' => $e->getMessage()
    ]);
}
