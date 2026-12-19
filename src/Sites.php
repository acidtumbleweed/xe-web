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
 * the site's web storage, icon.png its window icon, site.json a copy of its record), {cache}/lookups/<id>/ (icons
 * found by a lookup, until one is picked).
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
        $info['existing'] = null;
        foreach ($this->registry->All() as $site)
            if ($site['host'] === $info['host'])
                $info['existing'] = ['slug' => $site['slug'], 'name' => $site['name']];
        return $info;
    }

    /**
     * Adds a site from a lookup: ['lookup' => id, 'icon' => n | 'letter', 'name' => …, 'url' => …, 'menu' => bool].
     * A kept folder from a site taken out before (the same slug) is used again: its sign-ins come back.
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
        $slug = Registry::Slug($lookup['host'], array_keys($this->registry->All()));
        $dir = $this->ProfileDir($slug);
        $reused = is_dir("$dir/webview");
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
            'added' => gmdate('c'),
        ];
        $this->Save($site);
        $view = $this->View($site);
        $view['reused'] = $reused;
        return $view;
    }

    /** Writes the record (registry + the folder's copy) and the menu entry, or takes the entry away. */
    private function Save(array $site): void
    {
        $this->registry->Put($site);
        $dir = $this->ProfileDir($site['slug']);
        if (!is_dir($dir))
            mkdir($dir, 0775, true);
        file_put_contents("$dir/site.json", json_encode($site, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $class = $this->ClassOf($site['slug']);
        $exec = $this->launcher->Command();
        if ($site['menu'] && $exec !== null)
            $this->entries->Write($site, $class, $exec, is_file("$dir/icon.png") ? "$dir/icon.png" : null);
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
            'desktop' => Desktop::IsDesktop(),
        ];
    }

    public function Get(string $slug): array
    {
        $site = Registry::ValidSlug($slug) ? $this->registry->Find($slug) : null;
        if ($site === null)
            throw new Problem('There\'s no site called that.', 404);
        return $site;
    }

    /** A site's record for the page: + storage, class, running, iconUrl, menuEntry. */
    public function View(array $site): array
    {
        $dir = $this->ProfileDir($site['slug']);
        $storage = Storage::Of($dir);
        $storage['human'] = ['cache' => Storage::Human($storage['cache']), 'data' => Storage::Human($storage['data']), 'total' => Storage::Human($storage['total'])];
        $icon = "$dir/icon.png";
        return $site + [
            'class' => $this->ClassOf($site['slug']),
            'storage' => $storage,
            'running' => $this->launcher->Running($site['slug']),
            'icon' => is_file($icon) ? '/icon?slug=' . rawurlencode($site['slug']) . '&v=' . filemtime($icon) : null,
            'menuEntry' => $this->entries->Exists($this->ClassOf($site['slug'])),
        ];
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
            $saved = is_array($saved) ? $saved : [];
            $storage = Storage::Of($dir);
            $storage['human'] = ['cache' => Storage::Human($storage['cache']), 'data' => Storage::Human($storage['data']), 'total' => Storage::Human($storage['total'])];
            $out[] = [
                'slug' => $slug,
                'name' => SiteInfo::Clean((string)($saved['name'] ?? ''), 80) ?: $slug,
                'url' => is_string($saved['url'] ?? null) && Http::IsWeb($saved['url']) ? $saved['url'] : null,
                'host' => (string)($saved['host'] ?? ''),
                'storage' => $storage,
                'icon' => is_file("$dir/icon.png") ? '/icon?leftover=' . rawurlencode($slug) . '&v=' . filemtime("$dir/icon.png") : null,
                'running' => $this->launcher->Running($slug),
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

    /** Rename, change the start address or the menu entry: ['name' => …, 'url' => …, 'menu' => bool], each optional. */
    public function Update(string $slug, array $in): array
    {
        $site = $this->Get($slug);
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
            if ($site['menu'] && $this->launcher->Command() === null)
                throw new Problem('A menu entry needs the installed app (xe-web isn\'t installed, or this is a development run).', 409);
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
        $this->NotRunning($slug);
        Storage::ClearCache($this->ProfileDir($slug));
        return $this->View($site);
    }

    /** Takes a site out: its entry and menu entry go; its folder (sign-ins, settings, cache) goes too unless $keepData. Not while it's open. */
    public function Remove(string $slug, bool $keepData): void
    {
        $this->Get($slug);
        $this->NotRunning($slug);
        $this->registry->Drop($slug);
        $this->entries->Delete($this->ClassOf($slug));
        if (!$keepData)
            Storage::DeleteTree($this->ProfileDir($slug));
    }

    /** Deletes a leftover folder for good. */
    public function RemoveLeftover(string $slug): void
    {
        $this->Leftover($slug);
        $this->NotRunning($slug);
        Storage::DeleteTree($this->ProfileDir($slug));
    }

    /** Brings a leftover back as an installed site, from the record its folder kept. */
    public function Restore(string $slug): array
    {
        $l = $this->Leftover($slug);
        if ($l['url'] === null)
            throw new Problem('That folder doesn\'t remember its site. Add the site again instead: a site at the same address gets this folder back.', 409);
        $saved = json_decode((string)file_get_contents($this->ProfileDir($slug) . '/site.json'), true);
        $site = [
            'slug' => $slug,
            'url' => $l['url'],
            'host' => $l['host'] !== '' ? $l['host'] : strtolower((string)parse_url($l['url'], PHP_URL_HOST)),
            'name' => $l['name'],
            'description' => SiteInfo::Clean((string)($saved['description'] ?? ''), 200),
            'color' => Icons::Hex((string)($saved['color'] ?? '')) ?? Icons::Color($l['host']),
            'menu' => !empty($saved['menu']) && $this->launcher->Command() !== null,
            'added' => gmdate('c'),
        ];
        $this->Save($site);
        return $this->View($site);
    }

    private function Leftover(string $slug): array
    {
        if (!Registry::ValidSlug($slug) || $this->registry->Find($slug) !== null || !is_dir($this->ProfileDir($slug)))
            throw new Problem('There\'s no leftover folder called that.', 404);
        foreach ($this->Leftovers() as $l)
            if ($l['slug'] === $slug)
                return $l;
        throw new Problem('There\'s no leftover folder called that.', 404);
    }

    private function NotRunning(string $slug): void
    {
        if ($this->launcher->Running($slug))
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
        if ($this->launcher->Activate($slug))
            return ['started' => false, 'activated' => true, 'note' => $url !== null ? 'The site is already open; its window came forward.' : null];
        $this->launcher->Start($slug, $url !== null ? '/?url=' . rawurlencode($url) : null);
        return ['started' => true, 'activated' => false, 'note' => null];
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
