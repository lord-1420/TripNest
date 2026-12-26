/* ==========================================================================
   TripNest — Homepage Controller (Pure Vanilla JS)
   ========================================================================== */
(function () {
  const Store = window.TripNestStore;
  const UI = window.TripNestUI;

  const SCENES = [
    { asset: "cape-coast", label: "Cape Coast Castle", region: "Central Region" },
    { asset: "accra-shore", label: "Accra Coastline", region: "Greater Accra" },
    { asset: "peduase", label: "Peduase Hills", region: "Eastern Region" },
  ];

  const POPULAR = ["Accra", "Cape Coast", "Kumasi", "Aburi", "Mole"];

  // Loads one part of the page: placeholder first, then the cards or an error.
  async function fillSection(id, load, render) {
    const el = document.getElementById(id);
    if (!el) return;
    el.innerHTML = '<p class="section-loading" role="status">Loading…</p>';
    const items = await load();
    if (items.length) {
      el.innerHTML = render(items);
      UI.initReveal();
    } else if (Store.lastError) {
      UI.showError(el, Store.lastError, () => fillSection(id, load, render));
    } else {
      el.innerHTML = UI.messageHtml("Nothing here yet", "There are no published places in this section at the moment.");
    }
  }

  document.addEventListener("DOMContentLoaded", () => {
    UI.mountHeader({ active: "home", overlay: true });
    UI.mountFooter();

    initHeroVideo();
    initHeroSearch();
    renderCategories();
    renderTrending();
    renderStays();
    renderHiddenGems();
    renderExperiences();
  });

  function initHeroVideo() {
    const videoEl = document.getElementById("hero-video");
    const toggleBtn = document.getElementById("hero-video-toggle");
    const indexEl = document.getElementById("hero-scene-index");
    const labelEl = document.getElementById("hero-scene-label");
    const regionEl = document.getElementById("hero-scene-region");
    const dotsEl = document.getElementById("hero-scene-dots");
    if (!videoEl || !dotsEl) return;

    let idx = 0;

    const controller = UI.attachBackgroundVideo({
      videoEl,
      toggleBtn,
      onEnded: () => setScene((idx + 1) % SCENES.length),
    });

    function renderDots() {
      dotsEl.innerHTML = SCENES.map(
        (s, i) =>
          `<button type="button" class="scene-dot ${i === idx ? "is-active" : ""}" aria-pressed="${
            i === idx
          }" aria-label="Show ${UI.esc(s.label)}" data-scene="${i}"></button>`
      ).join("");
      dotsEl.querySelectorAll("[data-scene]").forEach((btn) => {
        btn.addEventListener("click", () => setScene(Number(btn.dataset.scene)));
      });
    }

    function setScene(nextIdx) {
      idx = nextIdx;
      const s = SCENES[idx];
      if (indexEl) indexEl.textContent = `0${idx + 1}/0${SCENES.length}`;
      if (labelEl) labelEl.textContent = s.label;
      if (regionEl) regionEl.textContent = `· ${s.region}`;
      if (controller) {
        controller.setSource(`assets/videos/${s.asset}.mp4`, `assets/videos/${s.asset}.webp`);
      }
      renderDots();
    }

    setScene(0);
  }

  function initHeroSearch() {
    const select = document.getElementById("hero-interest");
    const input = document.getElementById("hero-search");
    const form = document.getElementById("hero-search-form");
    const dropdown = document.getElementById("hero-search-dropdown");
    const popWrap = document.getElementById("hero-popular");

    if (select) {
      Store.listCategories("DESTINATION").then((categories) => {
        select.innerHTML =
          '<option value="">Any interest</option>' +
          categories.map((c) => `<option value="${UI.esc(c.slug)}">${UI.esc(c.name)}</option>`).join("");
      });
    }

    if (popWrap) {
      popWrap.innerHTML =
        '<span class="popular-label">Popular</span>' +
        POPULAR.map(
          (p) =>
            `<a href="destinations.html?q=${encodeURIComponent(p)}" class="popular-chip">${UI.esc(p)}</a>`
        ).join("");
    }

    if (!input || !dropdown || !form) return;

    let suggestions = [];
    let activeIdx = -1;

    function renderDropdown() {
      if (!suggestions.length) {
        dropdown.classList.remove("is-open");
        dropdown.innerHTML = "";
        input.setAttribute("aria-expanded", "false");
        return;
      }
      dropdown.innerHTML = suggestions
        .map(
          (r, i) => `
          <a href="${UI.esc(r.href)}" id="hero-option-${i}" tabindex="-1" role="option" aria-selected="${i === activeIdx}" class="search-suggestion ${
            i === activeIdx ? "is-active" : ""
          }" data-idx="${i}">
            <span class="fw-600">${UI.esc(r.name)}</span>
            <span class="search-suggestion-meta">${UI.esc(
              r.kind === "destination" ? r.region : "Experience"
            )}</span>
          </a>`
        )
        .join("");
      dropdown.classList.add("is-open");
      input.setAttribute("aria-expanded", "true");
      if (activeIdx >= 0) input.setAttribute("aria-activedescendant", `hero-option-${activeIdx}`);
      else input.removeAttribute("aria-activedescendant");
    }

    // Wait until typing pauses, and ignore answers for an older word.
    let timer = 0;
    input.addEventListener("input", () => {
      activeIdx = -1;
      clearTimeout(timer);
      timer = setTimeout(async () => {
        const text = input.value;
        const found = await Store.searchSuggestions(text);
        if (text !== input.value) return;
        suggestions = found;
        renderDropdown();
      }, 200);
    });

    input.addEventListener("focus", () => {
      if (suggestions.length) dropdown.classList.add("is-open");
    });

    input.addEventListener("keydown", (e) => {
      if (!suggestions.length || !dropdown.classList.contains("is-open")) return;
      if (e.key === "ArrowDown") {
        e.preventDefault();
        activeIdx = (activeIdx + 1) % suggestions.length;
        renderDropdown();
      } else if (e.key === "ArrowUp") {
        e.preventDefault();
        activeIdx = activeIdx <= 0 ? suggestions.length - 1 : activeIdx - 1;
        renderDropdown();
      } else if (e.key === "Enter" && activeIdx >= 0) {
        e.preventDefault();
        window.location.href = suggestions[activeIdx].href;
      } else if (e.key === "Escape") {
        dropdown.classList.remove("is-open");
        input.setAttribute("aria-expanded", "false");
      }
    });

    document.addEventListener("mousedown", (e) => {
      if (!form.parentElement.contains(e.target)) {
        dropdown.classList.remove("is-open");
        input.setAttribute("aria-expanded", "false");
      }
    });

    form.addEventListener("submit", (e) => {
      e.preventDefault();
      const params = new URLSearchParams();
      if (input.value.trim()) params.set("q", input.value.trim());
      if (select && select.value) params.set("category", select.value);
      window.location.href = `destinations.html${params.toString() ? "?" + params.toString() : ""}`;
    });
  }

  async function renderCategories() {
    const more = document.getElementById("home-categories-more");
    const cats = await Store.listCategories("DESTINATION");

    await fillSection("home-categories-rail", async () => cats, (items) =>
      items
        .slice(0, 5)
        .map(
          (c) => `
        <a href="destinations.html?category=${encodeURIComponent(c.slug)}" class="vibe-card">
          <img src="${UI.thumb(c.image)}" alt="" loading="lazy" />
          <div class="vibe-card-grad"></div>
          <div class="vibe-card-copy">
            <h3>${UI.esc(c.name)}</h3>
            <p>${UI.esc(c.description || "")}</p>
          </div>
        </a>`
        )
        .join("")
    );

    if (more && cats.length > 5) {
      more.innerHTML =
        '<span class="eyebrow" style="margin-right:0.35rem">More interests</span>' +
        cats
          .slice(5)
          .map((c) => `<a href="destinations.html?category=${encodeURIComponent(c.slug)}">${UI.esc(c.name)}</a>`)
          .join("");
    }
  }

  function renderTrending() {
    // The API lists featured destinations first.
    const load = async () => (await Store.listDestinations({ page: 1, perPage: 6 })).items;
    fillSection("home-trending-grid", load, ([first, second, third, ...rest]) => `
      <div class="bento-lead reveal">
        ${UI.renderDestinationCard(first, { variant: "feature", fillHeight: true })}
      </div>
      <div class="bento-stack">
        ${second ? `<div class="reveal">${UI.renderDestinationCard(second, { variant: "wide", fillHeight: true })}</div>` : ""}
        ${third ? `<div class="reveal">${UI.renderDestinationCard(third, { variant: "wide", fillHeight: true })}</div>` : ""}
      </div>
      ${rest
        .slice(0, 3)
        .map((d) => `<div class="bento-third reveal">${UI.renderDestinationCard(d, { variant: "compact" })}</div>`)
        .join("")}`);
  }

  function renderStays() {
    const load = async () => (await Store.listAccommodations({ page: 1, perPage: 6, sort: "price_asc" })).items;
    fillSection("home-stays-grid", load, (stays) => stays.slice(0, 6).map((s) => UI.renderStayCard(s)).join(""));
  }

  function renderHiddenGems() {
    const load = async () => (await Store.listAttractions({ hidden: true, page: 1, perPage: 5 })).items;
    fillSection("home-gems-grid", load, ([lead, ...others]) => `
      <article class="gem-lead group">
        <a href="experience.html?slug=${encodeURIComponent(lead.slug)}" style="display:block">
          <div class="media media-zoom gem-lead-media">
            <img src="${UI.thumb(lead.image)}" alt="${UI.esc(lead.name)}, ${UI.esc(lead.region)}" loading="lazy" />
          </div>
          <div class="gem-lead-meta">
            <span class="gold">${UI.esc(lead.region)}</span>
            <span aria-hidden="true">·</span>
            <span>${UI.esc(lead.destination_name || lead.nearest_town || "Ghana")}</span>
          </div>
          <h3 class="gem-lead-title">${UI.esc(lead.name)}</h3>
          <p class="gem-lead-summary">${UI.esc(lead.summary)}</p>
          <span style="display:inline-flex;align-items:center;gap:0.4rem;margin-top:1rem;font-size:0.84rem;font-weight:600;color:#fff">
            Explore place <span aria-hidden="true">→</span>
          </span>
        </a>
      </article>
      <div>
        <ul class="gem-list">
          ${others
            .slice(0, 4)
            .map(
              (g) => `
            <li class="gem-list-item">
              <a href="experience.html?slug=${encodeURIComponent(g.slug)}" class="gem-row">
                <span class="gem-row-thumb">
                  <img src="${UI.thumb(g.image)}" alt="${UI.esc(g.name)}" loading="lazy" />
                </span>
                <span style="min-width:0">
                  <span class="gem-row-region">${UI.esc(g.region)}</span>
                  <h4>${UI.esc(g.name)}</h4>
                  <p class="gem-row-sub">${UI.esc(g.destination_name || g.nearest_town || "")}</p>
                </span>
                <span class="gem-row-arrow" aria-hidden="true">→</span>
              </a>
            </li>`
            )
            .join("")}
        </ul>
      </div>`);
  }

  function renderExperiences() {
    const load = async () => (await Store.listAttractions({ featured: true, page: 1, perPage: 5 })).items;
    fillSection("home-experiences-grid", load, ([lead, ...rest]) => `
      <article class="group">
        <a href="experience.html?slug=${encodeURIComponent(lead.slug)}" style="display:block">
          <div class="media media-zoom exp-card-media">
            <img src="${UI.thumb(lead.image)}" alt="${UI.esc(lead.name)}" loading="lazy" />
            <span class="stay-badge-top" style="text-transform:capitalize">${UI.esc((lead.categories && lead.categories[0]) || "Experience")}</span>
          </div>
          <h3 class="display-sm mt-4">${UI.esc(lead.name)}</h3>
          <p class="text-sm text-muted mt-2" style="max-width:34rem">${UI.esc(lead.summary)}</p>
          <p class="exp-card-meta mt-2">${UI.esc(lead.region)}${lead.destination_name ? ` · ${UI.esc(lead.destination_name)}` : ""}</p>
        </a>
      </article>
      <div>
        <div class="exp-row-grid">
          ${rest.slice(0, 4).map((a) => UI.renderExperienceRow(a)).join("")}
        </div>
        <div class="save-callout">
          <p class="eyebrow">Save as you browse</p>
          <p class="text-sm text-muted mt-2">
            Signed-in travellers can bookmark destinations, experiences and stays, then add experiences to
            a dated itinerary with a running budget.
          </p>
          <div class="flex flex-wrap gap-2 mt-4">
            <a href="sign-up.html" class="btn btn-primary btn-sm">Create free account</a>
            <a href="dashboard.html?tab=saved" class="btn btn-outline btn-sm">View saved places</a>
          </div>
        </div>
      </div>`);
  }
})();
