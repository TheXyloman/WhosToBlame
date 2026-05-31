<?php
declare(strict_types=1);

ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

const DEFAULT_TTL = 60;
const HTTP_TIMEOUT = 7;

$cacheFile = __DIR__ . '/../cache/status-cache.json';
$forceRefresh = isset($_GET['refresh']) && $_GET['refresh'] === '1';

try {
    $cached = read_cache($cacheFile);
    if (!$forceRefresh && is_fresh_cache($cached)) {
        echo json_encode($cached['payload'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $payload = build_payload($cached['payload']['providers'] ?? []);
    write_cache($cacheFile, $payload);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'generated_at' => gmdate('c'),
        'summary' => [
            'status' => 'unknown',
            'status_label' => 'Unknown',
            'severity' => 5,
            'message' => 'Unable to build status dashboard',
        ],
        'providers' => [],
        'error' => $e->getMessage(),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function read_cache(string $cacheFile): ?array
{
    if (!is_file($cacheFile)) {
        return null;
    }

    $raw = file_get_contents($cacheFile);
    if ($raw === false || trim($raw) === '') {
        return null;
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function is_fresh_cache(?array $cached): bool
{
    if (!$cached || !isset($cached['stored_at'], $cached['payload'])) {
        return false;
    }

    return (time() - (int) $cached['stored_at']) < DEFAULT_TTL;
}

function write_cache(string $cacheFile, array $payload): void
{
    $dir = dirname($cacheFile);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    if (!is_dir($dir) || !is_writable($dir)) {
        return;
    }

    @file_put_contents($cacheFile, json_encode([
        'stored_at' => time(),
        'payload' => $payload,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
}

function build_payload(array $staleProviders): array
{
    $providers = [];
    foreach (provider_definitions() as $definition) {
        $id = $definition['id'];
        try {
            $provider = fetch_provider($definition);
            $provider['source_health'] = 'live';
            $providers[] = $provider;
        } catch (Throwable $e) {
            $stale = find_stale_provider($staleProviders, $id);
            if ($stale) {
                $stale['source_health'] = 'stale';
                $stale['source_error'] = $e->getMessage();
                $stale['last_checked'] = gmdate('c');
                $providers[] = $stale;
            } else {
                $providers[] = error_provider($definition, $e->getMessage());
            }
        }
    }

    usort($providers, static function (array $a, array $b): int {
        if ((int) $a['severity'] === (int) $b['severity']) {
            return strcasecmp($a['name'], $b['name']);
        }
        return (int) $b['severity'] <=> (int) $a['severity'];
    });

    $worst = ['status' => 'operational', 'status_label' => 'Operational', 'severity' => 0];
    foreach ($providers as $provider) {
        if ((int) $provider['severity'] > (int) $worst['severity']) {
            $worst = [
                'status' => $provider['status'],
                'status_label' => $provider['status_label'],
                'severity' => $provider['severity'],
            ];
        }
    }

    return [
        'generated_at' => gmdate('c'),
        'summary' => [
            'status' => $worst['status'],
            'status_label' => $worst['status_label'],
            'severity' => $worst['severity'],
            'message' => summary_message($providers, $worst),
        ],
        'providers' => $providers,
    ];
}

function find_stale_provider(array $providers, string $id): ?array
{
    foreach ($providers as $provider) {
        if (($provider['id'] ?? '') === $id) {
            return $provider;
        }
    }
    return null;
}

function provider_definitions(): array
{
    return [
        [
            'id' => 'aws',
            'name' => 'AWS',
            'description' => 'AWS public service health across global and regional services.',
            'type' => 'aws_health',
            'url' => 'https://health.aws.amazon.com/health/status',
            'api_url' => 'https://health.aws.amazon.com/public/currentevents',
            'iframe_allowed' => false,
        ],
        [
            'id' => 'claude',
            'name' => 'Claude',
            'description' => 'Claude.ai, Anthropic Console, API, Claude Code, and related service status.',
            'type' => 'statuspage',
            'url' => 'https://status.claude.com/',
            'api_base' => 'https://status.claude.com',
            'iframe_allowed' => true,
        ],
        [
            'id' => 'cloudflare',
            'name' => 'Cloudflare',
            'description' => 'Cloudflare network, dashboard, API, security, and developer platform status.',
            'type' => 'statuspage',
            'url' => 'https://www.cloudflarestatus.com/',
            'api_base' => 'https://www.cloudflarestatus.com',
            'iframe_allowed' => true,
        ],
        [
            'id' => 'connectsecure',
            'name' => 'ConnectSecure',
            'description' => 'ConnectSecure platform and regional pod health.',
            'type' => 'instatus',
            'url' => 'https://status.myconnectsecure.com/',
            'api_base' => 'https://connectsecure.instatus.com',
            'iframe_allowed' => true,
        ],
        [
            'id' => 'halo',
            'name' => 'Halo Service Solutions',
            'description' => 'Halo core application, email processing, integrations, reporting, automations, chat, and trials status.',
            'type' => 'statusio',
            'url' => 'https://status.haloservicesolutions.com/',
            'page_id' => '63ef45da7ee94905308a1a4a',
            'iframe_allowed' => true,
        ],
        [
            'id' => 'connectwise',
            'name' => 'ConnectWise',
            'description' => 'ConnectWise products, services, and regional status.',
            'type' => 'statusio',
            'url' => 'https://status.connectwise.com/',
            'page_id' => '619cf82551fec9053d612f09',
            'iframe_allowed' => true,
        ],
        [
            'id' => 'google',
            'name' => 'Google Workspace',
            'description' => 'Google Workspace public product status.',
            'type' => 'google',
            'url' => 'https://www.google.com/appsstatus/dashboard/',
            'iframe_allowed' => true,
        ],
        [
            'id' => 'huntress',
            'name' => 'Huntress',
            'description' => 'Huntress portal, agent, SAT, ITDR, and SIEM status.',
            'type' => 'statuspage',
            'url' => 'https://huntressstatus.statuspage.io/',
            'api_base' => 'https://huntressstatus.statuspage.io',
            'iframe_allowed' => true,
        ],
        [
            'id' => 'kaseya',
            'name' => 'Kaseya',
            'description' => 'Kaseya platform and service status.',
            'type' => 'statuspage',
            'url' => 'https://status.kaseya.com/',
            'api_base' => 'https://status.kaseya.com',
            'iframe_allowed' => true,
        ],
        [
            'id' => 'meraki',
            'name' => 'Cisco Meraki',
            'description' => 'Meraki dashboard, API, connectivity, and device status.',
            'type' => 'statuspage',
            'url' => 'https://status.meraki.net/',
            'api_base' => 'https://status.meraki.net',
            'iframe_allowed' => true,
        ],
        [
            'id' => 'microsoft',
            'name' => 'Microsoft 365',
            'description' => 'Public Microsoft 365 admin-center service health notice.',
            'type' => 'microsoft',
            'url' => 'https://status.cloud.microsoft/m365/referrer=serviceStatusRedirect',
            'iframe_allowed' => false,
        ],
        [
            'id' => 'mspbots',
            'name' => 'MSPbots',
            'description' => 'MSPbots public UptimeRobot monitors for app and flow services.',
            'type' => 'uptimerobot',
            'url' => 'https://stats.uptimerobot.com/dicrzoPzPa',
            'public_key' => 'dicrzoPzPa',
            'iframe_allowed' => true,
        ],
        [
            'id' => 'mimecast',
            'name' => 'Mimecast',
            'description' => 'Mimecast grids, email security, awareness, and support status.',
            'type' => 'statusio',
            'url' => 'https://status.mimecast.com/',
            'page_id' => '5d849b1c02e65b3ec45369d4',
            'iframe_allowed' => true,
        ],
        [
            'id' => 'nable',
            'name' => 'N-able',
            'description' => 'N-able SaaS products, support channels, and regional service status.',
            'type' => 'uptime_com',
            'url' => 'https://uptime.n-able.com/',
            'api_base' => 'https://uptime.n-able.com',
            'iframe_allowed' => true,
        ],
        [
            'id' => 'openai',
            'name' => 'OpenAI',
            'description' => 'OpenAI API, ChatGPT, Codex, and platform service status.',
            'type' => 'statuspage',
            'url' => 'https://status.openai.com/',
            'api_base' => 'https://status.openai.com',
            'iframe_allowed' => true,
        ],
        [
            'id' => 'rewst',
            'name' => 'Rewst',
            'description' => 'Rewst regional app, API, robot, and workflow status.',
            'type' => 'rewst',
            'url' => 'https://status.rewst.io/',
            'iframe_allowed' => true,
        ],
    ];
}

function fetch_provider(array $definition): array
{
    switch ($definition['type']) {
        case 'statuspage':
            return fetch_statuspage($definition);
        case 'statusio':
            return fetch_statusio($definition);
        case 'instatus':
            return fetch_instatus($definition);
        case 'rewst':
            return fetch_rewst($definition);
        case 'google':
            return fetch_google($definition);
        case 'microsoft':
            return fetch_microsoft($definition);
        case 'uptime_com':
            return fetch_uptime_com($definition);
        case 'uptimerobot':
            return fetch_uptimerobot($definition);
        case 'aws_health':
            return fetch_aws_health($definition);
        default:
            throw new RuntimeException('Unsupported provider type');
    }
}

function fetch_statuspage(array $definition): array
{
    $data = fetch_json(rtrim($definition['api_base'], '/') . '/api/v2/summary.json');
    $components = [];
    $incidents = [];
    $maintenance = [];

    foreach (($data['components'] ?? []) as $component) {
        if (!is_array($component) || ($component['only_show_if_degraded'] ?? false) === true && ($component['status'] ?? '') === 'operational') {
            continue;
        }
        $components[] = normalize_component(
            $component['name'] ?? 'Unnamed component',
            map_statuspage_status($component['status'] ?? 'unknown'),
            $component['updated_at'] ?? null,
            [
                'id' => $component['id'] ?? null,
                'group' => group_name_for_statuspage_component($component, $data['components'] ?? []),
            ]
        );
    }

    foreach (($data['incidents'] ?? []) as $incident) {
        if (!is_array($incident)) {
            continue;
        }
        $latest = latest_incident_update($incident['incident_updates'] ?? []);
        $incidents[] = [
            'id' => $incident['id'] ?? '',
            'name' => $incident['name'] ?? 'Incident',
            'status' => titleize_status($incident['status'] ?? ''),
            'impact' => titleize_status($incident['impact'] ?? ''),
            'severity' => severity_for_status(map_statuspage_indicator($incident['impact'] ?? 'minor')),
            'started_at' => $incident['created_at'] ?? null,
            'updated_at' => $incident['updated_at'] ?? ($latest['display_at'] ?? null),
            'body' => clean_text($latest['body'] ?? ''),
            'components' => affected_component_names($incident['components'] ?? []),
            'url' => $incident['shortlink'] ?? $definition['url'],
        ];
    }

    foreach (($data['scheduled_maintenances'] ?? []) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $latest = latest_incident_update($item['incident_updates'] ?? []);
        $maintenance[] = [
            'id' => $item['id'] ?? '',
            'name' => $item['name'] ?? 'Scheduled maintenance',
            'status' => titleize_status($item['status'] ?? ''),
            'impact' => titleize_status($item['impact'] ?? ''),
            'severity' => strtolower((string) ($item['status'] ?? '')) === 'in_progress' ? 1 : 0,
            'started_at' => $item['scheduled_for'] ?? null,
            'ends_at' => $item['scheduled_until'] ?? null,
            'updated_at' => $item['updated_at'] ?? ($latest['display_at'] ?? null),
            'body' => clean_text($latest['body'] ?? ''),
            'components' => affected_component_names($item['components'] ?? []),
            'url' => $item['shortlink'] ?? $definition['url'],
        ];
    }

    $status = map_statuspage_indicator($data['status']['indicator'] ?? 'none');
    $status = worst_status([$status], $components, $incidents, $maintenance);

    return provider_payload($definition, $status, [
        'last_updated' => $data['page']['updated_at'] ?? null,
        'components' => $components,
        'incidents' => $incidents,
        'maintenance' => $maintenance,
    ]);
}

function group_name_for_statuspage_component(array $component, array $allComponents): ?string
{
    if (!empty($component['group'])) {
        return $component['name'] ?? null;
    }
    if (empty($component['group_id'])) {
        return null;
    }
    foreach ($allComponents as $candidate) {
        if (($candidate['id'] ?? '') === $component['group_id']) {
            return $candidate['name'] ?? null;
        }
    }
    return null;
}

function fetch_statusio(array $definition): array
{
    $data = fetch_json('https://api.status.io/1.0/status/' . rawurlencode($definition['page_id']));
    $result = $data['result'] ?? [];
    if (!is_array($result)) {
        throw new RuntimeException('Status.io response missing result object');
    }

    $components = [];
    $incidents = [];
    $maintenance = [];
    $statusCandidates = [map_statusio_code((int) ($result['status_overall']['status_code'] ?? 0))];

    foreach (($result['status'] ?? []) as $component) {
        if (!is_array($component)) {
            continue;
        }
        $componentStatus = map_statusio_code((int) ($component['status_code'] ?? 0));
        $components[] = normalize_component(
            $component['name'] ?? 'Unnamed component',
            $componentStatus,
            $component['updated'] ?? null,
            [
                'id' => $component['id'] ?? null,
                'children' => normalize_statusio_containers($component['containers'] ?? []),
            ]
        );
        $statusCandidates[] = $componentStatus;
    }

    foreach (($result['incidents'] ?? []) as $incident) {
        if (!is_array($incident)) {
            continue;
        }
        $messages = $incident['messages'] ?? [];
        $latest = latest_statusio_message($messages);
        $incidentStatus = map_statusio_code((int) ($latest['status'] ?? 0));
        if (($incident['current_active'] ?? false) && severity_for_status($incidentStatus) === 0) {
            $incidentStatus = 'informational';
        }
        $statusCandidates[] = $incidentStatus;
        $incidents[] = [
            'id' => $incident['_id'] ?? '',
            'name' => $incident['name'] ?? 'Incident',
            'status' => status_label($incidentStatus),
            'impact' => status_label($incidentStatus),
            'severity' => severity_for_status($incidentStatus),
            'started_at' => $incident['datetime_open'] ?? null,
            'updated_at' => $latest['datetime'] ?? ($incident['datetime_open'] ?? null),
            'body' => clean_text($latest['details'] ?? ''),
            'components' => names_from_statusio_list($incident['components_affected'] ?? []),
            'locations' => names_from_statusio_list($incident['containers_affected'] ?? []),
            'url' => rtrim($definition['url'], '/') . '/pages/incident/' . rawurlencode($definition['page_id']) . '/' . rawurlencode((string) ($incident['_id'] ?? '')),
        ];
    }

    foreach (($result['maintenance']['active'] ?? []) as $item) {
        if (is_array($item)) {
            $maintenance[] = normalize_statusio_maintenance($definition, $item, true);
            $statusCandidates[] = 'maintenance';
        }
    }
    foreach (($result['maintenance']['upcoming'] ?? []) as $item) {
        if (is_array($item) && !maintenance_is_past($item)) {
            $maintenance[] = normalize_statusio_maintenance($definition, $item, false);
        }
    }

    $status = worst_status($statusCandidates, $components, $incidents, $maintenance);

    return provider_payload($definition, $status, [
        'last_updated' => $result['status_overall']['updated'] ?? null,
        'components' => $components,
        'incidents' => $incidents,
        'maintenance' => $maintenance,
    ]);
}

function normalize_statusio_containers(array $containers): array
{
    $children = [];
    foreach ($containers as $container) {
        if (!is_array($container)) {
            continue;
        }
        $children[] = normalize_component(
            $container['name'] ?? 'Location',
            map_statusio_code((int) ($container['status_code'] ?? 0)),
            $container['updated'] ?? null,
            ['id' => $container['id'] ?? null]
        );
    }
    return $children;
}

function normalize_statusio_maintenance(array $definition, array $item, bool $active): array
{
    $latest = latest_statusio_message($item['messages'] ?? []);
    return [
        'id' => $item['_id'] ?? '',
        'name' => $item['name'] ?? 'Scheduled maintenance',
        'status' => $active ? 'In progress' : 'Scheduled',
        'impact' => 'Maintenance',
        'severity' => $active ? 1 : 0,
        'started_at' => $item['datetime_planned_start'] ?? ($item['datetime_open'] ?? null),
        'ends_at' => $item['datetime_planned_end'] ?? null,
        'updated_at' => $latest['datetime'] ?? ($item['datetime_open'] ?? null),
        'body' => clean_text($latest['details'] ?? ''),
        'components' => names_from_statusio_list($item['components_affected'] ?? []),
        'locations' => names_from_statusio_list($item['containers_affected'] ?? []),
        'url' => rtrim($definition['url'], '/') . '/pages/maintenance/' . rawurlencode($definition['page_id']) . '/' . rawurlencode((string) ($item['_id'] ?? '')),
    ];
}

function maintenance_is_past(array $item): bool
{
    if (empty($item['datetime_planned_end'])) {
        return false;
    }
    $end = strtotime((string) $item['datetime_planned_end']);
    return $end !== false && $end < time();
}

function fetch_instatus(array $definition): array
{
    $base = rtrim($definition['api_base'], '/');
    $summary = fetch_json($base . '/v3/summary.json');
    $componentData = fetch_json($base . '/v3/components.json');
    $rawComponents = $componentData['components'] ?? (is_array($componentData) ? $componentData : []);
    $components = [];
    $statusCandidates = [];

    foreach ($rawComponents as $component) {
        if (!is_array($component)) {
            continue;
        }
        $status = map_instatus_status($component['status'] ?? 'UNKNOWN');
        $statusCandidates[] = $status;
        $components[] = normalize_component(
            trim((string) ($component['name'] ?? 'Unnamed component')),
            $status,
            $component['updatedAt'] ?? null,
            [
                'id' => $component['id'] ?? null,
                'group' => is_array($component['group'] ?? null) ? ($component['group']['name'] ?? null) : null,
                'description' => clean_text($component['description'] ?? ''),
            ]
        );
    }

    $incidents = [];
    foreach (($summary['activeIncidents'] ?? []) as $incident) {
        if (!is_array($incident)) {
            continue;
        }
        $status = map_instatus_status($incident['impact'] ?? $incident['status'] ?? 'HASISSUES');
        $statusCandidates[] = $status;
        $incidents[] = [
            'id' => $incident['id'] ?? '',
            'name' => $incident['name'] ?? 'Incident',
            'status' => titleize_status($incident['status'] ?? ''),
            'impact' => titleize_status($incident['impact'] ?? ''),
            'severity' => severity_for_status($status),
            'started_at' => $incident['started'] ?? null,
            'updated_at' => $incident['updatedAt'] ?? null,
            'body' => clean_text($incident['message'] ?? ''),
            'components' => [],
            'url' => $incident['url'] ?? $definition['url'],
        ];
    }

    $maintenance = [];
    foreach (($summary['activeMaintenances'] ?? []) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $statusCandidates[] = 'maintenance';
        $maintenance[] = [
            'id' => $item['id'] ?? '',
            'name' => $item['name'] ?? 'Maintenance',
            'status' => titleize_status($item['status'] ?? ''),
            'impact' => 'Maintenance',
            'severity' => 1,
            'started_at' => $item['start'] ?? null,
            'ends_at' => null,
            'updated_at' => $item['updatedAt'] ?? null,
            'body' => '',
            'components' => [],
            'url' => $item['url'] ?? $definition['url'],
        ];
    }

    $summaryStatus = map_instatus_status($summary['page']['status'] ?? 'UNKNOWN');
    $status = worst_status(array_merge([$summaryStatus], $statusCandidates), $components, $incidents, $maintenance);

    return provider_payload($definition, $status, [
        'last_updated' => most_recent_datetime($components, $incidents, $maintenance),
        'components' => $components,
        'incidents' => $incidents,
        'maintenance' => $maintenance,
    ]);
}

function fetch_rewst(array $definition): array
{
    $html = fetch_text($definition['url']);
    if (!preg_match('/<script[^>]+id=["\']__NEXT_DATA__["\'][^>]*>(.*?)<\/script>/s', $html, $matches)) {
        throw new RuntimeException('Unable to locate Rewst status data');
    }

    $json = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $decoded = json_decode($json, true);
    $data = $decoded['props']['pageProps']['data'] ?? null;
    if (!is_array($data)) {
        throw new RuntimeException('Unable to parse Rewst status data');
    }

    $components = [];
    $statusCandidates = [map_cronitor_status($data['status']['state'] ?? 'unknown')];
    foreach (($data['components'] ?? []) as $component) {
        if (!is_array($component)) {
            continue;
        }
        $status = map_cronitor_status($component['status']['state'] ?? 'unknown');
        $children = [];
        foreach (($component['children'] ?? []) as $child) {
            if (!is_array($child)) {
                continue;
            }
            $childStatus = map_cronitor_status($child['status']['state'] ?? 'unknown');
            $statusCandidates[] = $childStatus;
            $children[] = normalize_component(
                $child['name'] ?? 'Unnamed component',
                $childStatus,
                null,
                ['id' => $child['key'] ?? null]
            );
        }

        $statusCandidates[] = $status;
        $components[] = normalize_component(
            $component['name'] ?? 'Unnamed component',
            $status,
            $component['updated'] ?? null,
            [
                'id' => $component['key'] ?? null,
                'children' => $children,
                'description' => clean_text($component['description'] ?? ''),
            ]
        );
    }

    $incidents = [];
    foreach (($data['incidents'] ?? []) as $incident) {
        if (!is_array($incident)) {
            continue;
        }
        $status = map_cronitor_status($incident['status']['state'] ?? 'degraded_performance');
        $statusCandidates[] = $status;
        $incidents[] = [
            'id' => $incident['key'] ?? '',
            'name' => $incident['title'] ?? ($incident['name'] ?? 'Incident'),
            'status' => status_label($status),
            'impact' => status_label($status),
            'severity' => severity_for_status($status),
            'started_at' => $incident['created'] ?? null,
            'updated_at' => $incident['updated'] ?? null,
            'body' => clean_text($incident['body'] ?? ''),
            'components' => [],
            'url' => $definition['url'],
        ];
    }

    $maintenance = [];
    foreach (($data['maintenance_windows'] ?? []) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $maintenance[] = [
            'id' => $item['key'] ?? '',
            'name' => $item['title'] ?? ($item['name'] ?? 'Maintenance'),
            'status' => titleize_status($item['status'] ?? ''),
            'impact' => 'Maintenance',
            'severity' => 1,
            'started_at' => $item['start'] ?? null,
            'ends_at' => $item['end'] ?? null,
            'updated_at' => $item['updated'] ?? null,
            'body' => clean_text($item['body'] ?? ''),
            'components' => [],
            'url' => $definition['url'],
        ];
    }

    $status = worst_status($statusCandidates, $components, $incidents, $maintenance);

    return provider_payload($definition, $status, [
        'last_updated' => most_recent_datetime($components, $incidents, $maintenance),
        'components' => $components,
        'incidents' => $incidents,
        'maintenance' => $maintenance,
    ]);
}

function fetch_google(array $definition): array
{
    $html = fetch_text($definition['url']);
    $incidentsJson = fetch_json('https://www.google.com/appsstatus/dashboard/incidents.json');
    $productsJson = fetch_json('https://www.google.com/appsstatus/dashboard/products.json');

    $components = parse_google_components_from_html($html);
    if (!$components) {
        $components = parse_google_products($productsJson);
    }

    $incidents = [];
    $statusCandidates = [];
    $incidentSource = $incidentsJson['incidents'] ?? $incidentsJson;
    foreach ($incidentSource as $incident) {
        if (!is_array($incident) || !google_incident_is_active($incident)) {
            continue;
        }
        $status = map_google_status($incident['most_recent_update']['status'] ?? $incident['status_impact'] ?? '');
        $statusCandidates[] = $status;
        $incidents[] = [
            'id' => $incident['id'] ?? '',
            'name' => clean_text($incident['external_desc'] ?? ($incident['service_name'] ?? 'Incident')),
            'status' => status_label($status),
            'impact' => titleize_status($incident['status_impact'] ?? ''),
            'severity' => severity_for_status($status),
            'started_at' => $incident['begin'] ?? null,
            'updated_at' => $incident['most_recent_update']['when'] ?? ($incident['modified'] ?? null),
            'body' => clean_google_update_text($incident['most_recent_update']['text'] ?? ($incident['external_desc'] ?? '')),
            'components' => google_affected_products($incident),
            'url' => !empty($incident['uri']) ? rtrim($definition['url'], '/') . '/' . ltrim((string) $incident['uri'], '/') : $definition['url'],
        ];
    }

    foreach ($components as $component) {
        $statusCandidates[] = $component['status'];
    }

    $lastUpdated = parse_google_last_updated($html);
    $status = worst_status(array_merge(['operational'], $statusCandidates), $components, $incidents, []);

    return provider_payload($definition, $status, [
        'last_updated' => $lastUpdated,
        'components' => $components,
        'incidents' => $incidents,
        'maintenance' => [],
    ]);
}

function fetch_microsoft(array $definition): array
{
    $post = fetch_json('https://status.cloud.microsoft/api/posts/mac');
    $status = map_microsoft_status($post['Status'] ?? 'Unknown');
    $components = [
        normalize_component('Microsoft 365 (Business or Enterprise)', $status, $post['LastUpdatedTime'] ?? null, [
            'description' => 'Public status is posted when administrators may be unable to access the Microsoft 365 admin center service health page.',
        ]),
    ];

    $incidents = [];
    if (severity_for_status($status) > 0 && !empty($post['Title'])) {
        $incidents[] = [
            'id' => $post['Id'] ?? '',
            'name' => $post['Title'],
            'status' => $post['Status'] ?? status_label($status),
            'impact' => status_label($status),
            'severity' => severity_for_status($status),
            'started_at' => $post['AuthoredDateTime'] ?? null,
            'updated_at' => $post['LastUpdatedTime'] ?? null,
            'body' => clean_text($post['Message'] ?? ''),
            'components' => ['Microsoft 365'],
            'url' => $definition['url'],
        ];
    }

    return provider_payload($definition, $status, [
        'last_updated' => $post['LastUpdatedTime'] ?? null,
        'components' => $components,
        'incidents' => $incidents,
        'maintenance' => [],
        'notes' => ['Tenant-specific Microsoft 365 service health requires authenticated Microsoft Graph access and is not enabled in this public-only build.'],
    ]);
}

function fetch_uptime_com(array $definition): array
{
    $data = fetch_json(rtrim($definition['api_base'], '/') . '/api/v1/public/dashboard/');
    $items = $data['objects'] ?? [];
    if (!is_array($items)) {
        throw new RuntimeException('Uptime.com response missing objects');
    }

    $components = [];
    $statusCandidates = ['operational'];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $status = map_uptime_com_status((int) ($item['status'] ?? -1));
        $statusCandidates[] = $status;
        $components[] = normalize_component(
            (string) ($item['name'] ?? 'Service'),
            $status,
            null,
            [
                'id' => isset($item['id']) ? (string) $item['id'] : null,
                'group' => $item['group'] ?? null,
                'description' => clean_text($item['description'] ?? ''),
            ]
        );
    }

    $status = $components ? worst_status($statusCandidates, $components, [], []) : 'unknown';
    return provider_payload($definition, $status, [
        'last_updated' => null,
        'components' => $components,
        'incidents' => [],
        'maintenance' => [],
    ]);
}

function fetch_uptimerobot(array $definition): array
{
    $key = (string) ($definition['public_key'] ?? '');
    if ($key === '') {
        throw new RuntimeException('UptimeRobot public key is missing');
    }

    $data = fetch_json('https://stats.uptimerobot.com/api/getMonitorList/' . rawurlencode($key));
    if (($data['status'] ?? '') !== 'ok') {
        throw new RuntimeException('UptimeRobot response was not ok');
    }

    $monitors = $data['data'] ?? ($data['psp']['monitors'] ?? []);
    if (!is_array($monitors)) {
        throw new RuntimeException('UptimeRobot response missing monitors');
    }

    $components = [];
    $incidents = [];
    $statusCandidates = [];
    foreach ($monitors as $monitor) {
        if (!is_array($monitor)) {
            continue;
        }
        $status = map_uptimerobot_status($monitor['statusClass'] ?? '');
        $statusCandidates[] = $status;
        $description = uptimerobot_monitor_description($monitor);
        $components[] = normalize_component(
            (string) ($monitor['name'] ?? 'Monitor'),
            $status,
            null,
            [
                'id' => isset($monitor['monitorId']) ? (string) $monitor['monitorId'] : null,
                'group' => $monitor['groupName'] ?? null,
                'description' => $description,
            ]
        );

        if (severity_for_status($status) >= 2) {
            $incidents[] = [
                'id' => isset($monitor['monitorId']) ? (string) $monitor['monitorId'] : '',
                'name' => (string) ($monitor['name'] ?? 'Monitor') . ' is ' . strtolower(status_label($status)),
                'status' => status_label($status),
                'impact' => status_label($status),
                'severity' => severity_for_status($status),
                'started_at' => null,
                'updated_at' => null,
                'body' => $description,
                'components' => [(string) ($monitor['name'] ?? 'Monitor')],
                'url' => $definition['url'],
            ];
        }
    }

    $counts = $data['statistics']['counts'] ?? [];
    if (is_array($counts)) {
        if ((int) ($counts['down'] ?? 0) > 0) {
            $statusCandidates[] = 'major_outage';
        }
        if ((int) ($counts['paused'] ?? 0) > 0) {
            $statusCandidates[] = 'informational';
        }
    }

    $status = $components ? worst_status($statusCandidates ?: ['operational'], $components, $incidents, []) : 'unknown';
    return provider_payload($definition, $status, [
        'last_updated' => null,
        'components' => $components,
        'incidents' => $incidents,
        'maintenance' => [],
    ]);
}

function fetch_aws_health(array $definition): array
{
    $events = fetch_json($definition['api_url'] ?? 'https://health.aws.amazon.com/public/currentevents');
    if (isset($events['events']) && is_array($events['events'])) {
        $events = $events['events'];
    }
    if (!is_array($events)) {
        throw new RuntimeException('AWS Health response missing events');
    }

    $components = [];
    $incidents = [];
    $statusCandidates = ['operational'];
    foreach ($events as $event) {
        if (!is_array($event)) {
            continue;
        }

        $status = map_aws_health_status($event['status'] ?? '');
        $statusCandidates[] = $status;
        $latestLog = latest_aws_health_log($event['event_log'] ?? []);
        $startedAt = aws_health_timestamp($event['date'] ?? null);
        $updatedAt = aws_health_timestamp($latestLog['timestamp'] ?? null) ?? $startedAt;
        $region = trim((string) ($event['region_name'] ?? ''));
        $service = trim((string) ($event['service_name'] ?? 'AWS service'));
        $componentName = $region === '' ? $service : $service . ' (' . $region . ')';
        $children = aws_health_affected_components($event['affected_services'] ?? []);

        $components[] = normalize_component(
            $componentName,
            $status,
            $updatedAt,
            [
                'id' => $event['arn'] ?? ($event['service'] ?? null),
                'group' => $region !== '' ? $region : null,
                'description' => clean_text($event['summary'] ?? ''),
                'children' => $children,
            ]
        );

        $incidentComponents = array_values(array_filter(array_unique([$service, $region])));
        $incidents[] = [
            'id' => (string) ($event['arn'] ?? ($event['service'] ?? '')),
            'name' => aws_health_event_name($event),
            'status' => aws_health_status_label($event['status'] ?? ''),
            'impact' => status_label($status),
            'severity' => severity_for_status($status),
            'started_at' => $startedAt,
            'updated_at' => $updatedAt,
            'body' => clean_text($latestLog['message'] ?? ($event['summary'] ?? '')),
            'components' => $incidentComponents,
            'url' => $definition['url'],
        ];
    }

    $status = worst_status($statusCandidates, $components, $incidents, []);
    return provider_payload($definition, $status, [
        'last_updated' => most_recent_datetime($components, $incidents, []),
        'components' => $components,
        'incidents' => $incidents,
        'maintenance' => [],
    ]);
}

function provider_payload(array $definition, string $status, array $data): array
{
    return [
        'id' => $definition['id'],
        'name' => $definition['name'],
        'description' => $definition['description'] ?? '',
        'url' => $definition['url'],
        'status' => $status,
        'status_label' => status_label($status),
        'severity' => severity_for_status($status),
        'last_updated' => $data['last_updated'] ?? null,
        'last_checked' => gmdate('c'),
        'components' => array_values($data['components'] ?? []),
        'incidents' => array_values($data['incidents'] ?? []),
        'maintenance' => array_values($data['maintenance'] ?? []),
        'notes' => array_values($data['notes'] ?? []),
        'source_health' => 'live',
        'iframe_allowed' => (bool) ($definition['iframe_allowed'] ?? false),
    ];
}

function error_provider(array $definition, string $message): array
{
    return [
        'id' => $definition['id'],
        'name' => $definition['name'],
        'description' => $definition['description'] ?? '',
        'url' => $definition['url'],
        'status' => 'unknown',
        'status_label' => 'Unknown',
        'severity' => 5,
        'last_updated' => null,
        'last_checked' => gmdate('c'),
        'components' => [],
        'incidents' => [],
        'maintenance' => [],
        'notes' => [],
        'source_health' => 'error',
        'source_error' => $message,
        'iframe_allowed' => (bool) ($definition['iframe_allowed'] ?? false),
    ];
}

function normalize_component(string $name, string $status, ?string $updated = null, array $extra = []): array
{
    return array_merge([
        'id' => $extra['id'] ?? '',
        'name' => $name,
        'status' => $status,
        'status_label' => status_label($status),
        'severity' => severity_for_status($status),
        'updated_at' => $updated,
        'group' => $extra['group'] ?? null,
        'description' => $extra['description'] ?? '',
        'children' => $extra['children'] ?? [],
    ], []);
}

function fetch_json(string $url): array
{
    $response = http_get($url);
    if (!$response['ok']) {
        throw new RuntimeException('HTTP ' . $response['status'] . ' from ' . $url);
    }
    $data = json_decode(decode_json_body($response['body']), true);
    if (!is_array($data)) {
        throw new RuntimeException('Invalid JSON from ' . $url);
    }
    return $data;
}

function decode_json_body(string $body): string
{
    if (strncmp($body, "\xEF\xBB\xBF", 3) === 0) {
        return substr($body, 3);
    }

    $sample = substr($body, 0, 200);
    if (strncmp($body, "\xFF\xFE", 2) === 0 || strncmp($body, "\xFE\xFF", 2) === 0 || strpos($sample, "\0") !== false) {
        if (function_exists('mb_convert_encoding')) {
            $converted = @mb_convert_encoding($body, 'UTF-8', 'UTF-16');
            if (is_string($converted) && $converted !== '') {
                return $converted;
            }
        }
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-16', 'UTF-8//IGNORE', $body);
            if (is_string($converted) && $converted !== '') {
                return $converted;
            }
        }
    }

    return $body;
}

function fetch_text(string $url): string
{
    $response = http_get($url);
    if (!$response['ok']) {
        throw new RuntimeException('HTTP ' . $response['status'] . ' from ' . $url);
    }
    return $response['body'];
}

function http_get(string $url): array
{
    if (function_exists('curl_init')) {
        $headers = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => HTTP_TIMEOUT,
            CURLOPT_USERAGENT => 'WhosToBlameStatusDashboard/1.0',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$headers): int {
                $length = strlen($header);
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $length;
            },
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        if ($body === false) {
            throw new RuntimeException($error ?: 'cURL request failed');
        }

        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'headers' => $headers,
            'body' => (string) $body,
        ];
    }

    $context = stream_context_create([
        'http' => [
            'timeout' => HTTP_TIMEOUT,
            'header' => "User-Agent: WhosToBlameStatusDashboard/1.0\r\n",
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    $responseHeaders = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?: []) : [];
    foreach ($responseHeaders as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $matches)) {
            $status = (int) $matches[1];
        }
    }
    if ($body === false) {
        throw new RuntimeException('HTTP request failed for ' . $url);
    }
    return [
        'ok' => $status === 0 || ($status >= 200 && $status < 300),
        'status' => $status,
        'headers' => [],
        'body' => $body,
    ];
}

function map_statuspage_indicator(string $indicator): string
{
    $indicator = strtolower($indicator);
    if ($indicator === 'none') {
        return 'operational';
    }
    if ($indicator === 'minor') {
        return 'degraded';
    }
    if ($indicator === 'major') {
        return 'partial_outage';
    }
    if ($indicator === 'critical') {
        return 'major_outage';
    }
    return 'unknown';
}

function map_statuspage_status(string $status): string
{
    $status = strtolower($status);
    return [
        'operational' => 'operational',
        'degraded_performance' => 'degraded',
        'partial_outage' => 'partial_outage',
        'major_outage' => 'major_outage',
        'under_maintenance' => 'maintenance',
    ][$status] ?? 'unknown';
}

function map_statusio_code(int $code): string
{
    if ($code === 100) {
        return 'operational';
    }
    if ($code === 200) {
        return 'maintenance';
    }
    if ($code === 300) {
        return 'degraded';
    }
    if ($code === 400) {
        return 'partial_outage';
    }
    if ($code >= 500) {
        return 'major_outage';
    }
    return 'unknown';
}

function map_instatus_status(string $status): string
{
    $status = strtoupper($status);
    if (in_array($status, ['UP', 'OPERATIONAL', 'RESOLVED', 'COMPLETED'], true)) {
        return 'operational';
    }
    if (contains_text($status, 'MAINTENANCE')) {
        return 'maintenance';
    }
    if (contains_text($status, 'DEGRADED') || $status === 'HASISSUES' || $status === 'INVESTIGATING' || $status === 'IDENTIFIED' || $status === 'MONITORING') {
        return 'degraded';
    }
    if (contains_text($status, 'PARTIAL') || contains_text($status, 'MINOR')) {
        return 'partial_outage';
    }
    if (contains_text($status, 'MAJOR')) {
        return 'major_outage';
    }
    return 'unknown';
}

function map_cronitor_status(string $status): string
{
    $status = strtolower($status);
    return [
        'operational' => 'operational',
        'degraded_performance' => 'degraded',
        'partial_outage' => 'partial_outage',
        'major_outage' => 'major_outage',
        'under_maintenance' => 'maintenance',
    ][$status] ?? 'unknown';
}

function map_google_status(string $status): string
{
    $status = strtoupper($status);
    return [
        'AVAILABLE' => 'operational',
        'SERVICE_INFORMATION' => 'informational',
        'SERVICE_DISRUPTION' => 'degraded',
        'SERVICE_OUTAGE' => 'major_outage',
    ][$status] ?? 'unknown';
}

function map_microsoft_status(string $status): string
{
    $status = strtolower($status);
    if (in_array($status, ['available', 'operational', 'service restored'], true)) {
        return 'operational';
    }
    if ($status === 'service degradation') {
        return 'degraded';
    }
    return 'unknown';
}

function map_uptime_com_status(int $status): string
{
    return [
        0 => 'operational',
        1 => 'degraded',
        2 => 'partial_outage',
        3 => 'major_outage',
    ][$status] ?? 'unknown';
}

function map_uptimerobot_status($statusClass): string
{
    $statusClass = strtolower((string) $statusClass);
    if (in_array($statusClass, ['success', 'up'], true)) {
        return 'operational';
    }
    if (in_array($statusClass, ['warning', 'degraded'], true)) {
        return 'degraded';
    }
    if (in_array($statusClass, ['danger', 'down', 'error'], true)) {
        return 'major_outage';
    }
    if (in_array($statusClass, ['paused', 'secondary'], true)) {
        return 'informational';
    }
    return 'unknown';
}

function map_aws_health_status($status): string
{
    $status = (int) $status;
    if ($status === 0) {
        return 'operational';
    }
    if ($status === 1) {
        return 'degraded';
    }
    if ($status === 2) {
        return 'partial_outage';
    }
    if ($status >= 3) {
        return 'major_outage';
    }
    return 'unknown';
}

function aws_health_status_label($status): string
{
    return [
        0 => 'Operational',
        1 => 'Service impact',
        2 => 'Service degradation',
        3 => 'Service disruption',
    ][(int) $status] ?? 'Unknown';
}

function aws_health_event_name(array $event): string
{
    $summary = trim((string) ($event['summary'] ?? 'AWS Health event'));
    $region = trim((string) ($event['region_name'] ?? ''));
    $name = aws_health_status_label($event['status'] ?? '') . ': ' . $summary;
    return $region === '' ? $name : $name . ' (' . $region . ')';
}

function aws_health_timestamp($value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    if (is_numeric($value)) {
        return gmdate('c', (int) $value);
    }
    $time = strtotime((string) $value);
    return $time !== false ? gmdate('c', $time) : null;
}

function latest_aws_health_log($logs): array
{
    if (!is_array($logs)) {
        return [];
    }
    $items = array_values(array_filter($logs, 'is_array'));
    if (!$items) {
        return [];
    }
    usort($items, static function (array $a, array $b): int {
        return (int) ($b['timestamp'] ?? 0) <=> (int) ($a['timestamp'] ?? 0);
    });
    return $items[0];
}

function aws_health_affected_components($affected): array
{
    if (!is_array($affected)) {
        return [];
    }

    $components = [];
    foreach ($affected as $key => $item) {
        if (!is_array($item)) {
            continue;
        }
        $components[] = normalize_component(
            (string) ($item['service_name'] ?? $key),
            map_aws_health_status($item['current'] ?? ($item['status'] ?? ($item['max'] ?? ''))),
            null,
            ['id' => (string) $key]
        );
    }
    return $components;
}

function uptimerobot_monitor_description(array $monitor): string
{
    $parts = [];
    if (!empty($monitor['type'])) {
        $parts[] = 'Type: ' . $monitor['type'] . '.';
    }
    foreach ([
        'Current uptime' => $monitor['ratio']['ratio'] ?? null,
        '30d uptime' => $monitor['30dRatio']['ratio'] ?? null,
        '90d uptime' => $monitor['90dRatio']['ratio'] ?? null,
    ] as $label => $ratio) {
        if ($ratio !== null && $ratio !== '') {
            $parts[] = $label . ': ' . $ratio . '%.';
        }
    }
    if (is_array($monitor['lastDowntime'] ?? null) && !empty($monitor['lastDowntime']['dateTime'])) {
        $parts[] = 'Last downtime: ' . $monitor['lastDowntime']['dateTime'] . '.';
    }
    return clean_text(implode(' ', $parts));
}

function severity_for_status(string $status): int
{
    return [
        'operational' => 0,
        'informational' => 1,
        'maintenance' => 1,
        'degraded' => 2,
        'partial_outage' => 3,
        'major_outage' => 4,
        'unknown' => 5,
    ][$status] ?? 5;
}

function status_label(string $status): string
{
    return [
        'operational' => 'Operational',
        'informational' => 'Informational',
        'maintenance' => 'Maintenance',
        'degraded' => 'Degraded performance',
        'partial_outage' => 'Partial outage',
        'major_outage' => 'Major outage',
        'unknown' => 'Unknown',
    ][$status] ?? 'Unknown';
}

function worst_status(array $statuses, array $components = [], array $incidents = [], array $maintenance = []): string
{
    $worst = 'operational';
    foreach ($statuses as $status) {
        if (severity_for_status((string) $status) > severity_for_status($worst)) {
            $worst = (string) $status;
        }
    }
    foreach ($components as $component) {
        if (severity_for_status($component['status'] ?? 'unknown') > severity_for_status($worst)) {
            $worst = $component['status'];
        }
        foreach (($component['children'] ?? []) as $child) {
            if (severity_for_status($child['status'] ?? 'unknown') > severity_for_status($worst)) {
                $worst = $child['status'];
            }
        }
    }
    foreach (array_merge($incidents, $maintenance) as $item) {
        $candidate = status_from_severity((int) ($item['severity'] ?? 0));
        if (severity_for_status($candidate) > severity_for_status($worst)) {
            $worst = $candidate;
        }
    }
    return $worst;
}

function status_from_severity(int $severity): string
{
    if ($severity >= 5) {
        return 'unknown';
    }
    if ($severity === 4) {
        return 'major_outage';
    }
    if ($severity === 3) {
        return 'partial_outage';
    }
    if ($severity === 2) {
        return 'degraded';
    }
    if ($severity === 1) {
        return 'informational';
    }
    return 'operational';
}

function latest_incident_update(array $updates): array
{
    if (!$updates) {
        return [];
    }
    usort($updates, static function (array $a, array $b): int {
        return strtotime((string) ($b['display_at'] ?? $b['created_at'] ?? '')) <=> strtotime((string) ($a['display_at'] ?? $a['created_at'] ?? ''));
    });
    return $updates[0];
}

function latest_statusio_message(array $messages): array
{
    if (!$messages) {
        return [];
    }
    usort($messages, static function (array $a, array $b): int {
        return strtotime((string) ($b['datetime'] ?? '')) <=> strtotime((string) ($a['datetime'] ?? ''));
    });
    return $messages[0];
}

function affected_component_names(array $components): array
{
    $names = [];
    foreach ($components as $component) {
        if (is_array($component) && !empty($component['name'])) {
            $names[] = $component['name'];
        }
    }
    return array_values(array_unique($names));
}

function names_from_statusio_list(array $items): array
{
    $names = [];
    foreach ($items as $item) {
        if (is_array($item) && !empty($item['name'])) {
            $names[] = $item['name'];
        }
    }
    return array_values(array_unique($names));
}

function google_incident_is_active(array $incident): bool
{
    if (empty($incident['end'])) {
        return true;
    }
    $latestStatus = strtoupper((string) ($incident['most_recent_update']['status'] ?? ''));
    return $latestStatus !== '' && $latestStatus !== 'AVAILABLE';
}

function google_affected_products(array $incident): array
{
    $names = [];
    foreach (($incident['affected_products'] ?? []) as $product) {
        if (is_array($product) && !empty($product['title'])) {
            $names[] = $product['title'];
        }
    }
    if (!$names && !empty($incident['service_name'])) {
        $names[] = $incident['service_name'];
    }
    return array_values(array_unique($names));
}

function parse_google_components_from_html(string $html): array
{
    if (!class_exists('DOMDocument') || !class_exists('DOMXPath')) {
        return [];
    }

    $components = [];
    $previous = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $loaded = $dom->loadHTML($html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
        return [];
    }

    $xpath = new DOMXPath($dom);
    $rows = $xpath->query('//tr[contains(concat(" ", normalize-space(@class), " "), " product-row ")]');
    if (!$rows) {
        return [];
    }

    foreach ($rows as $row) {
        $nameNode = $xpath->query('.//td[contains(concat(" ", normalize-space(@class), " "), " product-name ")]', $row)->item(0);
        if (!$nameNode) {
            continue;
        }
        $name = trim(preg_replace('/\s+/', ' ', $nameNode->textContent));
        if ($name === '') {
            continue;
        }
        $status = 'unknown';
        $statusCells = $xpath->query('.//td[contains(concat(" ", normalize-space(@class), " "), " product-day ")]', $row);
        $statusNode = $statusCells && $statusCells->length > 0 ? $statusCells->item($statusCells->length - 1) : $row;
        $statusHtml = $dom->saveHTML($statusNode) ?: '';
        if (contains_text($statusHtml, 'psd__available')) {
            $status = 'operational';
        } elseif (contains_text($statusHtml, 'psd__information')) {
            $status = 'informational';
        } elseif (contains_text($statusHtml, 'psd__disruption')) {
            $status = 'degraded';
        } elseif (contains_text($statusHtml, 'psd__outage')) {
            $status = 'major_outage';
        }
        $components[] = normalize_component($name, $status, null);
    }

    return $components;
}

function parse_google_products(array $productsJson): array
{
    $items = [];
    $source = $productsJson['products'] ?? $productsJson;
    foreach ($source as $product) {
        if (!is_array($product)) {
            continue;
        }
        $name = $product['title'] ?? $product['name'] ?? $product['service_name'] ?? null;
        if ($name) {
            $items[] = normalize_component((string) $name, 'unknown', null, ['id' => $product['id'] ?? null]);
        }
    }
    return $items;
}

function parse_google_last_updated(string $html): ?string
{
    if (preg_match('/Last updated(?: time)?:\s*([^<]+?UTC)/i', $html, $matches)) {
        $timestamp = strtotime(html_entity_decode(trim($matches[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return $timestamp !== false ? gmdate('c', $timestamp) : trim($matches[1]);
    }
    return null;
}

function clean_google_update_text(string $text): string
{
    $text = preg_replace('/\*\*(.*?)\*\*/', '$1: ', $text);
    return clean_text((string) $text);
}

function clean_text(?string $text): string
{
    $text = (string) $text;
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
    $text = strip_tags($text);
    $text = preg_replace('/[ \t]+/', ' ', $text);
    $text = preg_replace('/\n{3,}/', "\n\n", $text);
    return trim((string) $text);
}

function titleize_status(string $status): string
{
    $status = trim(str_replace(['_', '-'], ' ', $status));
    return $status === '' ? '' : ucwords(strtolower($status));
}

function most_recent_datetime(array ...$collections): ?string
{
    $latest = 0;
    foreach ($collections as $items) {
        foreach ($items as $item) {
            foreach (['updated_at', 'started_at', 'ends_at'] as $key) {
                if (!empty($item[$key])) {
                    $time = strtotime((string) $item[$key]);
                    if ($time !== false && $time > $latest) {
                        $latest = $time;
                    }
                }
            }
            foreach (($item['children'] ?? []) as $child) {
                if (!empty($child['updated_at'])) {
                    $time = strtotime((string) $child['updated_at']);
                    if ($time !== false && $time > $latest) {
                        $latest = $time;
                    }
                }
            }
        }
    }
    return $latest > 0 ? gmdate('c', $latest) : null;
}

function summary_message(array $providers, array $worst): string
{
    $problemCount = 0;
    $unknownCount = 0;
    foreach ($providers as $provider) {
        if (($provider['status'] ?? '') === 'unknown') {
            $unknownCount++;
        } elseif ((int) ($provider['severity'] ?? 0) > 0) {
            $problemCount++;
        }
    }

    if ($unknownCount > 0 && $problemCount === 0) {
        return $unknownCount === 1 ? 'One provider could not be checked.' : $unknownCount . ' providers could not be checked.';
    }
    if ($problemCount === 0) {
        return 'All tracked services are operational.';
    }
    return $problemCount === 1 ? 'One tracked provider is reporting a non-operational status.' : $problemCount . ' tracked providers are reporting non-operational statuses.';
}

function contains_text(string $haystack, string $needle): bool
{
    return $needle === '' || strpos($haystack, $needle) !== false;
}
