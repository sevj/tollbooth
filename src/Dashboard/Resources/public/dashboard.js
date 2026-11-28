// Tollbooth dashboard: what only Tollbooth's screens do. Shared behaviour (filter, tabs, copy,
// confirmations, theme) comes from switchyard-ui's switchyard.js.

for (const menu of document.querySelectorAll('details.groups, details.chip')) {
  document.addEventListener('click', (event) => {
    if (menu.open && !menu.contains(event.target)) menu.open = false;
  });
}

const live = document.querySelector('[data-live]');
if (live) {
  const rows = document.querySelector('[data-rows]');
  let timer = null;
  let last = live.dataset.last;
  const dot = live.querySelector('.sy-dot');
  const poll = async () => {
    try {
      const url = new URL(live.dataset.live, location.href);
      if (last) url.searchParams.set('after', last);
      const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      if (!response.ok) return;
      const data = await response.json();
      if (data.html) {
        const template = document.createElement('template');
        template.innerHTML = data.html;
        for (const row of template.content.querySelectorAll('.rq')) row.classList.add('fresh');
        rows.prepend(template.content);
        while (rows.children.length > 200) rows.lastElementChild.remove();
      }
      if (data.last) last = data.last;
    } catch {
      return;
    }
  };
  const toggle = (on) => {
    live.setAttribute('aria-pressed', String(on));
    dot.style.background = on ? 'var(--sy-ok)' : 'var(--sy-dim)';
    clearInterval(timer);
    timer = on ? setInterval(poll, 2000) : null;
    if (on) poll();
    try { localStorage.setItem('tollbooth.live', on ? '1' : '0'); } catch {}
  };
  live.addEventListener('click', () => toggle(live.getAttribute('aria-pressed') !== 'true'));
  let saved = null;
  try { saved = localStorage.getItem('tollbooth.live'); } catch {}
  if (saved === '1' && !new URLSearchParams(location.search).has('before')) toggle(true);
}

for (const layouts of document.querySelectorAll('[data-layouts]')) {
  const options = [...layouts.children];
  const pick = () => {
    const room = layouts.clientWidth - 36;
    const fit = options.find((option) => Number(option.dataset.width) <= room) ?? options[options.length - 1];
    for (const option of options) {
      option.hidden = option !== fit;
    }
  };
  pick();
  new ResizeObserver(pick).observe(layouts);
}
