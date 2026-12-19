<?php

namespace App;

/**
 * The installed sites: sites.json in xe-web's data folder, one record per site under its slug (the profile name
 * phpxe-desktop runs it as, and the end of its WM class and menu entry). Written whole, by a temp file and rename.
 */
final class Registry
{
    public function __construct(private string $file)
    {
    }

    /** @return array<string, array> slug => site, in the order they were added */
    public function All(): array
    {
        $json = is_file($this->file) ? json_decode((string)file_get_contents($this->file), true) : null;
        $sites = is_array($json['sites'] ?? null) ? $json['sites'] : [];
        $out = [];
        foreach ($sites as $slug => $site)
            if (is_string($slug) && self::ValidSlug($slug) && is_array($site))
                $out[$slug] = ['slug' => $slug] + $site;
        return $out;
    }

    public function Find(string $slug): ?array
    {
        return $this->All()[$slug] ?? null;
    }

    public function Put(array $site): void
    {
        $all = $this->All();
        $all[$site['slug']] = $site;
        $this->Save($all);
    }

    public function Drop(string $slug): void
    {
        $all = $this->All();
        unset($all[$slug]);
        $this->Save($all);
    }

    private function Save(array $sites): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir))
            mkdir($dir, 0775, true);
        $tmp = $this->file . '.tmp';
        file_put_contents($tmp, json_encode(['version' => 1, 'sites' => (object)$sites], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        rename($tmp, $this->file);
    }

    /** phpxe-desktop's rule for a profile name: letters, digits, - and _, up to 64, starting with a letter or digit. */
    public static function ValidSlug(string $slug): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $slug);
    }

    /**
     * A slug for a site at $host that isn't among $taken: the host with its dots as dashes ("mail.google.com" →
     * mail-google-com; a leading www. dropped), then -2, -3… when that one is taken.
     */
    public static function Slug(string $host, array $taken): string
    {
        $base = strtolower(trim($host));
        $base = preg_replace('/^www\./', '', $base);
        $base = trim((string)preg_replace('/[^a-z0-9]+/', '-', $base), '-');
        $base = substr($base, 0, 56);
        $base = rtrim($base, '-');
        if ($base === '' || !preg_match('/^[a-z0-9]/', $base))
            $base = 'site' . ($base === '' ? '' : '-' . $base);
        $slug = $base;
        for ($n = 2; in_array($slug, $taken, true); $n++)
            $slug = "$base-$n";
        return $slug;
    }
}
