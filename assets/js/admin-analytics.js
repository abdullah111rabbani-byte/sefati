(() => {
  "use strict";

  const loginView = document.getElementById("loginView");
  const dashboard = document.getElementById("dashboard");
  const loginForm = document.getElementById("loginForm");
  const loginError = document.getElementById("loginError");
  const offlineNotice = document.getElementById("offlineNotice");
  let refreshTimer;
  let csrfToken = "";

  async function api(path, options = {}) {
    const response = await fetch(path, {
      credentials: "same-origin",
      headers: { Accept: "application/json", ...(options.headers || {}) },
      ...options
    });
    if (response.status === 401) {
      showLogin();
      throw new Error("Authentication required");
    }
    const payload = await response.json().catch(() => null);
    if (!response.ok) throw new Error(payload?.error || `Request failed (${response.status})`);
    return payload;
  }

  function showLogin() {
    clearInterval(refreshTimer);
    dashboard.hidden = true;
    loginView.hidden = false;
  }

  function showDashboard() {
    loginView.hidden = true;
    dashboard.hidden = false;
  }

  loginForm.addEventListener("submit", async event => {
    event.preventDefault();
    loginError.hidden = true;
    const submitButton = loginForm.querySelector("button");
    submitButton.disabled = true;
    try {
      const login = await api("api/analytics.php?action=login", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(Object.fromEntries(new FormData(loginForm)))
      });
      csrfToken = login.csrf;
      showDashboard();
      await refreshDashboard();
      refreshTimer = setInterval(refreshDashboard, 30000);
    } catch (error) {
      loginError.textContent = error.message;
      loginError.hidden = false;
    } finally {
      submitButton.disabled = false;
    }
  });

  document.getElementById("logoutBtn").addEventListener("click", async () => {
    try {
      await api("api/analytics.php?action=logout", {
        method: "POST",
        headers: { "X-CSRF-TOKEN": csrfToken }
      });
    } catch (_) {}
    csrfToken = "";
    showLogin();
  });

  function setText(id, value) {
    document.getElementById(id).textContent = value;
  }

  function formatNumber(value) {
    return new Intl.NumberFormat(undefined, { maximumFractionDigits: 0 }).format(value);
  }

  function escapeHtml(value) {
    const element = document.createElement("span");
    element.textContent = String(value ?? "");
    return element.innerHTML;
  }

  function percent(value) {
    return `${Number(value || 0).toFixed(1)}%`;
  }

  function dateBounds() {
    const preset = document.getElementById("rangePreset").value;
    const now = new Date();
    const end = now.toISOString().slice(0, 10);
    if (preset === "custom") {
      return { from: document.getElementById("dateFrom").value, to: document.getElementById("dateTo").value };
    }
    const days = preset === "7d" ? 7 : preset === "90d" ? 90 : 30;
    const start = new Date(now);
    start.setDate(start.getDate() - days + 1);
    return { from: start.toISOString().slice(0, 10), to: end };
  }

  async function refreshDashboard() {
    const bounds = dateBounds();
    if (!bounds.from || !bounds.to) return;
    try {
      const params = new URLSearchParams({ action: "dashboard", from: bounds.from, to: bounds.to });
      const data = await api(`api/analytics.php?${params}`);
      offlineNotice.hidden = true;
      render(data);
    } catch (error) {
      if (error.message !== "Authentication required") {
        offlineNotice.textContent = `Analytics API unavailable: ${error.message}`;
        offlineNotice.hidden = false;
      }
    }
  }

  function render(data) {
    setText("totalVisitors", formatNumber(data.summary.total_visitors));
    setText("uniqueVisitors", formatNumber(data.summary.unique_visitors));
    setText("totalLeads", formatNumber(data.summary.total_leads));
    setText("successfulLeads", `${formatNumber(data.summary.successful_leads)} successful`);
    setText("conversionRate", percent(data.summary.conversion_rate));
    setText("todayTraffic", formatNumber(data.periods.today));
    setText("weekTraffic", formatNumber(data.periods.week));
    setText("monthTraffic", formatNumber(data.periods.month));
    setText("leadCount", `${formatNumber(data.leads.length)} records`);

    renderServices(data.services);
    renderChart(data.series);
    renderLeads(data.leads);
  }

  function renderServices(items) {
    const max = Math.max(1, ...items.map(item => item.count));
    document.getElementById("serviceTraffic").innerHTML = items.slice(0, 5).map(item => `
      <div class="service-row"><span>${escapeHtml(item.name)}</span><strong>${formatNumber(item.count)}</strong>
      <i aria-hidden="true" style="--width:${item.count / max * 100}%"></i></div>`).join("");
  }

  function renderLeads(leads) {
    const body = document.getElementById("leadsBody");
    body.innerHTML = leads.length ? leads.map(lead => {
      const email = lead.email || "No email";
      const phone = lead.phone || "No phone";
      return `<tr>
        <td>${escapeHtml(lead.name)}</td>
        <td><a class="contact-link" href="mailto:${encodeURI(email)}">${escapeHtml(email)}</a><br><small>${escapeHtml(phone)}</small></td>
        <td>${escapeHtml(lead.service)}</td>
        <td>${escapeHtml(lead.marketplace)}</td>
        <td><span class="status">${escapeHtml(lead.status)}</span></td>
        <td>${escapeHtml(lead.created_at)}</td>
      </tr>`;
    }).join("") : `<tr><td colspan="6">No submissions in this period.</td></tr>`;
  }

  function renderChart(series) {
    const canvas = document.getElementById("trafficChart");
    const context = canvas.getContext("2d");
    const ratio = window.devicePixelRatio || 1;
    const rect = canvas.getBoundingClientRect();
    canvas.width = rect.width * ratio;
    canvas.height = rect.height * ratio;
    context.setTransform(ratio, 0, 0, ratio, 0, 0);
    const width = rect.width;
    const height = rect.height;
    context.clearRect(0, 0, width, height);
    if (!series.length) return;

    const padding = { left: 42, right: 12, top: 12, bottom: 32 };
    const plotWidth = width - padding.left - padding.right;
    const plotHeight = height - padding.top - padding.bottom;
    const maximum = Math.max(1, ...series.map(point => point.count));

    context.strokeStyle = "#edf0f5";
    context.fillStyle = "#8b92a6";
    context.font = "10px Segoe UI";
    context.textAlign = "right";
    for (let index = 0; index <= 4; index++) {
      const y = padding.top + plotHeight * index / 4;
      context.beginPath(); context.moveTo(padding.left, y); context.lineTo(width - padding.right, y); context.stroke();
      context.fillText(String(Math.round(maximum * (4 - index) / 4)), padding.left - 8, y + 3);
    }

    const points = series.map((point, index) => ({
      x: padding.left + (series.length === 1 ? plotWidth / 2 : plotWidth * index / (series.length - 1)),
      y: padding.top + plotHeight - (point.count / maximum * plotHeight)
    }));
    const gradient = context.createLinearGradient(0, padding.top, 0, height - padding.bottom);
    gradient.addColorStop(0, "rgba(0,168,201,.24)"); gradient.addColorStop(1, "rgba(0,168,201,0)");
    context.beginPath(); context.moveTo(points[0].x, height - padding.bottom);
    points.forEach(point => context.lineTo(point.x, point.y));
    context.lineTo(points.at(-1).x, height - padding.bottom); context.closePath(); context.fillStyle = gradient; context.fill();

    context.beginPath(); points.forEach((point, index) => index ? context.lineTo(point.x, point.y) : context.moveTo(point.x, point.y));
    context.strokeStyle = "#00a8c9"; context.lineWidth = 2; context.stroke();
    points.forEach(point => { context.beginPath(); context.arc(point.x, point.y, 3, 0, Math.PI * 2); context.fillStyle = "#fff"; context.fill(); context.stroke(); });

    context.fillStyle = "#8b92a6"; context.textAlign = "center";
    const labelEvery = Math.max(1, Math.ceil(series.length / 6));
    series.forEach((point, index) => {
      if (index % labelEvery === 0 || index === series.length - 1) context.fillText(point.date.slice(5), points[index].x, height - 10);
    });
  }

  document.getElementById("rangePreset").addEventListener("change", event => {
    document.getElementById("customRange").hidden = event.target.value !== "custom";
    refreshDashboard();
  });
  document.getElementById("dateFrom").addEventListener("change", refreshDashboard);
  document.getElementById("dateTo").addEventListener("change", refreshDashboard);
  document.getElementById("refreshBtn").addEventListener("click", refreshDashboard);
  window.addEventListener("resize", refreshDashboard);

  api("api/analytics.php?action=session")
    .then(session => {
      csrfToken = session.csrf || "";
      showDashboard();
      refreshDashboard();
      refreshTimer = setInterval(refreshDashboard, 30000);
    })
    .catch(() => showLogin());
})();
