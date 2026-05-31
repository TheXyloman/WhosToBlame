# Who's To Blame

One clean dashboard for checking the live public status of the services your team depends on.

Try the hosted version at [whostoblame.uk](https://whostoblame.uk).

<p align="center">
  <img src="Icons/web/icon-192.png" alt="Who's To Blame icon" width="96" height="96">
  <br>
  <sub>This was co-written using Codex.</sub>
</p>

## Features

- Shared-hosting friendly: PHP, HTML, CSS, and JavaScript only
- No build step or database required
- One provider tile per service with overall status, incident count, and last checked time
- Details modal with overview, components, incidents, maintenance, and source page access
- 60-second frontend polling with manual refresh
- PHP caching with stale fallback when a provider fetch fails
- Normalized status model across different provider APIs

## Tracked Providers

- Google Workspace
- Mimecast
- Rewst
- ConnectSecure
- Huntress
- ConnectWise
- Cisco Meraki
- Microsoft 365 public status
- Kaseya
- AWS
- N-able
- Halo Service Solutions
- Cloudflare
- OpenAI
- Claude
- MSPbots

## Requirements

- PHP 7.4 or newer
- PHP cURL recommended
- PHP JSON support
- PHP DOMDocument/DOMXPath for Google Workspace HTML parsing
- A writable `cache/` directory

## Deployment

Upload the project files to any PHP-capable shared hosting account and point your browser at `index.php`. Make sure `cache/` is writable by PHP. The included `cache/.htaccess` blocks direct access to cached runtime data on Apache-compatible hosts.

## Customizing Providers

Provider configuration lives in `api/status.php` inside `provider_definitions()`. Each provider definition controls the display name, public status URL, adapter type, API details, and whether the source page should be embedded in the modal.

Example provider definition:

```php
[
    'id' => 'example',
    'name' => 'Example Service',
    'description' => 'Example public service status.',
    'type' => 'statuspage',
    'url' => 'https://status.example.com/',
    'api_base' => 'https://status.example.com',
    'iframe_allowed' => true,
],
```

Supported adapter types:

- `statuspage`: Atlassian Statuspage sites with `/api/v2/summary.json`
- `statusio`: Status.io public pages using `https://api.status.io/1.0/status/{pageId}`
- `instatus`: Instatus public pages using `/v3/summary.json` and `/v3/components.json`
- `rewst`: Cronitor-style status page parsing from embedded `__NEXT_DATA__`
- `google`: Google Workspace public dashboard parsing
- `microsoft`: Microsoft public cloud status endpoint
- `uptime_com`: Uptime.com public dashboard endpoints
- `uptimerobot`: UptimeRobot public status pages
- `aws_health`: AWS Health public current events endpoint

To add your own service:

1. Find out what status platform the service uses.
2. Add a new entry to `provider_definitions()`.
3. Set `type` to one of the supported adapters.
4. Add the required adapter field, such as `api_base` or `page_id`.
5. Set `iframe_allowed` to `false` if the status page blocks iframe embedding.
6. Open `api/status.php?refresh=1` to confirm the provider appears in the JSON response.

To remove a service, delete its entry from `provider_definitions()`.

To support a different status feed, add a new `fetch_*` adapter in `api/status.php`, map the provider response into the normalized fields, and add the new adapter name to `fetch_provider()`.

The normalized provider shape is:

```text
name, url, status, severity, last_updated, last_checked,
components[], incidents[], maintenance[], source_health, iframe_allowed
```

## Styling

Update `assets/css/app.css` to change colors, spacing, and layout. The dashboard currently uses the included `Icons/web/*` app icons and a pink, orange, and blue accent palette.

## Notes

Microsoft 365 uses the public Microsoft status endpoint. Tenant-specific service health requires authenticated Microsoft Graph access and is not included in this public-only build.

## License

Open source under the [MIT License](LICENSE).

## AI Assistance

This project was created with assistance from Codex by OpenAI.
