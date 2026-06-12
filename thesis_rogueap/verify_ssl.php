<?php
$hostname = gethostname();

if (empty($hostname)) {
    echo json_encode(['error' => 'No host provided']);
    exit;
}

$context = stream_context_create([
    "ssl" => [
        "capture_peer_cert" => true,
        "verify_peer" => true,
        "verify_peer_name" => true,
    ]
]);

$client = @stream_socket_client("ssl://$hostname:443", $errno, $errstr, 30, STREAM_CLIENT_CONNECT, $context);
if (!$client) {
    echo json_encode(['error' => "Connection failed: $errstr ($errno)"]);
    exit;
}

$cont = stream_context_get_params($client);
$cert = openssl_x509_parse($cont["options"]["ssl"]["peer_certificate"]);

$cn = $cert['subject']['CN'] ?? null;
$org = $cert['subject']['O'] ?? null;
$issuer = $cert['issuer']['O'] ?? null;

echo json_encode([
    'common_name' => $cn,
    'organization' => $org,
    'issuer' => $issuer,
]);
