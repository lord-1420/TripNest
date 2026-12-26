/* ==========================================================================
   TripNest — Static & Editorial Pages (Plan, About, Contact, Credits, Legal)
   Pure Vanilla JS
   ========================================================================== */
(function () {
  const Store = window.TripNestStore;
  const UI = window.TripNestUI;

  document.addEventListener("DOMContentLoaded", () => {
    const page = document.body.dataset.page || "";
    UI.mountHeader({ active: page === "plan" ? "plan" : "", overlay: false });
    UI.mountFooter();

    if (page === "plan") initPlanPage();
    if (page === "about") initAboutPage();
    if (page === "credits") initCreditsPage();
  });

  /* ---------------- Plan a Trip ---------------- */
  async function initPlanPage() {
    initEstimator();
    renderGuide();
    await Store.ready;
    if (!Store.getSession()) return;
    document.querySelectorAll("[data-plan-cta]").forEach((link) => {
      link.setAttribute("href", "dashboard.html?tab=new-trip");
    });
  }

  async function initEstimator() {
    const form = document.getElementById("estimate-form");
    const result = document.getElementById("estimate-result");
    const destination = document.getElementById("estimate-dest");
    const destinations = await Store.listDestinations({ sort: "az" });
    destination.innerHTML =
      '<option value="">Anywhere in Ghana</option>' +
      destinations.map((d) => `<option value="${d.id}">${UI.esc(d.name)} (${UI.esc(d.region)})</option>`).join("");

    let latest = 0;
    async function estimate() {
      const request = ++latest;
      const values = Object.fromEntries(new FormData(form));
      result.setAttribute("aria-busy", "true");
      const answer = await Store.estimateBudget(values);
      if (request !== latest) return;
      result.removeAttribute("aria-busy");
      if (!answer) {
        UI.showError(result, Store.lastError, estimate);
        return;
      }
      const place = destinations.find((d) => String(d.id) === values.destinationId);
      renderEstimate(result, answer, place);
    }

    form.addEventListener("submit", (e) => {
      e.preventDefault();
      estimate();
    });
    estimate(); // start with an example, using the values already in the form
  }

  function renderEstimate(el, e, place) {
    const rows = [
      { key: "accommodation", label: "Accommodation", note: `${e.rooms} ${UI.pluralise(e.rooms, "room")} × ${e.nights} ${UI.pluralise(e.nights, "night")} at ${UI.cedis(e.price_per_night)}` },
      { key: "food", label: "Food", note: `${e.days} days` },
      { key: "transport", label: "Transport", note: `${e.days} days` },
      { key: "activities", label: "Activities", note: `${e.days} days` },
    ];
    const share = (key) => (e.total ? (e.costs[key] / e.total) * 100 : 0);
    el.innerHTML = `
      <p class="eyebrow">${UI.esc(place ? place.name : "Anywhere in Ghana")} · ${e.nights} ${UI.pluralise(e.nights, "night")} · ${
      e.travellers
    } ${UI.pluralise(e.travellers, "traveller")}</p>
      <p class="estimate-total">${UI.cedis(e.total, true)}</p>
      <p class="text-sm text-muted">${UI.cedis(e.per_person, true)} per person</p>
      <div class="budget-bar" aria-hidden="true">
        ${rows.map((r) => `<span class="cost-${r.key}" style="width:${share(r.key)}%"></span>`).join("")}
      </div>
      <dl class="info-dl estimate-rows">
        ${rows
          .map(
            (r) => `
          <div>
            <dt><span class="cost-dot cost-${r.key}" aria-hidden="true"></span>${r.label}<small>${UI.esc(r.note)}</small></dt>
            <dd>${UI.cedis(e.costs[r.key], true)}</dd>
          </div>`
          )
          .join("")}
      </dl>
      <p class="text-xs text-muted mt-3">
        ${
          e.price_source === "destination"
            ? "The nightly rate comes from the stays listed at this destination."
            : place
              ? "The nightly rate comes from stays across Ghana, because no matching stay is listed at this destination."
              : "The nightly rate comes from stays across Ghana."
        }
        Food, transport and activities use typical daily amounts. Treat this as a guide, not a quote.
      </p>
      <a href="dashboard.html?tab=new-trip${place ? `&destination=${encodeURIComponent(place.slug)}` : ""}" class="btn btn-primary btn-sm mt-4">Start this trip</a>`;
  }

  async function renderGuide() {
    const el = document.getElementById("plan-tips");
    const guide = await Store.guide();
    if (!guide.tips.length) {
      document.getElementById("plan-tips-section").classList.add("hidden");
      return;
    }
    el.innerHTML = guide.tips
      .map(
        (tip) => `
        <div class="info-card">
          <h3>${UI.esc(tip.title)}</h3>
          <p class="text-sm text-muted mt-2">${UI.esc(tip.body || "")}</p>
        </div>`
      )
      .join("");
  }

  /* ---------------- About ---------------- */
  async function initAboutPage() {
    const stats = await Store.publicStats();
    const show = (name, value) =>
      document.querySelectorAll(`[data-stat-${name}]`).forEach((el) => {
        el.textContent = value;
      });
    if (!stats) {
      document.getElementById("about-stats").classList.add("hidden");
      return;
    }
    show("destinations", stats.destinations);
    show("experiences", stats.experiences);
    show("gems", stats.hiddenGems);
    show("stays", stats.stays);
    show("regions", stats.regions);
  }

  /* ---------------- Photo Credits ---------------- */
  function initCreditsPage() {
    const listEl = document.getElementById("credits-list");
    const countEl = document.getElementById("credits-count");
    if (!listEl) return;
    const credits = window.TRIPNEST_CREDITS || [];
    if (countEl) countEl.textContent = `${credits.length} images`;

    listEl.innerHTML = credits
      .map(
        (c) => `
        <li class="data-list-row" style="align-items:flex-start">
          <img src="${UI.thumb(c.file)}" alt="" style="width:80px;height:56px;border-radius:10px;object-fit:cover;flex-shrink:0" loading="lazy" />
          <div style="flex:1;min-width:180px">
            <p class="fw-600 text-sm text-forest">${UI.esc(c.title || c.slug)}</p>
            <p class="text-xs text-muted">${UI.esc(c.artist || "Author unknown")}${c.license ? ` · ${UI.esc(c.license)}` : ""}</p>
            ${c.description ? `<p class="text-xs text-muted mt-1" style="opacity:0.8">${UI.esc(c.description)}</p>` : ""}
          </div>
          <div style="display:flex;flex-direction:column;align-items:flex-end;gap:0.25rem;font-size:0.74rem">
            ${
              c.sourcePage
                ? `<a href="${UI.esc(c.sourcePage)}" target="_blank" rel="noopener noreferrer" class="link-underline">Source</a>`
                : ""
            }
            ${
              c.licenseUrl
                ? `<a href="${UI.esc(c.licenseUrl)}" target="_blank" rel="noopener noreferrer" class="text-muted" style="text-decoration:underline">Licence</a>`
                : ""
            }
          </div>
        </li>`
      )
      .join("");
  }
})();
