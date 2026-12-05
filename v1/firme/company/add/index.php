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

function solrRequest(string $method, string $url, ?string $payload = null, ?string $user = null, ?string $pass = null): array {
    $headers = [];
    if ($payload !== null) {
        $headers[] = "Content-Type: application/json";
    }
    if ($user && $pass) {
        $headers[] = "Authorization: Basic " . base64_encode("$user:$pass");
    }
    $options = [
        'method'        => $method,
        'header'        => implode("\r\n", $headers),
        'timeout'       => 10,
        'ignore_errors' => true
    ];
    if ($payload !== null) {
        $options['content'] = $payload;
    }
    $context = stream_context_create(['http' => $options]);
    $data = @file_get_contents($url, false, $context);
    if ($data === false) {
        $err = error_get_last()['message'] ?? 'Unknown error';
        throw new Exception("FETCH FAILED: $url | $err");
    }
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match)) {
            $status = (int)$match[1];
        }
    }
    $json = json_decode($data, true);
    return [$status, is_array($json) ? $json : []];
}

function fetchCompanyDoc(string $url, ?string $user = null, ?string $pass = null): ?array {
    [$status, $json] = solrRequest('GET', $url, null, $user, $pass);
    if ($status < 200 || $status >= 300) {
        throw new Exception("Solr GET failed with HTTP $status");
    }
    $doc = $json['doc'] ?? null;
    return is_array($doc) ? $doc : null;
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

function parseShouldScrape($value): ?bool {
    if (is_bool($value)) return $value;
    if ($value === 0 || $value === 1) return (bool)$value;
    return null;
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

try {
    if (!$SOLR_SERVER) {
        throw new Exception("SOLR_SERVER not set");
    }

    $raw_data = file_get_contents("php://input");
    $data = json_decode($raw_data);

    if (!$data || !is_object($data)) {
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

    $hasShouldScrape = property_exists($data, 'shouldScrape');
    $shouldScrape = null;
    if ($hasShouldScrape) {
        $shouldScrape = parseShouldScrape($data->shouldScrape);
        if ($shouldScrape === null) {
            http_response_code(400);
            echo json_encode([
                "error" => "Field 'shouldScrape' must be a boolean (true/false)",
                "code" => 400
            ]);
            exit;
        }
    }

    if ($id === '') {
        http_response_code(400);
        echo json_encode([
            "error" => "Missing required field: id",
            "code" => 400
        ]);
        exit;
    }

    if ($company === '' && !$hasShouldScrape) {
        http_response_code(400);
        echo json_encode([
            "error" => "Missing required field: company",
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

    // A request with only id + shouldScrape updates that single field and keeps
    // everything else untouched. The company must already exist.
    $partial = ($company === '' && $hasShouldScrape);

    if ($status !== null && !in_array($status, $ALLOWED_STATUSES, true)) {
        http_response_code(400);
        echo json_encode([
            "error" => "Field 'status' must be one of: " . implode(', ', $ALLOWED_STATUSES),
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
    $getUrl = "$PROTOCOL://$SOLR_SERVER/solr/$core/get?wt=json&id=" . rawurlencode($id);
    $updateUrl = "$PROTOCOL://$SOLR_SERVER/solr/$core/update?commitWithin=1000&overwrite=true&wt=json";

    if ($partial) {
        $written = false;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $doc = fetchCompanyDoc($getUrl, $SOLR_USER, $SOLR_PASS);
            if ($doc === null) {
                http_response_code(404);
                echo json_encode([
                    "error" => "Company not found",
                    "code" => 404
                ]);
                exit;
            }

            // Read-modify-write: keep every stored field, only change the flag.
            unset($doc['_root_']);
            $doc['shouldScrape'] = $shouldScrape;

            [$updateStatus] = solrRequest('POST', $updateUrl, json_encode([$doc]), $SOLR_USER, $SOLR_PASS);
            if ($updateStatus >= 200 && $updateStatus < 300) {
                $written = true;
                break;
            }
            if ($updateStatus === 409 && $attempt === 0) {
                usleep(50000);
                continue;
            }
            throw new Exception("Solr update failed with HTTP $updateStatus");
        }

        if (!$written) {
            throw new Exception("Solr update conflict could not be resolved");
        }

        error_log("COMPANY ADD: partial shouldScrape update CIF=$id value=" . ($shouldScrape ? 'true' : 'false'));

        echo json_encode([
            "success" => true,
            "id" => $id,
            "shouldScrape" => $shouldScrape,
            "message" => "Company '$id' shouldScrape updated"
        ]);
        exit;
    }

    $item = new stdClass();
    $item->id = $id;
    $item->company = $company;

    if ($brand !== null && $brand !== '') $item->brand = $brand;
    if ($group !== null && $group !== '') $item->group = $group;
    if ($status !== null) $item->status = $status;
    if (!empty($locationArr)) $item->location = $locationArr;
    if (!empty($websiteArr)) $item->website = $websiteArr;
    if (!empty($careerArr)) $item->career = $careerArr;
    if ($lastScraped !== null && $lastScraped !== '') $item->lastScraped = $lastScraped;
    if ($scraperFile !== null && $scraperFile !== '') $item->scraperFile = $scraperFile;

    if ($shouldScrape !== null) {
        $item->shouldScrape = $shouldScrape;
    } else {
        // Full updates that don't send the flag must not re-enable scraping.
        try {
            $existing = fetchCompanyDoc($getUrl, $SOLR_USER, $SOLR_PASS);
            if ($existing !== null && array_key_exists('shouldScrape', $existing)) {
                $item->shouldScrape = normalizeShouldScrape($existing['shouldScrape']);
            }
        } catch (Exception $e) {
            error_log("COMPANY ADD: could not read existing shouldScrape: " . $e->getMessage());
        }
    }

    $payload = json_encode([$item]);

    error_log("COMPANY ADD: CIF=$id company=" . preg_replace('/[\r\n]/', '', $company));

    [$responseStatus, $response] = solrRequest('POST', $updateUrl, $payload, $SOLR_USER, $SOLR_PASS);
    if ($responseStatus < 200 || $responseStatus >= 300) {
        throw new Exception("Solr update failed with HTTP $responseStatus");
    }

    $result = [
        "success" => true,
        "id" => $id,
        "message" => "Company '$company' ($id) upserted to company core"
    ];
    if (isset($item->shouldScrape)) {
        $result['shouldScrape'] = (bool)$item->shouldScrape;
    }
    echo json_encode($result);

} catch (Exception $e) {
    error_log("COMPANY ADD FAILED: " . $e->getMessage());
    http_response_code(503);
    echo json_encode([
        'error' => 'Company core unavailable',
        'details' => $e->getMessage()
    ]);
}
