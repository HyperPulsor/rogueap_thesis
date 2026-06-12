# Research Manual: Rogue Access Point Detection System

## Overview

This thesis implements a two-component system to detect and mitigate rogue access point (Rogue AP) attacks targeting Wi-Fi users, specifically in the context of Universitas Indonesia's SSO login infrastructure.

| Component | Location | Tech Stack |
|---|---|---|
| `thesis_rogueap` | AWS VM (server-side) | PHP, OpenNDS, RADIUS |
| `thesis_solution` | Client machine (Windows) | Python, PyQt5 |

---

## System Architecture

```
[Attacker's Rogue AP]
        |
        | (victim connects, gets redirected)
        v
[thesis_rogueap] — PHP captive portal page on AWS VM
        |
        | (RADIUS auth request)
        v
[RADIUS Server] — <radius-server-ip>
        
[Client Machine]
        |
        | (thesis_solution monitors)
        v
  Detect captive portal?
        |
       YES → Get redirected URL → Fetch SSL cert → Compare to known_web.json
        |                                                    |
        |                                           MATCH → Open browser
        |                                        MISMATCH → Block IP via Firewall
```

---

## Component 1: `thesis_rogueap` (AWS VM Server)

### Purpose
A fake captive portal page that mimics Universitas Indonesia's SSO (`sso.ui.ac.id`) login interface. Used as the **attacker simulation** in the research experiment.

### File Structure
```
thesis_rogueap/
├── .env                  # RADIUS server credentials
├── index.php             # Main captive portal page (SSO UI clone)
├── auth_radius.php       # RADIUS authentication handler
├── composer.json         # PHP dependencies
└── vendor/
    └── dapphp/radius/    # RADIUS client library
```

### How It Works

1. **OpenNDS Integration**: The VM runs OpenNDS (open captive portal daemon). When a client connects to the rogue AP, OpenNDS redirects them to `index.php` with encrypted query parameters (`fas` and `iv`).

2. **Parameter Decryption** (`index.php:16`):
   ```php
   $decrypted = openssl_decrypt(base64_decode($string), "AES-256-CBC", $key, 0, $iv);
   ```
   The FAS (Forwarding Authentication Service) token is decrypted to extract `clientip`, `gatewayaddress`, `hid`, and other OpenNDS parameters.

3. **Authentication Token** (`index.php:47`):
   ```php
   $tok = hash('sha256', $hid . $key);
   ```
   This token is embedded in the form and submitted to OpenNDS to grant network access.

4. **RADIUS Verification** (`auth_radius.php`): Before submitting to OpenNDS, the browser POSTs credentials to `auth_radius.php`, which performs an actual RADIUS `Access-Request`. If RADIUS rejects, the login is blocked client-side.

5. **Post-login redirect**: Successful auth redirects the user to `https://www.google.com`.

### Configuration

**`.env` file:**
```env
RADIUS_SERVER = '<your-radius-server-ip>'
RADIUS_SECRET = '<your-radius-shared-secret>'
FAS_KEY = '<64-char hex string — must match the fas_key set in OpenNDS config>'
```

The `FAS_KEY` must match the FAS secret configured in OpenNDS on the AP device.

### Deployment Steps (AWS EC2)

1. **Provision EC2 instance** (Ubuntu recommended, ensure port 80/443 open).

2. **Install PHP and Composer:**
   ```bash
   sudo apt install php php-curl
   curl -sS https://getcomposer.org/installer | php
   ```

3. **Install dependencies:**
   ```bash
   cd thesis_rogueap
   php composer.phar install
   ```

4. **Copy `.env.example` to `.env`:**
   ```bash
   cp .env.example .env
   ```

5. **Set up web server** (Apache/Nginx) pointing to `thesis_rogueap/` as document root.

6. **Configure `.env`** with your FreeRADIUS server IP and shared secret (see FreeRADIUS Setup below).

7. **Configure OpenNDS** on the rogue AP device to point FAS to this server's IP/hostname (see OpenWrt Router Setup below).

---

## FreeRADIUS Setup

FreeRADIUS acts as the authentication backend. When a user submits credentials on the fake SSO page, `auth_radius.php` forwards them to FreeRADIUS via the RADIUS protocol. FreeRADIUS can be installed on the same EC2 instance as the PHP server or on a separate machine.

### Installation (Ubuntu)

```bash
sudo apt update
sudo apt install freeradius
```

### Configure the RADIUS Client

A RADIUS client is any machine allowed to send authentication requests to FreeRADIUS. The PHP server (`auth_radius.php`) is the client here.

Edit `/etc/freeradius/3.0/clients.conf` and add:

```
client php_server {
    ipaddr      = <IP-of-your-PHP-server>
    secret      = <your-radius-shared-secret>
    shortname   = thesis_rogueap
}
```

> If the PHP server and FreeRADIUS are on the **same machine**, use `ipaddr = 127.0.0.1`.

The `secret` here must exactly match `RADIUS_SECRET` in `thesis_rogueap/.env`.

### Add Test Users

For research purposes, add the following to `/etc/freeradius/3.0/users`:

```
testuser1   Cleartext-Password := "testpassword1"
testuser2   Cleartext-Password := "testpassword2"

DEFAULT Auth-Type := Accept
```

The `DEFAULT Auth-Type := Accept` entry must be placed **after** any specific user entries. It acts as a catch-all that accepts any credential not matched by a named entry above it — useful in a rogue AP experiment where the goal is to let all victims through regardless of what password they enter.

> In a production university deployment, FreeRADIUS would be configured to proxy authentication to the institution's LDAP/Active Directory instead of using local users. The `DEFAULT` catch-all would be removed in that case.

### Configure the Listening Interface

By default FreeRADIUS listens on all interfaces on UDP port 1812. Verify in `/etc/freeradius/3.0/radiusd.conf`:

```
listen {
    type        = auth
    ipaddr      = *
    port        = 1812
}
```

If FreeRADIUS is on the same machine as the PHP server, restrict it to localhost only:

```
listen {
    type        = auth
    ipaddr      = 127.0.0.1
    port        = 1812
}
```

### Start and Enable FreeRADIUS

```bash
# Test config before starting (check for errors)
sudo freeradius -X

# Start the service
sudo systemctl start freeradius

# Enable on boot
sudo systemctl enable freeradius
```

### Test Authentication

Use `radtest` to verify FreeRADIUS is accepting credentials before connecting the PHP server:

```bash
radtest <username> <password> 127.0.0.1 0 <your-radius-shared-secret>
```

A successful response looks like:

```
Received Access-Accept Id 0 from 127.0.0.1:1812
```

A failed authentication returns `Access-Reject`.

### EC2 Security Group Rules

If FreeRADIUS is on a **separate** machine from the PHP server, open UDP port 1812 inbound in the EC2 security group, scoped to the PHP server's IP only:

| Type | Protocol | Port | Source |
|---|---|---|---|
| Custom UDP | UDP | 1812 | `<PHP-server-IP>/32` |

If both are on the **same** EC2 instance, no inbound rule is needed — traffic stays on localhost.

---

## OpenWrt Router Setup (Rogue AP Device)

The rogue AP is a physical router running OpenWrt with OpenNDS installed. This is the device the victim connects to.

### Hardware Requirements

- Any router supported by OpenWrt with **at least 2 network interfaces** (WAN + LAN/WLAN)
- Minimum **16 MB flash** and **128 MB RAM** recommended (OpenNDS is lightweight but needs headroom)
- Wi-Fi capability (single or dual band)

### OpenWrt Version

- **Minimum**: OpenWrt 21.02
- **Recommended**: OpenWrt 23.05 or later
- Verify support for your router model at [openwrt.org/toh](https://openwrt.org/toh/start)

### Required Packages

```bash
opkg update
opkg install opennds
```

OpenNDS pulls in its own dependencies automatically. No additional packages are required for FAS with AES encryption — OpenNDS uses its own built-in crypto.

### Network Interface Setup

OpenNDS must be bound to the LAN/wireless bridge interface (`br-lan` by default). Ensure:

- The wireless interface is configured as an **Access Point** (not client/monitor mode)
- SSID is set to whatever the attacker wants to advertise (e.g., mimicking a legitimate network)
- DHCP is enabled on `br-lan` so clients receive an IP address

```bash
# /etc/config/wireless
config wifi-iface
    option device   'radio0'
    option mode     'ap'
    option ssid     '<target-ssid>'
    option network  'lan'
    option encryption 'none'
```

> Use `option encryption 'none'` — open networks are required for captive portal scenarios.

### OpenNDS Configuration

Edit `/etc/config/opennds`:

```
config opennds
    option enabled          '1'
    option gatewayinterface 'br-lan'
    option fasport          '80'
    option fasremoteip      '<your-EC2-public-IP>'
    option fasepath         '/index.php'
    option fas_key          '<64-char hex string matching FAS_KEY in .env>'
    option fasprotocol      'http'
    option redirectURL      'https://www.google.com'
    option loglevel         '1'
```

| Option | Description |
|---|---|
| `gatewayinterface` | LAN bridge interface OpenNDS listens on |
| `fasport` | Port of the remote FAS server (AWS EC2) |
| `fasremoteip` | Public IP of the AWS EC2 instance |
| `fasepath` | Path to `index.php` on the FAS server |
| `fas_key` | Must exactly match `FAS_KEY` in `thesis_rogueap/.env` |
| `fasprotocol` | Protocol used to reach the FAS server (`http` or `https`) |
| `redirectURL` | Where the client is sent after successful auth |
| `loglevel` | `1` = errors only, `7` = full debug |

### Start and Enable OpenNDS

```bash
# Start immediately
service opennds start

# Enable on boot
service opennds enable
```

### Verify OpenNDS is Running

```bash
service opennds status

# Check live logs
logread -f | grep opennds
```

A connected client should be redirected to the FAS page within a few seconds of joining the Wi-Fi network.

### Firewall Note

OpenNDS manages its own `iptables` rules automatically. Do **not** manually add NAT or redirect rules for port 80 — OpenNDS handles this internally and manual rules will conflict.

---

## Component 2: `thesis_solution` (Client-side Windows App)

### Purpose
A desktop monitoring application that runs on the victim's Windows machine. It automatically detects captive portal redirections and verifies whether the captive portal belongs to a known trusted domain by comparing SSL certificate fingerprints.

### File Structure
```
thesis_solution/
├── main.pyw              # Main detector (auto-runs on startup)
├── config.pyw            # Config tool for managing trusted domains
├── main_window.py        # Main window UI logic
├── edit_window.py        # Add trusted domain window
├── delete_window.py      # Remove trusted domain window
├── paths.py              # Base directory resolution (script vs .exe)
├── requirements.txt      # Python dependencies
└── storage/
    └── known_web.json    # Stored trusted domain SSL certificates
```

### How It Works

#### Step 1: Captive Portal Detection (`main.pyw:29-45`)
The app queries two Microsoft connectivity test endpoints:
```python
url = "http://www.msftconnecttest.com/connecttest.txt"  # expected: "Microsoft Connect Test"
url_legacy = "http://www.msftncsi.com/ncsi.txt"         # expected: "Microsoft NCSI"
```
If either response is unexpected (i.e., redirected by a captive portal), `is_captive_portal()` returns `True`.

#### Step 2: Condition to Show Window (`main.pyw:54-57`)
The main window only appears if:
- A captive portal is detected (`is_captive == True`), **AND**
- At least one trusted domain is saved (`has_known_webs == True`)

#### Step 3: Get Redirected URL (`main_window.py:213-222`)
```python
url = "http://www.msftconnecttest.com/redirect"
response = requests.get(url, allow_redirects=True, timeout=10)
final_url = response.url  # This is the captive portal's actual URL
```

#### Step 4: SSL Certificate Retrieval (`main_window.py:295-317`)
The app opens a raw TLS socket to the captive portal hostname and retrieves:
- Subject: `commonName`, `organizationName`, `organizationalUnitName`
- Issuer: `commonName`, `organizationName`, `organizationalUnitName`
- SHA-256 fingerprint of the DER-encoded certificate

#### Step 5: Certificate Comparison (`main_window.py:224-272`)
The retrieved certificate fields are compared to the stored `known_web.json` entry for the selected trusted domain. Any mismatch in CN, O, OU (subject or issuer), or SHA-256 fingerprint is flagged as an issue.

#### Step 6: Block or Allow
- **Mismatch detected**: Calls `block_access()` which adds a Windows Firewall outbound block rule:
  ```python
  command = f'netsh advfirewall firewall add rule name="{rule_name}" dir=out action=block remoteip={ip_address}'
  ```
  The app then closes itself after 10 seconds.
- **Match confirmed**: Opens the captive portal URL in the default browser. App closes after 10 seconds.

### `known_web.json` Format
```json
{
  "sso.ui.ac.id": {
    "subject": {
      "commonName": "sso.ui.ac.id",
      "organizationName": null,
      "organizationalUnit": null
    },
    "issuer": {
      "commonName": "R10",
      "organizationName": "Let's Encrypt",
      "organizationalUnit": null
    },
    "fingerprint": "<sha256-hex-fingerprint-of-der-cert>",
    "active": true
  }
}
```
Multiple domains can be stored. Only the one marked `"active": true` is used during verification.

### Configuration Tool (`config.pyw`)
Run separately (not on startup). Used to:
1. **Save Trusted Domain**: Enter an HTTPS URL → Fetch its SSL cert → Save to `known_web.json`.
2. **Set Active Domain**: Select which stored domain is used for comparison.
3. **Delete Trusted Domain**: Remove a domain from storage.

> **Important**: Must be run while connected to a **legitimate** network (not through a captive portal) so the correct SSL certificate is fetched.

### Installation & Deployment

**Dependencies:**
```bash
pip install -r requirements.txt
```

**Run from source:**
```bash
# Configuration tool (run once on a trusted network)
python config.pyw

# Main detector (run on startup)
pythonw main.pyw
```

**Build as .exe with PyInstaller:**
```bash
# Config tool
pyinstaller --noconsole --onefile --add-data "storage;storage" --add-data "static;static" config.pyw

# Main detector
pyinstaller --noconsole --onefile --add-data "storage;storage" --add-data "static;static" main.pyw
```

**Auto-run on Windows startup:**
Place a shortcut to `main.exe` (or `main.pyw`) in:
```
C:\Users\<username>\AppData\Roaming\Microsoft\Windows\Start Menu\Programs\Startup\
```

> **Requires Administrator privileges** because `netsh advfirewall` firewall rule creation needs elevated rights.

---

## End-to-End Experiment Flow

### Setup Phase (Researcher)
1. Deploy `thesis_rogueap` on AWS EC2 and configure OpenNDS on a physical AP.
2. On the victim's Windows machine, run `config.pyw` while on a **trusted** network to save the legitimate `sso.ui.ac.id` SSL certificate to `known_web.json`.
3. Set the saved domain as **active**.
4. Configure `main.pyw` (or `main.exe`) to run on system startup.

### Attack Simulation
1. Turn on the rogue AP (running OpenNDS + FAS pointing to `thesis_rogueap`).
2. Victim's machine connects to the rogue AP.
3. The OS detects internet unavailability and the captive portal redirects to the fake SSO page.

### Detection Phase (Automatic)
4. `main.pyw` starts on login, detects captive portal via Microsoft connectivity test.
5. Fetches the final redirected URL (the fake SSO page on the attacker's server).
6. Retrieves the SSL certificate from the fake SSO page's hostname.
7. Compares the certificate against the stored `sso.ui.ac.id` entry.
8. **Mismatch is detected** (the attacker's server uses a different certificate).
9. The attacker's IP is blocked via Windows Firewall.
10. UI shows "Domain Identity Could Not Be Verified" in red.

---

## Key Technical Parameters

| Parameter | Value | Location |
|---|---|---|
| AES Cipher | AES-256-CBC | `index.php:10` |
| FAS Key | 64-char hex string (researcher-defined) | `.env` |
| RADIUS Server IP | Configured in `.env` | `.env` |
| RADIUS Secret | Configured in `.env` | `.env` |
| Captive portal probe URL | `msftconnecttest.com/connecttest.txt` | `main.pyw:31` |
| Firewall rule prefix | `BlockCaptivePortal` | `main_window.py:323` |
| Auto-close delay | 10 seconds | `main_window.py:272` |

---

## Limitations & Areas for Further Research

### Current Limitations

1. **Windows-only**: The client uses `netsh advfirewall` and Windows-specific captive portal detection URLs. Not portable to Linux/macOS.

2. **Certificate pinning is static**: The stored SSL fingerprint will break when the legitimate server renews its TLS certificate (Let's Encrypt certificates expire every 90 days). No automated renewal mechanism exists.

3. **No detection without known domains**: If `known_web.json` is empty, `main.pyw` silently exits without warning the user.

4. **Single active domain**: Only one domain can be marked active at a time. If a network legitimately uses a different captive portal, the user must manually switch.

5. **FAS key rotation**: The AES key is stored in `.env` but there is no mechanism to rotate it without redeploying. A key compromise requires a manual update on both the server and the OpenNDS AP config.

6. **RADIUS secret exposure**: The shared secret is stored in plaintext in `.env`. Production deployments need a strong, rotated secret managed via a secrets manager.

7. **No certificate chain validation**: Only the leaf certificate's fields are compared, not the full chain. An attacker with a cert from the same CA could potentially bypass this.

### Suggested Research Extensions

1. **Cross-platform client**: Port `thesis_solution` to Linux using `iptables` for blocking and NetworkManager's captive portal APIs.

2. **Automatic certificate renewal handling**: Implement a background process that periodically re-fetches and updates the stored fingerprint when the user is on a trusted network.

3. **Multiple active domains**: Support a list of known captive portals for environments with multiple legitimate networks.

4. **HPKP-inspired approach**: Instead of exact fingerprint matching, pin the public key (SPKI) so that cert renewals from the same key pair don't break detection.

5. **Machine learning anomaly detection**: Augment SSL comparison with behavioral signals (SSID, BSSID, signal strength, timing) to reduce false positives.

6. **Android/iOS implementation**: Implement equivalent detection using platform-specific captive portal detection APIs.

7. **Centralized threat reporting**: When a rogue AP is detected, send a report (IP, fingerprint, location) to a central server for threat intelligence aggregation.

---

## Dependency Reference

### `thesis_rogueap` (PHP)
| Package | Version | Purpose |
|---|---|---|
| `vlucas/phpdotenv` | ^5 | Load `.env` config |
| `dapphp/radius` | ^3.0 | RADIUS client for authentication |

### `thesis_solution` (Python)
| Package | Version | Purpose |
|---|---|---|
| `PyQt5` | 5.15.11 | Desktop GUI framework |
| `requests` | 2.32.3 | HTTP requests + redirect following |
| `pyinstaller` | 6.13.0 | Package to Windows .exe |

---

## Troubleshooting

| Problem | Cause | Fix |
|---|---|---|
| `main.pyw` opens then immediately closes | No known domains saved, or not on captive portal | Run `config.pyw` first to save a domain |
| Firewall block fails silently | Not running as Administrator | Right-click → "Run as administrator" |
| Auth always fails on rogueap | RADIUS server unreachable or wrong secret | Check `.env` values and EC2 security group rules |
| SSL fingerprint mismatch on legitimate network | Certificate was renewed | Re-run `config.pyw` on trusted network to update |
| OpenNDS not redirecting to PHP page | FAS key mismatch | Ensure OpenNDS `fas_key` matches `FAS_KEY` in `.env` |

---

## References

- [OpenNDS Captive Portal Setup on OpenWrt (YouTube)](https://www.youtube.com/watch?v=HtguNiBDfiw)
