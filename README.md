# xe-web

Web sites as desktop apps. Type a site (`github.com`, `mail.google.com`), xe-web looks it up (name, icon, colour)
and adds it: from then on it's an app of its own, with its own window, tabs, icon, entry in the applications menu,
dock grouping, and its own storage, separate from every other site and from your browser.

A [phpxe-desktop](https://github.com/acidtumbleweed/phpxe-desktop) app: PHP 8.2+, vanilla JS, no build step for the
pages' scripts.

![The manager: your sites, each with its icon, address and what it keeps on disk](docs/screenshots/sites.png)

| | |
|---|---|
| ![A site in its own window, with tabs](docs/screenshots/window.png) | ![Adding a site: pick its icon and name](docs/screenshots/lookup.png) |
| ![Taking a site out: keep its data or delete it](docs/screenshots/remove.png) | ![The manager in the dark](docs/screenshots/sites-dark.png) |

## What you get

- **A manager window**: add sites, see each one's icon, address and what it keeps on disk (cache vs. site data),
  open it, rename it, change its start page, update its icon, clear its cache, put it in or take it out of the
  applications menu, take it out altogether.
- **A window per site**: a thin bar of tabs over the site. Links the site opens in a new window (a middle click,
  `target="_blank"`, a pop-up) become a **tab** when they're for the same site (a middle click opens it behind, a pop-up
  in front), and a **window of their own** when they're for another site. The last tab closing closes the window.
  **With a single tab there's no bar at all**: the site has the whole window, like an app of its own; the bar appears
  with the second tab and goes again with it (Ctrl+Shift+B keeps it with one tab too, remembered for that site), and
  full screen never shows it. Keyboard: Ctrl+T, Ctrl+W, Ctrl+Shift+T, Ctrl+Tab / Ctrl+Shift+Tab, Ctrl+1…9, Ctrl+R / F5,
  Alt+←/→, Alt+Home, Ctrl++/−/0, F11, Ctrl+N, Ctrl+Shift+B. The ⋯ menu has the same plus Copy link, Open in the
  browser and Manage sites.
- **Sites that play protected media** (Spotify, Netflix, Disney+, Prime Video, Apple Music…) open in an installed
  browser's app window instead: Chrome, Brave, Edge, Vivaldi or Opera (Widevine built in), Chromium (when its Widevine
  component is installed) or Firefox (it fetches Widevine itself the first time). xe-web's own windows are WebKitGTK,
  which has no Widevine on the desktop, so those streams can't play in them. The lookup says when a site is one of
  those and picks the best browser found; **Opens with** (in a site's ⋯ menu, or when adding it) changes it for any
  site. The browser keeps the site's profile inside xe-web's own folder for the site (a snap's in
  `~/snap/<browser>/common/xe-web/<site>`, the one place a snap may write), so the site still has one icon, one menu
  entry (the browser in app mode with the site's window class, so the dock groups it) and one lot of storage here,
  counted, cleared and deleted per site like any other. Nothing is copied or worked around: the browser plays the
  stream with its own licensed Widevine, for your own account there.
- **A desktop entry per site**: `~/.local/share/applications/com.acidtumbleweed.xeweb.<site>.desktop` with the site's
  icon, which runs xe-web with `--profile=<site>` (or the site's browser in app mode). The window's class is the same
  name, so the dock groups the site's windows under its own icon and you can pin it like any app. A site you keep out
  of the applications menu still has the entry, hidden: the desktop takes a window's icon from the entry that matches
  it (on Wayland from nowhere else), so without one the site's windows would get the generic icon. Opening a site
  writes the entry it lacks first (sites added by older versions had none while out of the menu).
- **Storage per site**: everything a site keeps (sign-ins, local storage, service workers, its cache) lives in
  `~/.local/share/com.acidtumbleweed.xeweb/profiles/<site>/`. The manager shows the cache part (what the site can
  download again) and the site data apart, clears the cache alone, and when you take a site out asks whether to keep
  its data: a kept folder is listed under **Kept data**, comes back with **Add back**, or is used again when you add
  the same site later (its sign-ins return), or can be deleted for good.

## Install

With [phpxe-desktop](https://github.com/acidtumbleweed/phpxe-desktop) installed (the one-command installer sets it
up), xe-web is listed in **xe-market**; or download `xe-web` from the latest release, make it executable and run it:
it offers to install itself (the command `xe-web`, a menu entry, its icon). Sites' menu entries need the installed
command, since they run it.

A site's window from the command line: `xe-web --profile=<site>` (the slug the manager shows under the name, like
`github-com`). A second start of the same site brings its window forward.

## How it works

- `src/SiteInfo.php` looks a site up: the page (through curl, http(s) only, a size cap), its `application-name`,
  web app manifest (`name`/`short_name`, icons, `theme_color`), `og:site_name`, `<title>`, description, theme
  colour, and icons from `<link rel="icon">`, apple-touch-icons, the manifest and `/favicon.ico`. `src/Icons.php`
  decodes them (PNG/JPEG/GIF/WebP/BMP through GD; `.ico` files are taken apart here, PNG-in-ICO or DIBs of 1–32 bits
  with their AND mask), fits each into a square of a standard icon size, and draws a letter on the site's colour
  when a site has no icon worth using. The person picks the icon and the name before the site is added.
- `src/Registry.php` is `sites.json`; `src/Sites.php` does everything the manager does; `src/Storage.php` sizes a
  profile folder, splitting WebKit's cache folders (`WebKitCache`, `CacheStorage`, …: the same list phpxe-desktop's
  cache cleanup uses) and a browser's (`Default/Cache`, `cache2`, …) from the rest; `src/DesktopEntry.php` writes the
  `.desktop` file and the hicolor icon the way phpxe-desktop installs an app's own; `src/Launcher.php` starts the
  app's own file (`PHPXE_APP_FILE`) with `--profile=<slug>` (detached), and talks to a running profile through
  phpxe-desktop's control socket (`app.activate`) to tell whether it's open and to bring it forward.
- `src/Browsers.php` finds the browsers that can open a site in an app window (on the PATH, as a Flatpak export, as a
  snap, or a script on the PATH that runs the snap, like Ubuntu's `/usr/bin/firefox`), knows which sites play
  protected media, starts each browser on its own profile for the site (Chromium family: `--app= --user-data-dir=
  --class=`; Firefox: `--profile` with a `user.js` and `userChrome.css`, written on every start, that hide its
  toolbars, give the window the window manager's title bar and allow DRM, and no `--no-remote`, so a second start
  hands the address to the running instance; a Flatpak gets access to the folder),
  tells whether it's open (Chromium's `SingletonLock`, Firefox's `lock`: links naming the process; a Flatpak by
  `flatpak ps`), doesn't start it twice while it's still coming up, and brings its window forward (xdotool or
  wmctrl, X11).
- The bar (`public/js/bar.js`) is phpxe-desktop's **views**: the window's page takes the top 36 px
  (`window.setBar`), the site's pages are views under it, and `view.newWindow` events (with `kind` popup or link)
  decide tab or window by `public/js/site.js`'s same-site rule (registrable domains: `mail.google.com` and
  `accounts.google.com` are one site, two `github.io` accounts are not).
- The manager keeps its open marks right by asking `GET /api/running` every few seconds (cheap: no sizes) and
  redrawing the list only when something changed; the whole list every 15 seconds and when the window gets the focus.
- Changes are POSTs with a header only the app's own pages send (`X-Xe-Web: 1`), from this computer. The answers go
  through `src/Api.php`, so they stay JSON when PHP has something to say: a warning is logged (the launcher's
  `~/.cache/com.acidtumbleweed.xeweb/logs/php.log`) and listed in the answer's `warnings`, a fatal error is a 500
  with the message, which the page shows.
- A site window's own output (what WebKit, GStreamer and the launcher said; a page's process crashing while a video
  plays) goes to `~/.cache/com.acidtumbleweed.xeweb/logs/launcher.log` with phpxe-desktop newer than 0.5.29, since the
  window has no terminal. A page whose process dies three times in a minute is left stopped with a page saying so;
  video trouble is usually the computer's decoder or driver under WebKit: in xe-control's settings for app windows,
  turn hardware video decoding off first, then the DMA-BUF renderer, then compositing.

## Developing

```bash
composer install
composer build           # compiles the pages (phpxe) into build/
composer test            # node tests/site.test.mjs + php tests/sites.test.php (no network, no desktop)
phpxe-desktop run .      # the manager; a site: phpxe-desktop run . -- --profile=<slug>
```

Outside phpxe-desktop (`php -S 127.0.0.1:8190 -t public public/index.php`) the manager works for looking sites up
and keeping the registry; opening a site needs the desktop. Lookups go through `App\Http::Get` (tests set
`Http::$transport`), starts through `App\Launcher` (`Launcher::$runner`).

## Later

- Opening a page of a site in its already-running window (today the window comes forward and the page is left).
- A site's own settings: zoom remembered, notifications, where downloads go.
