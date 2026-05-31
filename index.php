<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Who's To Blame Status Dashboard</title>
    <meta name="description" content="One dashboard for the current status of key cloud and security services.">
    <link rel="icon" href="Icons/web/favicon.ico">
    <link rel="apple-touch-icon" href="Icons/web/apple-touch-icon.png">
    <link rel="stylesheet" href="assets/css/app.css">
</head>
<body>
    <header class="site-header">
        <div class="brand-lockup">
            <img src="Icons/web/icon-192.png" alt="" class="brand-mark">
            <div>
                <h1>
                    <span>Who's To Blame</span>
                    <a class="heading-info-link" href="https://github.com/TheXyloman/WhosToBlame" target="_blank" rel="noopener noreferrer" aria-label="Open GitHub project TheXyloman/WhosToBlame" title="Open GitHub project: TheXyloman/WhosToBlame">
                        <svg viewBox="0 0 24 24" width="18" height="18" focusable="false" aria-hidden="true">
                            <path d="M11 10h2v7h-2zm0-3h2v2h-2z" fill="currentColor"></path>
                            <path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 18a8 8 0 1 1 0-16 8 8 0 0 1 0 16z" fill="currentColor"></path>
                        </svg>
                    </a>
                </h1>
                <p>Service status dashboard</p>
            </div>
        </div>
        <div class="header-actions">
            <span id="lastRefresh" class="last-refresh">Not checked yet</span>
            <button id="refreshButton" class="button button-primary" type="button">
                <span class="button-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="18" height="18" focusable="false">
                        <path d="M17.7 6.3A8 8 0 1 0 20 12h-2a6 6 0 1 1-1.8-4.3L13 11h8V3z" fill="currentColor"></path>
                    </svg>
                </span>
                Refresh
            </button>
        </div>
    </header>

    <main class="page-shell">
        <section class="summary-band" aria-live="polite">
            <div>
                <p class="eyebrow">Overall status</p>
                <h2 id="summaryTitle">Checking services</h2>
                <p id="summaryMessage">Fetching current public service health.</p>
            </div>
            <div class="summary-stats" aria-label="Status summary">
                <div class="summary-stat">
                    <span id="providerCount">0</span>
                    <small>Providers</small>
                </div>
                <button id="incidentSummaryButton" class="summary-stat summary-stat-button" type="button" aria-haspopup="dialog">
                    <span id="incidentCount">0</span>
                    <small>Incidents</small>
                </button>
                <button id="attentionSummaryButton" class="summary-stat summary-stat-button" type="button" aria-pressed="false">
                    <span id="issueCount">0</span>
                    <small>Attention</small>
                </button>
            </div>
        </section>

        <section class="toolbar" aria-label="Dashboard tools">
            <div class="toolbar-filters">
                <label class="search-field">
                    <span class="search-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" focusable="false">
                            <path d="m21 19.6-5.1-5.1a7 7 0 1 0-1.4 1.4L19.6 21zM5 10a5 5 0 1 1 10 0 5 5 0 0 1-10 0z" fill="currentColor"></path>
                        </svg>
                    </span>
                    <input id="serviceSearch" type="search" placeholder="Filter services" autocomplete="off">
                </label>
                <button id="clearAttentionFilter" class="filter-chip" type="button" hidden>
                    Attention only
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div id="loadingState" class="loading-state" hidden>
                <span class="spinner" aria-hidden="true"></span>
                Updating
            </div>
        </section>

        <section id="serviceGrid" class="service-grid" aria-label="Tracked services"></section>
        <p id="emptyState" class="empty-state" hidden>No services match the current filter.</p>
    </main>

    <div id="modalOverlay" class="modal-overlay" hidden>
        <section class="modal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
            <header class="modal-header">
                <div>
                    <p id="modalStatus" class="modal-status"></p>
                    <h2 id="modalTitle"></h2>
                </div>
                <button id="modalClose" class="icon-button" type="button" aria-label="Close details">
                    <svg viewBox="0 0 24 24" width="22" height="22" focusable="false">
                        <path d="m6.4 5 5.6 5.6L17.6 5 19 6.4 13.4 12l5.6 5.6-1.4 1.4-5.6-5.6L6.4 19 5 17.6l5.6-5.6L5 6.4z" fill="currentColor"></path>
                    </svg>
                </button>
            </header>

            <div class="modal-actions">
                <a id="modalExternalLink" class="button button-secondary" target="_blank" rel="noopener noreferrer">
                    <span class="button-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="18" height="18" focusable="false">
                            <path d="M14 4v2h2.6l-7.3 7.3 1.4 1.4L18 7.4V10h2V4zM5 6h6v2H7v9h9v-4h2v6H5z" fill="currentColor"></path>
                        </svg>
                    </span>
                    Open status page
                </a>
            </div>

            <nav class="tabs" role="tablist" aria-label="Service details">
                <button class="tab-button is-active" type="button" role="tab" aria-selected="true" data-tab="overview">Overview</button>
                <button class="tab-button" type="button" role="tab" aria-selected="false" data-tab="components">Components</button>
                <button class="tab-button" type="button" role="tab" aria-selected="false" data-tab="incidents">Incidents</button>
                <button class="tab-button" type="button" role="tab" aria-selected="false" data-tab="source">Source Page</button>
            </nav>

            <div id="modalBody" class="modal-body" tabindex="-1"></div>
        </section>
    </div>

    <div id="incidentsOverlay" class="modal-overlay" hidden>
        <section class="modal incidents-modal" role="dialog" aria-modal="true" aria-labelledby="incidentsModalTitle">
            <header class="modal-header">
                <div>
                    <p class="modal-status">Attention summary</p>
                    <h2 id="incidentsModalTitle">Incident shortlist</h2>
                </div>
                <button id="incidentsModalClose" class="icon-button" type="button" aria-label="Close incident shortlist">
                    <svg viewBox="0 0 24 24" width="22" height="22" focusable="false">
                        <path d="m6.4 5 5.6 5.6L17.6 5 19 6.4 13.4 12l5.6 5.6-1.4 1.4-5.6-5.6L6.4 19 5 17.6l5.6-5.6L5 6.4z" fill="currentColor"></path>
                    </svg>
                </button>
            </header>
            <div id="incidentsModalBody" class="modal-body" tabindex="-1"></div>
        </section>
    </div>

    <noscript>
        <p class="noscript">JavaScript is required to display live service status.</p>
    </noscript>

    <script src="assets/js/app.js" defer></script>
</body>
</html>
