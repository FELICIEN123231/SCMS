/* Feature detection for progressive enhancement */
(function () {
  'use strict';

  var root = document.documentElement;

  // Backdrop filter support
  if (!CSS.supports('backdrop-filter', 'blur(1px)') && !CSS.supports('-webkit-backdrop-filter', 'blur(1px)')) {
    root.classList.add('no-backdrop-filter');
  }

  // CSS Grid support
  if (!CSS.supports('display', 'grid')) {
    root.classList.add('no-grid');
  }

  // CSS custom properties support
  if (!CSS.supports('color', 'var(--test)')) {
    root.classList.add('no-css-vars');
  }

  // Flexbox gap support
  if (!CSS.supports('gap', '1px')) {
    root.classList.add('no-flex-gap');
  }

  // prefers-reduced-motion
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    root.classList.add('reduce-motion');
  }

  // Touch device detection
  if ('ontouchstart' in window || navigator.maxTouchPoints > 0) {
    root.classList.add('touch-device');
  }
})();
