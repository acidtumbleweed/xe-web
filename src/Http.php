<?php

namespace App;

/**
 * Fetching pages and icons when a site is added: http(s) only, redirects followed, a size cap, short timeouts. The
 * request looks like a browser's (some sites answer unknown clients with an empty page), says nothing about the
 * person, and goes through curl (in every PHP xe-web runs on). Tests set $transport = fn(string $url, int $max):
 * ?array{url, type, body} to answer without a network.
 */
final class Http
{
    public static ?\Closure $transport = null;
    public const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15 xe-web';

    /** An http(s) address up to 2000 characters, with a host. */
    public static function IsWeb(string $url): bool
    {
        if (strlen($url) > 2000 || preg_match('/[\s\x00-\x1f]/', $url))
            return false;
        $p = parse_url($url);
        return is_array($p) && in_array(strtolower((string)($p['scheme'] ?? '')), ['http', 'https'], true) && ($p['host'] ?? '') !== '';
    }

    /**
     * GETs $url: ['url' => where it ended up, 'type' => the content type, 'body' => up to $max bytes], or null when it
     * can't be reached, isn't a 200 or is bigger than $max.
     */
    public static function Get(string $url, int $max = 2_000_000, int $timeout = 15): ?array
    {
        if (!self::IsWeb($url))
            return null;
        if (self::$transport)
            return (self::$transport)($url, $max);
        if (!function_exists('curl_init'))
            return null;
        $c = curl_init($url);
        $body = '';
        $tooBig = false;
        curl_setopt_array($c, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 8,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/*;q=0.8,*/*;q=0.5', 'Accept-Language: en'],
            CURLOPT_WRITEFUNCTION => function ($c, string $chunk) use (&$body, &$tooBig, $max): int {
                $body .= $chunk;
                if (strlen($body) > $max)
                {
                    $tooBig = true;
                    return -1;
                }
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $final = (string)curl_getinfo($c, CURLINFO_EFFECTIVE_URL);
        $type = (string)curl_getinfo($c, CURLINFO_CONTENT_TYPE);
        curl_close($c);
        if ($ok === false || $tooBig || $status !== 200)
            return null;
        return ['url' => $final !== '' ? $final : $url, 'type' => strtolower(trim(explode(';', $type)[0])), 'body' => $body];
    }

    /** $href as the page at $base would open it (relative paths, "//host", "?query"), or null when it isn't a web address. */
    public static function Resolve(string $href, string $base): ?string
    {
        $href = trim($href);
        if ($href === '' || str_starts_with($href, 'data:') || str_starts_with($href, 'javascript:'))
            return null;
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $href))
            return self::IsWeb($href) ? $href : null;
        $b = parse_url($base);
        if (!is_array($b) || ($b['host'] ?? '') === '')
            return null;
        $origin = ($b['scheme'] ?? 'https') . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($href, '//'))
            return self::IsWeb(($b['scheme'] ?? 'https') . ':' . $href) ? ($b['scheme'] ?? 'https') . ':' . $href : null;
        if (str_starts_with($href, '/'))
            return $origin . self::Normalise($href);
        $dir = $b['path'] ?? '/';
        $dir = substr($dir, 0, (int)strrpos($dir, '/') + 1) ?: '/';
        if (str_starts_with($href, '?'))
            return $origin . ($b['path'] ?? '/') . $href;
        if (str_starts_with($href, '#'))
            return null;
        return $origin . self::Normalise($dir . $href);
    }

    /** Folds "." and ".." segments of a path. */
    private static function Normalise(string $path): string
    {
        [$path, $rest] = array_pad(explode('?', $path, 2), 2, null);
        $out = [];
        foreach (explode('/', $path) as $seg)
        {
            if ($seg === '.' || $seg === '')
                continue;
            if ($seg === '..')
                array_pop($out);
            else
                $out[] = $seg;
        }
        $p = '/' . implode('/', $out) . (str_ends_with($path, '/') && $out ? '/' : '');
        return $p . ($rest === null ? '' : '?' . $rest);
    }
}
