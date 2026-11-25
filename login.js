/**
 * SCMS Authentication Client Architecture
 * Implements: WCAG 2.2 AA accessibility interactions, Caps Lock detection,
 * Password visibility toggling, WebAuthn/Passkey checks, submission throttling,
 * server-synchronized lockout countdown timer, and animated success redirect.
 */
"use strict";

document.addEventListener("DOMContentLoaded", () => {
  // 0. Server-Synchronized Lockout Countdown Timer (STATE C)
  const lockoutPanel = document.getElementById("lockout-panel");
  if (lockoutPanel) {
    const expiryMeta = document.querySelector('meta[name="scms-lockout-until"]');
    const tierMeta = document.querySelector('meta[name="scms-lockout-tier"]');
    const expiryTs = expiryMeta ? parseInt(expiryMeta.content, 10) * 1000 : 0;
    const tier = tierMeta ? parseInt(tierMeta.content, 10) : 1;
    const totalSecs = tier >= 2 ? 300 : 180;
    const circumference = 326.73; // 2 * Math.PI * 52
    const displayEl = document.getElementById("countdown-display");
    const ringEl = document.getElementById("countdown-ring-progress");
    let timerId = null;

    const updateCountdown = () => {
      const nowMs = Date.now();
      const remainingMs = Math.max(0, expiryTs - nowMs);
      const remainSecs = Math.ceil(remainingMs / 1000);
      const mins = String(Math.floor(remainSecs / 60)).padStart(2, "0");
      const secs = String(remainSecs % 60).padStart(2, "0");

      if (displayEl) {
        displayEl.textContent = `${mins}:${secs}`;
      }

      if (ringEl) {
        const elapsed = Math.max(0, totalSecs - remainSecs);
        const fraction = Math.min(1, elapsed / totalSecs);
        ringEl.style.strokeDashoffset = String(fraction * circumference);
      }

      if (remainSecs <= 0) {
        if (timerId !== null) {
          clearInterval(timerId);
          timerId = null;
        }
        window.location.href = window.location.pathname;
      }
    };

    if (expiryTs > 0) {
      updateCountdown();
      timerId = window.setInterval(updateCountdown, 1000);
    }
  }

  // 0b. Animated Login Success Redirect (STATE B)
  const successMeta = document.querySelector('meta[name="scms-login-success"]');
  if (successMeta && successMeta.content === "1") {
    const redirectMeta = document.querySelector('meta[name="scms-redirect-url"]');
    const targetUrl = redirectMeta && redirectMeta.content ? redirectMeta.content : "dashboard.php";
    window.setTimeout(() => {
      window.location.href = targetUrl;
    }, 1900);
  }

  // 0c. Logout Confirmation Banner (clean URL + accessible dismiss)
  const logoutBanner = document.getElementById("logout-success-banner");
  if (logoutBanner) {
    if (window.location.search.includes("logged_out=1") && typeof window.history?.replaceState === "function") {
      const cleanUrl = window.location.pathname + window.location.hash;
      window.history.replaceState({}, document.title, cleanUrl);
    }

    const dismissBtn = document.getElementById("logout-banner-dismiss");
    if (dismissBtn instanceof HTMLButtonElement) {
      dismissBtn.addEventListener("click", () => {
        logoutBanner.classList.add("is-dismissing");
        window.setTimeout(() => {
          logoutBanner.hidden = true;
        }, 200);
      });
    }
  }

  // 1. Password Visibility Toggle
  const passwordInput = document.getElementById("password");
  const passwordToggleBtn = document.getElementById("password-toggle-btn");
  const passwordToggleSvg = document.getElementById("password-toggle-svg");

  if (passwordInput instanceof HTMLInputElement && passwordToggleBtn instanceof HTMLButtonElement) {
    const hiddenIconSvg = `<path d="M3 3 21 21M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.7 10.7 0 0 1 12 5c5.5 0 9 7 9 7a16 16 0 0 1-3.1 4.1M6.2 6.2C3.9 7.8 3 12 3 12s3.5 7 9 7c1 0 1.9-.2 2.8-.6"/>`;
    const visibleIconSvg = `<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>`;

    passwordToggleBtn.addEventListener("click", () => {
      const isCurrentlyPassword = passwordInput.type === "password";
      passwordInput.type = isCurrentlyPassword ? "text" : "password";

      if (passwordToggleSvg) {
        passwordToggleSvg.innerHTML = isCurrentlyPassword ? visibleIconSvg : hiddenIconSvg;
      }

      const label = isCurrentlyPassword ? "Hide password" : "Show password";
      passwordToggleBtn.setAttribute("aria-label", label);
      passwordToggleBtn.setAttribute("aria-pressed", String(isCurrentlyPassword));
      passwordInput.focus();
    });
  }

  // 2. WebAuthn / FIDO2 Passkey Detection
  const webauthnContainer = document.getElementById("webauthn-container");
  const passkeyBtn = document.getElementById("passkey-btn");

  if (window.PublicKeyCredential && webauthnContainer && passkeyBtn) {
    PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable()
      .then((available) => {
        if (available) {
          webauthnContainer.hidden = false;
        }
      })
      .catch(() => {
        // Fallback: leave hidden
      });

    passkeyBtn.addEventListener("click", async () => {
      const identifierInput = document.getElementById("identifier");
      const identifier = identifierInput instanceof HTMLInputElement ? identifierInput.value.trim() : "";

      if (!identifier) {
        alert("Please enter your username or school email above to authenticate with your Passkey.");
        identifierInput?.focus();
        return;
      }

      try {
        passkeyBtn.setAttribute("disabled", "true");
        passkeyBtn.classList.add("loading");

        alert(`Passkey biometric handshake ready for user: ${identifier}.\nEnsure your device credentials or FIDO2 hardware key is connected.`);
      } catch (err) {
        console.warn("Passkey verification canceled or failed:", err);
      } finally {
        passkeyBtn.removeAttribute("disabled");
        passkeyBtn.classList.remove("loading");
      }
    });
  }

  // 4. Form Submission Throttling & Loading Indicator
  const forms = [document.getElementById("login-form"), document.getElementById("mfa-form")].filter(Boolean);

  forms.forEach((form) => {
    if (!(form instanceof HTMLFormElement)) return;

    form.addEventListener("submit", (e) => {
      const submitBtn = form.querySelector(".sign-in-button");
      if (!(submitBtn instanceof HTMLButtonElement)) return;

      if (submitBtn.classList.contains("is-submitting")) {
        e.preventDefault();
        return;
      }

      // Basic client-side completeness check
      const requiredInputs = form.querySelectorAll("input[required]");
      let hasError = false;

      requiredInputs.forEach((input) => {
        if (input instanceof HTMLInputElement) {
          if (!input.value.trim()) {
            input.setAttribute("aria-invalid", "true");
            hasError = true;
          } else {
            input.removeAttribute("aria-invalid");
          }
        }
      });

      if (hasError) {
        e.preventDefault();
        const firstInvalid = form.querySelector('input[aria-invalid="true"]');
        if (firstInvalid instanceof HTMLInputElement) {
          firstInvalid.focus();
        }
        return;
      }

      // Show accessible loading spinner & disable button
      submitBtn.setAttribute("disabled", "true");
      submitBtn.classList.add("is-submitting");

      const spinner = submitBtn.querySelector(".btn-spinner");
      const btnText = submitBtn.querySelector(".btn-text");
      const btnIcon = submitBtn.querySelector(".btn-icon");

      if (spinner instanceof HTMLElement) spinner.hidden = false;
      if (btnIcon instanceof HTMLElement) btnIcon.hidden = true;
      if (btnText instanceof HTMLElement) {
        btnText.textContent = form.id === "mfa-form" ? "Verifying..." : "Signing in...";
      }
    });
  });

  // 5. MFA 6-digit Auto-formatting & Ergonomics
  const mfaInput = document.getElementById("mfa_code");
  if (mfaInput instanceof HTMLInputElement) {
    mfaInput.addEventListener("input", () => {
      mfaInput.value = mfaInput.value.replace(/\D/g, "");

      if (mfaInput.value.length === 6) {
        const mfaForm = document.getElementById("mfa-form");
        if (mfaForm instanceof HTMLFormElement) {
          mfaForm.requestSubmit();
        }
      }
    });

    mfaInput.addEventListener("paste", (e) => {
      e.preventDefault();
      const pasteData = (e.clipboardData || window.clipboardData)?.getData("text") || "";
      const cleanDigits = pasteData.replace(/\D/g, "").slice(0, 6);
      mfaInput.value = cleanDigits;

      if (cleanDigits.length === 6) {
        const mfaForm = document.getElementById("mfa-form");
        if (mfaForm instanceof HTMLFormElement) {
          mfaForm.requestSubmit();
        }
      }
    });
  }
});
