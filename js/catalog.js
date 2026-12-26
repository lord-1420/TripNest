/* ==========================================================================
   TripNest — Catalog Pages (Destinations, Stays, Experiences)
   Filters and the page number are kept in the address, so a filtered page
   can be shared, reloaded or reached with the Back button.
   ========================================================================== */
(function () {
  const Store = window.TripNestStore;
  const UI = window.TripNestUI;
  const PER_PAGE = 12;

  const byId = (id) => document.getElementById(id);

  document.addEventListener("DOMContentLoaded", () => {
    const page = document.body.dataset.page;
    UI.mountHeader({ active: page, overlay: false });
    UI.mountFooter();

    if (page === "destinations") initDestinations();
    if (page === "stays") initStays();
    if (page === "experiences") initExperiences();
  });

  function fillSelect(select, firstLabel, options) {
    select.innerHTML =
      `<option value="">${UI.esc(firstLabel)}</option>` +
      options.map((o) => `<option value="${UI.esc(o.value)}">${UI.esc(o.label)}</option>`).join("");
  }

  const categoryOptions = (cats) => cats.map((c) => ({ value: c.slug, label: c.name }));
  const regionOptions = (regions) => regions.map((r) => ({ value: r, label: r }));

  // A row of buttons where one is active.
  function renderPills(wrap, options, current, onPick) {
    wrap.innerHTML = options
      .map((o) => {
        const active = o.value === current;
        return `<button type="button" class="filter-pill ${active ? "is-active" : ""}" aria-pressed="${active}" data-pill="${UI.esc(
          o.value
        )}">${UI.esc(o.label)}</button>`;
      })
      .join("");
    wrap.querySelectorAll("[data-pill]").forEach((btn) => {
      btn.addEventListener("click", () => {
        onPick(btn.dataset.pill);
        const again = wrap.querySelector(".is-active");
        if (again) again.focus();
      });
    });
  }

  /* ---------------- Shared by the three directories ----------------
     prefix      start of the element ids: dest, stay or exp
     noun        "destination", "stay" or "experience"
     load        Store function that returns {items, pagination}
     renderCard  turns one record into HTML
     setFilters  puts filter values (from the address) into the form
     getFilters  reads the form; only filled-in values reach the address
     defaults    values that are left out of the address
     afterRead   optional: updates pills and other parts of the form
     check       optional: returns a message when the filters make no sense */
  function createDirectory(config) {
    const grid = byId(`${config.prefix}-grid`);
    const meta = byId(`${config.prefix}-results-meta`);
    const pager = byId(`${config.prefix}-pagination`);
    let latest = 0; // ignores answers that arrive after a newer request
    let timer = 0;

    function addressFor(filters, page) {
      const params = new URLSearchParams();
      Object.entries(filters).forEach(([key, value]) => {
        if (value && value !== (config.defaults || {})[key]) params.set(key, value);
      });
      if (page > 1) params.set("page", page);
      const qs = params.toString();
      return window.location.pathname + (qs ? `?${qs}` : "");
    }

    async function show(page, { push = false } = {}) {
      clearTimeout(timer);
      const filters = config.getFilters();
      const request = ++latest;
      window.history[push ? "pushState" : "replaceState"](null, "", addressFor(filters, page));
      if (config.afterRead) config.afterRead(filters);

      const problem = config.check && config.check(filters);
      if (problem) {
        meta.textContent = "";
        pager.innerHTML = "";
        grid.innerHTML = UI.messageHtml("Check your filters", problem);
        return;
      }

      grid.setAttribute("aria-busy", "true");
      const { items, pagination, error } = await config.load({ ...filters, page, perPage: PER_PAGE });
      if (request !== latest) return;
      grid.removeAttribute("aria-busy");

      if (error) {
        meta.textContent = "";
        pager.innerHTML = "";
        UI.showError(grid, error, () => show(page));
        return;
      }
      // The address asked for a page that no longer exists: show the last one.
      if (!items.length && pagination.total > 0 && page > pagination.pages) {
        show(pagination.pages);
        return;
      }
      if (!items.length) {
        meta.textContent = `No ${config.noun}s found`;
        pager.innerHTML = "";
        grid.innerHTML = UI.messageHtml(
          `No ${config.noun}s match those filters`,
          "Try a different word, or clear the filters to see everything.",
          '<button type="button" class="btn btn-primary btn-sm" data-reset>Clear filters</button>'
        );
        grid.querySelector("[data-reset]").addEventListener("click", clear);
        return;
      }

      const first = (pagination.page - 1) * pagination.perPage + 1;
      const last = first + items.length - 1;
      const range = pagination.pages > 1 ? `${first}–${last} of ${pagination.total}` : pagination.total;
      meta.innerHTML = `Showing <strong>${range}</strong> ${UI.pluralise(pagination.total, config.noun)}`;
      grid.innerHTML = items.map((item) => config.renderCard(item)).join("");
      UI.renderPagination(
        pager,
        pagination,
        (n) => addressFor(filters, n),
        async (n) => {
          await show(n, { push: true });
          meta.focus({ preventScroll: true });
          meta.scrollIntoView({ block: "center" });
        }
      );
    }

    function readAddress() {
      config.setFilters(UI.param);
      return Math.max(1, parseInt(UI.param("page"), 10) || 1);
    }

    function clear() {
      config.setFilters(() => "");
      show(1);
    }

    // Wait until typing pauses before asking the API again.
    function filtersChanged() {
      clearTimeout(timer);
      timer = setTimeout(() => show(1), 250);
    }

    grid.innerHTML = UI.loadingHtml(6);
    byId(`${config.prefix}-clear`).addEventListener("click", clear);
    window.addEventListener("popstate", () => show(readAddress()));

    return { start: () => show(readAddress()), refresh: () => show(1), filtersChanged };
  }

  /* ---------------- Destinations ---------------- */
  async function initDestinations() {
    const q = byId("dest-q");
    const region = byId("dest-region");
    const category = byId("dest-category");
    const sort = byId("dest-sort");
    let pills = [{ value: "", label: "All" }];

    const directory = createDirectory({
      prefix: "dest",
      noun: "destination",
      load: Store.listDestinations,
      renderCard: (d) => UI.renderDestinationCard(d, { variant: "grid" }),
      defaults: { sort: "featured" },
      setFilters: (value) => {
        q.value = value("q");
        region.value = value("region");
        category.value = value("category");
        sort.value = value("sort") || "featured";
      },
      getFilters: () => ({
        q: q.value.trim(),
        region: region.value,
        category: category.value,
        sort: sort.value || "featured",
      }),
      afterRead: (filters) =>
        renderPills(byId("dest-cat-pills"), pills, filters.category, (value) => {
          category.value = value;
          directory.refresh();
        }),
    });

    const [regions, categories] = await Promise.all([Store.listRegions(), Store.listCategories("DESTINATION")]);
    fillSelect(region, "All regions", regionOptions(regions));
    fillSelect(category, "All interests", categoryOptions(categories));
    pills = pills.concat(categoryOptions(categories));

    [q, region, category, sort].forEach((el) => el.addEventListener("input", directory.filtersChanged));
    directory.start();
  }

  /* ---------------- Stays ---------------- */
  async function initStays() {
    const q = byId("stay-q");
    const region = byId("stay-region");
    const destination = byId("stay-dest");
    const min = byId("stay-min");
    const max = byId("stay-max");
    const sort = byId("stay-sort");
    let type = "";
    let destinations = [];

    const TYPES = [
      { value: "", label: "All stays" },
      { value: "HOTEL", label: "Hotels" },
      { value: "HOSTEL", label: "Hostels" },
      { value: "APARTMENT", label: "Apartments" },
    ];

    // Only offers destinations in the chosen region.
    function fillDestinations(selected) {
      const options = destinations
        .filter((d) => !region.value || d.region === region.value)
        .map((d) => ({ value: String(d.id), label: d.name }));
      fillSelect(destination, "All destinations", options);
      destination.value = options.some((o) => o.value === selected) ? selected : "";
    }

    const directory = createDirectory({
      prefix: "stay",
      noun: "stay",
      load: Store.listAccommodations,
      renderCard: UI.renderStayCard,
      defaults: { sort: "price_asc" },
      setFilters: (value) => {
        q.value = value("q");
        region.value = value("region");
        fillDestinations(value("destinationId"));
        min.value = value("minPrice");
        max.value = value("maxPrice");
        sort.value = value("sort") || "price_asc";
        const wanted = value("type").toUpperCase();
        type = TYPES.some((t) => t.value === wanted) ? wanted : "";
      },
      getFilters: () => ({
        q: q.value.trim(),
        type,
        region: region.value,
        destinationId: destination.value,
        minPrice: min.value,
        maxPrice: max.value,
        sort: sort.value || "price_asc",
      }),
      afterRead: (filters) =>
        renderPills(byId("stay-type-pills"), TYPES, filters.type, (value) => {
          type = value;
          directory.refresh();
        }),
      check: ({ minPrice, maxPrice }) => {
        if (Number(minPrice) < 0 || Number(maxPrice) < 0) return "Prices cannot be below zero.";
        if (minPrice && maxPrice && Number(minPrice) > Number(maxPrice)) {
          return "The lowest price is higher than the highest price.";
        }
        return "";
      },
    });

    const [regions, places] = await Promise.all([Store.listRegions(), Store.listDestinations({ sort: "az" })]);
    destinations = places;
    fillSelect(region, "All regions", regionOptions(regions));

    region.addEventListener("input", () => fillDestinations(destination.value));
    [q, region, destination, min, max, sort].forEach((el) => el.addEventListener("input", directory.filtersChanged));
    directory.start();
  }

  /* ---------------- Experiences ---------------- */
  async function initExperiences() {
    const q = byId("exp-q");
    const region = byId("exp-region");
    const category = byId("exp-category");
    const hiddenBtn = byId("exp-hidden-toggle");
    let hidden = "";

    const directory = createDirectory({
      prefix: "exp",
      noun: "experience",
      load: Store.listAttractions,
      renderCard: UI.renderExperienceCard,
      setFilters: (value) => {
        q.value = value("q");
        region.value = value("region");
        category.value = value("category");
        hidden = value("hidden") === "1" ? "1" : "";
      },
      getFilters: () => ({ q: q.value.trim(), region: region.value, category: category.value, hidden }),
      afterRead: () => {
        hiddenBtn.classList.toggle("is-active", hidden === "1");
        hiddenBtn.setAttribute("aria-pressed", String(hidden === "1"));
      },
    });

    const [regions, categories] = await Promise.all([
      Store.listRegions("attractions"),
      Store.listCategories("ATTRACTION"),
    ]);
    fillSelect(region, "All regions", regionOptions(regions));
    fillSelect(category, "All interests", categoryOptions(categories));

    [q, region, category].forEach((el) => el.addEventListener("input", directory.filtersChanged));
    hiddenBtn.addEventListener("click", () => {
      hidden = hidden ? "" : "1";
      directory.refresh();
    });
    directory.start();
  }
})();
