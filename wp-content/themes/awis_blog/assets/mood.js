/* Filters the article list by mood and (optionally) by search text. */
(function(){
  const rows = [...document.querySelectorAll('.read-card, .hm-row, .row')];
  const count = document.getElementById('count');
  const q = document.getElementById('q');
  const emptyMsg = document.getElementById('read-empty-msg');
  let mood = 'all';
  function apply(){
    const t = q ? q.value.trim().toLowerCase() : '';
    let n = 0;
    rows.forEach(r => {
      const rowMood = r.dataset && r.dataset.mood ? r.dataset.mood.split(' ') : [];
      const ok = (mood === 'all' || rowMood.includes(mood)) && (!t || r.textContent.toLowerCase().includes(t));
      r.style.display = ok ? '' : 'none';
      if (ok) n++;
    });
    if (count) count.textContent = n + (n === 1 ? ' piece' : ' pieces') + (n ? ' to read' : '. Try another search word.');
    if (emptyMsg) emptyMsg.style.display = (n === 0) ? 'block' : 'none';
  }
  document.querySelectorAll('.chip').forEach(b => b.addEventListener('click', () => {
    document.querySelectorAll('.chip').forEach(x => x.setAttribute('aria-pressed', x === b));
    mood = b.dataset.mood; apply();
  }));
  if (q) q.addEventListener('input', apply);
  apply();
})();
