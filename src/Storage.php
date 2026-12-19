<?php

namespace App;

/**
 * What a site keeps on disk: its profile folder ({data}/profiles/<slug>), where phpxe-desktop puts the site's web
 * storage in webview/, and, for a site that opens in a browser's app window, the profile that browser keeps for it
 * (inside the same folder, or a snap's area). CACHE and BROWSER_CACHE name the folders a browser can make again
 * (pages, images, scripts); the rest is the site's own data (cookies and sign-ins, local storage, databases, service
 * workers), which clearing would lose. Sizes are read only; clearing and deleting touch nothing outside the folders
 * they're given.
 */
final class Storage
{
    /** WebKit's cache folders inside webview/ (the same list as phpxe-desktop's cache parts). */
    public const CACHE = ['WebKitCache', 'CacheStorage', 'offline-web-application-cache', 'GPUCache', 'ShaderCache'];
    /** A browser's cache folders inside the profile it keeps for a site (Browsers::DataDir), by family. */
    public const BROWSER_CACHE = [
        'chromium' => ['GrShaderCache', 'ShaderCache', 'GraphiteDawnCache', 'component_crx_cache', 'Default/Cache', 'Default/Code Cache', 'Default/GPUCache', 'Default/DawnGraphiteCache', 'Default/DawnWebGPUCache', 'Default/Media Cache', 'Default/blob_storage', 'Default/Service Worker/CacheStorage', 'Default/Service Worker/ScriptCache'],
        'firefox' => ['cache2', 'startupCache', 'shader-cache', 'thumbnails', 'safebrowsing', 'OfflineCache'],
    ];
    public const MAX_FILES = 200_000;

    /**
     * @param ?array{dir: string, family: string} $browser the profile a browser keeps for the site, when it opens in one
     * @return array{cache: int, data: int, total: int} bytes
     */
    public static function Of(string $profileDir, ?array $browser = null): array
    {
        $web = "$profileDir/webview";
        $cache = 0;
        foreach (self::CACHE as $name)
            $cache += self::Folder("$web/$name");
        $total = self::Folder($profileDir);
        if ($browser !== null)
        {
            foreach (self::BROWSER_CACHE[$browser['family']] ?? [] as $name)
                $cache += self::Folder("{$browser['dir']}/$name");
            if (!self::Inside($browser['dir'], $profileDir))
                $total += self::Folder($browser['dir']);
        }
        return ['cache' => $cache, 'data' => max(0, $total - $cache), 'total' => $total];
    }

    /** Clears the cache folders (what the site can download again); sign-ins and settings stay. */
    public static function ClearCache(string $profileDir, ?array $browser = null): void
    {
        foreach (self::CACHE as $name)
            self::DeleteTree("$profileDir/webview/$name");
        if ($browser !== null)
            foreach (self::BROWSER_CACHE[$browser['family']] ?? [] as $name)
                self::DeleteTree("{$browser['dir']}/$name");
    }

    /** Is $dir $parent or inside it? */
    public static function Inside(string $dir, string $parent): bool
    {
        return str_starts_with(rtrim($dir, '/') . '/', rtrim($parent, '/') . '/');
    }

    /** A folder's size in bytes (links aren't followed; 0 when it isn't there), up to MAX_FILES files. */
    public static function Folder(string $dir): int
    {
        if (!is_dir($dir) || is_link($dir))
            return 0;
        $sum = 0;
        $n = 0;
        try
        {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($it as $f)
            {
                if (!$f->isLink() && $f->isFile())
                    $sum += $f->getSize();
                if (++$n >= self::MAX_FILES)
                    break;
            }
        }
        catch (\UnexpectedValueException)
        {
        }
        return $sum;
    }

    /** Deletes a folder and everything in it (links are unlinked, never followed). Nothing when it isn't there. */
    public static function DeleteTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir))
        {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir))
            return;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f)
        {
            if ($f->isDir() && !$f->isLink())
                @rmdir($f->getPathname());
            else
                @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /** "12.3 MB", "640 KB", "0 B". */
    public static function Human(int $bytes): string
    {
        if ($bytes >= 1_000_000_000)
            return round($bytes / 1_000_000_000, 2) . ' GB';
        if ($bytes >= 1_000_000)
            return round($bytes / 1_000_000, 1) . ' MB';
        if ($bytes >= 1000)
            return round($bytes / 1000) . ' KB';
        return $bytes . ' B';
    }
}
