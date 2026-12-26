/* ==========================================================================
   TripNest — Role-Based Dashboard Workspace (Traveller, Provider, Admin)
   Each view loads its data from the API, then draws itself into #dash-main.
   The API checks every permission again; this file only decides what to show.
   ========================================================================== */
(function () {
  const Store = window.TripNestStore;
  const UI = window.TripNestUI;
  const esc = UI.esc;

  // Every view: its title, who may open it, and the function that draws it.
  // "nav" is the sidebar label. Views without it are opened from another view.
  const EVERYONE = ["TRAVELLER", "PROVIDER", "ADMIN"];
  const VIEWS = {
    overview: { title: "Overview", nav: "Overview", roles: ["TRAVELLER"], draw: overviewView },
    provider: { title: "Your listings", nav: "Your listings", roles: ["PROVIDER"], draw: providerView },
    admin: { title: "Platform overview", nav: "Platform overview", roles: ["ADMIN"], draw: adminView },
    "admin-stays": { title: "Stay approvals", nav: "Stay approvals", roles: ["ADMIN"], draw: adminStaysView },
    "new-listing": { title: "Property", nav: "+ Add a property", roles: ["PROVIDER", "ADMIN"], draw: listingFormView },
    "admin-destinations": { title: "Destinations", nav: "Destinations", roles: ["ADMIN"], draw: adminDestinationsView },
    "admin-destination": { title: "Destination", parent: "admin-destinations", roles: ["ADMIN"], draw: destinationFormView },
    "admin-attractions": { title: "Experiences", nav: "Experiences", roles: ["ADMIN"], draw: adminAttractionsView },
    "admin-attraction": { title: "Experience", parent: "admin-attractions", roles: ["ADMIN"], draw: attractionFormView },
    "admin-guide": { title: "Travel guide", nav: "Travel guide", roles: ["ADMIN"], draw: adminGuideView },
    "admin-users": { title: "Users", nav: "Users", roles: ["ADMIN"], draw: adminUsersView },
    saved: { title: "Saved places", nav: "Saved places", roles: EVERYONE, draw: savedView },
    trips: { title: "My trips", nav: "My trips", roles: EVERYONE, draw: tripsView },
    trip: { title: "Trip", parent: "trips", roles: EVERYONE, draw: tripView },
    "edit-trip": { title: "Edit trip", parent: "trips", roles: EVERYONE, draw: tripFormView },
    "new-trip": { title: "New trip", nav: "+ New trip", roles: EVERYONE, draw: tripFormView },
    profile: { title: "Profile", nav: "Profile", roles: EVERYONE, draw: profileView },
  };
  const HOME = { TRAVELLER: "overview", PROVIDER: "provider", ADMIN: "admin" };

  // Order and colour of the budget categories. Transport is indigo in the design document.
  const CATEGORIES = {
    ACCOMMODATION: "var(--color-slate, #1f2933)",
    FOOD: "#c98a2b",
    ACTIVITIES: "var(--color-terracotta, #b85032)",
    TRANSPORT: "var(--color-indigo, #2b547e)",
    OTHER: "#8b939b",
  };
  const STAY_STATUS = {
    PENDING: { label: "Pending", chip: "chip-pending" },
    APPROVED: { label: "Approved", chip: "chip-success" },
    REJECTED: { label: "Rejected", chip: "chip-danger" },
  };
  const ROLE_LABEL = { TRAVELLER: "Traveller", PROVIDER: "Provider", ADMIN: "Administrator" };
  const MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];

  let user = null;
  let main = null;
  let drawNumber = 0; // goes up with each view, so a slow answer cannot replace a newer view
  const lastStopDate = {}; // trip id -> the date of the stop added last

  /* ==========================================================================
     Start, navigation and sign out
     ========================================================================== */
  document.addEventListener("DOMContentLoaded", async () => {
    main = document.getElementById("dash-main");
    await Store.ready;
    user = Store.getSession();
    if (!user) return goToSignIn();
    mountShell();
    drawView();
  });

  function goToSignIn() {
    window.location.replace(UI.signInUrl());
  }

  // The view in the address bar, or the role's first view when it may not open that one.
  function currentTab() {
    const tab = UI.param("tab");
    const allowed = Object.hasOwn(VIEWS, tab) && VIEWS[tab].roles.includes(user.role);
    return allowed ? tab : HOME[user.role];
  }

  function viewUrl(tab, params = {}) {
    return `dashboard.html?${new URLSearchParams({ tab, ...params })}`;
  }

  function go(tab, params) {
    window.history.pushState(null, "", viewUrl(tab, params));
    openView();
  }

  // Draws the view named in the address bar, starting at the top.
  function openView() {
    closeDialog();
    setSidebarOpen(false);
    drawView();
    window.scrollTo(0, 0);
    main.focus({ preventScroll: true });
  }

  function drawView(quiet = false) {
    const tab = currentTab();
    document.title = `${VIEWS[tab].title} · TripNest`;
    drawNav(tab);
    VIEWS[tab].draw(quiet);
  }

  // Loads the data again without the "Loading" message, so the page does not jump.
  const refresh = () => drawView(true);

  function drawNav(tab) {
    const active = VIEWS[tab].parent || tab;
    document.getElementById("dash-nav").innerHTML = Object.entries(VIEWS)
      .filter(([, view]) => view.nav && view.roles.includes(user.role))
      .map(
        ([key, view]) =>
          `<a href="${viewUrl(key)}" data-go class="dash-nav-item ${key === active ? "is-active" : ""}" ${
            key === active ? 'aria-current="page"' : ""
          }>${esc(view.nav)}</a>`
      )
      .join("");
  }

  const desktopMq = window.matchMedia("(min-width: 768px)");

  function setSidebarOpen(isOpen) {
    const sidebar = document.getElementById("dash-sidebar");
    const open = !desktopMq.matches && isOpen;
    sidebar.classList.toggle("is-open", open);
    sidebar.inert = !desktopMq.matches && !open;
    document.getElementById("dash-menu-btn").setAttribute("aria-expanded", String(open));
  }

  function drawUserCard() {
    document.getElementById("dash-mobile-avatar").textContent = UI.initials(user.name);
    document.getElementById("dash-user-card").innerHTML = `
      <span class="avatar-circle dash-avatar">${esc(UI.initials(user.name))}</span>
      <div class="dash-user-text">
        <p class="fw-600 text-sm">${esc(user.name)}</p>
        <p class="text-xs text-muted">${esc(ROLE_LABEL[user.role])}</p>
      </div>`;
  }

  function mountShell() {
    document.getElementById("dash-logo-desktop").innerHTML = UI.logoHtml({ tone: "dark" });
    document.getElementById("dash-logo-mobile").innerHTML = UI.logoHtml({ tone: "dark", size: "sm" });
    drawUserCard();

    const menuBtn = document.getElementById("dash-menu-btn");
    const sidebar = document.getElementById("dash-sidebar");
    const isOpen = () => sidebar.classList.contains("is-open");
    menuBtn.addEventListener("click", (e) => {
      e.stopPropagation();
      setSidebarOpen(!isOpen());
    });
    desktopMq.addEventListener("change", () => setSidebarOpen(false));
    window.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && isOpen()) {
        setSidebarOpen(false);
        menuBtn.focus();
      }
    });
    setSidebarOpen(false);

    // Links between views change the address without loading the page again
    document.addEventListener("click", (e) => {
      const link = e.target.closest("a[data-go]");
      if (link && !e.ctrlKey && !e.metaKey && !e.shiftKey) {
        e.preventDefault();
        window.history.pushState(null, "", link.href);
        openView();
      } else if (isOpen() && !sidebar.contains(e.target)) {
        setSidebarOpen(false);
      }
    });
    window.addEventListener("popstate", openView);

    const signOutBtn = document.getElementById("dash-signout");
    signOutBtn.addEventListener("click", async () => {
      signOutBtn.disabled = true;
      const res = await Store.signOut();
      if (res.ok) {
        window.location.href = "index.html";
        return;
      }
      signOutBtn.disabled = false;
      UI.showToast(res.error);
    });
  }

  /* ==========================================================================
     Shared helpers: loading, forms, dialogs and small pieces of HTML
     ========================================================================== */
  const byId = (id) => document.getElementById(id);

  // Shows "Loading", waits for the data, then draws it (or an error with a retry button).
  async function loadView(quiet, load, draw) {
    const mine = ++drawNumber;
    if (!quiet) main.innerHTML = `<p class="dash-loading" role="status">Loading…</p>`;
    Store.lastError = "";
    const data = await load();
    if (mine !== drawNumber) return; // the user has already opened something else
    if (!Store.getSession()) return goToSignIn();
    if (Store.lastError) return UI.showError(main, Store.lastError, () => drawView());
    draw(data);
  }

  function drawNotFound(what, tab, label) {
    main.innerHTML = UI.messageHtml(
      `${what} not found`,
      "It may have been deleted, or it belongs to another account.",
      goLink(label, tab, {}, "btn-primary btn-sm")
    );
  }

  // Runs a change (save, delete...) with its button switched off, then reports the result.
  // After a success the button stays off: the view is drawn again, and a second click on
  // the old button would undo the change.
  async function change(btn, request, doneMessage) {
    btn.disabled = true;
    const res = await request();
    btn.disabled = res.ok;
    if (!Store.getSession()) {
      goToSignIn();
      return false;
    }
    UI.showToast(res.ok ? doneMessage : res.error);
    return res.ok;
  }

  // Sends a form. "send" gets the values as an object and returns the API's answer.
  // After a success its button stays off, so the same thing cannot be added twice while
  // the view is loading again. A form that stays on the page switches it on in "done".
  function onSubmit(form, send, done) {
    const error = form.querySelector(".alert-error");
    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      const btn = form.querySelector('button[type="submit"]');
      error.classList.add("hidden");
      btn.disabled = true;
      const res = await send(Object.fromEntries(new FormData(form)), form);
      btn.disabled = res.ok;
      if (res.ok) return done(res, btn);
      if (!Store.getSession()) return goToSignIn();
      error.textContent = res.error;
      error.classList.remove("hidden");
      error.focus();
      error.scrollIntoView({ block: "center" });
    });
  }

  const errorBox = `<div class="alert alert-error hidden" role="alert" tabindex="-1"></div>`;

  // Opens the shared dialog with a form in it. The browser keeps the focus inside.
  function openDialog({ title, body, button: label, danger = false, send, done }) {
    const dialog = byId("dash-dialog");
    dialog.innerHTML = `
      <form class="form-stack">
        <h2 class="display-sm" id="dash-dialog-title">${esc(title)}</h2>
        ${errorBox}
        ${body}
        <div class="flex flex-wrap gap-2 mt-2">
          <button type="submit" class="btn ${danger ? "btn-danger" : "btn-primary"} btn-sm">${esc(label)}</button>
          <button type="button" class="btn btn-outline btn-sm" data-close>Cancel</button>
        </div>
      </form>`;
    dialog.querySelector("[data-close]").addEventListener("click", closeDialog);
    onSubmit(dialog.querySelector("form"), send, (res) => {
      closeDialog();
      done(res);
    });
    dialog.showModal();
  }

  function closeDialog() {
    const dialog = byId("dash-dialog");
    if (dialog.open) dialog.close();
  }

  function confirmDelete(what, warning, remove, after = refresh) {
    openDialog({
      title: `Delete ${what}?`,
      body: `<p class="text-sm">${esc(warning)}</p>`,
      button: "Delete",
      danger: true,
      send: remove,
      done: () => {
        UI.showToast("Deleted.");
        after();
      },
    });
  }

  // Calls handler(button) for clicks on the matching buttons.
  function onClick(selector, handler) {
    main.querySelectorAll(selector).forEach((el) => el.addEventListener("click", () => handler(el)));
  }

  // One labelled input, textarea or select. "options" is a list of [value, text].
  // "prefix" keeps the ids different when the same field is on the page twice.
  function field(label, name, { value = "", type = "text", options, attrs = "", hint = "", prefix = "f" } = {}) {
    const id = `${prefix}-${name}`;
    const common = `id="${id}" name="${name}" class="field" ${hint ? `aria-describedby="${id}-hint"` : ""} ${attrs}`;
    let input;
    if (options) {
      input = `<select ${common}>${options
        .map(
          ([v, text]) =>
            `<option value="${esc(v)}" ${String(v) === String(value ?? "") ? "selected" : ""}>${esc(text)}</option>`
        )
        .join("")}</select>`;
    } else if (type === "textarea") {
      input = `<textarea ${common}>\n${esc(value)}</textarea>`;
    } else {
      input = `<input type="${type}" value="${esc(value)}" ${common} />`;
    }
    return `
      <div class="form-field">
        <label class="field-label" for="${id}">${esc(label)}</label>
        ${input}
        ${hint ? `<p class="field-hint" id="${id}-hint">${esc(hint)}</p>` : ""}
      </div>`;
  }

  function checkbox(label, name, checked, value = "1") {
    return `
      <label class="check-row">
        <input type="checkbox" name="${esc(name)}" value="${esc(value)}" ${checked ? "checked" : ""} />
        <span>${esc(label)}</span>
      </label>`;
  }

  // A group of checkboxes. "items" is a list of [value, text].
  function checkboxGroup(legend, name, items, selected) {
    return `
      <fieldset class="check-group">
        <legend class="field-label">${esc(legend)}</legend>
        <div class="flex flex-wrap gap-2">
          ${items.map(([value, text]) => checkbox(text, name, selected.includes(value), value)).join("")}
        </div>
      </fieldset>`;
  }

  const checkedValues = (form, name) =>
    [...form.querySelectorAll(`input[name="${name}"]:checked`)].map((el) => el.value);

  // Cedis with two decimals, so the category amounts visibly add up to the total.
  const money = (amount) => UI.cedis(amount, true);

  const plural = (count, word) => `${count} ${UI.pluralise(count, word)}`;

  // Joins the parts that are not empty: "Osu · Accra"
  const joined = (...parts) => parts.filter(Boolean).join(" · ");

  // Today as YYYY-MM-DD in the visitor's own time zone
  function today() {
    const d = new Date();
    const two = (n) => String(n).padStart(2, "0");
    return `${d.getFullYear()}-${two(d.getMonth() + 1)}-${two(d.getDate())}`;
  }

  const header = (eyebrow, title, text, actions = "") => `
    <header class="flex flex-wrap items-center justify-between gap-4">
      <div class="dash-heading">
        <p class="eyebrow eyebrow-forest">${esc(eyebrow)}</p>
        <h1 class="display-lg mt-2">${esc(title)}</h1>
        ${text ? `<p class="text-sm text-muted mt-2">${esc(text)}</p>` : ""}
      </div>
      ${actions ? `<div class="flex flex-wrap gap-2">${actions}</div>` : ""}
    </header>`;

  // A link to another view, drawn as a button
  const goLink = (label, tab, params, style = "btn-outline btn-xs") =>
    `<a href="${esc(viewUrl(tab, params))}" data-go class="btn ${style}">${esc(label)}</a>`;

  const button = (label, data, style = "btn-outline btn-xs") =>
    `<button type="button" class="btn ${style}" ${data}>${esc(label)}</button>`;

  const DANGER = "btn-danger btn-xs";

  const chip = (label, style = "chip-muted") => `<span class="chip ${style}">${esc(label)}</span>`;

  const statCard = (label, value, hint) => `
    <div class="stat-card">
      <p class="stat-card-label">${esc(label)}</p>
      <p class="stat-card-val">${esc(value)}</p>
      <p class="stat-card-hint">${esc(hint)}</p>
    </div>`;

  // One line of a list. title, meta and search are plain text; the rest is HTML.
  // Leave "image" out for a list without photos.
  function row({ image, chips = "", title, href = "", meta, extra = "", actions = "", search = "" }) {
    let photo = "";
    if (image) photo = `<img src="${UI.thumb(image)}" alt="" class="row-thumb" loading="lazy" />`;
    else if (image !== undefined) photo = `<span class="row-thumb" aria-hidden="true"></span>`;
    return `
      <div class="data-list-row" data-row="${esc(search.toLowerCase())}">
        ${photo}
        <div class="row-text">
          ${chips ? `<div class="flex flex-wrap gap-2 row-chips">${chips}</div>` : ""}
          <p class="fw-600">${href ? `<a href="${esc(href)}">${esc(title)}</a>` : esc(title)}</p>
          ${meta ? `<p class="text-xs text-muted mt-1">${esc(meta)}</p>` : ""}
          ${extra}
        </div>
        <div class="flex flex-wrap gap-2 row-actions">${actions}</div>
      </div>`;
  }

  // A search box that hides the rows that do not match.
  const searchBox = (label) => `
    <div class="dash-search mt-6">
      <label class="field-label" for="dash-search">${esc(label)}</label>
      <input id="dash-search" type="search" class="field" autocomplete="off" />
    </div>
    <p id="dash-search-empty" class="info-card text-sm text-muted mt-4 hidden" role="status">Nothing matches your search.</p>`;

  // Draws a list with a search box. Keeps the typed text when it is drawn again after a change.
  function drawWithSearch(html) {
    const typed = byId("dash-search")?.value || "";
    main.innerHTML = html;
    const input = byId("dash-search");
    if (!input) return;
    const rows = [...main.querySelectorAll("[data-row]")];
    const filter = () => {
      const q = input.value.trim().toLowerCase();
      rows.forEach((el) => el.classList.toggle("hidden", !el.dataset.row.includes(q)));
      const none = rows.every((el) => el.classList.contains("hidden"));
      byId("dash-search-empty").classList.toggle("hidden", !none);
      main.querySelector(".data-list").classList.toggle("hidden", none);
    };
    input.addEventListener("input", filter);
    input.value = typed;
    filter();
  }

  // Choices for a "destination" list. A hidden destination that is already chosen stays in it.
  function destinationOptions(destinations, currentId, currentName) {
    const options = destinations.map((d) => [d.id, `${d.name} (${d.region})`]);
    if (currentId && !destinations.some((d) => d.id === currentId)) {
      options.unshift([currentId, `${currentName || "Current destination"} (not public now)`]);
    }
    return options;
  }

  /* ==========================================================================
     Traveller: overview, saved places and trips
     ========================================================================== */
  function overviewView(quiet) {
    loadView(
      quiet,
      () => Promise.all([Store.listTrips(), Store.getSaved()]),
      ([trips, saved]) => {
        const planned = trips.reduce((sum, t) => sum + t.budget_total, 0);
        main.innerHTML = `
          ${header(
            "Traveller workspace",
            `Welcome back, ${user.name.split(" ")[0]}`,
            "Your saved places, dated itineraries and cedi budgets in one place.",
            goLink("+ Plan a trip", "new-trip", {}, "btn-primary btn-sm") +
              `<a href="destinations.html" class="btn btn-outline btn-sm">Explore Ghana</a>`
          )}
          <div class="grid-4 stat-grid mt-8">
            ${statCard("Trips", trips.length, "Planned so far")}
            ${statCard("Saved places", saved.destinations.length + saved.attractions.length, "Destinations and experiences")}
            ${statCard("Saved stays", saved.stays.length, "Places to sleep")}
            ${statCard("Planned spend", money(planned), "All trips together")}
          </div>
          <section class="mt-8">
            <div class="flex items-center justify-between mb-3">
              <h2 class="display-sm">Your trips</h2>
              <a href="${viewUrl("trips")}" data-go class="link-underline">View all</a>
            </div>
            ${tripGrid(trips.slice(0, 4))}
          </section>`;
      }
    );
  }

  function tripsView(quiet) {
    loadView(quiet, Store.listTrips, (trips) => {
      main.innerHTML = `
        ${header(
          "Trip planner",
          "My trips",
          "Day-by-day itineraries with their budget in Ghana cedis.",
          goLink("+ New trip", "new-trip", {}, "btn-primary btn-sm")
        )}
        <div class="mt-8">${tripGrid(trips)}</div>`;
    });
  }

  function tripGrid(trips) {
    if (!trips.length) {
      return UI.messageHtml(
        "No trips yet",
        "Pick a destination, set your dates and start adding stops.",
        goLink("Create your first trip", "new-trip", {}, "btn-primary btn-sm")
      );
    }
    return `<div class="grid-2">${trips
      .map(
        (t) => `
        <article class="info-card trip-card">
          <div class="trip-card-photo">
            <img src="${UI.thumb(t.destination_image)}" alt="" loading="lazy" />
            <span class="stay-badge-top">${esc(t.destination_name || "Several destinations")}</span>
          </div>
          <div class="trip-card-body">
            <h3 class="display-sm">${esc(t.name)}</h3>
            <p class="text-xs text-muted mt-1">${esc(
              joined(UI.dateRange(t.start_date, t.end_date), plural(t.travellers, "traveller"))
            )}</p>
            <div class="trip-card-foot">
              <span class="text-xs fw-600">${money(t.budget_total)} · ${plural(t.entry_count, "stop")}</span>
              ${goLink("Open trip", "trip", { id: t.id })}
            </div>
          </div>
        </article>`
      )
      .join("")}</div>`;
  }

  function savedView(quiet) {
    // kind is what the API calls it; page is where the place opens
    const section = (title, kind, page, items, browse) => `
      <section class="mt-8">
        <h2 class="display-sm mb-3">${title} (${items.length})</h2>
        ${
          items.length
            ? `<div class="data-list">${items
                .map((p) => {
                  const href = `${page}?slug=${encodeURIComponent(p.slug)}`;
                  return row({
                    image: p.hero_image || p.image || "",
                    title: p.name,
                    href,
                    meta:
                      kind === "stay"
                        ? joined(UI.TYPE_LABEL[p.type], p.destination_name, `${money(p.price_per_night)} / night`)
                        : joined(p.region, p.destination_name || p.summary),
                    actions:
                      `<a href="${href}" class="btn btn-outline btn-xs">Open</a>` +
                      button("Remove", `data-unsave="${kind}" data-id="${p.id}" aria-label="Remove ${esc(p.name)}"`, DANGER),
                  });
                })
                .join("")}</div>`
            : `<p class="info-card text-sm text-muted">Nothing saved yet. ${browse}</p>`
        }
      </section>`;

    loadView(quiet, Store.getSaved, (saved) => {
      main.innerHTML = `
        ${header("Shortlist", "Saved places", "Everything you saved while exploring.")}
        ${section("Destinations", "destination", "destination.html", saved.destinations, '<a href="destinations.html" class="link-underline">Browse destinations</a>')}
        ${section("Experiences", "attraction", "experience.html", saved.attractions, '<a href="experiences.html" class="link-underline">Browse experiences</a>')}
        ${section("Stays", "stay", "stay.html", saved.stays, '<a href="stays.html" class="link-underline">Find a stay</a>')}`;

      onClick("[data-unsave]", async (btn) => {
        const remove = () => Store.toggleSaved(btn.dataset.unsave, Number(btn.dataset.id));
        if (await change(btn, remove, "Removed from saved places.")) refresh();
      });
    });
  }

  /* ---------------- Trip form: new and edit ---------------- */
  function tripFormView(quiet) {
    const isEdit = currentTab() === "edit-trip";
    const id = Number(UI.param("id"));
    loadView(
      quiet,
      () => Promise.all([Store.listDestinations({ sort: "az" }), isEdit ? Store.getTrip(id) : null]),
      ([destinations, trip]) => {
        const chosen = destinations.find((d) => d.slug === UI.param("destination"));
        const t = trip || {
          name: chosen ? `${chosen.name} trip` : "",
          destination_id: chosen ? chosen.id : "",
          travellers: 2,
        };
        main.innerHTML = `
          ${header(
            "Trip planner",
            isEdit ? "Edit trip" : "Plan a new trip",
            isEdit ? "Changing the dates does not move the stops you already added." : "Add a name and dates now. Stops and costs come next."
          )}
          <form id="trip-form" class="info-card form-stack dash-form mt-6">
            ${errorBox}
            ${field("Trip name", "name", { value: t.name, attrs: 'required minlength="2" maxlength="120" placeholder="e.g. Coast and castles weekend"' })}
            ${field("Main destination", "destinationId", {
              value: t.destination_id,
              options: [["", "Several destinations"], ...destinationOptions(destinations, t.destination_id, t.destination_name)],
            })}
            <div class="grid-2">
              ${field("Start date", "startDate", { type: "date", value: t.start_date })}
              ${field("End date", "endDate", { type: "date", value: t.end_date })}
            </div>
            ${field("Travellers", "travellers", { type: "number", value: t.travellers, attrs: 'required min="1" max="20"' })}
            ${field("Notes (optional)", "notes", { type: "textarea", value: t.notes, attrs: 'maxlength="2000"' })}
            <div class="flex flex-wrap gap-2">
              <button type="submit" class="btn btn-primary btn-sm">${isEdit ? "Save changes" : "Create trip"}</button>
              ${isEdit ? goLink("Cancel", "trip", { id }, "btn-outline btn-sm") : goLink("Cancel", "trips", {}, "btn-outline btn-sm")}
            </div>
          </form>`;

        // The end date cannot be before the start date
        const start = byId("f-startDate");
        const limitEnd = () => (byId("f-endDate").min = start.value);
        start.addEventListener("input", limitEnd);
        limitEnd();

        onSubmit(
          byId("trip-form"),
          (values) => (isEdit ? Store.updateTrip(id, values) : Store.createTrip(values)),
          (res) => {
            UI.showToast(isEdit ? "Trip saved." : "Trip created.");
            go("trip", { id: res.trip.id });
          }
        );
      }
    );
  }

  /* ---------------- One trip: itinerary and budget ---------------- */
  function tripView(quiet) {
    const id = Number(UI.param("id"));
    loadView(
      quiet,
      () => Promise.all([Store.getTrip(id), Store.listAttractions()]),
      ([trip, attractions]) => drawTrip(trip, attractions)
    );
  }

  const categoryOptions = Object.keys(CATEGORIES).map((c) => [c, UI.BUDGET_LABELS[c]]);

  // The same fields are used to add a stop and to edit one.
  function stopFields(trip, attractions, stop, prefix) {
    const places = attractions.map((a) => [a.id, `${a.name} (${a.region})`]);
    if (stop.attraction_id && !attractions.some((a) => a.id === stop.attraction_id)) {
      places.unshift([stop.attraction_id, "Current experience (not public now)"]);
    }
    // A stop must be inside the trip dates, if the trip has them
    const limits = `${trip.start_date ? `min="${esc(trip.start_date)}"` : ""} ${trip.end_date ? `max="${esc(trip.end_date)}"` : ""}`;
    return `
      ${field("Link an experience (optional)", "attractionId", { prefix, value: stop.attraction_id, options: [["", "None"], ...places] })}
      ${field("Stop title", "title", { prefix, value: stop.title, attrs: 'required maxlength="150" placeholder="e.g. Tour of Cape Coast Castle"' })}
      <div class="grid-2">
        ${field("Date", "entryDate", { prefix, type: "date", value: stop.entry_date, attrs: `required ${limits}` })}
        ${field("Time (optional)", "startTime", { prefix, type: "time", value: stop.start_time })}
      </div>
      <div class="grid-2">
        ${field("Category", "category", { prefix, value: stop.category || "ACTIVITIES", options: categoryOptions })}
        ${field("Estimated cost (GH₵)", "estimatedCost", { prefix, type: "number", value: stop.estimated_cost ?? 0, attrs: 'min="0" max="10000000" step="0.01" inputmode="decimal"' })}
      </div>
      ${field("Notes (optional)", "notes", { prefix, value: stop.notes, attrs: 'maxlength="2000"' })}`;
  }

  // Choosing an experience fills in the title, if that is still empty.
  function bindExperiencePick(attractions, prefix) {
    const select = byId(`${prefix}-attractionId`);
    select.addEventListener("change", () => {
      const picked = attractions.find((a) => a.id === Number(select.value));
      const title = byId(`${prefix}-title`);
      if (picked && !title.value.trim()) title.value = picked.name;
    });
  }

  function budgetFields(item, prefix) {
    return `
      ${field("What is it for?", "label", { prefix, value: item.label, attrs: 'required maxlength="150" placeholder="e.g. 2 nights in a guesthouse"' })}
      <div class="grid-2">
        ${field("Category", "category", { prefix, value: item.category || "ACCOMMODATION", options: categoryOptions })}
        ${field("Amount (GH₵)", "amount", { prefix, type: "number", value: item.amount ?? "", attrs: 'required min="0" max="10000000" step="0.01" inputmode="decimal"' })}
      </div>
      ${field("Notes (optional)", "notes", { prefix, value: item.notes, attrs: 'maxlength="2000"' })}`;
  }

  const isOutside = (trip, date) =>
    Boolean((trip.start_date && date < trip.start_date) || (trip.end_date && date > trip.end_date));

  // "Day 2" counts from the start of the trip.
  function dayLabel(trip, date) {
    if (isOutside(trip, date)) return "Outside the trip dates";
    return trip.start_date ? `Day ${UI.nights(trip.start_date, date) + 1}` : "";
  }

  const categoryDot = (category) =>
    `<span class="cat-dot" style="background:${CATEGORIES[category]}" aria-hidden="true"></span>`;

  // One stop or budget item. kind is "stop" or "budget"; title is plain text.
  function costItem({ kind, id, title, category, amount, notes, time = "" }) {
    return `
      <li class="stop">
        ${time}
        <div class="stop-text">
          <p class="fw-600 text-sm">${esc(title)}</p>
          <p class="text-xs text-muted mt-1">${categoryDot(category)} ${esc(UI.BUDGET_LABELS[category])} · ${money(amount)}</p>
          ${notes ? `<p class="text-xs text-muted mt-1">${esc(notes)}</p>` : ""}
        </div>
        <div class="flex gap-2">
          ${button("Edit", `data-edit-${kind}="${id}" aria-label="Edit ${esc(title)}"`)}
          ${button("Delete", `data-delete-${kind}="${id}" aria-label="Delete ${esc(title)}"`, DANGER)}
        </div>
      </li>`;
  }

  function dayListHtml(trip) {
    if (!trip.entries.length) {
      return `<p class="text-sm text-muted">No stops yet. Add your first one below.</p>`;
    }
    const days = {};
    trip.entries.forEach((e) => (days[e.entry_date] = days[e.entry_date] || []).push(e));
    return Object.entries(days)
      .map(
        ([date, stops]) => `
        <section class="day-group ${isOutside(trip, date) ? "is-outside" : ""}">
          <h3 class="day-head">
            <span>${esc(joined(dayLabel(trip, date), UI.formatDateShort(date)))}</span>
            <span>${money(stops.reduce((sum, s) => sum + s.estimated_cost, 0))}</span>
          </h3>
          <ul>
            ${stops
              .map((s) =>
                costItem({
                  ...s,
                  kind: "stop",
                  amount: s.estimated_cost,
                  time: `<span class="stop-time">${esc(s.start_time || "Any time")}</span>`,
                })
              )
              .join("")}
          </ul>
        </section>`
      )
      .join("");
  }

  // The amounts come from the API, which counts both stops and budget items.
  function breakdownHtml(trip) {
    const total = trip.budget_total;
    const share = (amount) => (total > 0 ? (amount / total) * 100 : 0);
    const amounts = Object.keys(CATEGORIES).map((c) => [c, trip.category_totals[c] || 0]);
    return `
      <div class="budget-bar" aria-hidden="true">
        ${amounts
          .filter(([, amount]) => amount > 0)
          .map(([c, amount]) => `<span style="width:${share(amount).toFixed(2)}%;background:${CATEGORIES[c]}"></span>`)
          .join("")}
      </div>
      <table class="cat-table mt-4">
        <thead><tr><th scope="col">Category</th><th scope="col">Share</th><th scope="col">Amount</th></tr></thead>
        <tbody>
          ${amounts
            .map(
              ([c, amount]) => `
            <tr>
              <th scope="row">${categoryDot(c)} ${esc(UI.BUDGET_LABELS[c])}</th>
              <td>${Math.round(share(amount))}%</td>
              <td>${money(amount)}</td>
            </tr>`
            )
            .join("")}
        </tbody>
        <tfoot><tr><th scope="row">Total</th><td></td><td>${money(total)}</td></tr></tfoot>
      </table>`;
  }

  function drawTrip(trip, attractions) {
    const nights = UI.nights(trip.start_date, trip.end_date);
    const lastDate = lastStopDate[trip.id];
    const newStop = {
      entry_date: lastDate && !isOutside(trip, lastDate) ? lastDate : trip.start_date || trip.end_date || today(),
      start_time: "09:00",
    };

    main.innerHTML = `
      <nav class="breadcrumb mb-3" aria-label="Breadcrumb">
        <a href="${viewUrl("trips")}" data-go>My trips</a><span aria-hidden="true">/</span><span>${esc(trip.name)}</span>
      </nav>
      ${header(
        trip.destination_name || "Several destinations",
        trip.name,
        joined(
          UI.dateRange(trip.start_date, trip.end_date),
          nights ? plural(nights, "night") : "",
          plural(trip.travellers, "traveller")
        ),
        goLink("Edit trip", "edit-trip", { id: trip.id }, "btn-outline btn-sm") +
          button("Delete trip", "data-delete-trip", "btn-danger btn-sm")
      )}
      ${trip.notes ? `<p class="trip-notes mt-4">${esc(trip.notes)}</p>` : ""}

      <div class="trip-layout mt-8">
        <section class="info-card" aria-labelledby="itinerary-title">
          <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
            <h2 class="display-sm" id="itinerary-title">Itinerary</h2>
            <span class="text-xs text-muted">${plural(trip.entries.length, "stop")} · ${money(trip.itinerary_total)}</span>
          </div>
          ${dayListHtml(trip)}
          <form id="stop-form" class="form-stack form-divider">
            <h3 class="form-title">Add a stop</h3>
            ${errorBox}
            ${stopFields(trip, attractions, newStop, "stop")}
            <div><button type="submit" class="btn btn-primary btn-sm">+ Add stop</button></div>
          </form>
        </section>

        <section class="info-card" aria-labelledby="budget-title">
          <h2 class="display-sm" id="budget-title">Budget</h2>
          <p class="budget-total mt-2">${money(trip.budget_total)}</p>
          <p class="text-xs text-muted mt-1">About ${money(trip.budget_total / trip.travellers)} per traveller. Stops and budget items are both counted.</p>
          ${breakdownHtml(trip)}

          <h3 class="form-title mt-6">Budget items</h3>
          ${
            trip.budgets.length
              ? `<ul class="mt-2">${trip.budgets.map((b) => costItem({ ...b, kind: "budget", title: b.label })).join("")}</ul>`
              : `<p class="text-sm text-muted mt-2">No budget items yet. Add transport, meals or your stay below.</p>`
          }
          <form id="budget-form" class="form-stack form-divider">
            <h3 class="form-title">Add a budget item</h3>
            ${errorBox}
            ${budgetFields({}, "budget")}
            <div><button type="submit" class="btn btn-primary btn-sm">+ Add item</button></div>
          </form>
        </section>
      </div>`;

    const saved = (message) => () => {
      UI.showToast(message);
      refresh();
    };
    const findStop = (id) => trip.entries.find((e) => e.id === Number(id));
    const findBudget = (id) => trip.budgets.find((b) => b.id === Number(id));

    bindExperiencePick(attractions, "stop");
    onSubmit(
      byId("stop-form"),
      (values) => {
        lastStopDate[trip.id] = values.entryDate;
        return Store.addStop(trip.id, values);
      },
      saved("Stop added.")
    );
    onSubmit(byId("budget-form"), (values) => Store.addBudget(trip.id, values), saved("Budget item added."));

    onClick("[data-edit-stop]", (btn) => {
      const stop = findStop(btn.dataset.editStop);
      openDialog({
        title: "Edit stop",
        body: stopFields(trip, attractions, stop, "edit"),
        button: "Save stop",
        send: (values) => Store.updateStop(stop.id, values),
        done: saved("Stop saved."),
      });
    });
    onClick("[data-edit-budget]", (btn) => {
      const item = findBudget(btn.dataset.editBudget);
      openDialog({
        title: "Edit budget item",
        body: budgetFields(item, "edit"),
        button: "Save item",
        send: (values) => Store.updateBudget(item.id, values),
        done: saved("Budget item saved."),
      });
    });
    onClick("[data-delete-stop]", (btn) => {
      const stop = findStop(btn.dataset.deleteStop);
      confirmDelete("this stop", `"${stop.title}" will be removed from your itinerary.`, () => Store.deleteStop(stop.id));
    });
    onClick("[data-delete-budget]", (btn) => {
      const item = findBudget(btn.dataset.deleteBudget);
      confirmDelete("this budget item", `"${item.label}" will be removed from your budget.`, () => Store.deleteBudget(item.id));
    });
    onClick("[data-delete-trip]", () =>
      confirmDelete(
        "this trip",
        `"${trip.name}" will be deleted with all its stops and budget items. This cannot be undone.`,
        () => Store.deleteTrip(trip.id),
        () => go("trips")
      )
    );
  }

  /* ==========================================================================
     Profile and password (every role)
     ========================================================================== */
  function profileView() {
    drawNumber++;
    main.innerHTML = `
      ${header("Account", "Profile", `Signed in as ${user.email}`)}
      <div class="grid-2 dash-top mt-8">
        <form id="profile-form" class="info-card form-stack">
          <h2 class="display-sm">Your details</h2>
          ${errorBox}
          ${field("Full name", "name", { value: user.name, attrs: 'required minlength="2" maxlength="100" autocomplete="name"' })}
          ${field("Email", "email", { value: user.email, type: "email", attrs: "disabled", hint: "You sign in with this address. It cannot be changed here." })}
          <div><button type="submit" class="btn btn-primary btn-sm">Save details</button></div>
        </form>
        <form id="password-form" class="info-card form-stack">
          <h2 class="display-sm">Change password</h2>
          ${errorBox}
          <input type="text" name="username" value="${esc(user.email)}" autocomplete="username" hidden />
          ${field("Current password", "current", { type: "password", attrs: 'required autocomplete="current-password"' })}
          ${field("New password", "next", { type: "password", attrs: 'required minlength="8" autocomplete="new-password"', hint: "Use at least 8 characters. Your other devices will be signed out." })}
          ${field("Repeat new password", "repeat", { type: "password", attrs: 'required autocomplete="new-password"' })}
          <div><button type="submit" class="btn btn-primary btn-sm">Change password</button></div>
        </form>
      </div>`;

    onSubmit(
      byId("profile-form"),
      (values) => Store.updateProfile(values.name),
      (res, btn) => {
        btn.disabled = false;
        user = res.user;
        drawUserCard();
        UI.showToast("Details saved.");
      }
    );
    const passwordForm = byId("password-form");
    onSubmit(
      passwordForm,
      (values) =>
        values.next === values.repeat
          ? Store.changePassword(values.current, values.next)
          : { ok: false, error: "The two new passwords are not the same." },
      (res, btn) => {
        btn.disabled = false;
        passwordForm.reset();
        UI.showToast("Password changed.");
      }
    );
  }

  /* ==========================================================================
     Provider: listings
     ========================================================================== */
  function providerView(quiet) {
    loadView(quiet, Store.listMyListings, (listings) => {
      const count = (status) => listings.filter((l) => l.status === status).length;
      main.innerHTML = `
        ${header(
          "Provider workspace",
          "Your listings",
          "An administrator checks every new or edited listing before visitors can see it.",
          goLink("+ Add a property", "new-listing", {}, "btn-primary btn-sm")
        )}
        <div class="grid-4 stat-grid mt-8">
          ${statCard("Listings", listings.length, "All your properties")}
          ${statCard("Pending", count("PENDING"), "Waiting for review")}
          ${statCard("Approved", count("APPROVED"), "Checked by an administrator")}
          ${statCard("Rejected", count("REJECTED"), "Need changes from you")}
        </div>
        <section class="mt-8">
          <h2 class="display-sm mb-3">Your properties</h2>
          ${
            listings.length
              ? `<div class="data-list">${listings.map(listingRow).join("")}</div>`
              : UI.messageHtml(
                  "No listings yet",
                  "Add your hotel, hostel or apartment so travellers can contact you directly.",
                  goLink("Add your first property", "new-listing", {}, "btn-primary btn-sm")
                )
          }
        </section>`;
      onClick("[data-delete-listing]", (btn) => confirmDeleteListing(btn, listings));
    });
  }

  // Status, type and whether an administrator has hidden the listing
  const listingChips = (l) =>
    chip(STAY_STATUS[l.status].label, STAY_STATUS[l.status].chip) +
    chip(UI.TYPE_LABEL[l.type]) +
    (l.status === "APPROVED" && !l.published ? chip("Hidden by admin", "chip-danger") : "");

  const reviewerNote = (l) =>
    l.reviewer_note ? `<p class="review-note mt-2"><strong>Reviewer's note:</strong> ${esc(l.reviewer_note)}</p>` : "";

  function listingRow(l) {
    const isLive = l.status === "APPROVED" && l.published;
    return row({
      image: l.image || "",
      chips: listingChips(l),
      title: l.name,
      meta: joined(UI.stayLocation(l), `${money(l.price_per_night)} / night`),
      extra: reviewerNote(l),
      actions:
        (isLive ? `<a href="stay.html?slug=${encodeURIComponent(l.slug)}" class="btn btn-outline btn-xs">Public page</a>` : "") +
        goLink("Edit", "new-listing", { edit: l.id }) +
        button("Delete", `data-delete-listing="${l.id}" aria-label="Delete ${esc(l.name)}"`, DANGER),
    });
  }

  function confirmDeleteListing(btn, listings) {
    const listing = listings.find((l) => l.id === Number(btn.dataset.deleteListing));
    confirmDelete(
      "this listing",
      `"${listing.name}" will be deleted for good, also from travellers' saved places.`,
      () => Store.deleteListing(listing.id)
    );
  }

  // A photo that shows the area normally follows the destination, so it is not put in the
  // form. Only a web address the provider typed is shown again.
  function ownPhoto(listing, destinations) {
    if (!listing.is_area_photo) return listing.image || "";
    const isDestinationPhoto = destinations.some((d) => d.hero_image === listing.image);
    return /^https:/.test(listing.image || "") && !isDestinationPhoto ? listing.image : "";
  }

  function listingFormView(quiet) {
    const isAdmin = user.role === "ADMIN";
    const editId = Number(UI.param("edit")) || null;
    const back = isAdmin ? "admin-stays" : "provider";
    const backParams = isAdmin ? { status: UI.param("status") || "PENDING" } : {};
    loadView(
      quiet,
      () =>
        Promise.all([
          Store.listDestinations({ sort: "az" }),
          Store.listAmenities(),
          editId ? (isAdmin ? Store.adminStays() : Store.listMyListings()) : [],
        ]),
      ([destinations, amenities, listings]) => {
        const existing = listings.find((l) => l.id === editId);
        if (editId && !existing) return drawNotFound("Listing", back, "Back to listings");
        const l = existing || { type: "HOTEL", is_area_photo: 1, email: isAdmin ? "" : user.email, amenities: [] };
        const savedDirectly = isAdmin && existing; // an administrator's edit keeps the status

        main.innerHTML = `
          ${header(
            isAdmin ? "Administration" : "Provider workspace",
            existing ? "Edit property" : "Add a property",
            savedDirectly
              ? "Your changes are saved without a new review."
              : "An administrator checks the listing before visitors can see it."
          )}
          ${reviewerNote(l)}
          <form id="listing-form" class="info-card form-stack dash-form mt-6">
            ${errorBox}
            <div class="grid-2">
              ${field("Property name", "name", { value: l.name, attrs: 'required minlength="3" maxlength="120"' })}
              ${field("Property type", "type", { value: l.type, options: Object.entries(UI.TYPE_LABEL) })}
              ${field("Destination", "destinationId", {
                value: l.destination_id,
                attrs: "required",
                options: [["", "Choose a destination"], ...destinationOptions(destinations, l.destination_id, l.destination_name)],
              })}
              ${field("Price per night (GH₵)", "pricePerNight", { type: "number", value: l.price_per_night, attrs: 'required min="1" max="1000000" step="0.01" inputmode="decimal"' })}
              ${field("Area or neighbourhood", "area", { value: l.area, attrs: 'maxlength="120" placeholder="e.g. Osu"' })}
              ${field("Address (optional)", "address", { value: l.address, attrs: 'maxlength="255"' })}
            </div>
            ${field("Description", "description", { type: "textarea", value: l.description, attrs: 'required minlength="12" maxlength="5000" rows="5"', hint: "Rooms, atmosphere and what is nearby." })}
            ${checkboxGroup("Amenities", "amenity", amenities.map((a) => [a.name, a.name]), l.amenities)}

            <fieldset class="check-group">
              <legend class="form-title">How travellers contact you</legend>
              <div class="grid-2">
                ${field("Phone", "phone", { type: "tel", value: l.phone, attrs: 'maxlength="30" placeholder="+233"' })}
                ${field("WhatsApp", "whatsapp", { type: "tel", value: l.whatsapp, attrs: 'maxlength="30" placeholder="+233"' })}
                ${field("Email", "email", { type: "email", value: l.email, attrs: 'maxlength="190"' })}
              </div>
            </fieldset>

            ${field("Photo address (optional)", "image", {
              value: ownPhoto(l, destinations),
              attrs: IMAGE_ATTRS,
              hint: "A web address that starts with https://. Leave it empty to use the destination's photo.",
            })}
            <div>${checkbox("This photo shows the area, not the property itself", "isAreaPhoto", l.is_area_photo)}</div>
            <div class="flex flex-wrap gap-2">
              <button type="submit" class="btn btn-primary btn-sm">${savedDirectly ? "Save listing" : "Send for review"}</button>
              ${goLink("Cancel", back, backParams, "btn-outline btn-sm")}
            </div>
          </form>`;

        // Without its own photo, a listing always shows an area photo
        const image = byId("f-image");
        const areaBox = main.querySelector('[name="isAreaPhoto"]');
        const syncAreaBox = () => {
          areaBox.disabled = !image.value.trim();
          if (areaBox.disabled) areaBox.checked = true;
        };
        image.addEventListener("input", syncAreaBox);
        syncAreaBox();

        onSubmit(
          byId("listing-form"),
          (values, form) => {
            const { amenity, ...data } = values;
            return Store.saveListing({
              ...data,
              editId,
              amenities: checkedValues(form, "amenity"),
              isAreaPhoto: areaBox.checked ? 1 : 0,
            });
          },
          () => {
            UI.showToast(savedDirectly ? "Listing saved." : "Listing sent for review.");
            go(back, backParams);
          }
        );
      }
    );
  }

  /* ==========================================================================
     Administration
     ========================================================================== */
  function adminView(quiet) {
    loadView(
      quiet,
      () => Promise.all([Store.adminStats(), Store.adminStays("PENDING")]),
      ([stats, queue]) => {
        main.innerHTML = `
          ${header(
            "Administration",
            "Platform overview",
            "Listing approvals, content and accounts.",
            goLink(`Review queue (${stats.pendingStays})`, "admin-stays", {}, "btn-primary btn-sm")
          )}
          <div class="grid-3 stat-grid mt-8">
            ${statCard("Destinations", stats.destinations, `${stats.publishedDestinations} public`)}
            ${statCard("Experiences", stats.attractions, plural(stats.hiddenGems, "hidden gem"))}
            ${statCard("Stays", stats.accommodations, `${stats.approvedStays} public · ${stats.pendingStays} pending`)}
            ${statCard(
              "Accounts",
              stats.travellers + stats.providers + stats.admins,
              joined(plural(stats.travellers, "traveller"), plural(stats.providers, "provider"), plural(stats.admins, "admin"))
            )}
            ${statCard("Trips", stats.trips, "Planned by all users")}
            ${statCard("Saved places", stats.savedPlaces, "Bookmarks of all users")}
          </div>
          <section class="mt-8">
            <div class="flex items-center justify-between mb-3">
              <h2 class="display-sm">Waiting for review</h2>
              <a href="${viewUrl("admin-stays")}" data-go class="link-underline">Open queue</a>
            </div>
            ${
              queue.length
                ? `<div class="data-list">${queue
                    .slice(0, 5)
                    .map((s) =>
                      row({
                        image: s.image || "",
                        title: s.name,
                        meta: joined(UI.TYPE_LABEL[s.type], s.destination_name, `${money(s.price_per_night)} / night`),
                        actions: goLink("Review", "admin-stays"),
                      })
                    )
                    .join("")}</div>`
                : UI.messageHtml("Nothing to review", "New and edited listings will appear here.")
            }
          </section>`;
      }
    );
  }

  /* ---------------- Stay approvals ---------------- */
  function adminStaysView(quiet) {
    const asked = UI.param("status");
    const status = asked === "ALL" || Object.hasOwn(STAY_STATUS, asked) ? asked : "PENDING";
    loadView(
      quiet,
      () => Promise.all([Store.adminStays(status === "ALL" ? "" : status), Store.adminUsers()]),
      ([stays, users]) => {
        const tabs = [...Object.entries(STAY_STATUS).map(([key, s]) => [key, s.label]), ["ALL", "All"]];
        drawWithSearch(`
          ${header(
            "Administration",
            "Stay approvals",
            "Check the details, then approve the listing or reject it with a note for the provider."
          )}
          <nav class="filter-pills mt-6" aria-label="Listing status">
            ${tabs
              .map(
                ([key, label]) =>
                  `<a href="${esc(viewUrl("admin-stays", { status: key }))}" data-go class="filter-pill ${
                    key === status ? "is-active" : ""
                  }" ${key === status ? 'aria-current="true"' : ""}>${label}</a>`
              )
              .join("")}
          </nav>
          ${
            stays.length
              ? `${searchBox("Search these listings")}
                 <div class="data-list mt-4">${stays.map((s) => stayReviewRow(s, users, status)).join("")}</div>`
              : `<div class="mt-6">${
                  status === "PENDING"
                    ? UI.messageHtml("Nothing to review", "Every listing has been checked. New ones will appear here.")
                    : UI.messageHtml("No listings here", "No listing has this status.")
                }</div>`
          }`);

        const find = (btn) => stays.find((s) => s.id === Number(btn.dataset.id));
        onClick("[data-approve]", async (btn) => {
          const approve = () => Store.adminSetStayStatus(btn.dataset.id, "APPROVED");
          if (await change(btn, approve, "Approved. Visitors can see it now.")) refresh();
        });
        onClick("[data-toggle-stay]", async (btn) => {
          const toggle = () => Store.adminSetStayStatus(btn.dataset.id, "TOGGLE_PUBLISH");
          if (await change(btn, toggle, find(btn).published ? "Listing hidden." : "Listing is public again.")) refresh();
        });
        onClick("[data-reject]", (btn) => {
          const stay = find(btn);
          openDialog({
            title: `Reject ${stay.name}?`,
            body: field("Note for the provider", "note", {
              prefix: "reject",
              type: "textarea",
              attrs: 'required maxlength="500" rows="5"',
              hint: "Required. Say what must change, so the provider can fix it and send it again.",
            }),
            button: "Reject listing",
            danger: true,
            send: ({ note }) => Store.adminSetStayStatus(stay.id, "REJECTED", note.trim()),
            done: () => {
              UI.showToast("Listing rejected.");
              refresh();
            },
          });
        });
        onClick("[data-delete-listing]", (btn) => confirmDeleteListing(btn, stays));
      }
    );
  }

  function stayReviewRow(s, users, status) {
    const owner = users.find((u) => u.id === s.provider_id);
    const facts = {
      Provider: owner && `${owner.name} (${owner.email})`,
      Address: joined(s.address, s.area),
      Phone: s.phone,
      WhatsApp: s.whatsapp,
      Email: s.email,
      Amenities: s.amenities.join(", "),
      Photo: s.is_area_photo ? "Shows the area" : "Shows the property",
    };
    const data = (action, label) => `data-${action} data-id="${s.id}" aria-label="${label} ${esc(s.name)}"`;
    return row({
      image: s.image || "",
      search: joined(s.name, s.destination_name, s.area, owner && owner.name),
      chips: listingChips(s),
      title: s.name,
      meta: joined(s.destination_name, `${money(s.price_per_night)} / night`),
      extra: `
        ${reviewerNote(s)}
        <details class="row-details mt-2" ${s.status === "PENDING" ? "open" : ""}>
          <summary>Details</summary>
          <p class="mt-2">${esc(s.description)}</p>
          <dl>${Object.entries(facts)
            .map(([name, value]) => `<div><dt>${name}</dt><dd>${esc(value || "Not given")}</dd></div>`)
            .join("")}</dl>
        </details>`,
      actions:
        (s.status !== "APPROVED" ? button("Approve", data("approve", "Approve"), "btn-primary btn-xs") : "") +
        (s.status !== "REJECTED" ? button("Reject", data("reject", "Reject"), DANGER) : "") +
        (s.status === "APPROVED"
          ? button(s.published ? "Hide" : "Show", data("toggle-stay", s.published ? "Hide" : "Show"))
          : "") +
        goLink("Edit", "new-listing", { edit: s.id, status }) +
        button("Delete", `data-delete-listing="${s.id}" aria-label="Delete ${esc(s.name)}"`, DANGER),
    });
  }

  /* ---------------- Destinations and experiences: lists ---------------- */
  const isOn = (place, name) => (name === "verified" ? place.content_status === "VERIFIED" : Boolean(place[name]));

  // field name, button text when it is off, button text when it is on
  const PLACE_TOGGLES = [
    ["published", "Show", "Hide"],
    ["featured", "Feature", "Unfeature"],
    ["verified", "Mark verified", "Unverify"],
  ];

  // Both lists work the same way, so they share this function.
  function placeList({ quiet, load, title, text, editTab, addLabel, toggle, remove, toggles, imageKey, metaOf }) {
    loadView(quiet, load, (places) => {
      const placeRow = (p) =>
        row({
          image: p[imageKey] || "",
          search: joined(p.name, p.region),
          chips:
            (p.published ? chip("Public", "chip-success") : chip("Hidden", "chip-danger")) +
            (p.featured ? chip("Featured", "chip-solid") : "") +
            (p.hidden_gem ? chip("Hidden gem", "chip-gold") : "") +
            (isOn(p, "verified") ? chip("Verified") : ""),
          title: p.name,
          meta: metaOf(p),
          actions:
            goLink("Edit", editTab, { id: p.id }) +
            toggles
              .map(([name, off, on]) => button(isOn(p, name) ? on : off, `data-toggle="${name}" data-id="${p.id}"`))
              .join("") +
            button("Delete", `data-delete data-id="${p.id}" aria-label="Delete ${esc(p.name)}"`, DANGER),
        });

      drawWithSearch(`
        ${header("Content", `${title} (${places.length})`, text, goLink(addLabel, editTab, {}, "btn-primary btn-sm"))}
        ${
          places.length
            ? `${searchBox("Search by name or region")}
               <div class="data-list mt-4">${places.map(placeRow).join("")}</div>`
            : `<div class="mt-6">${UI.messageHtml("Nothing here yet", "Add the first one with the button above.")}</div>`
        }`);

      onClick("[data-toggle]", async (btn) => {
        if (await change(btn, () => toggle(Number(btn.dataset.id), btn.dataset.toggle), "Saved.")) refresh();
      });
      onClick("[data-delete]", (btn) => {
        const place = places.find((p) => p.id === Number(btn.dataset.id));
        confirmDelete(
          place.name,
          "It is deleted for good, also from saved places. To take it off the site for a while, hide it instead.",
          () => remove(place.id)
        );
      });
    });
  }

  function adminDestinationsView(quiet) {
    placeList({
      quiet,
      load: () => Store.adminDestinations(),
      title: "Destinations",
      text: "Visitors cannot see hidden destinations.",
      editTab: "admin-destination",
      addLabel: "+ Add a destination",
      imageKey: "hero_image",
      toggle: Store.adminToggleDestination,
      remove: Store.adminDeleteDestination,
      toggles: PLACE_TOGGLES,
      metaOf: (d) => joined(d.region, plural(d.stay_count, "stay"), plural(d.attraction_count, "experience")),
    });
  }

  function adminAttractionsView(quiet) {
    placeList({
      quiet,
      load: () => Store.adminAttractions(),
      title: "Experiences",
      text: "Attractions and things to do, including hidden gems.",
      editTab: "admin-attraction",
      addLabel: "+ Add an experience",
      imageKey: "image",
      toggle: Store.adminToggleAttraction,
      remove: Store.adminDeleteAttraction,
      toggles: [...PLACE_TOGGLES, ["hidden_gem", "Mark hidden gem", "Not a hidden gem"]],
      metaOf: (a) => joined(a.region, a.destination_name),
    });
  }

  /* ---------------- Destinations and experiences: forms ---------------- */
  // Lists such as tips are edited as text: one item per line, parts separated by "|".
  const LIST_PARTS = { gallery: ["url", "alt", "caption", "credit"], tips: ["title", "body"], checklist: ["label"] };

  const toLines = (items, parts) =>
    (items || [])
      .map((item) => parts.map((p) => String(item[p] || "").replace(/\s*[\r\n|]+\s*/g, " ")).join(" | "))
      .join("\n");

  const fromLines = (text, parts) =>
    text
      .split("\n")
      .filter((line) => line.trim())
      .map((line) => {
        const values = line.split("|").map((v) => v.trim());
        return Object.fromEntries(parts.map((p, i) => [p, values[i] || ""]));
      });

  const IMAGE_ATTRS = 'maxlength="255" pattern="(https://|assets/).+" title="Start with https:// or assets/"';

  // Fields that destinations and experiences have in common
  const nameFields = (p, regions) => `
    <datalist id="region-list">${regions.map((r) => `<option value="${esc(r)}"></option>`).join("")}</datalist>
    <div class="grid-2">
      ${field("Name", "name", { value: p.name, attrs: 'required maxlength="120"' })}
      ${field("Region", "region", { value: p.region, attrs: 'required maxlength="80" list="region-list"' })}
    </div>`;

  const storyFields = (p) => `
    ${field("Summary", "summary", { type: "textarea", value: p.summary, attrs: 'required maxlength="500"', hint: "One or two sentences for the cards." })}
    ${field("Description", "description", { type: "textarea", value: p.description, attrs: 'required maxlength="10000" rows="8"', hint: "Leave an empty line between paragraphs." })}`;

  const mapFields = (p) => `
    <div class="grid-3">
      ${field("Latitude", "lat", { type: "number", value: p.lat, attrs: 'min="-90" max="90" step="any"' })}
      ${field("Longitude", "lng", { type: "number", value: p.lng, attrs: 'min="-180" max="180" step="any"' })}
      ${field("Map position", "geo_precision", { value: p.geo_precision || "approximate", options: [["approximate", "Approximate"], ["exact", "Exact"]] })}
    </div>`;

  const interestFields = (p, categories) =>
    checkboxGroup("Interests", "category", categories.map((c) => [c.slug, c.name]), p.categories);

  const placeFormButtons = (back) => `
    <div class="flex flex-wrap gap-2">
      <button type="submit" class="btn btn-primary btn-sm">Save</button>
      ${goLink("Cancel", back, {}, "btn-outline btn-sm")}
    </div>`;

  function destinationFormView(quiet) {
    const id = Number(UI.param("id")) || null;
    loadView(
      quiet,
      () => Promise.all([id ? Store.adminDestinations() : [], Store.lookups()]),
      ([destinations, lookups]) => {
        const existing = destinations.find((d) => d.id === id);
        if (id && !existing) return drawNotFound("Destination", "admin-destinations", "Back to destinations");
        const d = existing || { country: "Ghana", published: 1, categories: [], best_months: [] };
        const oldLines = {};
        Object.keys(LIST_PARTS).forEach((key) => (oldLines[key] = toLines(d[key], LIST_PARTS[key])));

        main.innerHTML = `
          ${header("Content", existing ? `Edit ${d.name}` : "Add a destination", "")}
          <form id="place-form" class="info-card form-stack dash-form mt-6">
            ${errorBox}
            ${nameFields(d, lookups.regions)}
            <div class="grid-2">
              ${field("Country", "country", { value: d.country, attrs: 'required maxlength="80"' })}
              ${field("Tagline (optional)", "tagline", { value: d.tagline, attrs: 'maxlength="200"' })}
            </div>
            ${storyFields(d)}
            <div class="grid-2">
              ${field("Main photo", "hero_image", { value: d.hero_image, attrs: IMAGE_ATTRS, hint: "https://… or a file in assets/images/" })}
              ${field("Photo credit", "hero_credit", { value: d.hero_credit, attrs: 'maxlength="255"', hint: "Photographer and licence" })}
            </div>
            ${mapFields(d)}
            ${interestFields(d, lookups.categories)}
            ${checkboxGroup("Best months to visit", "month", MONTHS.map((m, i) => [i + 1, m]), d.best_months)}
            ${field("Best time, explained", "best_time", { type: "textarea", value: d.best_time, attrs: 'maxlength="2000"' })}
            ${field("Getting there", "getting_there", { type: "textarea", value: d.getting_there, attrs: 'maxlength="2000"' })}
            ${field("Getting around", "getting_around", { type: "textarea", value: d.getting_around, attrs: 'maxlength="2000"' })}
            ${field("Local tips", "tips", { type: "textarea", value: oldLines.tips, attrs: 'rows="5"', hint: "One tip per line: Title | Text" })}
            ${field("Packing checklist", "checklist", { type: "textarea", value: oldLines.checklist, attrs: 'rows="6"', hint: "One item per line." })}
            ${field("Gallery", "gallery", { type: "textarea", value: oldLines.gallery, attrs: 'rows="5"', hint: "One photo per line: https://… or assets/… | What it shows | Caption | Credit" })}
            ${field("Position in lists", "sort", { type: "number", value: d.sort ?? 0, attrs: 'min="0" max="100000"', hint: "Lower numbers come first." })}
            <div class="flex flex-wrap gap-2">
              ${checkbox("Visitors can see it", "published", d.published)}
              ${checkbox("Featured on the homepage", "featured", d.featured)}
            </div>
            ${placeFormButtons("admin-destinations")}
          </form>`;

        onSubmit(
          byId("place-form"),
          (values, form) => {
            const { category, month, ...data } = values;
            // Send a list only when its text was changed, so the stored one stays exact
            Object.keys(LIST_PARTS).forEach((key) => {
              const typed = data[key].replace(/\r\n/g, "\n");
              if (existing && typed === oldLines[key]) delete data[key];
              else data[key] = fromLines(typed, LIST_PARTS[key]);
            });
            return Store.adminSaveDestination({
              ...data,
              ...(id ? { id } : {}),
              categories: checkedValues(form, "category"),
              best_months: checkedValues(form, "month").map(Number),
              published: values.published ? 1 : 0,
              featured: values.featured ? 1 : 0,
            });
          },
          () => {
            UI.showToast("Destination saved.");
            go("admin-destinations");
          }
        );
      }
    );
  }

  function attractionFormView(quiet) {
    const id = Number(UI.param("id")) || null;
    loadView(
      quiet,
      () => Promise.all([id ? Store.adminAttractions() : [], Store.adminDestinations(), Store.lookups()]),
      ([attractions, destinations, lookups]) => {
        const existing = attractions.find((a) => a.id === id);
        if (id && !existing) return drawNotFound("Experience", "admin-attractions", "Back to experiences");
        const a = existing || { published: 1, categories: [] };
        main.innerHTML = `
          ${header("Content", existing ? `Edit ${a.name}` : "Add an experience", "")}
          <form id="place-form" class="info-card form-stack dash-form mt-6">
            ${errorBox}
            ${nameFields(a, lookups.attractionRegions)}
            <div class="grid-2">
              ${field("Destination (optional)", "destination_id", {
                value: a.destination_id,
                options: [["", "None"], ...destinations.map((d) => [d.id, d.name])],
              })}
              ${field("Nearest town (optional)", "nearest_town", { value: a.nearest_town, attrs: 'maxlength="120"' })}
            </div>
            ${storyFields(a)}
            ${field("Photo", "image", { value: a.image, attrs: IMAGE_ATTRS, hint: "https://… or a file in assets/images/" })}
            ${mapFields(a)}
            ${interestFields(a, lookups.categories)}
            <div class="flex flex-wrap gap-2">
              ${checkbox("Visitors can see it", "published", a.published)}
              ${checkbox("Featured", "featured", a.featured)}
              ${checkbox("Hidden gem", "hidden_gem", a.hidden_gem)}
            </div>
            ${placeFormButtons("admin-attractions")}
          </form>`;

        onSubmit(
          byId("place-form"),
          (values, form) => {
            const { category, ...data } = values;
            return Store.adminSaveAttraction({
              ...data,
              ...(id ? { id } : {}),
              categories: checkedValues(form, "category"),
              published: values.published ? 1 : 0,
              featured: values.featured ? 1 : 0,
              hidden_gem: values.hidden_gem ? 1 : 0,
            });
          },
          () => {
            UI.showToast("Experience saved.");
            go("admin-attractions");
          }
        );
      }
    );
  }

  /* ---------------- Travel guide: tips and checklist ---------------- */
  const GUIDE_KINDS = [["TIP", "Tips"], ["CHECKLIST", "Checklist"]];

  function adminGuideView(quiet) {
    loadView(quiet, Store.adminGuideItems, (items) => {
      const guideRow = (i) =>
        row({
          title: i.title,
          meta: i.body,
          actions:
            button("Edit", `data-edit-guide="${i.id}" aria-label="Edit ${esc(i.title)}"`) +
            button("Delete", `data-delete-guide="${i.id}" aria-label="Delete ${esc(i.title)}"`, DANGER),
        });

      main.innerHTML = `
        ${header(
          "Content",
          "Travel guide",
          "General tips and the preparation checklist for first-time travellers.",
          button("+ Add an item", "data-add-guide", "btn-primary btn-sm")
        )}
        ${GUIDE_KINDS.map(([kind, title]) => {
          const list = items.filter((i) => i.kind === kind);
          return `
            <section class="mt-8">
              <h2 class="display-sm mb-3">${title} (${list.length})</h2>
              ${
                list.length
                  ? `<div class="data-list">${list.map(guideRow).join("")}</div>`
                  : `<p class="info-card text-sm text-muted">Nothing here yet.</p>`
              }
            </section>`;
        }).join("")}`;

      const openForm = (item) =>
        openDialog({
          title: item ? "Edit guide item" : "Add a guide item",
          body: `
            ${field("List", "kind", { prefix: "guide", value: item ? item.kind : "TIP", options: GUIDE_KINDS })}
            ${field("Title", "title", { prefix: "guide", value: item ? item.title : "", attrs: 'required maxlength="150"' })}
            ${field("Text (optional)", "body", { prefix: "guide", type: "textarea", value: item ? item.body : "", attrs: 'maxlength="2000"' })}`,
          button: "Save item",
          // New items go to the end of the list
          send: (values) => Store.adminSaveGuideItem(item ? { ...values, id: item.id } : { ...values, sort: 1000 }),
          done: () => {
            UI.showToast("Guide item saved.");
            refresh();
          },
        });
      const find = (id) => items.find((i) => i.id === Number(id));
      onClick("[data-add-guide]", () => openForm(null));
      onClick("[data-edit-guide]", (btn) => openForm(find(btn.dataset.editGuide)));
      onClick("[data-delete-guide]", (btn) => {
        const item = find(btn.dataset.deleteGuide);
        confirmDelete("this guide item", `"${item.title}" will be removed from the travel guide.`, () =>
          Store.adminDeleteGuideItem(item.id)
        );
      });
    });
  }

  /* ---------------- Users ---------------- */
  const ROLE_CHIP = { TRAVELLER: "chip-muted", PROVIDER: "chip-gold", ADMIN: "chip-solid" };

  function adminUsersView(quiet) {
    loadView(quiet, () => Store.adminUsers(), (users) => {
      const userRow = (u) => {
        const blockLabel = u.is_active ? "Block" : "Unblock";
        const controls = `
          <select class="field field-sm" data-role="${u.id}" aria-label="Role of ${esc(u.name)}">
            ${Object.entries(ROLE_LABEL)
              .map(([role, label]) => `<option value="${role}" ${role === u.role ? "selected" : ""}>${label}</option>`)
              .join("")}
          </select>
          ${button(blockLabel, `data-block="${u.id}" aria-label="${blockLabel} ${esc(u.name)}"`, u.is_active ? DANGER : undefined)}`;
        return row({
          search: joined(u.name, u.email),
          chips: chip(ROLE_LABEL[u.role], ROLE_CHIP[u.role]) + (u.is_active ? "" : chip("Blocked", "chip-danger")),
          title: u.name,
          meta: joined(u.email, `Joined ${UI.formatDateShort(u.created_at.slice(0, 10))}`),
          actions: u.id === user.id ? `<span class="text-xs text-muted">This is you</span>` : controls,
        });
      };

      drawWithSearch(`
        ${header("Accounts", `Users (${users.length})`, "Change what someone may do, or block an account. You cannot change your own.")}
        ${searchBox("Search by name or email")}
        <div class="data-list mt-4">${users.map(userRow).join("")}</div>`);

      const find = (id) => users.find((u) => u.id === Number(id));
      const saved = () => {
        UI.showToast("Account updated.");
        refresh();
      };
      main.querySelectorAll("[data-role]").forEach((select) =>
        select.addEventListener("change", () => {
          const person = find(select.dataset.role);
          const role = select.value;
          select.value = person.role; // changes only after the confirmation
          openDialog({
            title: `Change the role of ${person.name}?`,
            body: `<p class="text-sm">From ${ROLE_LABEL[person.role]} to ${ROLE_LABEL[role]}. ${
              role === "ADMIN"
                ? "Administrators can change all content, listings and accounts."
                : "The new role works immediately."
            }</p>`,
            button: "Change role",
            send: () => Store.adminSetUserRole(person.id, role),
            done: saved,
          });
        })
      );
      onClick("[data-block]", async (btn) => {
        const person = find(btn.dataset.block);
        if (!person.is_active) {
          if (await change(btn, () => Store.adminSetUserActive(person.id, true), "Account unblocked.")) refresh();
          return;
        }
        openDialog({
          title: `Block ${person.name}?`,
          body: `<p class="text-sm">They are signed out immediately and cannot sign in until you unblock the account.</p>`,
          button: "Block account",
          danger: true,
          send: () => Store.adminSetUserActive(person.id, false),
          done: saved,
        });
      });
    });
  }
})();
