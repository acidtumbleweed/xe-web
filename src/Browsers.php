<?php

namespace App;

/**
 * The browsers installed on this computer that can show a site in an app window of their own (no tabs, no toolbar):
 * how a site that plays protected media (Spotify, Netflix…) opens, since those streams only play through Widevine,
 * which Chrome, Brave, Edge, Vivaldi and Opera ship, Chromium may have as a component, Firefox fetches itself, and
 * WebKitGTK (xe-web's own windows) has no desktop build of. The browser keeps the site's profile in a folder of its
 * own inside the site's profile folder (a snap's in the snap's writable area, the only place it may write), so the
 * site's storage is still counted, cleared and deleted per site. Found on the PATH, as a Flatpak (run with access to
 * that folder) or as a snap. Tests point PATH and $snapRoot at fakes.
 */
final class Browsers
{
    /** In order of preference for protected media: id → name, family (how it's started), commands on the PATH, Flatpak id, snap name, DRM. */
    public const KNOWN = [
        'google-chrome' => ['name' => 'Google Chrome', 'family' => 'chromium', 'commands' => ['google-chrome', 'google-chrome-stable'], 'flatpak' => 'com.google.Chrome', 'snap' => null, 'drm' => 'yes'],
        'brave' => ['name' => 'Brave', 'family' => 'chromium', 'commands' => ['brave-browser', 'brave'], 'flatpak' => 'com.brave.Browser', 'snap' => 'brave', 'drm' => 'yes'],
        'microsoft-edge' => ['name' => 'Microsoft Edge', 'family' => 'chromium', 'commands' => ['microsoft-edge', 'microsoft-edge-stable'], 'flatpak' => 'com.microsoft.Edge', 'snap' => null, 'drm' => 'yes'],
        'vivaldi' => ['name' => 'Vivaldi', 'family' => 'chromium', 'commands' => ['vivaldi', 'vivaldi-stable'], 'flatpak' => 'com.vivaldi.Vivaldi', 'snap' => null, 'drm' => 'yes'],
        'opera' => ['name' => 'Opera', 'family' => 'chromium', 'commands' => ['opera'], 'flatpak' => 'com.opera.Opera', 'snap' => 'opera', 'drm' => 'yes'],
        'chromium' => ['name' => 'Chromium', 'family' => 'chromium', 'commands' => ['chromium', 'chromium-browser'], 'flatpak' => 'org.chromium.Chromium', 'snap' => 'chromium', 'drm' => 'maybe'],
        'firefox' => ['name' => 'Firefox', 'family' => 'firefox', 'commands' => ['firefox', 'firefox-esr'], 'flatpak' => 'org.mozilla.firefox', 'snap' => 'firefox', 'drm' => 'fetches'],
    ];

    /** What each DRM answer means, for the page. */
    public const NOTES = [
        'yes' => 'plays protected media (Widevine built in)',
        'maybe' => 'plays protected media only if its Widevine component is installed',
        'fetches' => 'fetches Widevine itself the first time a site needs it',
    ];

    /** Sites known to play protected media: a host (or a suffix of one) → the service's name. */
    public const PROTECTED = [
        'spotify.com' => 'Spotify', 'netflix.com' => 'Netflix', 'disneyplus.com' => 'Disney+', 'primevideo.com' => 'Prime Video',
        'hulu.com' => 'Hulu', 'max.com' => 'Max', 'hbomax.com' => 'HBO Max', 'paramountplus.com' => 'Paramount+', 'peacocktv.com' => 'Peacock',
        'tv.apple.com' => 'Apple TV', 'music.apple.com' => 'Apple Music', 'crunchyroll.com' => 'Crunchyroll', 'deezer.com' => 'Deezer',
        'tidal.com' => 'Tidal', 'music.amazon.com' => 'Amazon Music', 'audible.com' => 'Audible', 'pandora.com' => 'Pandora', 'qobuz.com' => 'Qobuz',
        'dazn.com' => 'DAZN', 'sling.com' => 'Sling TV', 'fubo.tv' => 'Fubo', 'discoveryplus.com' => 'Discovery+', 'starz.com' => 'Starz',
        'mubi.com' => 'MUBI', 'nowtv.com' => 'NOW', 'skyshowtime.com' => 'SkyShowtime', 'viaplay.com' => 'Viaplay', 'joyn.de' => 'Joyn',
        'canalplus.com' => 'Canal+', 'hotstar.com' => 'Hotstar', 'sonyliv.com' => 'SonyLIV', 'zee5.com' => 'ZEE5', 'stan.com.au' => 'Stan',
        'binge.com.au' => 'Binge', 'crave.ca' => 'Crave', 'rakuten.tv' => 'Rakuten TV', 'itvx.com' => 'ITVX', 'channel4.com' => 'Channel 4',
    ];

    /** Where snaps are mounted (their commands resolve under it); tests point it elsewhere. */
    public static string $snapRoot = '/snap/';
    /** How long a browser just started gets to make its lock before another start on the profile is allowed (a snap's first start takes a while). */
    public const START_SECONDS = 15;
    private static ?array $found = null;

    /** The service a host is known to belong to, when it plays protected media; null otherwise. */
    public static function Protected(string $host): ?string
    {
        $host = strtolower(trim($host, " \t."));
        foreach (self::PROTECTED as $suffix => $name)
            if ($host === $suffix || str_ends_with($host, ".$suffix"))
                return $name;
        return null;
    }

    /** Forgets what was found (tests, after changing the PATH). */
    public static function Forget(): void
    {
        self::$found = null;
    }

    /** The browsers installed here, in order of preference: [id, name, family, kind (path | flatpak | snap), program, snap, drm, note]. */
    public static function Detected(): array
    {
        if (self::$found !== null)
            return self::$found;
        $out = [];
        foreach (self::KNOWN as $id => $k)
        {
            $b = self::Locate($id, $k);
            if ($b !== null)
                $out[] = $b;
        }
        return self::$found = $out;
    }

    public static function Find(string $id): ?array
    {
        foreach (self::Detected() as $b)
            if ($b['id'] === $id)
                return $b;
        return null;
    }

    /** The browsers for the page (no paths). */
    public static function Listed(): array
    {
        return array_map(fn(array $b) => ['id' => $b['id'], 'name' => $b['name'], 'family' => $b['family'], 'kind' => $b['kind'], 'drm' => $b['drm'], 'note' => $b['note']], self::Detected());
    }

    private static function Locate(string $id, array $k): ?array
    {
        $base = ['id' => $id, 'name' => $k['name'], 'family' => $k['family'], 'drm' => $k['drm'], 'note' => self::NOTES[$k['drm']], 'snap' => null];
        foreach ($k['commands'] as $cmd)
        {
            $path = self::OnPath($cmd);
            if ($path === null)
                continue;
            $real = realpath($path) ?: $path;
            if (str_starts_with($real, self::$snapRoot) || str_starts_with($path, rtrim(self::$snapRoot, '/') . '/bin/') || self::SnapLauncher($path))
                return ['kind' => 'snap', 'program' => $path, 'snap' => $k['snap'] ?? basename($path)] + $base;
            return ['kind' => 'path', 'program' => $path] + $base;
        }
        if ($k['flatpak'] !== null && self::OnPath('flatpak') !== null)
        {
            $share = getenv('XDG_DATA_HOME') ?: rtrim((string)getenv('HOME'), '/') . '/.local/share';
            foreach (["/var/lib/flatpak/exports/bin/{$k['flatpak']}", "$share/flatpak/exports/bin/{$k['flatpak']}"] as $f)
                if (is_file($f))
                    return ['kind' => 'flatpak', 'program' => $k['flatpak']] + $base;
        }
        return null;
    }

    /**
     * Is the command a script that runs a snap? Ubuntu's firefox package is one: /usr/bin/firefox is a shell script
     * that runs /snap/bin/firefox. The browser is then the snap, with a snap's view of the home folder (no hidden
     * folders like ~/.local), so its profile has to be in the snap's own area.
     */
    public static function SnapLauncher(string $path): bool
    {
        $size = @filesize($path);
        if ($size === false || $size > 65536)
            return false;
        $text = (string)@file_get_contents($path, false, null, 0, 65536);
        $bin = preg_quote(rtrim(self::$snapRoot, '/') . '/bin/', '~');
        return str_starts_with($text, '#!') && preg_match('~(^|[\s"\'=(;])(' . $bin . '|snap\s+run\s)~', $text) === 1;
    }

    /** The first executable called $cmd on the PATH. */
    public static function OnPath(string $cmd): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $dir)
        {
            if ($dir === '')
                continue;
            $f = rtrim($dir, '/') . "/$cmd";
            if (is_file($f) && is_executable($f))
                return $f;
        }
        return null;
    }

    /** Where a browser keeps a site's profile: inside the site's profile folder, or (a snap) in the snap's own writable area. */
    public static function DataDir(array $browser, string $profileDir, string $slug): string
    {
        if (($browser['kind'] ?? '') === 'snap' && !empty($browser['snap']))
            return self::SnapDir($browser['snap'], $slug);
        return "$profileDir/{$browser['id']}";
    }

    /** xe-web's folder for a site inside a snap's writable area (~/snap/<name>/common: a snap can't see hidden folders in the home). */
    public static function SnapDir(string $snap, string $slug): string
    {
        return rtrim((string)getenv('HOME'), '/') . "/snap/$snap/common/xe-web/$slug";
    }

    /**
     * How to open $url in the browser's app window: its own profile in $dir, the window class $class (what the menu
     * entry's StartupWMClass names, so the dock groups it under the site's icon). A Flatpak is run with access to
     * $dir. Firefox has no app mode: an instance of its own on that profile, which Prepare() has made toolbar-less; run
     * again on the same profile (no --no-remote), Firefox hands the address to that instance, which opens it as another
     * window (its remote service is named after the profile, so the person's own Firefox is never involved).
     */
    public static function Argv(array $browser, string $dir, string $url, string $class): array
    {
        $program = $browser['kind'] === 'flatpak' ? ['flatpak', 'run', "--filesystem=$dir", $browser['program']] : [$browser['program']];
        if ($browser['family'] === 'firefox')
            return [...$program, '--class', $class, '--name', $class, '--profile', $dir, '--new-window', $url];
        return [...$program, "--app=$url", "--user-data-dir=$dir", "--class=$class", '--no-first-run', '--no-default-browser-check'];
    }

    /**
     * Makes the profile folder. A Firefox profile gets the settings that make it an app window, written on every
     * start so an older profile picks up changes: the window manager's title bar (Firefox's own title bar is its tab
     * strip, which is hidden here: with it went the window's buttons and the only place to drag it by), no tab strip
     * or toolbar, DRM allowed, no first-run pages.
     */
    public static function Prepare(array $browser, string $dir): void
    {
        if (!is_dir($dir))
            mkdir($dir, 0700, true);
        if ($browser['family'] !== 'firefox')
            return;
        $prefs = [
            '// Written by xe-web on every start of this profile: an app window for one site. Firefox reads it each time it starts.',
            'user_pref("toolkit.legacyUserProfileCustomizations.stylesheets", true);',
            'user_pref("browser.tabs.inTitlebar", 0);',
            'user_pref("browser.tabs.drawInTitlebar", false);',
            'user_pref("browser.shell.checkDefaultBrowser", false);',
            'user_pref("browser.startup.homepage_override.mstone", "ignore");',
            'user_pref("browser.aboutwelcome.enabled", false);',
            'user_pref("datareporting.policy.dataSubmissionPolicyBypassNotification", true);',
            'user_pref("browser.tabs.warnOnClose", false);',
            'user_pref("browser.sessionstore.resume_from_crash", false);',
            'user_pref("media.eme.enabled", true);',
            'user_pref("media.gmp-widevinecdm.enabled", true);',
            'user_pref("media.gmp-widevinecdm.visible", true);',
        ];
        file_put_contents("$dir/user.js", implode("\n", $prefs) . "\n");
        if (!is_dir("$dir/chrome"))
            mkdir("$dir/chrome", 0700, true);
        file_put_contents("$dir/chrome/userChrome.css", "/* xe-web: an app window, without the tab strip and the toolbar. */\n#TabsToolbar, #nav-bar { visibility: collapse !important; }\n");
    }

    /**
     * Is the browser open on that profile? Chromium's SingletonLock and Firefox's lock are links naming the process.
     * A Flatpak's lock names the process as the sandbox numbers it, so there `flatpak ps` says whether the browser runs.
     */
    public static function Running(array $browser, string $dir): bool
    {
        $lock = $browser['family'] === 'firefox' ? "$dir/lock" : "$dir/SingletonLock";
        $target = is_link($lock) ? readlink($lock) : false;
        if (!is_string($target) || !preg_match('/[-+](\d+)$/', $target, $m))
            return false;
        if (($browser['kind'] ?? '') === 'flatpak')
            return self::FlatpakRunning($browser['program']);
        return self::Alive((int)$m[1]);
    }

    /** Is a Flatpak app running (flatpak ps lists it)? */
    private static function FlatpakRunning(string $id): bool
    {
        $flatpak = self::OnPath('flatpak');
        return $flatpak !== null && in_array($id, preg_split('/\s+/', self::Output([$flatpak, 'ps', '--columns=application'])) ?: [], true);
    }

    /** Remembers that the browser was just started on that profile (Starting()). */
    public static function MarkStarting(string $dir): void
    {
        @touch("$dir/.xe-web-starting");
    }

    /** Was the browser started on that profile in the last START_SECONDS, without a lock yet? Started again now, two instances would fight over the profile ("Firefox is already running, but is not responding"). */
    public static function Starting(string $dir): bool
    {
        $t = @filemtime("$dir/.xe-web-starting");
        return $t !== false && $t > time() - self::START_SECONDS;
    }

    private static function Alive(int $pid): bool
    {
        if ($pid <= 0)
            return false;
        if (function_exists('posix_kill'))
            return posix_kill($pid, 0) || posix_get_last_error() === 1; // EPERM: there, just not ours
        return is_dir("/proc/$pid");
    }

    /** Brings the windows of that class forward (X11 tools: xdotool, else wmctrl). False when it can't: no tool, Wayland, no window. */
    public static function Activate(string $class): bool
    {
        if (($xdotool = self::OnPath('xdotool')) !== null)
        {
            $ids = preg_split('/\s+/', trim(self::Output([$xdotool, 'search', '--class', '^' . preg_quote($class, '/') . '$'])), -1, PREG_SPLIT_NO_EMPTY);
            if ($ids)
            {
                self::Output([$xdotool, 'windowactivate', end($ids)]);
                return true;
            }
        }
        if (($wmctrl = self::OnPath('wmctrl')) !== null)
            foreach (explode("\n", self::Output([$wmctrl, '-l', '-x'])) as $line)
                if (preg_match('/^(0x[0-9a-f]+)\s+\S+\s+(\S+)/', $line, $m) && ($m[2] === $class || str_ends_with($m[2], ".$class")))
                {
                    self::Output([$wmctrl, '-i', '-a', $m[1]]);
                    return true;
                }
        return false;
    }

    /** A tool's standard output ('' when it can't run or says nothing). */
    private static function Output(array $argv): string
    {
        $p = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($p))
            return '';
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($p);
        return $out;
    }
}
