/* ==========================================================================
   TripNest — Data layer
   Reads return the data itself (an empty list or null if it failed, with the
   reason in Store.lastError). Writes return {ok, error?, ...}.
   ========================================================================== */
(function () {
  const Api = window.TripNestApi;

  let session = null; // the signed-in user, or null
  let lookupsRequest = null;
  let savedRequest = null;
  let pendingReads = 0;

  const Store = { lastError: "", lastStatus: 0 };

  // If the server says we are signed out, forget the user here too.
  function checkSession(answer) {
    if (answer.authRequired) {
      session = null;
      savedRequest = null;
    }
    return answer;
  }

  async function read(path, params) {
    // Pages often load several things at once: keep an error until all are done.
    if (pendingReads === 0) {
      Store.lastError = "";
      Store.lastStatus = 0;
    }
    pendingReads++;
    const answer = checkSession(await Api.get(path, params));
    pendingReads--;
    if (!answer.ok) {
      Store.lastError = answer.error;
      Store.lastStatus = answer.status;
    }
    return answer;
  }

  async function write(path, data) {
    return checkSession(await Api.post(path, data));
  }

  // A plain list, or {items, pagination} when a page was asked for.
  async function readList(path, key, opts) {
    const answer = await read(path, opts);
    const items = (answer.ok && answer[key]) || [];
    if (!opts || !opts.page) return items;
    const pagination = answer.pagination || { page: 1, perPage: items.length, total: items.length, pages: 1 };
    return { items, pagination, error: answer.ok ? "" : answer.error };
  }

  async function readOne(path, key, params) {
    const answer = await read(path, params);
    return (answer.ok && answer[key]) || null;
  }

  /* ---------------- Accounts ---------------- */
  Store.ready = Api.get("auth.php?action=me").then((answer) => {
    session = (answer.ok && answer.user) || null;
  });

  Store.getSession = () => session;

  function useAccount(answer) {
    if (answer.ok && answer.user) {
      session = answer.user;
      savedRequest = null;
    }
    return answer;
  }

  Store.signIn = async (email, password) =>
    useAccount(await write("auth.php?action=login", { email, password }));

  Store.signUp = async ({ name, email, password, role }) =>
    useAccount(await write("auth.php?action=register", { name, email, password, role }));

  Store.signOut = async () => {
    const answer = await write("auth.php?action=logout");
    if (answer.ok) {
      session = null;
      savedRequest = null;
    }
    return answer;
  };

  Store.updateProfile = async (name) => useAccount(await write("auth.php?action=update_profile", { name }));

  Store.changePassword = (currentPassword, newPassword) =>
    write("auth.php?action=change_password", { currentPassword, newPassword });

  Store.dashboardHome = (role) => {
    if (role === "ADMIN") return "dashboard.html?tab=admin";
    if (role === "PROVIDER") return "dashboard.html?tab=provider";
    return "dashboard.html?tab=overview";
  };

  /* ---------------- Public information ---------------- */
  // Categories, amenities, regions and totals. Loaded once per page.
  Store.lookups = async () => {
    if (!lookupsRequest) lookupsRequest = read("lookups.php");
    const answer = await lookupsRequest;
    if (answer.ok) return answer;
    lookupsRequest = null; // try again next time
    return { categories: [], amenities: [], countries: [], regions: [], attractionRegions: [], stats: null };
  };

  Store.listCategories = async (kind) =>
    (await Store.lookups()).categories.filter((c) => !kind || c.kind === kind || c.kind === "BOTH");

  Store.listAmenities = async () => (await Store.lookups()).amenities;

  Store.listRegions = async (source) => {
    const lookups = await Store.lookups();
    return source === "attractions" ? lookups.attractionRegions : lookups.regions;
  };

  Store.publicStats = async () => (await Store.lookups()).stats;

  Store.listDestinations = (opts) => readList("destinations.php", "destinations", opts);
  Store.listAttractions = (opts) => readList("attractions.php", "attractions", opts);
  Store.listAccommodations = (opts) => readList("accommodations.php", "accommodations", opts);

  Store.getDestination = (slug) => readOne("destinations.php", "destination", { slug });
  Store.getAttraction = (slug) => readOne("attractions.php", "attraction", { slug });
  Store.getAccommodation = (slug) => readOne("accommodations.php", "accommodation", { slug });

  // Same region first, then the others.
  Store.relatedDestinations = async (dest, limit = 3) => {
    const all = (await Store.listDestinations()).filter((d) => d.id !== dest.id);
    const near = all.filter((d) => d.region === dest.region);
    const rest = all.filter((d) => d.region !== dest.region);
    return [...near, ...rest].slice(0, limit);
  };

  // Same destination first, then the same region, then the others.
  Store.nearbyAttractions = async (att, limit = 3) => {
    const distance = (a) => {
      if (att.destination_id && a.destination_id === att.destination_id) return 0;
      return a.region === att.region ? 1 : 2;
    };
    return (await Store.listAttractions())
      .filter((a) => a.id !== att.id)
      .sort((a, b) => distance(a) - distance(b))
      .slice(0, limit);
  };

  Store.searchSuggestions = async (q) => {
    const text = String(q || "").trim();
    if (!text) return [];
    const answer = await read("search.php", { q: text });
    return (answer.ok && answer.suggestions) || [];
  };

  Store.guide = async () => {
    const answer = await read("guide.php");
    return { tips: answer.tips || [], checklist: answer.checklist || [] };
  };

  // params: destinationId, nights, travellers, type, style
  Store.estimateBudget = (params) => readOne("budget.php", "estimate", params);

  /* ---------------- Saved places ---------------- */
  Store.getSaved = async () => {
    const empty = { destinations: [], attractions: [], stays: [] };
    if (!session) return empty;
    if (!savedRequest) savedRequest = read("saved.php");
    const answer = await savedRequest;
    if (answer.ok) {
      return { destinations: answer.destinations, attractions: answer.attractions, stays: answer.stays };
    }
    savedRequest = null;
    return empty;
  };

  // kind: destination, attraction or stay
  Store.isSaved = async (kind, id) => {
    await Store.ready;
    const saved = await Store.getSaved();
    return saved[`${kind}s`].some((item) => item.id === Number(id));
  };

  Store.toggleSaved = async (kind, id) => {
    await Store.ready;
    if (!session) return { ok: false, authRequired: true, error: "Please sign in to save places." };
    const answer = await write("saved.php", { kind, id });
    savedRequest = null;
    return answer;
  };

  /* ---------------- Trips ---------------- */
  Store.listTrips = () => readList("trips.php", "trips");
  Store.getTrip = (id) => readOne("trips.php", "trip", { id });
  Store.createTrip = (fields) => write("trips.php?action=create", fields);
  Store.updateTrip = (id, fields) => write("trips.php?action=update", { ...fields, id });
  Store.deleteTrip = (id) => write("trips.php?action=delete", { id });

  Store.addStop = (tripId, fields) => write("trips.php?action=add_stop", { ...fields, tripId });
  Store.updateStop = (id, fields) => write("trips.php?action=update_stop", { ...fields, id });
  Store.deleteStop = (id) => write("trips.php?action=delete_stop", { id });

  Store.addBudget = (tripId, fields) => write("trips.php?action=add_budget", { ...fields, tripId });
  Store.updateBudget = (id, fields) => write("trips.php?action=update_budget", { ...fields, id });
  Store.deleteBudget = (id) => write("trips.php?action=delete_budget", { id });

  /* ---------------- Provider listings ---------------- */
  Store.listMyListings = () => readList("provider.php", "listings");
  Store.saveListing = (payload) => write("provider.php?action=save", payload);
  Store.deleteListing = (id) => write("provider.php?action=delete", { id });

  /* ---------------- Administration ---------------- */
  Store.adminStats = () => readOne("admin.php?action=stats", "stats");
  Store.adminUsers = (opts) => readList("admin.php?action=users", "users", opts);
  Store.adminDestinations = (opts) => readList("admin.php?action=destinations", "destinations", opts);
  Store.adminAttractions = (opts) => readList("admin.php?action=attractions", "attractions", opts);
  Store.adminStays = (status, opts) =>
    readList("admin.php?action=accommodations", "accommodations", { ...opts, status });

  Store.adminSaveDestination = (data) => write("admin.php?action=save_destination", data);
  Store.adminSaveAttraction = (data) => write("admin.php?action=save_attraction", data);
  Store.adminToggleDestination = (id, field) => write("admin.php?action=toggle_destination", { id, field });
  Store.adminToggleAttraction = (id, field) => write("admin.php?action=toggle_attraction", { id, field });
  Store.adminDeleteDestination = (id) => write("admin.php?action=delete_destination", { id });
  Store.adminDeleteAttraction = (id) => write("admin.php?action=delete_attraction", { id });
  Store.adminSetStayStatus = (id, status, note) =>
    write("admin.php?action=set_stay_status", { id, status, note: note || "" });
  Store.adminSetUserActive = (id, active) =>
    write("admin.php?action=set_user_active", { id, active: active ? 1 : 0 });
  Store.adminSetUserRole = (id, role) => write("admin.php?action=set_user_role", { id, role });

  // Guide items as one list, each with its kind (TIP or CHECKLIST).
  Store.adminGuideItems = async () => {
    const guide = await Store.guide();
    return [
      ...guide.tips.map((item) => ({ ...item, kind: "TIP" })),
      ...guide.checklist.map((item) => ({ ...item, kind: "CHECKLIST" })),
    ];
  };
  Store.adminSaveGuideItem = (data) => write("admin.php?action=save_guide_item", data);
  Store.adminDeleteGuideItem = (id) => write("admin.php?action=delete_guide_item", { id });

  window.TripNestStore = Store;
})();
