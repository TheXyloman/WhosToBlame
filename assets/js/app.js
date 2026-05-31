(function () {
    "use strict";

    var POLL_INTERVAL = 60000;
    var state = {
        payload: null,
        providers: [],
        activeId: null,
        activeTab: "overview",
        search: "",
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
        els.lastRefresh = document.getElementById("lastRefresh");
        els.refreshButton = document.getElementById("refreshButton");
        els.serviceSearch = document.getElementById("serviceSearch");
        els.loadingState = document.getElementById("loadingState");
        els.serviceGrid = document.getElementById("serviceGrid");
        els.emptyState = document.getElementById("emptyState");
        els.modalOverlay = document.getElementById("modalOverlay");
        els.modalClose = document.getElementById("modalClose");
        els.modalTitle = document.getElementById("modalTitle");
        els.modalStatus = document.getElementById("modalStatus");
        els.modalExternalLink = document.getElementById("modalExternalLink");
        els.modalBody = document.getElementById("modalBody");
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

        els.serviceGrid.addEventListener("click", function (event) {
            var card = event.target.closest(".service-card");
            if (card) {
                openModal(card.getAttribute("data-id"));
            }
        });

        els.modalClose.addEventListener("click", closeModal);
        els.modalOverlay.addEventListener("click", function (event) {
            if (event.target === els.modalOverlay) {
                closeModal();
            }
        });

        els.tabs.forEach(function (tab) {
            tab.addEventListener("click", function () {
                setActiveTab(tab.getAttribute("data-tab"));
            });
        });

        document.addEventListener("keydown", function (event) {
            if (els.modalOverlay.hidden) {
                return;
            }
            if (event.key === "Escape") {
                closeModal();
                return;
            }
            if (event.key === "Tab") {
                trapFocus(event);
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
        var attention = providers.filter(function (provider) {
            return Number(provider.severity || 0) > 0 || provider.source_health === "error";
        }).length;

        els.summaryTitle.textContent = summaryTitle(status, summary.status_label);
        els.summaryMessage.textContent = summary.message || "Current service health is unavailable.";
        els.providerCount.textContent = providers.length;
        els.incidentCount.textContent = incidents;
        els.issueCount.textContent = attention;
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
        document.body.classList.remove("modal-open");
        if (state.lastFocused && typeof state.lastFocused.focus === "function") {
            state.lastFocused.focus();
        }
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

    function trapFocus(event) {
        var focusable = Array.prototype.slice.call(els.modalOverlay.querySelectorAll('a[href], button:not([disabled]), iframe, [tabindex]:not([tabindex="-1"])'));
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
