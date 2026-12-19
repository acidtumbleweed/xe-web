// A site window's bar: the tab strip over the site (phpxe-desktop views), its menu and keyboard shortcuts. A page's
// request for a new window becomes a tab here when it's for the same site (a middle click opens it behind, a pop-up in
// front), else a window of its own with a bar like this one; the last tab closing closes the window.

import { isWeb, sameSite } from './site.js';

const BAR_H = 36;
const ZOOMS = [0.5, 0.67, 0.75, 0.8, 0.9, 1, 1.1, 1.25, 1.5, 1.75, 2, 2.5, 3];
const SHORTCUTS = [
  'ctrl+t', 'ctrl+w', 'ctrl+shift+t', 'ctrl+tab', 'ctrl+shift+tab', 'ctrl+pageup', 'ctrl+pagedown',
  'ctrl+1', 'ctrl+2', 'ctrl+3', 'ctrl+4', 'ctrl+5', 'ctrl+6', 'ctrl+7', 'ctrl+8', 'ctrl+9',
  'ctrl+r', 'f5', 'alt+left', 'alt+right', 'alt+home', 'ctrl+plus', 'ctrl+equal', 'ctrl+minus', 'ctrl+0', 'f11', 'ctrl+n', 'escape',
  'ctrl+shift+b',
];
const BAR_KEY = 'xe-web:bar';   // localStorage (this site's own storage): 'always' = the bar stays with one tab too

const $ = (id) => document.getElementById(id);
const tabsEl = $('tabs');
const menuEl = $('menu');
const progressEl = $('progress');

let me = null;            // the site this window is (GET /api/me)
let tabs = [];            // {view, title, url, icon, loading, progress, canGoBack, canGoForward, zoom}
let active = null;        // the shown view's id
let closed = [];          // addresses of closed tabs, for Ctrl+Shift+T
let fullscreen = false;
let barAlways = false;    // the bar with a single tab too (Ctrl+Shift+B, remembered for this site)
let barHeight = null;     // the last height given to window.setBar
try { barAlways = localStorage.getItem(BAR_KEY) === 'always'; } catch { /* no storage: the default */ }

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

const tab = (view) => tabs.find((t) => t.view === view);
const current = () => tab(active);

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

function shortTitle(t) {
  const title = (t.title || '').trim();
  if (title) return title;
  try {
    const u = new URL(t.url);
    return u.hostname + (u.pathname !== '/' ? u.pathname : '');
  } catch {
    return t.url || 'New tab';
  }
}

function render() {
  tabsEl.replaceChildren(...tabs.map((t) => {
    const fav = t.loading
      ? el('span', { class: 'fav spin' })
      : t.icon ? el('img', { class: 'fav', src: t.icon, alt: '' }) : el('span', { class: 'fav blank' });
    return el('div', {
      class: 'tab' + (t.view === active ? ' active' : ''),
      title: t.url || '',
      'data-view': t.view,
      onclick: () => show(t.view),
      onauxclick: (e) => { if (e.button === 1) { e.preventDefault(); close(t.view); } },
    }, [fav, el('span', { class: 't', text: shortTitle(t) }), el('button', { class: 'x', title: 'Close tab (Ctrl+W)', onclick: (e) => { e.stopPropagation(); close(t.view); } }, ['×'])]);
  }));
  const a = current();
  const activeEl = tabsEl.querySelector('.tab.active');
  if (activeEl) activeEl.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  if (a && a.loading) {
    progressEl.classList.add('on');
    progressEl.style.width = Math.max(5, Math.round((a.progress || 0) * 100)) + '%';
  } else {
    progressEl.classList.remove('on');
    progressEl.style.width = '100%';
  }
  const title = a ? shortTitle(a) : me.name;
  const full = title === me.name ? me.name : title + ' – ' + me.name;
  document.title = full;
  phpxe.window.setTitle(full).catch(() => {});
  syncBar();
}

/** The bar's height now: nothing with a single tab (unless Ctrl+Shift+B keeps it) or in full screen, else the bar, plus the menu while it's open. */
function wantBar() {
  if (fullscreen) return 0;
  if (tabs.length < 2 && !barAlways) return 0;
  return menuEl.hidden ? BAR_H : BAR_H + menuEl.offsetHeight + 8;
}

/** The one place that sizes the bar page (window.setBar): 0 hides it and the site has the whole window. */
async function syncBar(force = false) {
  const h = wantBar();
  if (h === barHeight && !force) return;
  barHeight = h;
  await phpxe.window.setBar(h).catch(() => {});
}

function toggleBar() {
  barAlways = !barAlways;
  try { localStorage.setItem(BAR_KEY, barAlways ? 'always' : 'auto'); } catch { /* not remembered, then */ }
  syncBar();
}

function add(view, url, { show: front = true } = {}) {
  if (!tab(view)) tabs.push({ view, title: '', url: url || '', icon: null, loading: true, progress: 0, canGoBack: false, canGoForward: false, zoom: 1 });
  if (front || active === null) show(view);
  else render();
}

async function open(url, { show: front = true } = {}) {
  const view = await phpxe.view.open(url, { show: front });
  add(view, url, { show: front });
  return view;
}

async function show(view) {
  active = view;
  render();
  await phpxe.view.show(view).catch(() => {});
}

async function close(view) {
  const t = tab(view);
  if (t && t.url && isWeb(t.url)) closed.push(t.url);
  if (closed.length > 20) closed.shift();
  if (tabs.length <= 1) {
    await phpxe.window.close();
    return;
  }
  drop(view);
  await phpxe.view.close(view).catch(() => {});
}

function drop(view) {
  const i = tabs.findIndex((t) => t.view === view);
  if (i < 0) return;
  tabs.splice(i, 1);
  if (active === view) {
    const next = tabs[Math.min(i, tabs.length - 1)];
    if (next) show(next.view);
    else render();
  } else render();
}

function step(delta) {
  if (tabs.length < 2) return;
  const i = tabs.findIndex((t) => t.view === active);
  show(tabs[(i + delta + tabs.length) % tabs.length].view);
}

async function zoomBy(delta) {
  const t = current();
  if (!t) return;
  let i = ZOOMS.indexOf(t.zoom);
  if (i < 0) i = ZOOMS.indexOf(1);
  const z = delta === 0 ? 1 : ZOOMS[Math.max(0, Math.min(ZOOMS.length - 1, i + delta))];
  t.zoom = z;
  await phpxe.view.zoom(t.view, z).catch(() => {});
  if (!menuEl.hidden) renderMenu();
}

async function toggleFullscreen() {
  fullscreen = !fullscreen;
  await phpxe.window.fullscreen(fullscreen).catch(() => {});
  syncBar(true);
}

/** A new window asked for by a page: a tab here for the same site, else a window of its own (the view moves there). */
async function newWindow({ view, url, new: created, kind }) {
  const opener = tab(view);
  const target = url || '';
  const blank = !target || target === 'about:blank';
  const ours = blank || sameSite(target, me.url) || (opener && sameSite(target, opener.url));
  if (ours) {
    add(created, target, { show: kind !== 'link' });
    if (kind === 'link') render();
    return;
  }
  try {
    const label = await phpxe.window.open('/window', { bar: BAR_H, shortcuts: SHORTCUTS, title: me.name });
    await phpxe.view.move(created, label, { show: true });
  } catch {
    // No window: show it here after all rather than lose it.
    add(created, target, { show: true });
  }
}

/** Views already in this window (made before this page loaded: a view moved here, or the window reopened). */
async function adopt() {
  const list = await phpxe.view.list().catch(() => []);
  for (const v of list) {
    if (tab(v.view)) continue;
    tabs.push({ view: v.view, title: v.title || '', url: v.url || '', icon: null, loading: !!v.loading, progress: v.progress || 0, canGoBack: !!v.canGoBack, canGoForward: !!v.canGoForward, zoom: 1 });
    if (v.shown) active = v.view;
  }
  if (tabs.length && active === null) active = tabs[0].view;
}

function onShortcut({ key }) {
  const t = current();
  switch (key) {
    case 'ctrl+t': open(me.url); break;
    case 'ctrl+w': if (t) close(t.view); break;
    case 'ctrl+shift+t': { const u = closed.pop(); if (u) open(u); break; }
    case 'ctrl+tab': case 'ctrl+pagedown': step(1); break;
    case 'ctrl+shift+tab': case 'ctrl+pageup': step(-1); break;
    case 'ctrl+r': case 'f5': if (t) phpxe.view.reload(t.view); break;
    case 'alt+left': if (t) phpxe.view.back(t.view); break;
    case 'alt+right': if (t) phpxe.view.forward(t.view); break;
    case 'alt+home': if (t) phpxe.view.load(t.view, me.url); break;
    case 'ctrl+plus': case 'ctrl+equal': zoomBy(1); break;
    case 'ctrl+minus': zoomBy(-1); break;
    case 'ctrl+0': zoomBy(0); break;
    case 'f11': toggleFullscreen(); break;
    case 'ctrl+shift+b': toggleBar(); break;
    case 'ctrl+n': phpxe.window.open('/window', { bar: BAR_H, shortcuts: SHORTCUTS, title: me.name }); break;
    case 'escape':
      if (!menuEl.hidden) closeMenu();
      else if (fullscreen) toggleFullscreen();
      else if (t && t.loading) phpxe.view.stop(t.view);
      break;
    default:
      if (/^ctrl\+[1-9]$/.test(key)) {
        const n = Number(key.slice(5));
        const target = n === 9 ? tabs[tabs.length - 1] : tabs[n - 1];
        if (target) show(target.view);
      }
  }
}

function renderMenu() {
  const t = current();
  const item = (label, key, fn, opts = {}) => el('button', { type: 'button', disabled: opts.disabled, class: opts.danger ? 'danger' : null, onclick: () => { closeMenu(); fn(); } }, [label, key ? el('span', { class: 'key', text: key }) : null]);
  const items = [
    item('Back', 'Alt+←', () => t && phpxe.view.back(t.view), { disabled: !t || !t.canGoBack }),
    item('Forward', 'Alt+→', () => t && phpxe.view.forward(t.view), { disabled: !t || !t.canGoForward }),
    item(t && t.loading ? 'Stop' : 'Reload', t && t.loading ? 'Esc' : 'Ctrl+R', () => t && (t.loading ? phpxe.view.stop(t.view) : phpxe.view.reload(t.view)), { disabled: !t }),
    item('Home', 'Alt+Home', () => t && phpxe.view.load(t.view, me.url), { disabled: !t }),
    el('hr'),
    item('New tab', 'Ctrl+T', () => open(me.url)),
    item('New window', 'Ctrl+N', () => phpxe.window.open('/window', { bar: BAR_H, shortcuts: SHORTCUTS, title: me.name })),
    item('Copy link', '', () => t && phpxe.clipboard.write(t.url), { disabled: !t || !t.url }),
    item('Open in the browser', '', () => t && phpxe.shell.open(t.url), { disabled: !t || !isWeb(t.url) }),
    el('hr'),
    el('div', { class: 'row' }, [
      el('span', { text: 'Zoom ' + Math.round(((t && t.zoom) || 1) * 100) + '%' }),
      el('button', { type: 'button', title: 'Zoom out (Ctrl+-)', onclick: () => zoomBy(-1) }, ['−']),
      el('button', { type: 'button', title: 'Zoom in (Ctrl++)', onclick: () => zoomBy(1) }, ['+']),
      el('button', { type: 'button', title: 'Actual size (Ctrl+0)', onclick: () => zoomBy(0) }, ['100%']),
    ]),
    item(fullscreen ? 'Leave full screen' : 'Full screen', 'F11', toggleFullscreen),
    item((barAlways ? '✓ ' : '') + 'Keep the bar with one tab', 'Ctrl+Shift+B', toggleBar),
    el('hr'),
    item('Manage sites…', '', () => api('/api/manage', {}).catch((e) => console.warn(e))),
  ];
  if (me.dev && t) items.push(item('Inspect', '', () => phpxe.view.devtools(t.view)));
  menuEl.replaceChildren(...items);
}

/** The menu hangs below the 36 px bar, so the bar page grows while it's open (the site gives up that room) and shrinks back after. */
async function openMenu() {
  renderMenu();
  menuEl.hidden = false;
  document.body.classList.add('menu-open');
  await syncBar();
}

async function closeMenu() {
  if (menuEl.hidden) return;
  menuEl.hidden = true;
  document.body.classList.remove('menu-open');
  await syncBar();
}

async function start() {
  const params = new URLSearchParams(location.search);
  try {
    me = await api('/api/me' + (params.get('site') ? '?site=' + encodeURIComponent(params.get('site')) : ''));
  } catch (e) {
    $('bar').hidden = true;
    $('no-desktop').hidden = false;
    $('no-desktop').querySelector('p').textContent = e.message;
    return;
  }
  document.title = me.name;
  if (!window.phpxe) {
    $('no-desktop').hidden = false;
    return;
  }
  phpxe.on('view.title', ({ view, title }) => { const t = tab(view); if (t) { t.title = title; render(); } });
  phpxe.on('view.url', ({ view, url, canGoBack, canGoForward }) => { const t = tab(view); if (t) { t.url = url || t.url; t.canGoBack = !!canGoBack; t.canGoForward = !!canGoForward; render(); } });
  phpxe.on('view.loading', ({ view, loading, progress }) => { const t = tab(view); if (t) { t.loading = !!loading; t.progress = progress || 0; render(); } });
  phpxe.on('view.icon', ({ view, icon }) => { const t = tab(view); if (t) { t.icon = icon || null; render(); } });
  phpxe.on('view.closed', ({ view }) => { if (tab(view)) { if (tabs.length <= 1) phpxe.window.close(); else drop(view); } });
  phpxe.on('view.newWindow', newWindow);
  // A page's own full screen (a video): the launcher hides the bar page and shows it again after, so size it afresh then.
  phpxe.on('view.fullscreen', ({ on }) => { fullscreen = !!on; syncBar(true); });
  phpxe.on('window.shortcut', onShortcut);

  // The first window of a run has no bar yet: a height makes one (a stack for the views under this page). It's then
  // hidden again by syncBar() (through render) until there's a second tab.
  await phpxe.window.setBar(BAR_H).catch(() => {});
  barHeight = BAR_H;
  await phpxe.window.setShortcuts(SHORTCUTS).catch((e) => console.warn(e));
  await adopt();
  if (!tabs.length) {
    const first = params.get('url');
    await open(first && isWeb(first) ? first : me.url);
  } else render();

  $('new-tab').addEventListener('click', () => open(me.url));
  $('menu-btn').addEventListener('click', (e) => {
    e.stopPropagation();
    if (menuEl.hidden) openMenu();
    else closeMenu();
  });
  document.addEventListener('click', (e) => { if (!menuEl.contains(e.target)) closeMenu(); });
  // A click on the site (another widget) never reaches this page, but it takes the focus: that closes the menu too.
  window.addEventListener('blur', () => closeMenu());
  tabsEl.addEventListener('wheel', (e) => { if (e.deltaY && !e.deltaX) { tabsEl.scrollLeft += e.deltaY; e.preventDefault(); } }, { passive: false });
  tabsEl.addEventListener('dblclick', (e) => { if (e.target === tabsEl) open(me.url); });
}

start();
