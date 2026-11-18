/* ============================================================
   SCMS Theme Manager
   Handles Light/Dark Mode and Dynamic Brand Accent Color Selection
   ============================================================ */

(() => {
  const root = document.documentElement;

  // Retrieve initial settings (from DOM or localStorage fallback)
  const currentTheme = root.getAttribute('data-theme') || localStorage.getItem('scms_theme_mode') || 'light';
  const currentAccent = root.getAttribute('data-accent') || localStorage.getItem('scms_theme_accent') || 'blue';

  root.setAttribute('data-theme', currentTheme);
  root.setAttribute('data-accent', currentAccent);

  async function persistTheme(payload) {
    try {
      const response = await fetch('api/update_theme.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: JSON.stringify(payload)
      });
      if (!response.ok) {
        console.warn('Theme preference could not be saved to server.');
      }
    } catch (err) {
      console.warn('Network error saving theme preference:', err);
    }
  }

  function applyThemeMode(mode) {
    root.setAttribute('data-theme', mode);
    localStorage.setItem('scms_theme_mode', mode);
    updateToggleButtons(mode);
    persistTheme({ theme_mode: mode });
  }

  function applyAccent(accent) {
    root.setAttribute('data-accent', accent);
    localStorage.setItem('scms_theme_accent', accent);
    updateActiveSwatch(accent);
    persistTheme({ theme_accent: accent });
  }

  function updateToggleButtons(mode) {
    const toggles = document.querySelectorAll('[data-theme-toggle]');
    toggles.forEach((btn) => {
      btn.setAttribute('aria-pressed', mode === 'dark' ? 'true' : 'false');
      btn.setAttribute('title', mode === 'dark' ? 'Switch to Light Mode' : 'Switch to Dark Mode');
    });
  }

  function updateActiveSwatch(accent) {
    const swatches = document.querySelectorAll('[data-accent-swatch]');
    swatches.forEach((swatch) => {
      const isSelected = swatch.getAttribute('data-accent-swatch') === accent;
      swatch.classList.toggle('is-active', isSelected);
      swatch.setAttribute('aria-checked', isSelected ? 'true' : 'false');
    });
  }

  document.addEventListener('DOMContentLoaded', () => {
    // 1. Dark / Light Toggle Click
    document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const active = root.getAttribute('data-theme') || 'light';
        const next = active === 'dark' ? 'light' : 'dark';
        applyThemeMode(next);
      });
    });

    // 2. Accent Color Swatch Click
    document.querySelectorAll('[data-accent-swatch]').forEach((swatch) => {
      swatch.addEventListener('click', (e) => {
        e.stopPropagation();
        const accent = swatch.getAttribute('data-accent-swatch');
        if (accent) {
          applyAccent(accent);
        }
      });
    });

    // Initial state reflection
    updateToggleButtons(root.getAttribute('data-theme') || 'light');
    updateActiveSwatch(root.getAttribute('data-accent') || 'blue');
  });
})();
