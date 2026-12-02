(() => {
  'use strict';

  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  document.querySelectorAll('.observer-hero, .observer-module-card, .observer-summary, .observer-readonly-banner')
    .forEach((element, index) => {
      element.animate(
        [
          { opacity: 0, transform: 'translateY(8px)' },
          { opacity: 1, transform: 'translateY(0)' },
        ],
        { duration: 260, delay: Math.min(index * 35, 280), easing: 'cubic-bezier(.2,.8,.2,1)' }
      );
    });
})();
