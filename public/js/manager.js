// The manager page: look a site up, pick its icon, name and what opens it (xe-web's own window, or an installed
// browser's app window for sites that play protected media), add it; the installed sites with what each keeps on
// disk; open, rename, menu entry, new icon, opens with, clear cache, take out (keeping or deleting its data); the kept
// folders. Everything on the page is built with textContent (a site's name and description are its own words).

const $ = (id) => document.getElementById(id);

async function api(path, body) {
  const r = await fetch(path, body === undefined ? {} : { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Xe-Web': '1' }, body: JSON.stringify(body) });
  const text = await r.text();
  let j = null;
  try { j = JSON.parse(text); } catch { j = null; }
  if (j === null || typeof j !== 'object') throw new Error(`The app answered ${r.status} with something that isn't JSON: ${text.trim().slice(0, 300) || '(nothing)'}`);
  if (!r.ok) throw new Error(j.error || r.statusText);
  if (Array.isArray(j.warnings)) for (const w of j.warnings) console.warn('xe-web:', w);
  return j;
}

function el(tag, attrs = {}, children = []) {
  const e = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (k === 'class') e.className = v;
    else if (k === 'text') e.textContent = v;
    else if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
    else if (v !== null && v !== undefined && v !== false) e.setAttribute(k, v === true ? '' : v);
  }
  for (const c of children) if (c) e.append(c);
  return e;
}

let toastTimer = 0;
function toast(text, error = false) {
  const t = $('toast');
  t.textContent = text;
  t.className = 'toast' + (error ? ' error' : '');
  t.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { t.hidden = true; }, error ? 6000 : 3000);
}

function note(text, error = false) {
  const n = $('note');
  n.textContent = text || '';
  n.className = 'note' + (error ? ' error' : '');
  n.hidden = !text;
}

let state = { sites: [], leftovers: [], totals: null, canStart: true, canMenu: true, browsers: [], desktop: false };
let lookup = null;      // the current lookup (GET /api/lookup) with the picked icon
let openMenu = null;    // the site menu that's open

function iconOf(site, cls = 'icon') {
  if (site.icon) return el('div', { class: cls }, [el('img', { src: site.icon, alt: '' })]);
  const d = el('div', { class: cls + ' letter', text: (site.name || '?').trim().charAt(0).toUpperCase() });
  d.style.setProperty('--c', site.color || '#3b6fd6');
  return d;
}

function storageLine(s) {
  return el('div', { class: 'store' }, [
    el('span', { text: s.storage.human.cache + ' cache' }),
    el('span', { class: 'dot', text: '·' }),
    el('span', { text: s.storage.human.data + ' site data' }),
  ]);
}

function closeMenus() {
  if (openMenu) { openMenu.remove(); openMenu = null; }
}

// ---- What opens a site ----

/** The browser that plays protected media best among the installed ones (null = none). */
function bestBrowser() {
  return state.browsers.find((b) => b.drm === 'yes') || state.browsers.find((b) => b.drm === 'fetches') || state.browsers[0] || null;
}

/** A select of the engines: xe-web's own window, then each installed browser's app window (+ a site's browser that's gone). */
function engineSelect(selected, missing = null) {
  const opts = [el('option', { value: 'xe-web', text: 'xe-web’s own window', selected: selected === 'xe-web' })];
  for (const b of state.browsers) {
    const kind = b.kind === 'flatpak' ? 'Flatpak, ' : b.kind === 'snap' ? 'snap, ' : '';
    opts.push(el('option', { value: 'browser:' + b.id, text: `${b.name}’s app window (${kind}${b.note})`, selected: selected === 'browser:' + b.id }));
  }
  if (missing && !state.browsers.some((b) => b.id === missing.id)) opts.push(el('option', { value: 'browser:' + missing.id, text: `${missing.name}’s app window (not installed)`, selected: true }));
  return el('select', {}, opts);
}

function engineOf(select) {
  const v = select.value;
  return v === 'xe-web' ? { engine: 'xe-web', browser: null } : { engine: 'browser', browser: v.slice('browser:'.length) };
}

function engineKey(s) {
  return s.engine === 'browser' ? 'browser:' + s.browser : 'xe-web';
}

function changeEngine(card, s) {
  const sel = engineSelect(engineKey(s), s.engine === 'browser' ? { id: s.browser, name: s.browserName } : null);
  const form = el('form', { class: 'rename' }, [sel, el('button', { class: 'small primary', type: 'submit', text: 'Save' }), el('button', { class: 'small', type: 'button', text: 'Cancel', onclick: () => form.remove() })]);
  form.addEventListener('submit', (e) => {
    e.preventDefault();
    form.remove();
    if (sel.value !== engineKey(s)) act(() => api(`/api/sites/${encodeURIComponent(s.slug)}/update`, engineOf(sel)), 'Changed what opens the site');
  });
  card.append(form);
  sel.focus();
}

function siteCard(s) {
  const info = el('div', { class: 'info' }, [
    el('div', { class: 'name', text: s.name, title: s.description || s.url }),
    el('div', { class: 'host' }, [
      el('span', { text: s.host + (s.engine === 'browser' ? ` · in ${s.browserName}` : '') + (s.menuEntry ? ' · in the menu' : '') }),
      s.browserMissing ? el('span', { class: 'warn', text: ` · ${s.browserName} isn’t installed` }) : null,
    ]),
    storageLine(s),
  ]);
  const openBtn = el('button', { class: 'small primary', type: 'button', text: s.running ? 'Show' : 'Open', disabled: s.browserMissing, title: s.browserMissing ? `${s.browserName} isn’t installed here. Change what opens the site, or install it.` : null, onclick: () => act(() => api(`/api/sites/${encodeURIComponent(s.slug)}/open`, {}), s.running ? '' : `Opening ${s.name}…`) });
  const more = el('button', { class: 'more', type: 'button', title: 'More', 'aria-label': 'More', text: '⋯' });
  const card = el('article', { class: 'card site', 'data-slug': s.slug }, [iconOf(s), info, el('div', { class: 'side' }, [s.running ? el('span', { class: 'state', title: 'Open now', text: '●' }) : null, openBtn, more])]);
  more.addEventListener('click', (e) => {
    e.stopPropagation();
    const was = openMenu && openMenu.parentElement === card;
    closeMenus();
    if (was) return;
    const item = (label, fn, opts = {}) => el('button', { type: 'button', class: opts.danger ? 'danger' : null, disabled: opts.disabled, onclick: () => { closeMenus(); fn(); } }, [label]);
    openMenu = el('div', { class: 'menu' }, [
      item('Rename…', () => rename(card, s)),
      item(s.menuEntry ? 'Take out of the applications menu' : 'Put in the applications menu', () => act(() => api(`/api/sites/${encodeURIComponent(s.slug)}/update`, { menu: !s.menuEntry }), s.menuEntry ? 'Menu entry taken out' : 'Menu entry written'), { disabled: !s.menuEntry && !(s.engine === 'browser' ? !s.browserMissing : state.canMenu) }),
      item('Update icon and description', () => act(() => api(`/api/sites/${encodeURIComponent(s.slug)}/refresh`, {}), 'Icon and description updated')),
      item('Change the start address…', () => changeUrl(card, s)),
      item('Opens with…', () => changeEngine(card, s), { disabled: s.running }),
      el('hr'),
      item('Clear its cache', () => act(() => api(`/api/sites/${encodeURIComponent(s.slug)}/clear`, {}), 'Cache cleared'), { disabled: s.running }),
      item('Open in the browser', () => { if (window.phpxe) phpxe.shell.open(s.url); else window.open(s.url, '_blank', 'noopener'); }),
      el('hr'),
      item('Take out…', () => askRemove(s), { danger: true, disabled: s.running }),
    ]);
    card.append(openMenu);
  });
  return card;
}

function inlineForm(card, value, placeholder, save) {
  const input = el('input', { type: 'text', value, placeholder, spellcheck: 'false' });
  const form = el('form', { class: 'rename' }, [input, el('button', { class: 'small primary', type: 'submit', text: 'Save' }), el('button', { class: 'small', type: 'button', text: 'Cancel', onclick: () => form.remove() })]);
  form.addEventListener('submit', (e) => { e.preventDefault(); form.remove(); save(input.value); });
  card.append(form);
  input.focus();
  input.select();
}

function rename(card, s) {
  inlineForm(card, s.name, 'Name', (name) => { if (name.trim() && name.trim() !== s.name) act(() => api(`/api/sites/${encodeURIComponent(s.slug)}/update`, { name }), 'Renamed'); });
}

function changeUrl(card, s) {
  inlineForm(card, s.url, 'https://…', (url) => { if (url.trim() && url.trim() !== s.url) act(() => api(`/api/sites/${encodeURIComponent(s.slug)}/update`, { url }), 'Start address changed'); });
}

function leftoverCard(l) {
  const info = el('div', { class: 'info' }, [
    el('div', { class: 'name', text: l.name }),
    el('div', { class: 'host', text: l.host || l.slug }),
    storageLine(l),
  ]);
  const side = el('div', { class: 'side' }, [
    l.url ? el('button', { class: 'small primary', type: 'button', text: 'Add back', onclick: () => act(() => api(`/api/leftovers/${encodeURIComponent(l.slug)}/restore`, {}), `${l.name} is back`) }) : null,
    el('button', { class: 'small danger', type: 'button', text: 'Delete', onclick: () => { if (confirm(`Delete the data kept for ${l.name}? Its sign-ins and settings go for good.`)) act(() => api(`/api/leftovers/${encodeURIComponent(l.slug)}/remove`, {}), 'Deleted'); } }),
  ]);
  return el('article', { class: 'card site', 'data-slug': l.slug }, [iconOf(l), info, side]);
}

function renderSites() {
  const sites = $('sites');
  if (!state.sites.length) {
    sites.replaceChildren(el('div', { class: 'empty', text: 'No sites yet. Type a site above and look it up: it gets its own window, icon, menu entry and storage.' }));
  } else sites.replaceChildren(...state.sites.map(siteCard));
  $('leftovers').hidden = !state.leftovers.length;
  $('leftover-list').replaceChildren(...state.leftovers.map(leftoverCard));
  const t = state.totals;
  $('totals').replaceChildren(...[
    el('span', { text: `${state.sites.length} site${state.sites.length === 1 ? '' : 's'}` }),
    el('span', { text: `${t.human} on disk (${humanOf(t.cache)} cache, ${humanOf(t.data)} site data)` }),
    state.canStart ? null : el('span', { text: 'This run can’t open sites (no app file: a development run).' }),
  ].filter(Boolean));
}

function humanOf(bytes) {
  if (bytes >= 1e9) return (bytes / 1e9).toFixed(2) + ' GB';
  if (bytes >= 1e6) return (bytes / 1e6).toFixed(1) + ' MB';
  if (bytes >= 1000) return Math.round(bytes / 1000) + ' KB';
  return bytes + ' B';
}

/** Is something on the list being used (a menu, a rename, address or opens-with form)? Then a redraw would pull it away. */
function listBusy() {
  return Boolean(openMenu) || Boolean($('sites').querySelector('form'));
}

async function load() {
  try {
    const got = await api('/api/sites');
    state = got;
    renderSites();
    if (got.args && got.args.length && !lookup && !$('url').value) {
      $('url').value = got.args[0];
      doLookup();
    }
  } catch (e) {
    note(e.message, true);
  }
}

/** Runs a change, says so, and reloads the list. */
async function act(fn, done) {
  try {
    const r = await fn();
    if (done) toast(done);
    if (r && r.note) toast(r.note);
    await load();
  } catch (e) {
    toast(e.message, true);
    await load();
  }
}

// ---- Looking up and adding ----

function renderLookup() {
  const box = $('lookup');
  if (!lookup) { box.hidden = true; box.replaceChildren(); return; }
  const l = lookup;
  const preview = el('img', { class: 'preview', src: iconUrl(l, l.pick), alt: '' });
  const nameInput = el('input', { type: 'text', value: l.name, placeholder: 'Name', spellcheck: 'false' });
  const best = bestBrowser();
  const engineSel = engineSelect(l.protected && best ? 'browser:' + best.id : 'xe-web');
  engineSel.id = 'engine-select';
  const menuCheck = el('input', { type: 'checkbox', id: 'menu-check' });
  const syncMenu = () => {
    const can = engineOf(engineSel).engine === 'browser' || state.canMenu;
    if (!can) menuCheck.checked = false;
    else if (menuCheck.disabled) menuCheck.checked = true;
    menuCheck.disabled = !can;
    menuCheck.nextElementSibling.textContent = can ? 'Put it in the applications menu' : 'Menu entries need the installed app (this is a development run)';
  };
  engineSel.addEventListener('change', syncMenu);
  const iconButtons = [...l.icons.map((i) => iconChoice(l, String(i.n), `${i.size} px`, preview)), iconChoice(l, 'letter', 'Letter', preview)];
  const addBtn = el('button', { class: 'primary', type: 'button', text: l.existing ? 'Add another copy' : 'Add' });
  addBtn.addEventListener('click', async () => {
    addBtn.disabled = true;
    try {
      const site = await api('/api/sites', { lookup: l.id, icon: l.pick, name: nameInput.value, url: l.url, menu: menuCheck.checked, ...engineOf(engineSel) });
      lookup = null;
      renderLookup();
      $('url').value = '';
      toast(site.reused ? `${site.name} is back, with the data kept for it.` : `${site.name} added.`);
      await load();
    } catch (e) {
      toast(e.message, true);
      addBtn.disabled = false;
    }
  });
  box.replaceChildren(...[
    el('div', { class: 'head' }, [preview, el('div', {}, [el('h2', { text: l.name }), el('div', { class: 'host', text: l.url })])]),
    l.description ? el('p', { class: 'muted', text: l.description }) : null,
    l.fetched ? null : el('p', { class: 'warn', text: 'The page couldn’t be loaded, so there’s only what the address says. You can still add it.' }),
    l.existing ? el('p', { class: 'muted', text: `Already added as “${l.existing.name}”. Another copy has its own sign-ins and storage.` }) : null,
    el('div', { class: 'field' }, [el('span', { class: 'lbl', text: 'Icon' }), el('div', { class: 'icons' }, iconButtons)]),
    el('div', { class: 'field' }, [el('label', { class: 'lbl', for: 'name-input', text: 'Name' }), nameInput]),
    el('div', { class: 'field' }, [el('label', { class: 'lbl', for: 'engine-select', text: 'Opens with' }), engineSel, el('p', { class: 'muted small', text: engineNote(l, best) })]),
    el('label', { class: 'check' }, [menuCheck, el('span', { text: '' })]),
    el('div', { class: 'actions' }, [addBtn, el('button', { class: 'plain', type: 'button', text: 'Cancel', onclick: () => { lookup = null; renderLookup(); } })]),
  ].filter(Boolean));
  nameInput.id = 'name-input';
  menuCheck.disabled = true;
  syncMenu();
  box.hidden = false;
}

/** Why a site would open in a browser: protected media (DRM), which xe-web's own window (WebKitGTK) can't play. */
function engineNote(l, best) {
  if (l.protected && best) return `${l.protected} plays protected media (DRM), which xe-web’s own window can’t show. In ${best.name}’s app window it plays through the browser’s own Widevine, and the site still gets its own icon, menu entry and storage here.`;
  if (l.protected) return `${l.protected} plays protected media (DRM), which xe-web’s own window can’t show. Install Chrome, Brave, Edge, Vivaldi, Opera or Firefox and the site can open in that browser’s app window instead.`;
  if (state.browsers.length) return 'A browser’s app window is for sites that play protected media (music and video services), which xe-web’s own window can’t.';
  return 'Sites that play protected media (music and video services) need a browser’s app window; none was found on this computer.';
}

function iconUrl(l, pick) {
  return `/icon?lookup=${encodeURIComponent(l.id)}&n=${encodeURIComponent(pick)}`;
}

function iconChoice(l, n, label, preview) {
  const b = el('button', { type: 'button', 'aria-pressed': String(l.pick === n) }, [el('img', { src: iconUrl(l, n), alt: '' }), el('span', { text: label })]);
  b.addEventListener('click', () => {
    l.pick = n;
    preview.src = iconUrl(l, n);
    for (const x of b.parentElement.children) x.setAttribute('aria-pressed', String(x === b));
  });
  return b;
}

async function doLookup() {
  const input = $('url').value.trim();
  if (!input) return;
  const btn = $('lookup-btn');
  btn.disabled = true;
  btn.textContent = 'Looking…';
  note('');
  try {
    const l = await api('/api/lookup?url=' + encodeURIComponent(input));
    l.pick = l.icons.length ? String(l.icons[0].n) : 'letter';
    lookup = l;
    renderLookup();
  } catch (e) {
    note(e.message, true);
  } finally {
    btn.disabled = false;
    btn.textContent = 'Look up';
  }
}

// ---- Taking a site out ----

function askRemove(s) {
  const d = $('remove-dialog');
  $('remove-title').textContent = `Take ${s.name} out?`;
  $('remove-text').textContent = 'Its window, menu entry and icon go. Its data (sign-ins, settings, cache) can stay in a folder, so adding the site again brings them back.';
  $('remove-storage').textContent = `${s.storage.human.data} of site data and ${s.storage.human.cache} of cache.`;
  const done = async (keepData) => {
    d.close();
    await act(() => api(`/api/sites/${encodeURIComponent(s.slug)}/remove`, { keepData }), keepData ? `${s.name} taken out; its data is kept.` : `${s.name} taken out.`);
  };
  $('remove-keep').onclick = () => done(true);
  $('remove-all').onclick = () => done(false);
  $('remove-cancel').onclick = () => d.close();
  d.showModal();
}

// ---- Start ----

$('add').addEventListener('submit', (e) => { e.preventDefault(); doLookup(); });
document.addEventListener('click', (e) => { if (openMenu && !openMenu.contains(e.target)) closeMenus(); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeMenus(); });

const params = new URLSearchParams(location.search);
if (params.get('add')) {
  $('url').value = params.get('add');
  history.replaceState(null, '', '/');
}
load().then(() => { if ($('url').value && !lookup) doLookup(); });

// Keeping up: which sites are open changes outside this page (a window closed, a site opened from the menu), so every
// few seconds the page asks just that (cheap) and redraws the list when an answer differs from what it shows; the
// whole list, sizes and all, every 15 seconds, and at once when the window comes back into view or gets the focus.
let polling = false;
async function pollRunning() {
  if (document.hidden || polling || listBusy()) return;
  polling = true;
  try {
    const { running } = await api('/api/running');
    let changed = false;
    for (const s of state.sites) {
      const now = Boolean(running[s.slug]);
      if (now !== Boolean(s.running)) { s.running = now; changed = true; }
    }
    if (changed && !listBusy()) renderSites();
  } catch { /* the next tick asks again */ } finally { polling = false; }
}
setInterval(pollRunning, 3000);
setInterval(() => { if (!document.hidden && !listBusy()) load(); }, 15000);
const refreshNow = () => { if (!document.hidden && !listBusy()) load(); };
document.addEventListener('visibilitychange', refreshNow);
window.addEventListener('focus', refreshNow);
