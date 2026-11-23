/**
 * SCMS Authentication Client Architecture
 * Implements: WCAG 2.2 AA accessibility interactions, Caps Lock detection,
 * Password visibility toggling, WebAuthn/Passkey checks, and submission throttling.
 */
"use strict";

document.addEventListener("DOMContentLoaded", () => {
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

  // 2. Real-Time Caps Lock Detection
  const capsLockWarning = document.getElementById("caps-lock-warning");
  if (passwordInput && capsLockWarning) {
    const checkCapsLock = (event) => {
      if (event instanceof KeyboardEvent && typeof event.getModifierState === "function") {
        const isCapsLock = event.getModifierState("CapsLock");
        capsLockWarning.hidden = !isCapsLock;
      }
    };

    passwordInput.addEventListener("keydown", checkCapsLock);
    passwordInput.addEventListener("keyup", checkCapsLock);
    passwordInput.addEventListener("blur", () => {
      capsLockWarning.hidden = true;
    });
  }

  // 3. WebAuthn / FIDO2 Passkey Detection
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

        // Request WebAuthn challenge from endpoint if enabled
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
      // Allow only digits
      mfaInput.value = mfaInput.value.replace(/\D/g, "");

      // Auto-submit when exactly 6 digits are provided
      if (mfaInput.value.length === 6) {
        const mfaForm = document.getElementById("mfa-form");
        if (mfaForm instanceof HTMLFormElement) {
          mfaForm.requestSubmit();
        }
      }
    });

    // Handle paste event nicely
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
