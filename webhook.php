<?php
// webhook.php - receives Netatmo pushes and writes the raw body to a log file.
// Netatmo always gets HTTP 200.

const LOG_FILE = '/home/www.private/netatmo.log';

// ---------- Entry point ----------

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Send a POST request.']);
    exit;
}

$raw = (string)file_get_contents('php://input');
@file_put_contents(LOG_FILE, '[' . date('c') . ']' . "\n". $raw . "\n", FILE_APPEND | LOCK_EX);

http_response_code(200);
echo json_encode(['ok' => true]);
