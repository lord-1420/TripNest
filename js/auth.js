/* ==========================================================================
   TripNest — Auth Pages (Sign In & Sign Up)
   ========================================================================== */
(function () {
  const Store = window.TripNestStore;
  const UI = window.TripNestUI;
  const MIN_PASSWORD = 8;

  document.addEventListener("DOMContentLoaded", async () => {
    const mode = document.body.dataset.page; // 'sign-in' or 'sign-up'
    const nextUrl = safeNextUrl(UI.param("next"));

    // Mount Logos
    document.getElementById("auth-logo-light").innerHTML = UI.logoHtml({ tone: "light" });
    document.getElementById("auth-logo-dark").innerHTML = UI.logoHtml({ tone: "dark" });

    // Background Ghana drone video (desktop only, respecting reduced motion)
    UI.attachBackgroundVideo({
      videoEl: document.getElementById("auth-bg-video"),
      toggleBtn: document.getElementById("auth-video-toggle"),
      desktopOnly: true,
    });

    // Keep the return link when moving between the two pages
    if (nextUrl) document.getElementById("auth-switch").href += `?next=${encodeURIComponent(nextUrl)}`;

    if (mode === "sign-in") initSignIn(nextUrl);
    if (mode === "sign-up") initSignUp(nextUrl);

    // Someone who is already signed in has nothing to do here
    await Store.ready;
    const user = Store.getSession();
    if (user) window.location.replace(nextUrl || Store.dashboardHome(user.role));
  });

  // Only a page of this site is accepted, such as "stay.html?slug=x".
  // Other websites and "javascript:" links do not match, so they are ignored.
  function safeNextUrl(raw) {
    if (!/^[a-zA-Z0-9_-]+\.html([?#].*)?$/.test(raw)) return "";
    return /^sign-(in|up)\.html/.test(raw) ? "" : raw;
  }

  function showError(message, field) {
    const box = document.getElementById("auth-error");
    box.textContent = message;
    box.classList.toggle("hidden", !message);
    document.querySelectorAll(".field").forEach((f) => f.removeAttribute("aria-invalid"));
    if (!message) return;
    if (field) {
      field.setAttribute("aria-invalid", "true");
      field.focus();
    } else {
      box.focus();
    }
  }

  // Runs the request with the button switched off, so nobody sends it twice.
  async function submit(form, nextUrl, request) {
    const btn = form.querySelector('button[type="submit"]');
    showError("");
    btn.disabled = true;
    const res = await request();
    btn.disabled = false;
    if (!res.ok) {
      showError(res.error);
      return;
    }
    window.location.href = nextUrl || Store.dashboardHome(res.user.role);
  }

  function initSignIn(nextUrl) {
    const form = document.getElementById("signin-form");
    const email = document.getElementById("signin-email");
    const password = document.getElementById("signin-password");

    if (nextUrl) {
      const notice = document.getElementById("auth-notice");
      notice.textContent = "Please sign in to continue. We will take you back to where you were.";
      notice.classList.remove("hidden");
    }
    showDemoAccounts(email, password);

    form.addEventListener("submit", (e) => {
      e.preventDefault();
      if (!email.value.trim() || !email.checkValidity()) return showError("Enter a valid email address.", email);
      if (!password.value) return showError("Enter your password.", password);
      submit(form, nextUrl, () => Store.signIn(email.value.trim(), password.value));
    });
  }

  // Demo accounts are for testing on your own computer, never on a live site.
  function showDemoAccounts(email, password) {
    if (!["localhost", "127.0.0.1"].includes(window.location.hostname)) return;
    const box = document.getElementById("demo-box");
    box.innerHTML = `
      <p class="eyebrow">Demo accounts (this computer only)</p>
      <div class="mt-2">
        ${["traveller", "provider", "admin"]
          .map(
            (role) => `
            <div class="demo-row">
              <span class="text-muted">${role[0].toUpperCase() + role.slice(1)}</span>
              <button type="button" class="demo-fill-btn" data-demo-email="${role}@tripnest.gh">${role}@tripnest.gh</button>
            </div>`
          )
          .join("")}
      </div>`;
    box.classList.remove("hidden");
    box.querySelectorAll("[data-demo-email]").forEach((btn) => {
      btn.addEventListener("click", () => {
        email.value = btn.dataset.demoEmail;
        password.value = "tripnest123";
        showError("");
        email.focus();
      });
    });
  }

  function initSignUp(nextUrl) {
    const form = document.getElementById("signup-form");
    const name = document.getElementById("signup-name");
    const email = document.getElementById("signup-email");
    const password = document.getElementById("signup-password");
    const role = document.getElementById("signup-role");
    if (UI.param("role") === "provider") role.value = "PROVIDER";

    form.addEventListener("submit", (e) => {
      e.preventDefault();
      if (name.value.trim().length < 2) return showError("Enter your full name.", name);
      if (!email.value.trim() || !email.checkValidity()) return showError("Enter a valid email address.", email);
      if (password.value.length < MIN_PASSWORD) {
        return showError(`Your password needs at least ${MIN_PASSWORD} characters.`, password);
      }
      submit(form, nextUrl, () =>
        Store.signUp({
          name: name.value.trim(),
          email: email.value.trim(),
          password: password.value,
          role: role.value,
        })
      );
    });
  }
})();
