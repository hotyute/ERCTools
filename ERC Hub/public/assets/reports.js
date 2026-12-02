(() => {
  'use strict';
  const printButton = document.querySelector('[data-print-report]');
  if (!printButton || document.querySelector('[data-monthly-summary]')) return;
  printButton.addEventListener('click', () => window.print());
  if (document.querySelector('[data-print-report-batch]') && window.location.hash === '#print') {
    const printBatch = () => {
      window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
      window.print();
    };
    if (document.readyState === 'complete') printBatch();
    else window.addEventListener('load', printBatch, { once: true });
  }
})();
