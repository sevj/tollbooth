// Tollbooth dashboard: what only Tollbooth's screens do. Shared behaviour (filter, tabs, copy,
// confirmations, theme) comes from switchyard-ui's switchyard.js.

for (const menu of document.querySelectorAll('details.groups, details.chip')) {
  document.addEventListener('click', (event) => {
    if (menu.open && !menu.contains(event.target)) menu.open = false;
  });
}

// New requests on top of the list, asked for by the suite's live indicator (sy_live) at each refresh.
// A page of older requests (?before=) opens paused: it is history.
const feed = document.querySelector('[data-requests-feed]');
if (feed) {
  const rows = document.querySelector('[data-rows]');
  let last = feed.dataset.last;
  document.addEventListener('sy:refresh', (event) => {
    const url = new URL(feed.dataset.requestsFeed, location.href);
    if (last) url.searchParams.set('after', last);
    event.detail.wait(fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
      .then((response) => {
        if (!response.ok) throw new Error(`feed ${response.status}`);
        return response.json();
      })
      .then((data) => {
        if (data.html && rows) {
          const template = document.createElement('template');
          template.innerHTML = data.html;
          for (const row of template.content.querySelectorAll('.sy-tr')) row.classList.add('fresh');
          rows.prepend(template.content);
          while (rows.children.length > 200) rows.lastElementChild.remove();
        }
        if (data.last) last = data.last;
      }));
  });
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
