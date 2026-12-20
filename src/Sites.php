<?php

namespace App;

use Phpxe\Desktop\Desktop;

/**
 * Everything the manager does with installed sites: looking one up, adding it (a profile folder with its icon, its
 * registry record, a menu entry), listing them with what each keeps on disk and whether it's open, opening one (a
 * second start goes to its window), renaming, refreshing its icon, clearing its cache, taking it out (keeping or
 * deleting its data) and the leftover folders of sites taken out with their data kept, which can come back.
 *
 * Folders: {data}/sites.json (the registry), {data}/profiles/<slug>/ (phpxe-desktop's profile folder: webview/ is
 * the site's web storage, icon.png its window icon, site.json a copy of its record, <browser id>/ the profile a
 * browser keeps when the site opens in one), {cache}/lookups/<id>/ (icons found by a lookup, until one is picked).
 *
 * Engines: a site opens in xe-web's own window (engine xe-web: phpxe-desktop with --profile=<slug>) or, when it plays
 * protected media that WebKitGTK can't (Spotify, Netflix…), in an installed browser's app window (engine browser +
 * the browser's id: Browsers). Either way the site is one record, one icon, one menu entry and one lot of storage.
 */
final class Sites
{
    public const ID = 'com.acidtumbleweed.xeweb';
    public const PAGE_SIZE = 500;

    public function __construct(private Registry $registry, private SiteInfo $info, private DesktopEntry $entries, private Launcher $launcher, private string $profiles, private string $id)
    {
    }

    public static function Make(): self
    {
        $home = rtrim((string)getenv('HOME'), '/');
        if (Desktop::IsDesktop())
        {
            $data = Desktop::DataDir();
            $cache = Desktop::CacheDir();
        }
        else
        {
            $id = self::ID;
            $data = (getenv('XDG_DATA_HOME') ?: "$home/.local/share") . "/$id";
            $cache = (getenv('XDG_CACHE_HOME') ?: "$home/.cache") . "/$id";
        }
        $id = Desktop::Id() ?: self::ID;
        return new self(new Registry("$data/sites.json"), new SiteInfo("$cache/lookups"), DesktopEntry::Make(), Launcher::Make(), "$data/profiles", $id);
    }

    public function Launcher(): Launcher
    {
        return $this->launcher;
    }

    public function Info(): SiteInfo
    {
        return $this->info;
    }

    /** The WM class phpxe-desktop gives the site's windows (and the name of its menu entry and icon). */
    public function ClassOf(string $slug): string
    {
        return "{$this->id}.$slug";
    }

    public function ProfileDir(string $slug): string
    {
        return "{$this->profiles}/$slug";
    }

    // region Looking up and adding

    /** What the person typed → the site's info (SiteInfo::Lookup) + the slug it would get and any site already at that host. */
    public function Lookup(string $input): array
    {
        $url = SiteInfo::Normalize($input);
        if ($url === null)
            throw new Problem('That isn\'t a web address. Try something like github.com or https://mail.example.org.', 400);
        $typedScheme = (bool)preg_match('~^\s*[a-z][a-z0-9+.-]*://~i', $input);
        $info = $this->info->Lookup($url, !$typedScheme);
        $info['slug'] = Registry::Slug($info['host'], array_keys($this->registry->All()));
        $info['protected'] = Browsers::Protected($info['host']);
        $info['existing'] = null;
        foreach ($this->registry->All() as $site)
            if ($site['host'] === $info['host'])
                $info['existing'] = ['slug' => $site['slug'], 'name' => $site['name']];
        return $info;
    }

    /**
     * Adds a site from a lookup: ['lookup' => id, 'icon' => n | 'letter', 'name' => …, 'url' => …, 'menu' => bool,
     * 'engine' => xe-web | browser, 'browser' => id]. A kept folder from a site taken out before (the same slug) is
     * used again: its sign-ins come back.
     */
    public function Add(array $in): array
    {
        $lookup = $this->info->Stored((string)($in['lookup'] ?? ''));
        if ($lookup === null)
            throw new Problem('That lookup is gone. Look the site up again.', 400);
        $url = SiteInfo::Normalize((string)($in['url'] ?? $lookup['url']));
        if ($url === null)
            throw new Problem('That isn\'t a web address.', 400);
        $name = SiteInfo::Clean((string)($in['name'] ?? ''), 80) ?: $lookup['name'];
        $iconFile = $this->info->IconFile($lookup['id'], (string)($in['icon'] ?? 'letter'));
        if ($iconFile === null)
            throw new Problem('That icon isn\'t among the lookup\'s.', 400);
        [$engine, $browser] = $this->Engine($in);
        $slug = Registry::Slug($lookup['host'], array_keys($this->registry->All()));
        $dir = $this->ProfileDir($slug);
        $reused = is_dir("$dir/webview") || ($browser !== null && is_dir("$dir/$browser"));
        if (!is_dir($dir))
            mkdir($dir, 0775, true);
        copy($iconFile, "$dir/icon.png");
        $site = [
            'slug' => $slug,
            'url' => $url,
            'host' => $lookup['host'],
            'name' => $name,
            'description' => $lookup['description'],
            'color' => $lookup['color'],
            'menu' => !isset($in['menu']) || (bool)$in['menu'],
            'engine' => $engine,
            'browser' => $browser,
            'added' => gmdate('c'),
        ];
        $this->Save($site);
        $view = $this->View($site);
        $view['reused'] = $reused;
        return $view;
    }

    /** The engine asked for: [xe-web, null] (the default) or [browser, an installed browser's id]. */
    private function Engine(array $in): array
    {
        $engine = (string)($in['engine'] ?? 'xe-web');
        if ($engine === 'xe-web' || $engine === '')
            return ['xe-web', null];
        if ($engine !== 'browser')
            throw new Problem('A site opens in xe-web\'s own window or in a browser\'s app window: engine xe-web or browser.', 400);
        $id = (string)($in['browser'] ?? '');
        $found = $id === '' ? (Browsers::Detected()[0] ?? null) : Browsers::Find($id);
        if ($found === null)
            throw new Problem($id === '' || !isset(Browsers::KNOWN[$id]) ? 'No browser that can open a site in an app window was found on this computer.' : Browsers::KNOWN[$id]['name'] . ' isn\'t installed here (or isn\'t on the PATH).', 400);
        return ['browser', $found['id']];
    }

    /** The browser a site opens in, with the folder it keeps the site's profile in (dir); null for a site in xe-web's window or when the browser isn't installed. */
    public function BrowserOf(array $site): ?array
    {
        if (($site['engine'] ?? 'xe-web') !== 'browser')
            return null;
        $b = Browsers::Find((string)($site['browser'] ?? ''));
        return $b === null ? null : $b + ['dir' => Browsers::DataDir($b, $this->ProfileDir($site['slug']), $site['slug'])];
    }

    /**
     * The browser profile to count and clear for a site: ['dir', 'family'], from the installed browser, else from
     * what's on disk (a browser that's gone still left its folder); null for a site in xe-web's window.
     */
    private function BrowserStore(array $site): ?array
    {
        if (($site['engine'] ?? 'xe-web') !== 'browser' || !isset(Browsers::KNOWN[$site['browser'] ?? '']))
            return null;
        $id = $site['browser'];
        $known = Browsers::KNOWN[$id];
        $b = $this->BrowserOf($site);
        if ($b !== null)
            return ['dir' => $b['dir'], 'family' => $known['family']];
        $dir = $this->ProfileDir($site['slug']) . "/$id";
        if (!is_dir($dir) && $known['snap'] !== null && is_dir(Browsers::SnapDir($known['snap'], $site['slug'])))
            $dir = Browsers::SnapDir($known['snap'], $site['slug']);
        return ['dir' => $dir, 'family' => $known['family']];
    }

    /** What starts the site from its menu entry: xe-web's installed command with the profile, or its browser in app mode; null when neither is there. */
    private function MenuArgv(array $site): ?array
    {
        if (($site['engine'] ?? 'xe-web') === 'browser')
        {
            $b = $this->BrowserOf($site);
            return $b === null ? null : Browsers::Argv($b, $b['dir'], $site['url'], $this->ClassOf($site['slug']));
        }
        $exec = $this->launcher->Command();
        return $exec === null ? null : [$exec, '--profile=' . $site['slug']];
    }

    /**
     * Writes the record (registry + the folder's copy) and the desktop entry: listed in the applications menu when
     * the site is, hidden otherwise (the desktop takes the window's icon from it either way). No entry only when
     * nothing could start the site from one (no installed command, the browser gone).
     */
    private function Save(array $site): void
    {
        $this->registry->Put($site);
        $dir = $this->ProfileDir($site['slug']);
        if (!is_dir($dir))
            mkdir($dir, 0775, true);
        file_put_contents("$dir/site.json", json_encode($site, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $class = $this->ClassOf($site['slug']);
        $argv = $this->MenuArgv($site);
        if ($argv !== null)
            $this->entries->Write($site, $class, $argv, is_file("$dir/icon.png") ? "$dir/icon.png" : null, (bool)$site['menu']);
        else
            $this->entries->Delete($class);
    }

    // endregion

    // region Listing

    /** Every site with its storage, class and whether it's open; the leftover folders; totals; what this run can do. */
    public function All(): array
    {
        $sites = [];
        $cache = 0;
        $data = 0;
        foreach ($this->registry->All() as $site)
        {
            $v = $this->View($site);
            $cache += $v['storage']['cache'];
            $data += $v['storage']['data'];
            $sites[] = $v;
        }
        $leftovers = [];
        foreach ($this->Leftovers() as $l)
        {
            $cache += $l['storage']['cache'];
            $data += $l['storage']['data'];
            $leftovers[] = $l;
        }
        return [
            'sites' => $sites,
            'leftovers' => $leftovers,
            'totals' => ['cache' => $cache, 'data' => $data, 'total' => $cache + $data, 'human' => Storage::Human($cache + $data)],
            'canStart' => $this->launcher->Argv(null) !== null,
            'canMenu' => $this->launcher->Command() !== null,
            'browsers' => Browsers::Listed(),
            'desktop' => Desktop::IsDesktop(),
        ];
    }

    /** Which sites are open right now: slug → bool. Cheap (no sizes): the page asks every few seconds. */
    public function Running(): array
    {
        $out = [];
        foreach ($this->registry->All() as $site)
            $out[$site['slug']] = $this->IsRunning($site);
        return $out;
    }

    public function Get(string $slug): array
    {
        $site = Registry::ValidSlug($slug) ? $this->registry->Find($slug) : null;
        if ($site === null)
            throw new Problem('There\'s no site called that.', 404);
        return $site;
    }

    /** A site's record for the page: + storage, class, running, iconUrl, menuEntry, engine, browser (name, missing), canStart. */
    public function View(array $site): array
    {
        $dir = $this->ProfileDir($site['slug']);
        $storage = Storage::Of($dir, $this->BrowserStore($site));
        $storage['human'] = ['cache' => Storage::Human($storage['cache']), 'data' => Storage::Human($storage['data']), 'total' => Storage::Human($storage['total'])];
        $icon = "$dir/icon.png";
        $engine = $site['engine'] ?? 'xe-web';
        $browser = $engine === 'browser' ? $this->BrowserOf($site) : null;
        return $site + [
            'engine' => $engine,
            'browser' => null,
            'class' => $this->ClassOf($site['slug']),
            'storage' => $storage,
            'running' => $this->IsRunning($site),
            'icon' => is_file($icon) ? '/icon?slug=' . rawurlencode($site['slug']) . '&v=' . filemtime($icon) : null,
            'menuEntry' => $this->entries->Listed($this->ClassOf($site['slug'])),
        ] + [
            'browserName' => $engine === 'browser' ? (Browsers::KNOWN[$site['browser'] ?? '']['name'] ?? (string)$site['browser']) : null,
            'browserMissing' => $engine === 'browser' && $browser === null,
            'canStart' => $engine === 'browser' ? $browser !== null : $this->launcher->Argv(null) !== null,
        ];
    }

    /** Is the site open: its xe-web window (the profile's control socket) or its browser (the profile's lock)? */
    private function IsRunning(array $site): bool
    {
        if (($site['engine'] ?? 'xe-web') === 'browser')
        {
            $b = $this->BrowserOf($site);
            return $b !== null && Browsers::Running($b, $b['dir']);
        }
        return $this->launcher->Running($site['slug']);
    }

    /** Profile folders of sites that aren't in the registry (taken out with their data kept), each with what its site.json remembers. */
    public function Leftovers(): array
    {
        $out = [];
        $known = $this->registry->All();
        foreach (glob("{$this->profiles}/*", GLOB_ONLYDIR) ?: [] as $dir)
        {
            $slug = basename($dir);
            if (!Registry::ValidSlug($slug) || isset($known[$slug]))
                continue;
            $saved = is_file("$dir/site.json") ? json_decode((string)file_get_contents("$dir/site.json"), true) : null;
            $saved = is_array($saved) ? $saved : ['slug' => $slug];
            $saved['slug'] = $slug;
            $storage = Storage::Of($dir, $this->BrowserStore($saved));
            $storage['human'] = ['cache' => Storage::Human($storage['cache']), 'data' => Storage::Human($storage['data']), 'total' => Storage::Human($storage['total'])];
            $out[] = [
                'slug' => $slug,
                'name' => SiteInfo::Clean((string)($saved['name'] ?? ''), 80) ?: $slug,
                'url' => is_string($saved['url'] ?? null) && Http::IsWeb($saved['url']) ? $saved['url'] : null,
                'host' => (string)($saved['host'] ?? ''),
                'storage' => $storage,
                'icon' => is_file("$dir/icon.png") ? '/icon?leftover=' . rawurlencode($slug) . '&v=' . filemtime("$dir/icon.png") : null,
                'running' => $this->IsRunning($saved),
            ];
        }
        return $out;
    }

    /** The site this run is (the bar page asks): a profile's record, or null for the app itself. */
    public function Me(?string $profile): ?array
    {
        if ($profile === null || !Registry::ValidSlug($profile))
            return null;
        $site = $this->registry->Find($profile);
        if ($site === null)
        {
            // Taken out while a window was open, or started by hand: the folder's copy, else just the name.
            $dir = $this->ProfileDir($profile);
            $saved = is_file("$dir/site.json") ? json_decode((string)file_get_contents("$dir/site.json"), true) : null;
            $site = is_array($saved) && Http::IsWeb((string)($saved['url'] ?? '')) ? ['slug' => $profile] + $saved : null;
        }
        return $site;
    }

    public function IconFile(string $slug, bool $leftover = false): ?string
    {
        if (!Registry::ValidSlug($slug) || (!$leftover && $this->registry->Find($slug) === null))
            return null;
        $f = $this->ProfileDir($slug) . '/icon.png';
        return is_file($f) ? $f : null;
    }

    // endregion

    // region Changing

    /**
     * Rename, change the start address, the menu entry or the engine: ['name' => …, 'url' => …, 'menu' => bool,
     * 'engine' => …, 'browser' => …], each optional. The engine changes only while the site is closed.
     */
    public function Update(string $slug, array $in): array
    {
        $site = $this->Get($slug);
        if (array_key_exists('engine', $in) || array_key_exists('browser', $in))
        {
            [$engine, $browser] = $this->Engine(['engine' => $in['engine'] ?? ($site['engine'] ?? 'xe-web'), 'browser' => $in['browser'] ?? ($site['browser'] ?? '')]);
            if ($engine !== ($site['engine'] ?? 'xe-web') || $browser !== ($site['browser'] ?? null))
            {
                $this->NotRunning($site);
                $site['engine'] = $engine;
                $site['browser'] = $browser;
            }
        }
        if (array_key_exists('name', $in))
        {
            $name = SiteInfo::Clean((string)$in['name'], 80);
            if ($name === '')
                throw new Problem('A site needs a name.', 400);
            $site['name'] = $name;
        }
        if (array_key_exists('url', $in))
        {
            $url = SiteInfo::Normalize((string)$in['url']);
            if ($url === null)
                throw new Problem('That isn\'t a web address.', 400);
            $site['url'] = $url;
            $site['host'] = strtolower((string)parse_url($url, PHP_URL_HOST));
        }
        if (array_key_exists('menu', $in))
        {
            $site['menu'] = (bool)$in['menu'];
            if ($site['menu'] && $this->MenuArgv($site) === null)
                throw new Problem(($site['engine'] ?? 'xe-web') === 'browser' ? 'A menu entry needs the site\'s browser, which isn\'t installed here.' : 'A menu entry needs the installed app (xe-web isn\'t installed, or this is a development run).', 409);
        }
        $this->Save($site);
        return $this->View($site);
    }

    /** Looks the site up again and takes its best icon, description and colour (the name stays as the person has it). */
    public function Refresh(string $slug): array
    {
        $site = $this->Get($slug);
        $info = $this->info->Lookup($site['url']);
        if (!$info['fetched'])
            throw new Problem('The site couldn\'t be reached, so nothing changed.', 502);
        $best = $info['icons'][0]['n'] ?? null;
        $file = $best !== null ? $this->info->IconFile($info['id'], (string)$best) : null;
        if ($file !== null)
            copy($file, $this->ProfileDir($slug) . '/icon.png');
        $site['description'] = $info['description'];
        $site['color'] = $info['color'];
        $this->Save($site);
        $view = $this->View($site);
        $view['iconChanged'] = $file !== null;
        return $view;
    }

    /** Clears the site's cache folders (its sign-ins and settings stay). Not while it's open. */
    public function ClearCache(string $slug): array
    {
        $site = $this->Get($slug);
        $this->NotRunning($site);
        Storage::ClearCache($this->ProfileDir($slug), $this->BrowserStore($site));
        return $this->View($site);
    }

    /** Takes a site out: its entry and menu entry go; its folder (sign-ins, settings, cache) goes too unless $keepData. Not while it's open. */
    public function Remove(string $slug, bool $keepData): void
    {
        $site = $this->Get($slug);
        $this->NotRunning($site);
        $this->registry->Drop($slug);
        $this->entries->Delete($this->ClassOf($slug));
        if (!$keepData)
            $this->DeleteData($site);
    }

    /** Deletes a site's folder, and a browser profile it keeps outside it (a snap's: only ever a folder of xe-web's own there). */
    private function DeleteData(array $site): void
    {
        $dir = $this->ProfileDir($site['slug']);
        $store = $this->BrowserStore($site);
        if ($store !== null && !Storage::Inside($store['dir'], $dir) && str_contains($store['dir'], '/xe-web/') && is_dir($store['dir']))
            Storage::DeleteTree($store['dir']);
        Storage::DeleteTree($dir);
    }

    /** Deletes a leftover folder for good. */
    public function RemoveLeftover(string $slug): void
    {
        $l = $this->Leftover($slug);
        $saved = $l['saved'];
        $this->NotRunning($saved);
        $this->DeleteData($saved);
    }

    /** Brings a leftover back as an installed site, from the record its folder kept. */
    public function Restore(string $slug): array
    {
        $l = $this->Leftover($slug);
        if ($l['url'] === null)
            throw new Problem('That folder doesn\'t remember its site. Add the site again instead: a site at the same address gets this folder back.', 409);
        $saved = $l['saved'];
        $engine = ($saved['engine'] ?? '') === 'browser' && isset(Browsers::KNOWN[$saved['browser'] ?? '']) ? 'browser' : 'xe-web';
        $site = [
            'slug' => $slug,
            'url' => $l['url'],
            'host' => $l['host'] !== '' ? $l['host'] : strtolower((string)parse_url($l['url'], PHP_URL_HOST)),
            'name' => $l['name'],
            'description' => SiteInfo::Clean((string)($saved['description'] ?? ''), 200),
            'color' => Icons::Hex((string)($saved['color'] ?? '')) ?? Icons::Color($l['host']),
            'menu' => !empty($saved['menu']),
            'engine' => $engine,
            'browser' => $engine === 'browser' ? $saved['browser'] : null,
            'added' => gmdate('c'),
        ];
        $site['menu'] = $site['menu'] && $this->MenuArgv($site) !== null;
        $this->Save($site);
        return $this->View($site);
    }

    /** A leftover's view + 'saved' = what its site.json remembers (at least the slug). */
    private function Leftover(string $slug): array
    {
        if (!Registry::ValidSlug($slug) || $this->registry->Find($slug) !== null || !is_dir($this->ProfileDir($slug)))
            throw new Problem('There\'s no leftover folder called that.', 404);
        foreach ($this->Leftovers() as $l)
            if ($l['slug'] === $slug)
            {
                $saved = is_file($this->ProfileDir($slug) . '/site.json') ? json_decode((string)file_get_contents($this->ProfileDir($slug) . '/site.json'), true) : null;
                $l['saved'] = (is_array($saved) ? $saved : []) + ['slug' => $slug];
                $l['saved']['slug'] = $slug;
                return $l;
            }
        throw new Problem('There\'s no leftover folder called that.', 404);
    }

    private function NotRunning(array $site): void
    {
        if ($this->IsRunning($site))
            throw new Problem('The site is open. Close its window first.', 409);
    }

    // endregion

    // region Opening

    /** Opens a site: its window comes forward when it's running, else it starts (at $url, a page of the site, when given). */
    public function Open(string $slug, ?string $url = null): array
    {
        $site = $this->Get($slug);
        if ($url !== null && !Http::IsWeb($url))
            throw new Problem('That isn\'t a web address.', 400);
        $this->EnsureEntry($site);
        if (($site['engine'] ?? 'xe-web') === 'browser')
            return $this->OpenInBrowser($site, $url);
        if ($this->launcher->Activate($slug))
            return ['started' => false, 'activated' => true, 'note' => $url !== null ? 'The site is already open; its window came forward.' : null];
        $this->launcher->Start($slug, $url !== null ? '/?url=' . rawurlencode($url) : null);
        return ['started' => true, 'activated' => false, 'note' => null];
    }

    /**
     * Opens a site in its browser's app window (the browser's own profile for it, made on the first start). Open
     * already: its window comes forward where the desktop lets us (xdotool or wmctrl on X11); otherwise the address
     * goes to the running browser, which opens it as another window (Chromium's app mode does; Firefox hands it to
     * its instance on that profile). Started a moment ago and not up yet: left alone, so two instances never fight
     * over the profile.
     */
    private function OpenInBrowser(array $site, ?string $url): array
    {
        $b = $this->BrowserOf($site);
        if ($b === null)
        {
            $name = Browsers::KNOWN[$site['browser'] ?? '']['name'] ?? 'Its browser';
            throw new Problem("$name isn't installed here (or isn't on the PATH), so the site can't open. Install it, or change what the site opens with.", 409);
        }
        $class = $this->ClassOf($site['slug']);
        $argv = Browsers::Argv($b, $b['dir'], $url ?? $site['url'], $class);
        if (Browsers::Running($b, $b['dir']))
        {
            if (Browsers::Activate($class))
                return ['started' => false, 'activated' => true, 'note' => $url !== null ? 'The site is already open; its window came forward.' : null];
            $this->launcher->Run($argv);
            return ['started' => false, 'activated' => false, 'note' => "The site is already open in {$b['name']}; the address opened as another window."];
        }
        if (Browsers::Starting($b['dir']))
            return ['started' => false, 'activated' => false, 'note' => "{$b['name']} is still starting."];
        Browsers::Prepare($b, $b['dir']);
        Browsers::MarkStarting($b['dir']);
        $this->launcher->Run($argv);
        return ['started' => true, 'activated' => false, 'note' => null];
    }

    /**
     * The desktop takes a window's icon from the entry whose StartupWMClass is the window's class, so a site needs
     * its entry even out of the menu (hidden). Sites added before xe-web wrote hidden ones (0.1.3) have none while
     * they're out of the menu, and their windows showed the generic icon: opening a site writes the entry it lacks
     * first, since the entry has to be there before the window appears. A saved site keeps its entry in step (Save).
     */
    private function EnsureEntry(array $site): void
    {
        $class = $this->ClassOf($site['slug']);
        if ($this->entries->Exists($class))
            return;
        $argv = $this->MenuArgv($site);
        if ($argv === null)
            return;
        $dir = $this->ProfileDir($site['slug']);
        $this->entries->Write($site, $class, $argv, is_file("$dir/icon.png") ? "$dir/icon.png" : null, (bool)$site['menu']);
    }

    /** Opens the manager (the app without a profile) from a site's window. */
    public function Manage(): array
    {
        if ($this->launcher->Activate(null))
            return ['started' => false];
        $this->launcher->Start(null);
        return ['started' => true];
    }

    // endregion
}
