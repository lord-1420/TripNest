/* ==========================================================================
   TripNest — Talks to the PHP API
   get() and post() always resolve to an answer object and never throw.
   ========================================================================== */
(function () {
  const OFFLINE = "We could not reach TripNest. Check your connection and try again.";
  const BROKEN = "Something went wrong on our side. Please try again in a moment.";

  let csrfToken = "";

  // Sends one request. A network problem or a broken answer becomes {ok: false, ...}.
  async function send(url, options) {
    let res;
    try {
      res = await fetch(url, options);
    } catch {
      return { ok: false, status: 0, error: OFFLINE };
    }
    let answer = null;
    try {
      answer = await res.json();
    } catch {
      /* not JSON, handled below */
    }
    if (!answer || typeof answer !== "object") {
      return { ok: false, status: res.status, error: BROKEN };
    }
    if (answer.csrfToken) csrfToken = answer.csrfToken;
    if (!answer.ok) {
      return { ...answer, ok: false, status: res.status, error: answer.error || BROKEN };
    }
    return answer;
  }

  // Addresses are relative, so the site also works in a subfolder.
  function buildUrl(path, params) {
    const query = new URLSearchParams();
    Object.entries(params || {}).forEach(([key, value]) => {
      if (value === true) query.set(key, "1");
      else if (value || value === 0) query.set(key, value);
    });
    const qs = query.toString();
    return "api/" + path + (qs ? (path.includes("?") ? "&" : "?") + qs : "");
  }

  function get(path, params) {
    return send(buildUrl(path, params), { headers: { Accept: "application/json" } });
  }

  function refreshToken() {
    return get("auth.php?action=me");
  }

  async function post(path, data) {
    const attempt = () =>
      send(buildUrl(path), {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          Accept: "application/json",
          "X-CSRF-Token": csrfToken,
        },
        body: JSON.stringify(data || {}),
      });

    if (!csrfToken) await refreshToken();
    let answer = await attempt();
    if (answer.csrf) {
      // The token was out of date: get a new one and try once more.
      await refreshToken();
      answer = await attempt();
    }
    return answer;
  }

  window.TripNestApi = { get, post };
})();
