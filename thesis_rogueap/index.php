<?php
require 'vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

$fullname = $email = $gatewayname = $clientip = $gatewayaddress = $hid = $gatewaymac = $clientif = $redir = $client_zone = "";

$key = $_SERVER["FAS_KEY"];
$cipher = "AES-256-CBC";
$iv = $_GET['iv'];
$string = $_GET['fas'];

$ndsparamlist = explode(" ", "clientip clientmac client_type gatewayname gatewayurl version hid gatewayaddress gatewaymac authdir originurl clientif admin_email location");

$decrypted = openssl_decrypt(base64_decode($string), $cipher, $key, 0, $iv);
$dec_r = explode(", ", $decrypted);

foreach ($ndsparamlist as $ndsparm) {
    foreach ($dec_r as $dec) {
        @list($name, $value) = explode("=", $dec);
        if ($name == $ndsparm) {
            $$name = $value;
            break;
        }
    }
}

if (isset($gatewayurl)) {
    $gatewayurl = rawurldecode($gatewayurl);
}

$me = $_SERVER['SCRIPT_NAME'];
$host = $_SERVER['HTTP_HOST'];
$fas = $GLOBALS["fas"];
$iv = $GLOBALS["iv"];
$clientip = $GLOBALS["clientip"];
$gatewayname = $GLOBALS["gatewayname"];
$gatewayaddress = $GLOBALS["gatewayaddress"];
$gatewaymac = $GLOBALS["gatewaymac"];
$key = $GLOBALS["key"];
$hid = $GLOBALS["hid"];
$clientif = $GLOBALS["clientif"];
$originurl = $GLOBALS["originurl"];

$authaction = "http://$gatewayaddress/opennds_auth/";
$tok = hash('sha256', $hid . $key);
$redir = "https://www.google.com";
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>SSO UI</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/x-icon" href="static/images/logo_ui.png">
    <link href="static/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="static/styles.css">
</head>

<body>
    <div class="container d-flex justify-content-center">
        <div class="main">
            <div class="bg"></div>
            <form id="form1" class="login" name="form1" method="GET"
                action="<?php echo htmlspecialchars($authaction); ?>" onsubmit="checkAuth(event)">
                <div class="top">
                    <div>
                        <h1>SSO</h1>
                        <div class="sub">Single Sign On</div>
                    </div>
                    <img class="sso_img" src="static/images/logo_header.png" alt="Logo UI">
                </div>
                <div class="middle">
                    <p>Masukkan username dan password UI Anda/<br><em>Enter your username and password</em>:</p>
                    <div class="form-group">
                        <input id="username" name="username" class="form-control"
                            onkeyup="this.value = this.value.toLowerCase()" placeholder="Username" autocapitalize="none"
                            type="text" value="" required>
                    </div>
                    <div class="form-group">
                        <input id="password" name="password" class="form-control" placeholder="Password" type="password"
                            value="" required>
                    </div>
                </div>
                <input name="tok" value="<?php echo htmlspecialchars($tok); ?>" type="hidden">
                <input name="redir" value="<?php echo htmlspecialchars($redir); ?>" type="hidden">
                <div style="text-align:right;padding:5px 40px 15px 40px;background:#eee;margin-top:-10px">
                    <input type="submit" class="btn btn-lg btn-primary" value="Login">
                </div>
                <div
                    style="padding:15px 0;display:flex;align-items:center;justify-content:space-evenly;border-top:1px solid #ddd;background:#eee">
                    <a class="btn btn-primary btn-outline" href="https://sso.ui.ac.id/office365">Pendaftaran Office
                        365</a>
                </div>
                <div class="bottom clearfix">
                    <div class="help">
                        <a href="https://sso.ui.ac.id/account/static/frequently-asked-question-faq"
                            style="text-decoration:none;">Bantuan
                            (<em>Help</em>)</a>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <script type="text/javascript">
        async function checkAuth(event) {
            event.preventDefault();

            const username = document.getElementById('username').value;
            const password = document.getElementById('password').value;

            const formData = new FormData();
            formData.append('username', username);
            formData.append('password', password);
            console.log("Form data to be sent:", formData);

            try {
                const response = await fetch('auth_radius.php', {
                    method: 'POST',
                    body: formData
                });

                if (response.ok) {
                    const result = await response.json();

                    if (result.status === 'success') {
                        document.getElementById('form1').submit();
                    } else {
                        alert('Authentication failed: ' + result.message);
                    }
                } else {
                    alert('Error in authentication request.');
                }
            } catch (error) {
                alert('An error occurred: ' + error.message);
            }
        }
    </script>
    <script src="static/js/bootstrap.bundle.min.js"></script>
</body>

</html>
