// Zweistufige Bestätigung für Formulare mit data-confirm (ohne window.confirm)
document.addEventListener('submit', e => {
  const f = e.target.closest('form[data-confirm]');
  if (!f || f.dataset.sure) return;
  e.preventDefault();
  const b = f.querySelector('button[type=submit],button:not([type])');
  f.dataset.sure = '1';
  if (b) { b.dataset.label = b.textContent; b.textContent = 'Sicher? Nochmal klicken'; b.classList.add('warn'); }
  setTimeout(() => { delete f.dataset.sure; if (b) { b.textContent = b.dataset.label; b.classList.remove('warn'); } }, 5000);
});
