"use strict";

const passwordInput = document.querySelector("#password");
const passwordToggle = document.querySelector(".password-toggle");

if (passwordInput instanceof HTMLInputElement && passwordToggle instanceof HTMLButtonElement) {
  passwordToggle.addEventListener("click", () => {
    const shouldShow = passwordInput.type === "password";
    passwordInput.type = shouldShow ? "text" : "password";
    passwordToggle.textContent = shouldShow ? "Hide" : "Show";
    passwordToggle.setAttribute("aria-label", shouldShow ? "Hide password" : "Show password");
    passwordToggle.setAttribute("aria-pressed", String(shouldShow));
  });
}
