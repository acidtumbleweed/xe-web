<?php

namespace App;

/**
 * What a site says about itself, for its entry: the page's name (application-name, its web app manifest, og:site_name,
 * the title), description, theme colour and icons (the page's <link rel="icon"> and apple-touch-icons, the manifest's,
 * /favicon.ico), each icon downloaded, decoded and squared, kept under a lookup id in the lookups folder so the person
 * can pick one before the site is added. A site that can't be reached still gets an entry from its address alone.
 */
final class SiteInfo
{
    public const MAX_ICONS = 6;
    public const MAX_CANDIDATES = 10;
    public const PAGE_BYTES = 1_000_000;
    public const ICON_BYTES = 1_000_000;
    public const KEEP_SECONDS = 86400;

    public function __construct(private string $lookups)
    {
    }

    /** Something typed as a site: "github.com", "https://mail.google.com/mail" → an http(s) address, or null when it can't be one. */
    public static function Normalize(string $input): ?string
    {
        $s = trim($input);
        if ($s === '' || preg_match('/\s/', $s))
            return null;
        if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $s))
            $s = 'https://' . $s;
        if (!Http::IsWeb($s))
            return null;
        $p = parse_url($s);
        $host = strtolower($p['host']);
        if (!preg_match('/^[a-z0-9.-]+$/', $host) && !preg_match('/^\[[0-9a-f:.]+\]$/i', $host) && !preg_match('/^[\p{L}\p{N}.-]+$/u', $host))
            return null;
        return ($p['scheme'] === 'http' ? 'http' : 'https') . '://' . $host . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? '') . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    /** Lookup ids are 16 hex characters. */
    public static function ValidId(string $id): bool
    {
        return (bool)preg_match('/^[a-f0-9]{16}$/', $id);
    }

    public function Folder(string $id): string
    {
        return "{$this->lookups}/$id";
    }

    /**
     * Looks the site up and stores the result: ['id', 'url' (where it ended up), 'host', 'name', 'description',
     * 'color', 'icons' => [['n', 'size', 'source']], 'fetched' => whether the page loaded]. With $tryHttp (the
     * person typed no scheme) an https address that fails is tried as http.
     */
    public function Lookup(string $url, bool $tryHttp = false): array
    {
        $this->Sweep();
        $page = Http::Get($url, self::PAGE_BYTES);
        if ($page === null && $tryHttp && str_starts_with($url, 'https://'))
        {
            $alt = 'http://' . substr($url, 8);
            $page = Http::Get($alt, self::PAGE_BYTES);
            if ($page !== null)
                $url = $alt;
        }
        $final = $page !== null && Http::IsWeb($page['url']) ? $page['url'] : $url;
        $host = strtolower((string)parse_url($final, PHP_URL_HOST));
        $meta = ['appName' => '', 'ogSite' => '', 'title' => '', 'description' => '', 'color' => '', 'manifest' => null, 'icons' => []];
        if ($page !== null && self::LooksHtml($page))
            $meta = self::Meta($page['body'], $final);
        $man = $meta['manifest'] !== null ? $this->Manifest($meta['manifest']) : ['name' => '', 'description' => '', 'color' => '', 'icons' => []];
        $name = self::Clean($meta['appName'] ?: $man['name'] ?: $meta['ogSite'] ?: self::FromTitle($meta['title']) ?: self::HostLabel($host), 80);
        $description = self::Clean($meta['description'] ?: $man['description'], 200);
        $color = Icons::Hex($meta['color']) ?? Icons::Hex($man['color']) ?? Icons::Color($host);

        $id = bin2hex(random_bytes(8));
        $dir = $this->Folder($id);
        mkdir($dir, 0775, true);
        $icons = $this->Download(array_merge($meta['icons'], $man['icons']), $final, $dir);
        file_put_contents("$dir/letter.png", Icons::Png(Icons::Letter($name, $color)));
        $info = ['id' => $id, 'url' => $final, 'host' => $host, 'name' => $name, 'description' => $description, 'color' => $color, 'icons' => $icons, 'fetched' => $page !== null];
        file_put_contents("$dir/info.json", json_encode($info, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $info;
    }

    /** A stored lookup, or null. */
    public function Stored(string $id): ?array
    {
        if (!self::ValidId($id) || !is_file($this->Folder($id) . '/info.json'))
            return null;
        $info = json_decode((string)file_get_contents($this->Folder($id) . '/info.json'), true);
        return is_array($info) ? $info : null;
    }

    /** The file of a lookup's icon: $n = a number from 'icons', or 'letter'. */
    public function IconFile(string $id, string $n): ?string
    {
        if (!self::ValidId($id) || !preg_match('/^(letter|[1-9][0-9]?)$/', $n))
            return null;
        $f = $this->Folder($id) . "/$n.png";
        return is_file($f) ? $f : null;
    }

    /** Lookups older than a day go (they're only there for the person to pick an icon). */
    private function Sweep(): void
    {
        foreach (glob("{$this->lookups}/*", GLOB_ONLYDIR) ?: [] as $dir)
            if (self::ValidId(basename($dir)) && filemtime($dir) < time() - self::KEEP_SECONDS)
                Storage::DeleteTree($dir);
    }

    private static function LooksHtml(array $page): bool
    {
        if ($page['type'] !== '' && !str_contains($page['type'], 'html') && !str_contains($page['type'], 'xml'))
            return false;
        return (bool)preg_match('/<(!doctype|html|head|title|meta|link|body)\b/i', substr($page['body'], 0, 20000));
    }

    /** The page's names, description, colour, manifest address and icon candidates. */
    private static function Meta(string $html, string $base): array
    {
        $m = ['appName' => '', 'ogSite' => '', 'title' => '', 'description' => '', 'color' => '', 'manifest' => null, 'icons' => []];
        $doc = new \DOMDocument();
        $before = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($before);
        $x = new \DOMXPath($doc);
        foreach ($x->query('//base[@href]') ?: [] as $el)
        {
            $b = Http::Resolve($el->getAttribute('href'), $base);
            if ($b !== null)
            {
                $base = $b;
                break;
            }
        }
        foreach ($x->query('//meta') ?: [] as $el)
        {
            $name = strtolower(trim($el->getAttribute('name') ?: $el->getAttribute('property')));
            $content = trim($el->getAttribute('content'));
            if ($content === '')
                continue;
            switch ($name)
            {
                case 'application-name':
                    $m['appName'] = $m['appName'] ?: $content;
                    break;
                case 'og:site_name':
                    $m['ogSite'] = $m['ogSite'] ?: $content;
                    break;
                case 'description':
                    $m['description'] = $content;
                    break;
                case 'og:description':
                    $m['description'] = $m['description'] ?: $content;
                    break;
                case 'theme-color':
                    $m['color'] = $m['color'] ?: (Icons::Hex($content) ?? '');
                    break;
            }
        }
        $t = ($x->query('//title') ?: null)?->item(0);
        $m['title'] = $t ? trim((string)preg_replace('/\s+/u', ' ', $t->textContent)) : '';
        foreach ($x->query('//link[@rel]') ?: [] as $el)
        {
            $rels = preg_split('/\s+/', strtolower(trim($el->getAttribute('rel')))) ?: [];
            $href = Http::Resolve($el->getAttribute('href'), $base);
            if ($href === null)
                continue;
            if (in_array('manifest', $rels, true))
            {
                $m['manifest'] ??= $href;
                continue;
            }
            $touch = in_array('apple-touch-icon', $rels, true) || in_array('apple-touch-icon-precomposed', $rels, true);
            if (!$touch && !in_array('icon', $rels, true))
                continue;
            if (str_contains(strtolower($el->getAttribute('type')), 'svg') || preg_match('/\.svg(\?|#|$)/i', $href))
                continue;
            $m['icons'][] = ['url' => $href, 'size' => self::Size($el->getAttribute('sizes')) ?: ($touch ? 180 : 0), 'rank' => 0];
        }
        return $m;
    }

    /** The web app manifest's name, description, colour and icons. */
    private function Manifest(string $url): array
    {
        $out = ['name' => '', 'description' => '', 'color' => '', 'icons' => []];
        $got = Http::Get($url, 300_000, 10);
        if ($got === null)
            return $out;
        $json = json_decode($got['body'], true);
        if (!is_array($json))
            return $out;
        $name = self::Clean((string)($json['name'] ?? ''), 80);
        $short = self::Clean((string)($json['short_name'] ?? ''), 80);
        $out['name'] = ($name !== '' && mb_strlen($name) <= 24) ? $name : ($short ?: $name);
        $out['description'] = (string)($json['description'] ?? '');
        $out['color'] = (string)($json['theme_color'] ?? '');
        foreach (is_array($json['icons'] ?? null) ? $json['icons'] : [] as $icon)
        {
            if (!is_array($icon) || !is_string($icon['src'] ?? null))
                continue;
            $purpose = strtolower((string)($icon['purpose'] ?? 'any'));
            if (str_contains($purpose, 'monochrome') || str_contains(strtolower((string)($icon['type'] ?? '')), 'svg'))
                continue;
            $src = Http::Resolve($icon['src'], $got['url']);
            if ($src === null || preg_match('/\.svg(\?|#|$)/i', $src))
                continue;
            // A maskable icon is drawn to be cropped (padding all round): the plain ones first.
            $out['icons'][] = ['url' => $src, 'size' => self::Size((string)($icon['sizes'] ?? '')), 'rank' => str_contains($purpose, 'any') ? 0 : 1];
        }
        return $out;
    }

    /** Downloads the candidates from the biggest down (plus /favicon.ico last), keeps the ones that decode, as squared PNGs <n>.png. */
    private function Download(array $candidates, string $pageUrl, string $dir): array
    {
        $p = parse_url($pageUrl);
        $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
        usort($candidates, fn($a, $b) => [$a['rank'], -$a['size']] <=> [$b['rank'], -$b['size']]);
        $candidates[] = ['url' => "$origin/favicon.ico", 'size' => 0, 'rank' => 2];
        $seen = [];
        $icons = [];
        $sizes = [];
        $tried = 0;
        foreach ($candidates as $c)
        {
            if (isset($seen[$c['url']]) || count($icons) >= self::MAX_ICONS || $tried >= self::MAX_CANDIDATES)
                continue;
            $seen[$c['url']] = true;
            $tried++;
            $got = Http::Get($c['url'], self::ICON_BYTES, 10);
            if ($got === null || str_contains($got['type'], 'html'))
                continue;
            $im = Icons::Decode($got['body']);
            if ($im === null)
                continue;
            $real = max(imagesx($im), imagesy($im));
            if ($real < 8 || isset($sizes[$real]))
                continue;
            $sizes[$real] = true;
            $n = count($icons) + 1;
            file_put_contents("$dir/$n.png", Icons::Png(Icons::Square($im)));
            $icons[] = ['n' => $n, 'size' => $real, 'source' => $c['url']];
        }
        usort($icons, fn($a, $b) => $b['size'] <=> $a['size']);
        return $icons;
    }

    /** The biggest size in a sizes attribute ("16x16 32x32" → 32; "any" → 0). */
    private static function Size(string $sizes): int
    {
        $best = 0;
        foreach (preg_split('/\s+/', strtolower(trim($sizes))) ?: [] as $s)
            if (preg_match('/^(\d+)x(\d+)$/', $s, $m))
                $best = max($best, (int)$m[1]);
        return $best;
    }

    /** The site's part of a title: "GitHub · Build software" → GitHub; "Internet Archive: Digital Library" → Internet Archive; "Inbox - Mail" → Mail (the last part when the first is long). */
    public static function FromTitle(string $title): string
    {
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s+(?:-|–|—|\||·|•|:|»|«|›|‹)\s+|:\s+/u', $title) ?: []), fn($p) => $p !== ''));
        if (!$parts)
            return '';
        $first = $parts[0];
        return (mb_strlen($first) > 40 && count($parts) > 1) ? end($parts) : $first;
    }

    /** "mail.google.com" → Google, "bbc.co.uk" → Bbc, "localhost" → Localhost. */
    public static function HostLabel(string $host): string
    {
        $parts = explode('.', $host);
        $n = count($parts);
        $label = $parts[0];
        if ($n >= 3 && strlen($parts[$n - 1]) === 2 && strlen($parts[$n - 2]) <= 3)
            $label = $parts[$n - 3];
        elseif ($n >= 2)
            $label = $parts[$n - 2];
        return mb_convert_case($label, MB_CASE_TITLE) ?: $host;
    }

    /** One line, no control characters, at most $max characters. */
    public static function Clean(string $s, int $max): string
    {
        $s = trim((string)preg_replace('/[\s\x00-\x1f\x7f]+/u', ' ', $s));
        if ($s === '')
            return '';
        return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1)) . '…' : $s;
    }
}
