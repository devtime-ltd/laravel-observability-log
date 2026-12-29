<?php

if (isset($_GET['drop'])) {
    posix_kill(getmypid(), 9);
}

file_put_contents(getenv('EXPORT_STUB_RECEIVED'), json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'headers' => array_change_key_case(getallheaders()),
    'body' => base64_encode(file_get_contents('php://input')),
]));

foreach ($_GET['headers'] ?? [] as $header) {
    header($header);
}

http_response_code((int) ($_GET['status'] ?? 200));

echo file_get_contents(getenv('EXPORT_STUB_RECEIVED').'.body');

if (isset($_GET['bytes'])) {
    echo str_repeat('x', (int) $_GET['bytes']);
}
