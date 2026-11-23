"use strict";

document.addEventListener("DOMContentLoaded", () => {
  const container = document.querySelector(".scms-wa-container");
  if (!container) return;

  const fab = container.querySelector(".scms-wa-fab");
  const card = container.querySelector(".scms-wa-card");
  const closeBtn = container.querySelector(".scms-wa-close-btn");
  const ctaLink = container.querySelector(".scms-wa-cta-link");
  const badge = container.querySelector(".scms-wa-badge");

  if (!fab || !card || !ctaLink) return;

  // Configuration from data attributes or defaults
  const rawPhone = container.getAttribute("data-phone") || "250724856895";
  const cleanPhone = rawPhone.replace(/[^\d]/g, "");
  const baseMessage = container.getAttribute("data-message") || "Hello SCMS team! I'm inquiring about your school ID card management system.";
  const autoOpenDelay = parseInt(container.getAttribute("data-auto-delay") || "6000", 10);

  // Dynamic context injection
  const pageTitle = document.title || "SCMS Portal";
  const pageUrl = window.location.href;
  const fullMessage = `${baseMessage}\n\n(Context: ${pageTitle} — ${pageUrl})`;

  // Construct official WhatsApp deep-link
  const encodedText = encodeURIComponent(fullMessage);
  ctaLink.href = `https://wa.me/${cleanPhone}?text=${encodedText}`;

  // Toggle Card
  const toggleWidget = (open) => {
    const isCurrentlyVisible = card.classList.contains("is-visible");
    const targetState = open !== undefined ? open : !isCurrentlyVisible;

    if (targetState) {
      card.classList.add("is-visible");
      fab.classList.add("is-active");
      card.setAttribute("aria-hidden", "false");
      if (badge) badge.style.display = "none";
    } else {
      card.classList.remove("is-visible");
      fab.classList.remove("is-active");
      card.setAttribute("aria-hidden", "true");
    }
  };

  // Event Listeners
  fab.addEventListener("click", () => toggleWidget());

  if (closeBtn) {
    closeBtn.addEventListener("click", (e) => {
      e.stopPropagation();
      toggleWidget(false);
      try {
        sessionStorage.setItem("scms_wa_dismissed", "true");
      } catch (err) {}
    });
  }

  // Dismiss on clicking outside
  document.addEventListener("click", (e) => {
    if (!container.contains(e.target) && card.classList.contains("is-visible")) {
      toggleWidget(false);
    }
  });

  // Dismiss on Escape key
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape" && card.classList.contains("is-visible")) {
      toggleWidget(false);
      fab.focus();
    }
  });

  // Analytics event tracking
  ctaLink.addEventListener("click", () => {
    if (typeof window.gtag === "function") {
      window.gtag("event", "whatsapp_contact_click", {
        event_category: "Conversion",
        event_label: pageTitle,
        transport_type: "beacon"
      });
    }

    // Custom browser DOM event for internal tracking
    window.dispatchEvent(new CustomEvent("scms:whatsapp:click", {
      detail: { phone: cleanPhone, url: pageUrl }
    }));
  });

  // Non-intrusive auto-prompt after delay if not previously dismissed
  try {
    const isDismissed = sessionStorage.getItem("scms_wa_dismissed");
    if (!isDismissed && autoOpenDelay > 0) {
      setTimeout(() => {
        // Only trigger if user hasn't already closed or interacted
        if (!sessionStorage.getItem("scms_wa_dismissed")) {
          toggleWidget(true);
        }
      }, autoOpenDelay);
    }
  } catch (err) {}
});
