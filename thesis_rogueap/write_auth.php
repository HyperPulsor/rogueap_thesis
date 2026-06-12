<?php
$data = json_decode(file_get_contents("php://input"), true);

$authline = "{$data['rhid']} {$data['sessionlength']} {$data['uploadrate']} {$data['downloadrate']} {$data['uploadquota']} {$data['downloadquota']} {$data['custom']}\n";

$logfile = "{$data['logpath']}/{$data['rhid']}";
if (!file_exists($data['logpath'])) {
    mkdir($data['logpath'], 0700, true);
}

file_put_contents($logfile, $authline);

echo json_encode(["status" => "ok"]);
?>
