(function () {
  'use strict';
  const p = document.querySelector('[data-print]');
  if (p) p.addEventListener('click', () => window.print());
  const b = document.querySelector('[data-back]');
  if (b) b.addEventListener('click', () => { if (history.length > 1) history.back(); else window.close(); });
})();
