# Netatmo Webhooks

A small PHP project that connects to the Netatmo API, manages a single webhook subscription, and receives the pushes Netatmo sends to it.

![Netatmo Webhooks admin page](docs/screenshot.png)

The project has two files that sit side by side on a web server:

| File | Purpose |
|------|---------|
| `webhook_manage.php` | Admin page: authorize with Netatmo, show your account, homes and devices, and create or delete the webhook. |
| `webhook.php` | Receiver: accepts the POST pushes from Netatmo and writes the raw body to a log file. |

## Features

- OAuth2 authorization with Netatmo (no third-party libraries).
- Stores the refresh token, access token and expiry time in a JSON file, and only requests a new access token when the saved one is about to expire.
- Retries once with a fresh token if Netatmo rejects the saved one.
- Caches the complete `api/homesdata` response in a JSON file. Refresh it with a button.
- Shows homes, modules (devices) and the room each module belongs to.
- Creates a webhook pointing at `webhook.php` in the same folder, and deletes it.
- Receiver always answers Netatmo with HTTP 200 and logs every push body to a file.

## Requirements

- PHP 7.4 or newer, with the `curl` extension.
- A web server that serves PHP over HTTPS. Netatmo requires an HTTPS webhook URL.
- A Netatmo developer app (client ID and client secret) from [dev.netatmo.com](https://dev.netatmo.com).
- A writable folder outside the public web root for the JSON and log files.

## Installation

1. Clone or download the repository and copy both PHP files into the same folder on your web server.

2. Create a folder outside the web root for the data files, for example `/home/www.private/`, and make sure PHP can write to it.

3. Open `webhook_manage.php` and set the paths at the top:

   ```php
   const CONFIG_FILE          = '/home/www.private/netatmo_config.json';
   const DATA_FILE            = '/home/www.private/netatmo_homesdata.json';
   const DEFAULT_WEBHOOK_FILE = 'webhook.php';
   ```

4. In `webhook.php`, set the log path:

   ```php
   const LOG_FILE = '/home/www.private/netatmo.log';
   ```

5. Open `webhook_manage.php` in your browser, enter your Client ID and Client secret, and click **Authorize**. You are sent to Netatmo, approve access, and come back to the page. The credentials and tokens are saved to `CONFIG_FILE`.

6. Once connected, the default webhook URL (the `webhook.php` next to the manage page) is pre-filled. Click **Add** to register it with Netatmo.

## Usage

- **Account**: shows the Application ID, your e-mail, and when the stored data was last fetched. Each home lists its modules with ID, type, name and room. **Refresh data** calls `api/homesdata` again and overwrites the cache.
- **Webhook**: shows the registered webhook. Only one webhook can exist, so the page shows either the current one with a **Delete** button, or an input to add one when none exists.
- **Reset setup**: deletes the config and data files and returns to the authorization screen.

Incoming pushes are appended to `netatmo.log` as:

```
[2026-12-02T14:03:10+01:00]
{"extra_params":{"modules":[{"co2":826,"co2_calibrating":false,"firmware":300, ...
```

## Files created at runtime

| File | Contents | Sensitive |
|------|----------|-----------|
| `netatmo_config.json` | Client ID, client secret, refresh token, access token, expiry | Yes |
| `netatmo_homesdata.json` | Full `api/homesdata` response | Personal data (e-mail, locations) |
| `netatmo.log` | Raw push bodies from Netatmo | Possibly |

Keep these outside the web root, restrict their permissions (the code sets `0600`), and never commit them to Git. Add them to `.gitignore`:

```gitignore
*.json
*.log
```

## Security notes

- Keep the client secret and tokens out of the public web root.
- `webhook.php` accepts any POST request, as Netatmo does not sign its pushes. Consider restricting access by IP or using a secret path segment.
- The admin page has no login. Protect it with HTTP authentication or restrict it by IP address before putting it online.

## Troubleshooting

- **"Not connected yet"**: the config file does not exist or has no refresh token. Authorize again.
- **"Netatmo did not return a refresh token"**: the redirect URI must match exactly. The page uses its own URL, so check that the scheme (http/https) and host are correct.
- **"Could not load Netatmo data"**: check the error text. Usually the refresh token has been revoked, and Reset setup followed by Authorize fixes it.
- **Nothing written to `netatmo.log`**: check that the folder exists and is writable by the PHP user, and that Netatmo can reach the HTTPS URL of `webhook.php`.

## Netatmo API references

- [Webhooks](https://dev.netatmo.com/apidocumentation/webhooks)
- [Authentication (OAuth2)](https://dev.netatmo.com/apidocumentation/oauth)
- [Home data](https://dev.netatmo.com/apidocumentation/energy#homesdata)

## License

-
