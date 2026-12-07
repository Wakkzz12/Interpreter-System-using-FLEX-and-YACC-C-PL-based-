<?php
/*
 * POST /api/compile.php   body: {"code": "<EECy source>"}
 * Returns the same things eecy.exe produces: stdout, stderr (in print order),
 * exit code, symbol_table.txt, plus the .data/.code part as a separate field.
 */
require __DIR__ . '/_eecy.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Send a POST request with {"code": "..."}']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);
$code = is_array($body) && isset($body['code']) && is_string($body['code']) ? $body['code'] : null;

if ($code === null) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing "code" field']);
    exit;
}
if (strlen($code) > 200000) {
    http_response_code(413);
    echo json_encode(['error' => 'Program is too large (limit 200 KB)']);
    exit;
}

$start = microtime(true);
$r = EECyCompiler::run($code);
$r['ms'] = round((microtime(true) - $start) * 1000, 2);

/* source can contain any bytes; never let json_encode fail on bad UTF-8 */
echo json_encode($r, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
