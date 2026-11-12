document.querySelectorAll("[data-account-menu]").forEach((root) => {
  const trigger = root.querySelector(".account-menu__trigger");
  const panel = root.querySelector(".account-menu__panel");
  const avatar = root.querySelector(".account-menu__avatar[data-fallback-src]");

  if (!trigger || !panel) {
    return;
  }

  if (avatar) {
    avatar.addEventListener("error", () => {
      const fallback = avatar.dataset.fallbackSrc;
      if (fallback && avatar.getAttribute("src") !== fallback) {
        avatar.src = fallback;
      }
    }, { once: true });
  }

  function setOpen(open, returnFocus = false) {
    trigger.setAttribute("aria-expanded", String(open));
    panel.hidden = !open;

    if (!open && returnFocus) {
      trigger.focus();
    }
  }

  trigger.addEventListener("click", () => {
    setOpen(trigger.getAttribute("aria-expanded") !== "true");
  });

  document.addEventListener("pointerdown", (event) => {
    if (!root.contains(event.target)) {
      setOpen(false);
    }
  });

  document.addEventListener("focusin", (event) => {
    if (!root.contains(event.target)) {
      setOpen(false);
    }
  });

  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && trigger.getAttribute("aria-expanded") === "true") {
      setOpen(false, true);
    }
  });
});
