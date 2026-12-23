<?php
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/http-helpers.php';
registerTestFile(__FILE__);

$API_PORT = (int)(getenv('API_PORT') ?: 8080);

function api(string $method, string $path): array {
    global $API_PORT;
    return apiCall($method, $path, [], null, $API_PORT);
}

function assertJsonResponse(array $res, string $context): array {
    assertTrue($res['body'] !== null, "$context: response is not valid JSON: " . $res['raw']);
    assertTrue(is_array($res['body']), "$context: response JSON should be array/object");
    $raw = ltrim($res['raw']);
    assertTrue($raw !== '' && ($raw[0] === '{' || $raw[0] === '['), "$context: response should start with JSON, got: " . substr($raw, 0, 40));
    return $res['body'];
}

test("GET /v1/firme/search/?id= returns 200 valid JSON (issue #1206)", function() {
    $res = api('GET', '/v1/firme/search/?id=14399840');
    assertEqual(200, $res['code'], "Expected 200, got {$res['code']}: {$res['raw']}");
    $body = assertJsonResponse($res, 'firme/search by id');
    assertTrue(isset($body[0]['id']), "Expected first result to contain id");
    assertEqual('14399840', $body[0]['id']);
});

test("GET /v1/firme/search/ missing id returns 400 valid JSON", function() {
    $res = api('GET', '/v1/firme/search/');
    assertEqual(400, $res['code'], "Expected 400, got {$res['code']}: {$res['raw']}");
    $body = assertJsonResponse($res, 'firme/search missing id');
    assertEqual('Missing required query parameter: id', $body['error'] ?? null);
});

test("POST /v1/firme/search/ returns 405 valid JSON", function() {
    $res = api('POST', '/v1/firme/search/?id=14399840');
    assertEqual(405, $res['code'], "Expected 405, got {$res['code']}: {$res['raw']}");
    $body = assertJsonResponse($res, 'firme/search POST');
    assertEqual('Only GET method is allowed', $body['error'] ?? null);
});

finish();
