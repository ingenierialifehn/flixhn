<?php
// /home/server01/flixhn/ottsync_proxy.php

$title_id = $_GET['title_id'] ?? '';

if (!$title_id) {
    http_response_code(400);
    echo json_encode(['error' => 'Falta title_id']);
    exit;
}

$url = "https://ottsync.com/api/v1/stream/" . $title_id;

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
curl_setopt($ch, CURLOPT_TIMEOUT, 30);
curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');

$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);
curl_close($ch);

if ($http_code === 200 && $response) {
    header('Content-Type: application/json');
    echo $response;
} else {
    http_response_code(500);
    echo json_encode([
        'error' => 'Error conectando con OTTSync',
        'http_code' => $http_code,
        'curl_error' => $error
    ]);
}
?>
