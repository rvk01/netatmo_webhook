<?php
declare(strict_types=1);

/* ============================================================
   Netatmo webhook manager - single self-contained file
   https://dev.netatmo.com/apidocumentation/webhooks
   ============================================================ */

const CONFIG_FILE          = '/home/www.private/netatmo_config.json';
const DATA_FILE            = '/home/www.private/netatmo_homesdata.json';
const DEFAULT_WEBHOOK_FILE = 'webhook.php'; // sits besides this file

const DEFAULT_SCOPE        = 'read_station read_thermostat';
const AUTHORIZE_URL        = 'https://api.netatmo.com/oauth2/authorize';
const TOKEN_URL            = 'https://api.netatmo.com/oauth2/token';
const WEBHOOKS_URL         = 'https://api.netatmo.com/webhooks/v1';
const HOMESDATA_URL        = 'https://api.netatmo.com/api/homesdata';

session_start();
$self = $_SERVER['PHP_SELF'];

/* ---------------------- helpers ---------------------- */

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** Thrown when Netatmo rejects the access token (HTTP 401/403). */
class NetatmoAuthException extends RuntimeException
{
}

/**
 * This page's own URL (scheme + host + path, without the query string).
 * Used as redirect_uri in BOTH the authorize call and the token call.
 */
function currentPageUrl(): string
{
    $https  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
           || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $scheme = $https ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $path   = strtok($_SERVER['REQUEST_URI'] ?? $_SERVER['PHP_SELF'], '?');
    return $scheme . '://' . $host . $path;
}

/**
 * Full URL of webhook.php in the same folder as this page.
 * e.g. https://example.com/netatmo/webhook_manage1.php -> https://example.com/netatmo/webhook.php
 */
function defaultWebhookUrl(): string
{
    $page = currentPageUrl();
    return substr($page, 0, (int)strrpos($page, '/') + 1) . DEFAULT_WEBHOOK_FILE;
}

function loadConfig(): ?array
{
    if (!is_file(CONFIG_FILE)) {
        return null;
    }
    $data = json_decode((string)file_get_contents(CONFIG_FILE), true);
    return (is_array($data) && !empty($data['refresh_token'])) ? $data : null;
}

function saveConfig(array $cfg): void
{
    file_put_contents(CONFIG_FILE, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod(CONFIG_FILE, 0600);
}

/** Returns the complete homesdata response that was saved earlier, or null. */
function loadData(): ?array
{
    if (!is_file(DATA_FILE)) {
        return null;
    }
    $data = json_decode((string)file_get_contents(DATA_FILE), true);
    return is_array($data) ? $data : null;
}

function saveData(array $data): void
{
    file_put_contents(
        DATA_FILE,
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        LOCK_EX
    );
    @chmod(DATA_FILE, 0600);
}

function requireConfig(?array $cfg): array
{
    if ($cfg === null) {
        throw new RuntimeException('Not connected yet. Please authorize first.');
    }
    return $cfg;
}

function flash(string $type, string $msg): void
{
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}

function takeFlash(): ?array
{
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

/**
 * Calls the Netatmo API and returns the decoded JSON.
 *  - $body is sent as form data, or as JSON when $asJson is true.
 *  - $bearer adds an "Authorization: Bearer" header.
 */
function apiCall(string $method, string $url, ?array $body = null, ?string $bearer = null, bool $asJson = false): array
{
    $headers = ['Accept: application/json'];
    if ($bearer !== null) {
        $headers[] = 'Authorization: Bearer ' . $bearer;
    }

    $payload = null;
    if ($body !== null) {
        if ($asJson) {
            $headers[] = 'Content-Type: application/json';
            $payload   = json_encode($body, JSON_UNESCAPED_SLASHES);
        } else {
            $payload = http_build_query($body);
        }
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 20,
    ]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    }

    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('Network error: ' . $err);
    }
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    $data = json_decode((string)$raw, true);
    $data = is_array($data) ? $data : [];

    if ($status >= 400 || isset($data['error'])) {
        $err = $data['error'] ?? $raw;
        $msg = is_array($err) ? ($err['message'] ?? json_encode($err)) : (string)$err;

        if ($status === 401 || $status === 403 || stripos($msg, 'token') !== false) {
            throw new NetatmoAuthException("Netatmo error ($status): $msg");
        }
        throw new RuntimeException("Netatmo error ($status): $msg");
    }
    return $data;
}

/**
 * Returns a valid access token. The saved token is reused until it is
 * within 60 seconds of expiring; then a new one is requested with the refresh token.
 */
function accessToken(array &$cfg): string
{
    if (!empty($cfg['access_token']) && time() < (int)($cfg['expires_at'] ?? 0) - 60) {
        return (string)$cfg['access_token'];
    }

    $res = apiCall('POST', TOKEN_URL, [
        'grant_type'    => 'refresh_token',
        'refresh_token' => $cfg['refresh_token'],
        'client_id'     => $cfg['client_id'],
        'client_secret' => $cfg['client_secret'],
    ]);

    if (empty($res['access_token'])) {
        throw new RuntimeException('Netatmo did not return an access token.');
    }

    $cfg['access_token'] = (string)$res['access_token'];
    $cfg['expires_at']   = time() + (int)($res['expires_in'] ?? 10800);

    // Netatmo may rotate the refresh token, so always keep the newest one
    if (!empty($res['refresh_token'])) {
        $cfg['refresh_token'] = (string)$res['refresh_token'];
    }

    saveConfig($cfg);
    return $cfg['access_token'];
}

/**
 * Runs $call with a valid token. If Netatmo rejects the token, the cached
 * token is discarded, a new one is requested, and the call is tried once more.
 */
function withToken(array &$cfg, callable $call)
{
    try {
        return $call(accessToken($cfg));
    } catch (NetatmoAuthException $e) {
        $cfg['expires_at'] = 0;          // force accessToken() to refresh
        return $call(accessToken($cfg));
    }
}

/* ---------- the webhook calls ---------- */

/** GET https://api.netatmo.com/webhooks/v1 */
function getWebhooks(string $token): array
{
    $res  = apiCall('GET', WEBHOOKS_URL, null, $token);
    $list = $res['body'] ?? [];
    if (is_array($list) && array_key_exists('url', $list)) {
        $list = [$list];                       // single object returned instead of a list
    }
    return is_array($list) ? array_values($list) : [];
}

/** POST https://api.netatmo.com/webhooks/v1  with JSON body {"url": "..."} */
function addWebhook(string $token, string $url): void
{
    apiCall('POST', WEBHOOKS_URL, ['url' => $url], $token, true);
}

/** DELETE https://api.netatmo.com/webhooks/v1  (removes all webhooks) */
function deleteAllWebhooks(string $token): void
{
    apiCall('DELETE', WEBHOOKS_URL, null, $token);
}

/* ---------- homes data ---------- */

/**
 * GET https://api.netatmo.com/api/homesdata
 * The complete response is saved unchanged, so any field can be read later.
 */
function fetchHomesData(string $token): array
{
    $res = apiCall('GET', HOMESDATA_URL, null, $token);
    saveData($res);
    return $res;
}

/** Maps room id => room name for one home, so modules can show their room. */
function roomNameMap(array $home): array
{
    $map = [];
    foreach (($home['rooms'] ?? []) as $room) {
        if (is_array($room)) {
            $map[(string)($room['id'] ?? '')] = (string)($room['name'] ?? '');
        }
    }
    return $map;
}

/* ---------------------- POST actions (Post/Redirect/Get) ---------------------- */

$cfg = loadConfig();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        switch ($action) {

            case 'authorize':
                $clientId     = trim((string)($_POST['client_id'] ?? ''));
                $clientSecret = trim((string)($_POST['client_secret'] ?? ''));
                $scope        = trim(str_replace('%20', ' ', (string)($_POST['scope'] ?? ''))) ?: DEFAULT_SCOPE;

                if ($clientId === '' || $clientSecret === '') {
                    throw new RuntimeException('Client ID and client secret are required.');
                }

                // Keep the credentials in the session until Netatmo sends us back with ?code=
                $_SESSION['pending'] = [
                    'client_id'     => $clientId,
                    'client_secret' => $clientSecret,
                    'scope'         => $scope,
                ];

                header('Location: ' . AUTHORIZE_URL
                    . '?client_id=' . rawurlencode($clientId)
                    . '&redirect_uri=' . rawurlencode(currentPageUrl())
                    . '&scope=' . rawurlencode($scope));
                exit;

            case 'add':
                $url = trim((string)($_POST['url'] ?? ''));
                if (!filter_var($url, FILTER_VALIDATE_URL)) {
                    throw new RuntimeException('Please enter a valid URL.');
                }
                $cfg = requireConfig($cfg);
                if (withToken($cfg, fn(string $t) => getWebhooks($t))) {
                    throw new RuntimeException('A webhook already exists. Delete it first.');
                }
                withToken($cfg, fn(string $t) => addWebhook($t, $url));
                flash('ok', 'Webhook added.');
                break;

            case 'delete_all':
                $cfg = requireConfig($cfg);
                withToken($cfg, fn(string $t) => deleteAllWebhooks($t));
                flash('ok', 'Webhook deleted.');
                break;

            case 'refresh_data':
                $cfg = requireConfig($cfg);
                withToken($cfg, fn(string $t) => fetchHomesData($t));
                flash('ok', 'Netatmo data refreshed.');
                break;

            case 'reset':
                if (is_file(CONFIG_FILE)) {
                    unlink(CONFIG_FILE);
                }
                if (is_file(DATA_FILE)) {
                    unlink(DATA_FILE);
                }
                unset($_SESSION['pending']);
                flash('ok', 'Setup reset.');
                break;
        }
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
    }

    header('Location: ' . $self);
    exit;
}

/* ---------------------- OAuth callback (Netatmo redirects here with ?code=) ---------------------- */

if (isset($_GET['error'])) {
    flash('error', 'Netatmo returned an error: ' . (string)$_GET['error']);
    header('Location: ' . $self);
    exit;
}

if (isset($_GET['code'])) {
    try {
        $p = $_SESSION['pending'] ?? null;
        if (!$p) {
            throw new RuntimeException('Session expired. Please enter your client ID and secret again.');
        }

        $res = apiCall('POST', TOKEN_URL, [
            'grant_type'    => 'authorization_code',
            'client_id'     => $p['client_id'],
            'client_secret' => $p['client_secret'],
            'code'          => (string)$_GET['code'],
            'redirect_uri'  => currentPageUrl(),
            'scope'         => $p['scope'],
        ]);

        if (empty($res['refresh_token'])) {
            throw new RuntimeException('Netatmo did not return a refresh token.');
        }

        saveConfig([
            'client_id'     => $p['client_id'],
            'client_secret' => $p['client_secret'],
            'refresh_token' => $res['refresh_token'],
            'access_token'  => (string)($res['access_token'] ?? ''),
            'expires_at'    => time() + (int)($res['expires_in'] ?? 10800),
            'scope'         => $p['scope'],
        ]);
        unset($_SESSION['pending']);
        flash('ok', 'Authorized! Credentials saved to ' . CONFIG_FILE . '.');
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
    }

    header('Location: ' . $self);
    exit;
}

/* ---------------------- Load data for display ---------------------- */

$flash     = takeFlash();
$webhooks  = [];
$loadError = null;
$netData   = null;
$dataError = null;

if ($cfg !== null) {
    try {
        $webhooks = withToken($cfg, fn(string $t) => getWebhooks($t));
    } catch (RuntimeException $e) {
        $loadError = $e->getMessage();
    }

    // Use the saved response. Fetch and save it only when the file is missing.
    $netData = loadData();
    if ($netData === null) {
        try {
            $netData = withToken($cfg, fn(string $t) => fetchHomesData($t));
        } catch (RuntimeException $e) {
            $dataError = 'Could not load Netatmo data: ' . $e->getMessage();
        }
    }
}

// Shortcuts into the saved response
$body       = is_array($netData['body'] ?? null) ? $netData['body'] : [];
$user       = is_array($body['user'] ?? null) ? $body['user'] : [];
$homes      = is_array($body['homes'] ?? null) ? $body['homes'] : [];
$serverTime = isset($netData['time_server'])
    ? date('Y-m-d H:i:s', (int)$netData['time_server'])
    : null;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Netatmo Webhooks</title>
<style>
  :root {
    --bg: #f4f6fb; --card: #ffffff; --text: #1d2433; --muted: #6b7385;
    --accent: #4f46e5; --danger: #dc2626; --border: #e3e7f0;
  }
  @media (prefers-color-scheme: dark) {
    :root { --bg: #0f1420; --card: #171e2e; --text: #e6eaf3; --muted: #8c95a8; --border: #262f43; }
  }
  * { box-sizing: border-box; }
  body {
    margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
    background: var(--bg); color: var(--text); line-height: 1.5;
  }
  .wrap { max-width: 820px; margin: 40px auto; padding: 0 20px 20px; }
  header h1 { margin: 0; font-size: 1.8rem; }
  header p { color: var(--muted); margin: .25rem 0 1.75rem; }
  .card {
    background: var(--card); border: 1px solid var(--border); border-radius: 14px;
    padding: 22px; margin-bottom: 20px; box-shadow: 0 4px 18px rgba(0,0,0,.04);
  }
  .card h2 { margin: 0 0 14px; font-size: 1.15rem; }
  label { display: block; font-size: .85rem; color: var(--muted); margin: 14px 0 4px; }
  input {
    width: 100%; padding: 10px 12px; border: 1px solid var(--border); border-radius: 10px;
    background: transparent; color: var(--text); font: inherit;
  }
  input:focus { outline: 2px solid var(--accent); border-color: transparent; }
  .btn {
    display: inline-block; border: 0; border-radius: 10px; padding: 10px 16px; font: inherit;
    font-weight: 600; cursor: pointer; text-decoration: none; color: #fff; background: var(--accent);
    white-space: nowrap;
  }
  .btn:hover { filter: brightness(1.08); }
  .btn-ghost { background: transparent; color: var(--text); border: 1px solid var(--border); }
  .btn-danger { background: var(--danger); }
  .btn-small { padding: 6px 12px; font-size: .85rem; }
  .row { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
  .row > input { flex: 1; min-width: 200px; }
  .between { justify-content: space-between; }
  .row form { margin: 0; }
  .hook { border: 1px solid var(--border); border-radius: 12px; padding: 16px; margin-top: 12px; }
  code { word-break: break-all; font-size: .95rem; }
  dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 14px; margin: 12px 0 0; font-size: .9rem; }
  dt { color: var(--muted); }
  dd { margin: 0; word-break: break-word; }
  table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: .9rem; }
  th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid var(--border); }
  th { color: var(--muted); font-weight: 500; }
  .flash { padding: 12px 16px; border-radius: 10px; margin-bottom: 20px; font-weight: 500; }
  .flash.ok { background: #dcfce7; color: #166534; }
  .flash.error { background: #fee2e2; color: #991b1b; }
  @media (prefers-color-scheme: dark) {
    .flash.ok { background: #14532d; color: #dcfce7; }
    .flash.error { background: #7f1d1d; color: #fee2e2; }
  }
  .muted { color: var(--muted); font-size: .9rem; }
  .empty { text-align: center; color: var(--muted); padding: 24px 0; margin: 0; }
  .mt { margin-top: 18px; }
  pre { background: var(--bg); padding: 12px; border-radius: 10px; overflow: auto; font-size: .8rem; }
  .footer {
    margin-top: 56px; padding-top: 28px; border-top: 1px solid var(--border);
    display: flex; justify-content: center;
  }
  .footer form { margin: 0; }
</style>
</head>
<body>
<div class="wrap">

  <header>
    <h1>🔔 Netatmo Webhooks</h1>
    <p>Manage your webhook subscription</p>
  </header>

  <?php if ($flash): ?>
    <div class="flash <?= h($flash['type']) ?>"><?= h($flash['msg']) ?></div>
  <?php endif; ?>

  <?php if ($cfg === null): ?>

    <section class="card">
      <h2>Connect to Netatmo</h2>
      <p class="muted">Enter your app credentials. You will be sent to Netatmo to approve access and brought back here.</p>
      <form method="post">
        <input type="hidden" name="action" value="authorize">

        <label for="client_id">Client ID</label>
        <input id="client_id" name="client_id" required autocomplete="off">

        <label for="client_secret">Client secret</label>
        <input id="client_secret" name="client_secret" type="password" required autocomplete="off">

        <label for="scope">Scope</label>
        <input id="scope" name="scope" value="<?= h(DEFAULT_SCOPE) ?>">

        <div class="mt"><button class="btn" type="submit">Authorize</button></div>
      </form>
    </section>

  <?php else: ?>

    <section class="card">
      <div class="row between">
        <h2 style="margin:0">Account</h2>
        <form method="post">
          <input type="hidden" name="action" value="refresh_data">
          <button class="btn btn-ghost btn-small" type="submit">↻ Refresh data</button>
        </form>
      </div>

      <dl>
        <dt>Application ID</dt>
        <dd><code><?= h($cfg['client_id']) ?></code></dd>
        <dt>E-mail</dt>
        <dd><?= h($user['email'] ?? '—') ?></dd>
        <?php if ($serverTime): ?>
          <dt>Data from</dt>
          <dd><?= h($serverTime) ?></dd>
        <?php endif; ?>
      </dl>

      <?php if ($dataError): ?>
        <div class="flash error mt"><?= h($dataError) ?></div>
      <?php endif; ?>

      <?php foreach ($homes as $home):
          if (!is_array($home)) {
              continue;
          }
          $rooms   = roomNameMap($home);
          $modules = is_array($home['modules'] ?? null) ? $home['modules'] : [];
      ?>
        <div class="hook">
          <strong><?= h($home['name'] ?? '') ?></strong>
          <span class="muted">(<?= h($home['id'] ?? '') ?>)</span>

          <?php if ($modules): ?>
            <table>
              <thead>
                <tr><th>ID</th><th>Type</th><th>Name</th><th>Room</th></tr>
              </thead>
              <tbody>
                <?php foreach ($modules as $m):
                    if (!is_array($m)) {
                        continue;
                    }
                    $roomId   = (string)($m['room_id'] ?? '');
                    $roomName = $rooms[$roomId] ?? '';
                ?>
                  <tr>
                    <td><code><?= h($m['id'] ?? '') ?></code></td>
                    <td><?= h($m['type'] ?? '') ?></td>
                    <td><?= h($m['name'] ?? '') ?></td>
                    <td><?= h($roomName !== '' ? $roomName : '—') ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php else: ?>
            <p class="muted">No devices.</p>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </section>

    <section class="card">
      <div class="row between">
        <h2 style="margin:0">Webhook</h2>
        <?php if ($webhooks): ?>
          <form method="post" onsubmit="return confirm('Delete the webhook?');">
            <input type="hidden" name="action" value="delete_all">
            <button class="btn btn-danger btn-small" type="submit">Delete</button>
          </form>
        <?php endif; ?>
      </div>

      <?php if ($loadError): ?>
        <div class="flash error mt"><?= h($loadError) ?></div>
      <?php endif; ?>

      <?php if ($webhooks):
          $w     = is_array($webhooks[0]) ? $webhooks[0] : ['url' => $webhooks[0]];
          $url   = (string)($w['url'] ?? '');
          $extra = array_diff_key($w, ['url' => true]);
      ?>
        <div class="hook">
          <div class="muted">URL</div>
          <code><?= h($url !== '' ? $url : '—') ?></code>

          <?php if ($extra): ?>
            <dl>
              <?php foreach ($extra as $k => $v): ?>
                <dt><?= h($k) ?></dt>
                <dd><?= h(is_array($v)
                        ? json_encode($v, JSON_UNESCAPED_SLASHES)
                        : (is_bool($v) ? ($v ? 'true' : 'false') : $v)) ?></dd>
              <?php endforeach; ?>
            </dl>
          <?php endif; ?>
        </div>
      <?php elseif (!$loadError): ?>
        <p class="muted">No webhook registered yet.</p>
        <form method="post" class="row mt">
          <input type="hidden" name="action" value="add">
          <input name="url" type="url" value="<?= h(defaultWebhookUrl()) ?>" required>
          <button class="btn" type="submit">Add</button>
        </form>
      <?php endif; ?>
    </section>

    <footer class="footer">
      <form method="post" onsubmit="return confirm('Forget the saved credentials and start setup again?');">
        <input type="hidden" name="action" value="reset">
        <button class="btn btn-ghost btn-small" type="submit">Reset setup</button>
      </form>
    </footer>

  <?php endif; ?>

</div>
</body>
</html>