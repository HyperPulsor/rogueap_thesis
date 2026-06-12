<?php
use Dapphp\Radius\Radius;

require 'vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

$radius_server = $_SERVER["RADIUS_SERVER"];
$radius_secret = $_SERVER["RADIUS_SECRET"];

$radius_client = new Radius();

$radius_client->setServer($radius_server)
  ->setSecret($radius_secret);

$response = array();

if (isset($_POST['username']) && isset($_POST['password'])) {
  $username = $_POST['username'];
  $password = $_POST['password'];

  $authenticated = $radius_client->accessRequest($username, $password);

  if ($authenticated === false) {
    $response['status'] = 'failure';
    $response['message'] = 'Authentication failed';
  } else {
    $response['status'] = 'success';
    $response['message'] = 'Authentication successful';
  }
}
header('Content-Type: application/json');
echo json_encode($response);
?>
