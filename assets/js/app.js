(function () {
    "use strict";

    var POLL_INTERVAL = 60000;
    var state = {
        payload: null,
        providers: [],
        activeId: null,
        activeTab: "overview",
        search: "",
        attentionOnly: false,
        loading: false,
        timer: null,
        lastFocused: null
    };

    var els = {};

    document.addEventListener("DOMContentLoaded", init);

    function init() {
        els.summaryTitle = document.getElementById("summaryTitle");
        els.summaryMessage = document.getElementById("summaryMessage");
        els.providerCount = document.getElementById("providerCount");
        els.incidentCount = document.getElementById("incidentCount");
        els.issueCount = document.getElementById("issueCount");
        els.incidentSummaryButton = document.getElementById("incidentSummaryButton");
        els.attentionSummaryButton = document.getElementById("attentionSummaryButton");
        els.lastRefresh = document.getElementById("lastRefresh");
        els.refreshButton = document.getElementById("refreshButton");
        els.serviceSearch = document.getElementById("serviceSearch");
        els.clearAttentionFilter = document.getElementById("clearAttentionFilter");
        els.loadingState = document.getElementById("loadingState");
        els.serviceGrid = document.getElementById("serviceGrid");
        els.emptyState = document.getElementById("emptyState");
        els.modalOverlay = document.getElementById("modalOverlay");
        els.modalClose = document.getElementById("modalClose");
        els.modalTitle = document.getElementById("modalTitle");
        els.modalStatus = document.getElementById("modalStatus");
        els.modalExternalLink = document.getElementById("modalExternalLink");
        els.modalBody = document.getElementById("modalBody");
        els.incidentsOverlay = document.getElementById("incidentsOverlay");
        els.incidentsModalClose = document.getElementById("incidentsModalClose");
        els.incidentsModalTitle = document.getElementById("incidentsModalTitle");
        els.incidentsModalBody = document.getElementById("incidentsModalBody");
        els.tabs = Array.prototype.slice.call(document.querySelectorAll(".tab-button"));

        bindEvents();
        loadStatus(false);
        state.timer = window.setInterval(function () {
            loadStatus(false);
        }, POLL_INTERVAL);
    }

    function bindEvents() {
        els.refreshButton.addEventListener("click", function () {
            loadStatus(true);
        });

        els.serviceSearch.addEventListener("input", function (event) {
            state.search = event.target.value || "";
            renderCards();
        });

        els.incidentSummaryButton.addEventListener("click", openIncidentsModal);

        els.attentionSummaryButton.addEventListener("click", function () {
            state.attentionOnly = !state.attentionOnly;
            renderSummary();
            renderCards();
        });

        els.clearAttentionFilter.addEventListener("click", function () {
            state.attentionOnly = false;
            renderSummary();
            renderCards();
            els.attentionSummaryButton.focus();
        });

        els.serviceGrid.addEventListener("click", function (event) {
            var card = event.target.closest(".service-card");
            if (card) {
                openModal(card.getAttribute("data-id"));
            }
        });

        els.modalClose.addEventListener("click", closeModal);
        els.incidentsModalClose.addEventListener("click", closeIncidentsModal);
        els.modalOverlay.addEventListener("click", function (event) {
            if (event.target === els.modalOverlay) {
                closeModal();
            }
        });
        els.incidentsOverlay.addEventListener("click", function (event) {
            if (event.target === els.incidentsOverlay) {
                closeIncidentsModal();
            }
        });

        els.tabs.forEach(function (tab) {
            tab.addEventListener("click", function () {
                setActiveTab(tab.getAttribute("data-tab"));
            });
        });

        document.addEventListener("keydown", function (event) {
            var activeOverlay = getActiveOverlay();
            if (!activeOverlay) {
                return;
            }
            if (event.key === "Escape") {
                if (activeOverlay === els.incidentsOverlay) {
                    closeIncidentsModal();
                } else {
                    closeModal();
                }
                return;
            }
            if (event.key === "Tab") {
                trapFocus(event, activeOverlay);
            }
        });
    }

    function loadStatus(force) {
        if (state.loading) {
            return;
        }

        setLoading(true);
        var url = "api/status.php";
        if (force) {
            url += "?refresh=1&_=" + Date.now();
        }

        fetch(url, { cache: "no-store" })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error("HTTP " + response.status);
                }
                return response.json();
            })
            .then(function (payload) {
                state.payload = payload || {};
                state.providers = Array.isArray(state.payload.providers) ? state.payload.providers : [];
                renderAll();
                if (state.activeId) {
                    renderModal();
                }
                if (!els.incidentsOverlay.hidden) {
                    renderIncidentsModal();
                }
            })
            .catch(function (error) {
                renderFetchError(error);
            })
            .finally(function () {
                setLoading(false);
            });
    }

    function setLoading(isLoading) {
        state.loading = isLoading;
        els.refreshButton.disabled = isLoading;
        els.loadingState.hidden = !isLoading;
    }

    function renderAll() {
        renderSummary();
        renderCards();
    }

    function renderSummary() {
        var summary = state.payload && state.payload.summary ? state.payload.summary : {};
        var status = summary.status || "unknown";
        var providers = state.providers;
        var incidents = sumBy(providers, function (provider) {
            return arrayLength(provider.incidents);
        });
        var attention = providers.filter(providerNeedsAttention).length;

        els.summaryTitle.textContent = summaryTitle(status, summary.status_label);
        els.summaryMessage.textContent = summary.message || "Current service health is unavailable.";
        els.providerCount.textContent = providers.length;
        els.incidentCount.textContent = incidents;
        els.issueCount.textContent = attention;
        els.incidentSummaryButton.setAttribute("aria-label", "Open incident shortlist for " + incidents + (incidents === 1 ? " incident" : " incidents"));
        els.attentionSummaryButton.classList.toggle("is-active", state.attentionOnly);
        els.attentionSummaryButton.setAttribute("aria-pressed", state.attentionOnly ? "true" : "false");
        els.attentionSummaryButton.setAttribute("aria-label", (state.attentionOnly ? "Clear" : "Apply") + " attention filter for " + attention + (attention === 1 ? " service" : " services"));
        els.clearAttentionFilter.hidden = !state.attentionOnly;
        els.lastRefresh.textContent = state.payload && state.payload.generated_at
            ? "Updated " + formatRelative(state.payload.generated_at)
            : "Not checked yet";
    }

    function summaryTitle(status, label) {
        if (status === "operational") {
            return "All tracked services operational";
        }
        if (status === "unknown") {
            return "Some status sources need attention";
        }
        return (label || "Service issue") + " reported";
    }

    function renderCards() {
        var query = state.search.trim().toLowerCase();
        var providers = state.providers.filter(function (provider) {
            if (state.attentionOnly && !providerNeedsAttention(provider)) {
                return false;
            }
            if (!query) {
                return true;
            }
            return [
                provider.name,
                provider.description,
                provider.status_label,
                provider.source_health
            ].join(" ").toLowerCase().indexOf(query) !== -1;
        });

        els.emptyState.hidden = providers.length !== 0;
        els.emptyState.textContent = state.attentionOnly
            ? "No services needing attention match the current filter."
            : "No services match the current filter.";
        els.serviceGrid.innerHTML = providers.map(renderCard).join("");
    }

    function renderCard(provider) {
        var status = provider.status || "unknown";
        var incidents = arrayLength(provider.incidents);
        var maintenance = arrayLength(provider.maintenance);
        var sourceHealth = provider.source_health || "unknown";
        var activeCountLabel = incidents + (incidents === 1 ? " incident" : " incidents");
        if (maintenance > 0) {
            activeCountLabel += ", " + maintenance + (maintenance === 1 ? " maintenance" : " maintenance");
        }

        return [
            '<button class="service-card ' + statusClass(status) + '" type="button" data-id="' + escapeAttribute(provider.id) + '" aria-label="Open ' + escapeAttribute(provider.name) + ' status details">',
            '  <span class="card-top">',
            '    <span>',
            '      <span class="status-badge ' + statusClass(status) + '">' + escapeHtml(provider.status_label || "Unknown") + '</span>',
            '      <span class="service-name">' + escapeHtml(provider.name || "Unnamed service") + '</span>',
            '      <span class="service-description">' + escapeHtml(provider.description || "") + '</span>',
            '    </span>',
            '    <span class="status-dot" aria-hidden="true"></span>',
            '  </span>',
            '  <span class="card-meta">',
            '    <span class="meta-box"><strong>Active</strong><span>' + escapeHtml(activeCountLabel) + '</span></span>',
            '    <span class="meta-box"><strong>Checked</strong><span>' + escapeHtml(formatRelative(provider.last_checked)) + '</span></span>',
            '  </span>',
            '  <span class="card-footer">',
            '    <span>Updated ' + escapeHtml(formatRelative(provider.last_updated)) + '</span>',
            '    <span class="source-badge ' + escapeAttribute(sourceHealth) + '">' + escapeHtml(titleCase(sourceHealth)) + '</span>',
            '  </span>',
            '</button>'
        ].join("");
    }

    function openModal(id) {
        var provider = findProvider(id);
        if (!provider) {
            return;
        }

        closeIncidentsModal(false);
        state.activeId = id;
        state.activeTab = "overview";
        state.lastFocused = document.activeElement;
        els.modalOverlay.hidden = false;
        document.body.classList.add("modal-open");
        renderModal();
        window.requestAnimationFrame(function () {
            els.modalClose.focus();
        });
    }

    function closeModal() {
        state.activeId = null;
        els.modalOverlay.hidden = true;
        updateModalOpenState();
        if (state.lastFocused && typeof state.lastFocused.focus === "function") {
            state.lastFocused.focus();
        }
    }

    function openIncidentsModal() {
        closeModalWithoutFocus();
        state.lastFocused = document.activeElement;
        els.incidentsOverlay.hidden = false;
        document.body.classList.add("modal-open");
        renderIncidentsModal();
        window.requestAnimationFrame(function () {
            els.incidentsModalClose.focus();
        });
    }

    function closeIncidentsModal(restoreFocus) {
        if (restoreFocus === undefined) {
            restoreFocus = true;
        }
        els.incidentsOverlay.hidden = true;
        updateModalOpenState();
        if (restoreFocus && state.lastFocused && typeof state.lastFocused.focus === "function") {
            state.lastFocused.focus();
        }
    }

    function closeModalWithoutFocus() {
        state.activeId = null;
        els.modalOverlay.hidden = true;
        updateModalOpenState();
    }

    function updateModalOpenState() {
        document.body.classList.toggle("modal-open", !els.modalOverlay.hidden || !els.incidentsOverlay.hidden);
    }

    function getActiveOverlay() {
        if (!els.incidentsOverlay.hidden) {
            return els.incidentsOverlay;
        }
        if (!els.modalOverlay.hidden) {
            return els.modalOverlay;
        }
        return null;
    }

    function setActiveTab(tab) {
        state.activeTab = tab || "overview";
        renderModal();
        els.modalBody.scrollTop = 0;
    }

    function renderModal() {
        var provider = findProvider(state.activeId);
        if (!provider) {
            closeModal();
            return;
        }

        var status = provider.status || "unknown";
        els.modalTitle.textContent = provider.name || "Service details";
        els.modalStatus.className = "modal-status status-badge " + statusClass(status);
        els.modalStatus.textContent = provider.status_label || "Unknown";
        els.modalExternalLink.href = provider.url || "#";

        els.tabs.forEach(function (tab) {
            var active = tab.getAttribute("data-tab") === state.activeTab;
            tab.classList.toggle("is-active", active);
            tab.setAttribute("aria-selected", active ? "true" : "false");
        });

        if (state.activeTab === "components") {
            els.modalBody.innerHTML = renderComponents(provider);
        } else if (state.activeTab === "incidents") {
            els.modalBody.innerHTML = renderIncidentsAndMaintenance(provider);
        } else if (state.activeTab === "source") {
            els.modalBody.innerHTML = renderSource(provider);
        } else {
            els.modalBody.innerHTML = renderOverview(provider);
        }
    }

    function renderOverview(provider) {
        var notes = Array.isArray(provider.notes) ? provider.notes : [];
        var sourceError = provider.source_error ? [provider.source_error] : [];
        var allNotes = notes.concat(sourceError);
        var sourceHealth = provider.source_health || "unknown";

        return [
            '<div class="detail-grid">',
            '  <section class="detail-panel">',
            '    <h3>Overview</h3>',
            '    <p class="detail-copy">' + escapeHtml(provider.description || "Public service status.") + '</p>',
            '    <ul class="notes-list">' + allNotes.map(function (note) {
                return '<li>' + escapeHtml(note) + '</li>';
            }).join("") + '</ul>',
            '  </section>',
            '  <section class="detail-panel">',
            '    <h3>Current snapshot</h3>',
            '    <div class="metric-row">',
            '      <div class="metric"><strong>Components</strong><span>' + arrayLength(provider.components) + '</span></div>',
            '      <div class="metric"><strong>Incidents</strong><span>' + arrayLength(provider.incidents) + '</span></div>',
            '      <div class="metric"><strong>Maintenance</strong><span>' + arrayLength(provider.maintenance) + '</span></div>',
            '    </div>',
            '    <div class="sub-meta">',
            '      <span>Last updated: ' + escapeHtml(formatDate(provider.last_updated)) + '</span>',
            '      <span>Last checked: ' + escapeHtml(formatDate(provider.last_checked)) + '</span>',
            '      <span class="source-badge ' + escapeAttribute(sourceHealth) + '">' + escapeHtml(titleCase(sourceHealth)) + '</span>',
            '    </div>',
            '  </section>',
            '</div>'
        ].join("");
    }

    function renderComponents(provider) {
        var components = Array.isArray(provider.components) ? provider.components.slice() : [];
        if (!components.length) {
            return '<p class="muted-empty">No component-level status was published by this source.</p>';
        }

        components.sort(compareStatusThenName);
        return '<div class="list">' + components.map(renderComponent).join("") + '</div>';
    }

    function renderComponent(component) {
        var status = component.status || "unknown";
        var children = Array.isArray(component.children) ? component.children : [];
        var meta = [];
        if (component.group) {
            meta.push("Group: " + component.group);
        }
        if (component.updated_at) {
            meta.push("Updated " + formatDate(component.updated_at));
        }

        return [
            '<article class="list-item">',
            '  <div class="list-item-header">',
            '    <div>',
            '      <h3>' + escapeHtml(component.name || "Component") + '</h3>',
            meta.length ? '      <div class="sub-meta">' + meta.map(function (item) {
                return '<span>' + escapeHtml(item) + '</span>';
            }).join("") + '</div>' : "",
            component.description ? '      <p>' + escapeHtml(component.description) + '</p>' : "",
            '    </div>',
            '    <span class="status-badge ' + statusClass(status) + '">' + escapeHtml(component.status_label || "Unknown") + '</span>',
            '  </div>',
            children.length ? '<div class="child-list">' + children.map(renderChildComponent).join("") + '</div>' : "",
            '</article>'
        ].join("");
    }

    function renderChildComponent(component) {
        var status = component.status || "unknown";
        return [
            '<div class="child-row">',
            '  <span>' + escapeHtml(component.name || "Location") + '</span>',
            '  <span class="status-badge ' + statusClass(status) + '">' + escapeHtml(component.status_label || "Unknown") + '</span>',
            '</div>'
        ].join("");
    }

    function renderIncidentsAndMaintenance(provider) {
        var incidents = Array.isArray(provider.incidents) ? provider.incidents.slice() : [];
        var maintenance = Array.isArray(provider.maintenance) ? provider.maintenance.slice() : [];

        incidents.sort(compareStatusThenUpdated);
        maintenance.sort(compareStatusThenUpdated);

        return [
            '<section>',
            '  <h3 class="section-title">Active incidents</h3>',
            incidents.length ? '<div class="list">' + incidents.map(renderEventItem).join("") + '</div>' : '<p class="muted-empty">No active incidents are currently published.</p>',
            '</section>',
            '<section class="section-spaced">',
            '  <h3 class="section-title">Maintenance</h3>',
            maintenance.length ? '<div class="list">' + maintenance.map(renderEventItem).join("") + '</div>' : '<p class="muted-empty">No active or upcoming maintenance is currently published.</p>',
            '</section>'
        ].join("");
    }

    function renderIncidentsModal() {
        var providers = attentionProviders();
        var issueCount = sumBy(providers, function (provider) {
            return providerIssuePoints(provider).length;
        });

        els.incidentsModalTitle.textContent = providers.length
            ? providers.length + (providers.length === 1 ? " service needs attention" : " services need attention")
            : "Incident shortlist";

        if (!providers.length) {
            els.incidentsModalBody.innerHTML = '<p class="muted-empty">No services currently need attention.</p>';
            return;
        }

        els.incidentsModalBody.innerHTML = [
            '<div class="attention-summary-row">',
            '  <span>' + issueCount + (issueCount === 1 ? " reported item" : " reported items") + '</span>',
            '  <span>' + sumBy(providers, function (provider) { return arrayLength(provider.incidents); }) + ' active incidents</span>',
            '</div>',
            '<div class="attention-accordion-list">',
            providers.map(renderIncidentAccordion).join(""),
            '</div>'
        ].join("");
    }

    function renderIncidentAccordion(provider, index) {
        var status = provider.status || "unknown";
        var issues = providerIssuePoints(provider);
        var visibleIssues = issues.slice(0, 10);
        var hiddenCount = issues.length - visibleIssues.length;

        return [
            '<details class="attention-accordion ' + statusClass(status) + '">',
            '  <summary>',
            '    <span class="accordion-service">',
            '      <strong>' + escapeHtml(provider.name || "Unnamed service") + '</strong>',
            '      <small>' + issues.length + (issues.length === 1 ? " reported item" : " reported items") + '</small>',
            '    </span>',
            '    <span class="status-badge ' + statusClass(status) + '">' + escapeHtml(provider.status_label || "Unknown") + '</span>',
            '  </summary>',
            '  <div class="accordion-body">',
            visibleIssues.length ? '<ul class="issue-list">' + visibleIssues.map(renderIssuePoint).join("") + '</ul>' : '<p class="muted-empty">No incident details were published by this source.</p>',
            hiddenCount > 0 ? '<p class="more-issues">+' + hiddenCount + ' more reported ' + (hiddenCount === 1 ? 'item' : 'items') + '</p>' : "",
            '  </div>',
            '</details>'
        ].join("");
    }

    function renderIssuePoint(issue) {
        var status = issue.status || "unknown";
        var meta = Array.isArray(issue.meta) ? issue.meta : [];
        return [
            '<li class="issue-point ' + statusClass(status) + '">',
            '  <div class="issue-point-header">',
            '    <div>',
            '      <span class="issue-type">' + escapeHtml(issue.type || "Issue") + '</span>',
            '      <h3>' + escapeHtml(issue.title || "Reported issue") + '</h3>',
            meta.length ? '      <div class="sub-meta">' + meta.map(function (value) {
                return '<span>' + escapeHtml(value) + '</span>';
            }).join("") + '</div>' : "",
            '    </div>',
            '    <span class="status-badge ' + statusClass(status) + '">' + escapeHtml(issue.statusLabel || statusLabel(status)) + '</span>',
            '  </div>',
            issue.body ? '  <p>' + escapeHtml(issue.body) + '</p>' : "",
            issue.url ? '  <div class="sub-meta"><a href="' + escapeAttribute(issue.url) + '" target="_blank" rel="noopener noreferrer">Open event</a></div>' : "",
            '</li>'
        ].join("");
    }

    function renderEventItem(item) {
        var status = String(item.impact || "").toLowerCase() === "maintenance" ? "maintenance" : statusFromSeverity(item.severity);
        var meta = [];
        var components = Array.isArray(item.components) ? item.components : [];
        var locations = Array.isArray(item.locations) ? item.locations : [];
        if (item.started_at) {
            meta.push("Started " + formatDate(item.started_at));
        }
        if (item.ends_at) {
            meta.push("Ends " + formatDate(item.ends_at));
        }
        if (item.updated_at) {
            meta.push("Updated " + formatDate(item.updated_at));
        }
        if (components.length) {
            meta.push("Components: " + components.join(", "));
        }
        if (locations.length) {
            meta.push("Locations: " + locations.join(", "));
        }

        return [
            '<article class="list-item">',
            '  <div class="list-item-header">',
            '    <div>',
            '      <h3>' + escapeHtml(item.name || "Event") + '</h3>',
            '      <div class="sub-meta">' + meta.map(function (value) {
                return '<span>' + escapeHtml(value) + '</span>';
            }).join("") + '</div>',
            '    </div>',
            '    <span class="status-badge ' + statusClass(status) + '">' + escapeHtml(item.status || item.impact || statusLabel(status)) + '</span>',
            '  </div>',
            item.body ? '  <p>' + escapeHtml(item.body) + '</p>' : "",
            item.url ? '  <div class="sub-meta"><a href="' + escapeAttribute(item.url) + '" target="_blank" rel="noopener noreferrer">Open event</a></div>' : "",
            '</article>'
        ].join("");
    }

    function renderSource(provider) {
        var directLink = [
            '<a class="button button-secondary" href="' + escapeAttribute(provider.url || "#") + '" target="_blank" rel="noopener noreferrer">',
            '  <span class="button-icon" aria-hidden="true">',
            '    <svg viewBox="0 0 24 24" width="18" height="18" focusable="false"><path d="M14 4v2h2.6l-7.3 7.3 1.4 1.4L18 7.4V10h2V4zM5 6h6v2H7v9h9v-4h2v6H5z" fill="currentColor"></path></svg>',
            '  </span>',
            '  Open status page',
            '</a>'
        ].join("");

        if (!provider.iframe_allowed) {
            return [
                '<div class="source-panel">',
                '  <p class="detail-copy">Embedded view unavailable for this source.</p>',
                directLink,
                '</div>'
            ].join("");
        }

        return [
            '<div class="source-panel">',
            '  <div>' + directLink + '</div>',
            '  <iframe class="source-frame" title="' + escapeAttribute((provider.name || "Service") + " status page") + '" src="' + escapeAttribute(provider.url || "about:blank") + '" loading="lazy"></iframe>',
            '</div>'
        ].join("");
    }

    function trapFocus(event, overlay) {
        var focusable = Array.prototype.slice.call(overlay.querySelectorAll('a[href], button:not([disabled]), iframe, [tabindex]:not([tabindex="-1"])'));
        if (!focusable.length) {
            return;
        }
        var first = focusable[0];
        var last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }

    function renderFetchError(error) {
        els.summaryTitle.textContent = "Status dashboard unavailable";
        els.summaryMessage.textContent = "The local status API did not return current data: " + error.message;
        els.lastRefresh.textContent = "Update failed";
        els.issueCount.textContent = state.providers.length ? els.issueCount.textContent : "0";
        if (!state.providers.length) {
            els.providerCount.textContent = "0";
            els.incidentCount.textContent = "0";
            els.serviceGrid.innerHTML = "";
            els.emptyState.hidden = false;
            els.emptyState.textContent = "No cached status data is available yet.";
        }
    }

    function findProvider(id) {
        for (var i = 0; i < state.providers.length; i += 1) {
            if (state.providers[i].id === id) {
                return state.providers[i];
            }
        }
        return null;
    }

    function providerNeedsAttention(provider) {
        return Number(provider.severity || 0) > 0 || provider.source_health === "error";
    }

    function attentionProviders() {
        return state.providers.filter(providerNeedsAttention).sort(compareStatusThenName);
    }

    function providerIssuePoints(provider) {
        var issues = [];
        var sourceHealth = provider.source_health || "unknown";

        if (sourceHealth !== "live") {
            issues.push({
                type: "Source",
                title: sourceHealth === "error" ? "Status source unavailable" : "Status source " + sourceHealth,
                status: sourceHealth === "error" ? "unknown" : "informational",
                statusLabel: titleCase(sourceHealth),
                severity: sourceHealth === "error" ? 5 : 1,
                body: provider.source_error || "",
                meta: provider.last_checked ? ["Checked " + formatDate(provider.last_checked)] : [],
                url: provider.url || ""
            });
        }

        (Array.isArray(provider.incidents) ? provider.incidents : []).forEach(function (item) {
            var status = statusFromSeverity(item.severity);
            issues.push({
                type: "Incident",
                title: item.name || "Incident",
                status: status,
                statusLabel: item.status || item.impact || statusLabel(status),
                severity: Number(item.severity || severityValue(status)),
                body: item.body || "",
                meta: eventMeta(item),
                url: item.url || ""
            });
        });

        (Array.isArray(provider.maintenance) ? provider.maintenance : []).forEach(function (item) {
            if (Number(item.severity || 0) <= 0) {
                return;
            }
            issues.push({
                type: "Maintenance",
                title: item.name || "Maintenance",
                status: "maintenance",
                statusLabel: item.status || "Maintenance",
                severity: Number(item.severity || 1),
                body: item.body || "",
                meta: eventMeta(item),
                url: item.url || ""
            });
        });

        (Array.isArray(provider.components) ? provider.components : []).forEach(function (component) {
            collectComponentIssues(component, issues, null);
        });

        if (!issues.length && providerNeedsAttention(provider)) {
            issues.push({
                type: "Status",
                title: provider.status_label || "Service needs attention",
                status: provider.status || "unknown",
                statusLabel: provider.status_label || "Unknown",
                severity: Number(provider.severity || severityValue(provider.status)),
                body: provider.description || "",
                meta: provider.last_updated ? ["Updated " + formatDate(provider.last_updated)] : [],
                url: provider.url || ""
            });
        }

        issues.sort(compareIssuePoints);
        return issues;
    }

    function collectComponentIssues(component, issues, parentName) {
        var status = component.status || "unknown";
        var severity = Number(component.severity || severityValue(status));
        var children = Array.isArray(component.children) ? component.children : [];
        var name = parentName ? parentName + " / " + (component.name || "Component") : (component.name || "Component");

        if (severity > 0) {
            issues.push({
                type: "Component",
                title: name,
                status: status,
                statusLabel: component.status_label || statusLabel(status),
                severity: severity,
                body: component.description || "",
                meta: componentMeta(component),
                url: ""
            });
        }

        children.forEach(function (child) {
            collectComponentIssues(child, issues, component.name || parentName);
        });
    }

    function eventMeta(item) {
        var meta = [];
        var components = Array.isArray(item.components) ? item.components : [];
        var locations = Array.isArray(item.locations) ? item.locations : [];
        if (item.started_at) {
            meta.push("Started " + formatDate(item.started_at));
        }
        if (item.ends_at) {
            meta.push("Ends " + formatDate(item.ends_at));
        }
        if (item.updated_at) {
            meta.push("Updated " + formatDate(item.updated_at));
        }
        if (components.length) {
            meta.push("Components: " + components.join(", "));
        }
        if (locations.length) {
            meta.push("Locations: " + locations.join(", "));
        }
        return meta;
    }

    function componentMeta(component) {
        var meta = [];
        if (component.group) {
            meta.push("Group: " + component.group);
        }
        if (component.updated_at) {
            meta.push("Updated " + formatDate(component.updated_at));
        }
        return meta;
    }

    function arrayLength(value) {
        return Array.isArray(value) ? value.length : 0;
    }

    function sumBy(items, mapper) {
        return items.reduce(function (total, item) {
            return total + mapper(item);
        }, 0);
    }

    function compareStatusThenName(a, b) {
        var severityDiff = Number(b.severity || 0) - Number(a.severity || 0);
        if (severityDiff !== 0) {
            return severityDiff;
        }
        return String(a.name || "").localeCompare(String(b.name || ""));
    }

    function compareStatusThenUpdated(a, b) {
        var severityDiff = Number(b.severity || 0) - Number(a.severity || 0);
        if (severityDiff !== 0) {
            return severityDiff;
        }
        return dateValue(b.updated_at || b.started_at) - dateValue(a.updated_at || a.started_at);
    }

    function compareIssuePoints(a, b) {
        var severityDiff = Number(b.severity || 0) - Number(a.severity || 0);
        if (severityDiff !== 0) {
            return severityDiff;
        }
        return String(a.title || "").localeCompare(String(b.title || ""));
    }

    function statusFromSeverity(severity) {
        severity = Number(severity || 0);
        if (severity >= 5) {
            return "unknown";
        }
        if (severity === 4) {
            return "major_outage";
        }
        if (severity === 3) {
            return "partial_outage";
        }
        if (severity === 2) {
            return "degraded";
        }
        if (severity === 1) {
            return "informational";
        }
        return "operational";
    }

    function severityValue(status) {
        return {
            operational: 0,
            informational: 1,
            maintenance: 1,
            degraded: 2,
            partial_outage: 3,
            major_outage: 4,
            unknown: 5
        }[status] || 0;
    }

    function statusLabel(status) {
        var labels = {
            operational: "Operational",
            informational: "Informational",
            maintenance: "Maintenance",
            degraded: "Degraded performance",
            partial_outage: "Partial outage",
            major_outage: "Major outage",
            unknown: "Unknown"
        };
        return labels[status] || "Unknown";
    }

    function statusClass(status) {
        return "status-" + String(status || "unknown").replace(/[^a-z0-9_]+/g, "_");
    }

    function titleCase(value) {
        value = String(value || "unknown").replace(/[_-]+/g, " ");
        return value.replace(/\w\S*/g, function (part) {
            return part.charAt(0).toUpperCase() + part.slice(1).toLowerCase();
        });
    }

    function formatDate(value) {
        if (!value) {
            return "Not reported";
        }
        var date = new Date(value);
        if (Number.isNaN(date.getTime())) {
            return String(value);
        }
        return date.toLocaleString(undefined, {
            month: "short",
            day: "numeric",
            hour: "2-digit",
            minute: "2-digit",
            timeZoneName: "short"
        });
    }

    function formatRelative(value) {
        if (!value) {
            return "not reported";
        }
        var date = new Date(value);
        if (Number.isNaN(date.getTime())) {
            return String(value);
        }
        var diff = Date.now() - date.getTime();
        var future = diff < 0;
        var seconds = Math.round(Math.abs(diff) / 1000);
        var units = [
            ["day", 86400],
            ["hour", 3600],
            ["minute", 60]
        ];
        if (seconds < 45) {
            return future ? "soon" : "just now";
        }
        for (var i = 0; i < units.length; i += 1) {
            var unit = units[i][0];
            var amount = Math.floor(seconds / units[i][1]);
            if (amount >= 1) {
                return future
                    ? "in " + amount + " " + unit + (amount === 1 ? "" : "s")
                    : amount + " " + unit + (amount === 1 ? "" : "s") + " ago";
            }
        }
        return future ? "in less than a minute" : "less than a minute ago";
    }

    function dateValue(value) {
        var date = new Date(value || 0);
        return Number.isNaN(date.getTime()) ? 0 : date.getTime();
    }

    function escapeHtml(value) {
        return String(value == null ? "" : value)
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    function escapeAttribute(value) {
        return escapeHtml(value);
    }
}());
