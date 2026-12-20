# xe-web: notes for Claude

Web sites as desktop apps, on phpxe-desktop (`acidtumbleweed/phpxe-desktop`, profiles + views). PHP 8.2+ (gd, dom,
curl), vanilla JS (no build step), phpxe pages compiled into build/. README.md has the map.

- **One site = one phpxe-desktop profile**: the slug (`Registry::Slug`: the host with dashes, `www.` dropped, `-2`
  when taken; must satisfy `Registry::ValidSlug` = phpxe-desktop's profile rule) is the `--profile=` name, the end of
  the WM class `<id>.<slug>` (`Sites::ClassOf`), the desktop entry's name (written by `Sites::Save` whenever something
  can start the site from it, and by `Sites::Open` → `EnsureEntry` when a site has none: ones added before 0.1.3 while out
  of the menu; `NoDisplay=true` when the site isn't in the menu, since the desktop takes a window's icon
  from the entry matching its class and, on Wayland, from nowhere else; `menuEntry` = `DesktopEntry::Listed`) and the profile folder
  `{data}/profiles/<slug>/` (phpxe-desktop puts the site's web storage in its `webview/`; xe-web adds `icon.png`
  (the window icon, read by the launcher) and `site.json` (a copy of the record, so a kept folder remembers its site)).
  The registry is `{data}/sites.json`. Outside the desktop `{data}` = `$XDG_DATA_HOME/com.acidtumbleweed.xeweb`
  (tests point HOME/XDG_* at a temp folder).
- **Storage** (`Storage`): `CACHE` = phpxe-desktop's `WEB_CACHE` list (cache.rs); keep them the same. `Of()` splits
  a profile folder into cache / data; `ClearCache` deletes only those folders; `DeleteTree` is only ever given a
  profile folder or a lookup folder. Clearing and taking a site out are refused while it runs (`Sites::NotRunning`).
- **Running / activating** = `Launcher::Running/Activate` through the profile's control socket:
  `Launcher::ControlPath` must match `launch::control_path` in phpxe-desktop (FNV-1a 64 of `<id>@<profile>` or the id,
  12 hex of the low 48 bits, `-dev` in dev, in `$XDG_RUNTIME_DIR/phpxe-desktop`); `app.activate` with no args only
  (with `--page=` it would reload the bar page and drop the tabs). PHP has no unsigned 64-bit ints: the seed is written
  negative and the multiply is `FnvStep`/`Add64` by halves (the tests pin two hashes computed in Python).
- **Starting** = `Launcher::Argv`: the app's own file (`PHPXE_APP_FILE`) + `--profile=<slug>` [+ `--page=/?url=…`];
  in `phpxe-desktop run` (no file) `phpxe-desktop run <root> -- --profile=…`. Detached with `setsid -f`, the
  environment without `PHPXE_*`. Menu entries run the installed command (`Launcher::Command`: `installed.json`'s
  `command` in `~/.local/bin`, else the app file) and can't be written without one (`canMenu`).
- **Lookups** (`SiteInfo::Lookup`): every fetch through `Http::Get` (curl, http(s) only, follow ≤ 8, size caps,
  browser-like UA; tests set `Http::$transport`); the result lives in `{cache}/lookups/<16 hex>/` (`info.json`,
  `<n>.png`, `letter.png`, swept after a day) until `Sites::Add` copies the picked icon. Icons: `Icons::Decode`
  (GD + the ICO reader), `Icons::Square` to a hicolor size (`Icons::SIZES`: a folder named for any other size is
  never found by the icon theme), `Icons::Letter` fallback. A site that can't be reached still adds (`fetched` false).
- **Engines** (record `engine` xe-web | browser + `browser` id; `Browsers`): a site that plays protected media
  (`Browsers::PROTECTED` host suffixes → `Lookup` `protected`) opens in an installed browser's app window (`KNOWN` in
  order of preference: Chrome, Brave, Edge, Vivaldi, Opera, Chromium, Firefox; found on the PATH, as a Flatpak export
  (`flatpak` on the PATH + exports/bin/<id>) or a snap (its command resolves under `$snapRoot`, or is a script that
  runs the snap (`SnapLauncher`: Ubuntu's `/usr/bin/firefox`), so the profile goes where the snap can write); `Detected()`,
  memoized, `Forget()`; the page gets `Listed()` in `All()` `browsers`; `Engine()` validates adds/updates, 400). The
  browser's profile = `Browsers::DataDir`: `<profile>/<browser id>`, a snap's `~/snap/<name>/common/xe-web/<slug>`
  (the one place it may write; `DeleteData` deletes it only under `/xe-web/`). `Storage::Of/ClearCache` take it as
  `['dir', 'family']` (`Sites::BrowserStore`, from what's on disk when the browser is gone) with `BROWSER_CACHE` per
  family. Start = `Browsers::Argv` (Chromium `--app= --user-data-dir= --class=<WM class>` + no first run; Firefox
  `--class --name --profile --new-window` after `Prepare()` writes `user.js` + `chrome/userChrome.css` (on every
  start; `browser.tabs.inTitlebar` 0 = the window manager's title bar, since the tab strip, Firefox's own title bar
  with the window's buttons, is hidden), and never
  `--no-remote`: Firefox's remote service is named after the profile, so a second start hands the address to the
  instance on that profile, while `--no-remote` only gets the "already running, but is not responding" dialog;
  Flatpak `flatpak run --filesystem=<dir> <id>`) through `Launcher::Run` (detached, like Start); the menu entry's Exec
  is the same argv (`DesktopEntry::Exec`: program quoted, plain arguments bare; no installed command needed, so
  `canMenu` only matters for xe-web sites). Running = `Browsers::Running` (Chromium `SingletonLock` host-pid, Firefox
  `lock` ip:+pid, the pid alive; a Flatpak's pid is the sandbox's, so `flatpak ps` decides); activating =
  `Activate(class)` with xdotool, else wmctrl (X11 only); a running browser that can't be brought forward is run again
  and opens the address as another window (`Open` answers `started` false + a `note`); a browser started in the last
  `START_SECONDS` without a lock yet (`MarkStarting`/`Starting`, `.xe-web-starting` in the profile) isn't started
  again. A browser that's gone: `browserMissing`, `canStart` false, Open/menu 409; `Update` changes
  engine/browser only while the site is closed. Never copy or ship Widevine: the browser plays with its own.
- **The bar page** (`pages/window.html` + `public/js/bar.js`): `/` with a profile, or `/window` for windows the bar
  opens itself. Tab-or-window = `site.js` `sameSite` against the installed site's address and the opener tab's
  (about:blank/empty = a tab); `kind` link = behind, popup = in front; a window for another site = `window.open('/window',
  {bar, shortcuts})` + `view.move`. A new shortcut goes in `SHORTCUTS` + `onShortcut` + the README list. The page is
  only the 36 px bar, and `syncBar()` is the one place that sizes it (`window.setBar`, called from `render`): 0 = hidden,
  the site alone, with a single tab (unless localStorage `xe-web:bar` = always, Ctrl+Shift+B) or in full screen; else
  36, plus the ⋯ menu's height while it's open (a click on the site reaches the page as `blur`, which closes it). The
  launcher shows the bar page again after a page's own full screen, so `view.fullscreen` off syncs by force. The page's CSP is `script-src 'self'; style-src 'self'`: no inline
  scripts or `style=""` attributes (set styles from JS).
- **API** (`public/index.php`): POSTs need `X-Xe-Web: 1` + a loopback Host; errors are `Problem` (status) → JSON
  `error`; `GET /api/running` (`Sites::Running`: slug → bool, no sizes) is what the manager polls every 3 s to keep
  the open marks right (the full `/api/sites` every 15 s and on focus/visibility; never while a menu or an inline
  form is in use: `listBusy()`); every answer goes out through `Api::Send` after `Api::Guard()` (output buffered, warnings → `error_log`
  (the launcher's php.log) + the answer's `warnings`, a fatal error → 500 `PHP stopped: …`, invalid UTF-8 substituted):
  the bundled PHP has no php.ini, so display_errors is on and anything printed would make a 200 that isn't JSON, which
  the pages' `api()` now reports as such instead of reading `{}`. Keep tests/api.test.php green. Everything the pages
  show is built with textContent (`el()` helpers): a site's name and description are the site's own words.
- Tests (must stay green): `composer test` = `tests/site.test.mjs` (Node) + `tests/api.test.php` + `tests/sites.test.php` (fixtures, a fake
  transport and runner, a stand-in control socket). Browser check: `php -S 127.0.0.1:8190 -t public public/index.php`
  with HOME/XDG_* in a scratch folder. Window check: build with phpxe-desktop, run under xvfb, then `--profile=<slug>`.
- Release: `.github/workflows/release.yml` on a `v*` tag (`bin/release.sh`), phpxe-update.yml for phpxe releases;
  listed in xe-market (`market/apps.json`); never tag from a session: the user releases with xe-deploy.
