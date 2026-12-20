<?php

/*
 * The sites service without a network or a desktop: slugs, a lookup from fixture pages (HTML, manifest, PNG, ICO),
 * adding a site (folder, icon, registry, menu entry), what it keeps on disk, clearing its cache, taking it out
 * keeping or deleting its data, the leftover coming back, the launcher's argv and socket path.
 * Run: php tests/sites.test.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\DesktopEntry;
use App\Http;
use App\Icons;
use App\Launcher;
use App\Problem;
use App\Registry;
use App\SiteInfo;
use App\Sites;
use App\Browsers;
use App\Storage;

$passed = 0;
$failed = 0;
function eq(mixed $got, mixed $want, string $what): void
{
    global $passed, $failed;
    if ($got === $want)
    {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL $what\n  got:  " . json_encode($got, JSON_UNESCAPED_SLASHES) . "\n  want: " . json_encode($want, JSON_UNESCAPED_SLASHES) . "\n";
}
function throws(callable $fn, int $status, string $what): void
{
    try
    {
        $fn();
        eq('no exception', "a Problem $status", $what);
    }
    catch (Problem $e)
    {
        eq($e->status, $status, $what);
    }
}

// A home of its own: the registry, profiles, menu entries and icons all land under it.
$home = sys_get_temp_dir() . '/xe-web-test-' . bin2hex(random_bytes(4));
mkdir($home);
putenv("HOME=$home");
putenv("XDG_DATA_HOME=$home/.local/share");
putenv("XDG_CACHE_HOME=$home/.cache");
putenv("XDG_RUNTIME_DIR=$home/run");
mkdir("$home/run");
putenv('PHPXE_APP_FILE=/apps/xe-web');
putenv('PHPXE_DESKTOP_COMMAND=');
$started = [];
Launcher::$runner = function (array $argv) use (&$started): bool {
    $started[] = $argv;
    return true;
};

// ---- Slugs ----
eq(Registry::Slug('github.com', []), 'github-com', 'a host becomes a slug');
eq(Registry::Slug('www.BBC.co.uk', []), 'bbc-co-uk', 'www. goes, case folds');
eq(Registry::Slug('github.com', ['github-com']), 'github-com-2', 'a taken slug gets -2');
eq(Registry::Slug('github.com', ['github-com', 'github-com-2']), 'github-com-3', 'then -3');
eq(Registry::Slug('-weird_.host-', []), 'weird-host', 'odd characters fold to dashes');
eq(Registry::Slug('', []), 'site', 'nothing at all still gets a slug');
eq(Registry::ValidSlug(Registry::Slug(str_repeat('a', 80) . '.com', [])), true, 'a long host fits the profile rule');
eq(Registry::ValidSlug('ok_name-1'), true, 'a valid slug');
eq(Registry::ValidSlug('../x'), false, 'a path is not a slug');
eq(Registry::ValidSlug(''), false, 'an empty slug');

// ---- Addresses ----
eq(SiteInfo::Normalize('github.com'), 'https://github.com', 'a bare host gets https');
eq(SiteInfo::Normalize('  Mail.Google.com/mail/u/0  '), 'https://mail.google.com/mail/u/0', 'the host folds, the path stays');
eq(SiteInfo::Normalize('http://example.org:8080/a?b=1'), 'http://example.org:8080/a?b=1', 'http with a port and query');
eq(SiteInfo::Normalize('ftp://files.example.org'), null, 'only http(s)');
eq(SiteInfo::Normalize('not a url'), null, 'spaces are refused');
eq(SiteInfo::Normalize(''), null, 'nothing');
eq(Http::IsWeb('javascript:alert(1)'), false, 'javascript: is not web');
eq(Http::Resolve('/favicon.ico', 'https://a.example/x/y'), 'https://a.example/favicon.ico', 'an absolute path');
eq(Http::Resolve('icons/i.png', 'https://a.example/x/y'), 'https://a.example/x/icons/i.png', 'a relative path');
eq(Http::Resolve('../i.png', 'https://a.example/x/y/'), 'https://a.example/x/i.png', 'a parent path');
eq(Http::Resolve('//cdn.example/i.png', 'https://a.example/'), 'https://cdn.example/i.png', 'a scheme-relative address');
eq(Http::Resolve('data:image/png;base64,AAAA', 'https://a.example/'), null, 'data: is not fetched');
eq(SiteInfo::FromTitle('GitHub · Build and ship software on a single, collaborative platform'), 'GitHub', 'the site part of a title');
eq(SiteInfo::FromTitle('Something quite long that is clearly a page heading here - Mail'), 'Mail', 'a long first part gives way to the last');
eq(SiteInfo::FromTitle('Internet Archive: Digital Library of Free & Borrowable Texts'), 'Internet Archive', 'a colon after the name');
eq(SiteInfo::FromTitle('Re:Zero wiki'), 'Re:Zero wiki', 'a colon inside a word is not a separator');
eq(SiteInfo::HostLabel('mail.google.com'), 'Google', 'a host label');
eq(SiteInfo::HostLabel('www.bbc.co.uk'), 'Bbc', 'a two-level suffix');
eq(SiteInfo::HostLabel('localhost'), 'Localhost', 'a bare name');
eq(SiteInfo::Clean("  A\x00 name\n with   lines ", 80), 'A name with lines', 'control characters and runs of spaces go');
eq(mb_strlen(SiteInfo::Clean(str_repeat('x', 100), 20)), 20, 'a clean string is cut with an ellipsis');

// ---- Icons: an ICO taken apart, a PNG squared, a letter drawn ----
function ico32(): string
{
    // A 4×4 32-bit icon: red, fully opaque, except one transparent pixel by alpha.
    $w = 4;
    $h = 4;
    $xor = '';
    for ($y = 0; $y < $h; $y++)
        for ($x = 0; $x < $w; $x++)
            $xor .= pack('C4', 0, 0, 255, ($x === 0 && $y === 0) ? 0 : 255); // bottom-up: (0,0) here is the bottom-left pixel
    $and = str_repeat("\x00\x00\x00\x00", $h);
    $dib = pack('VVVvvVVVVVV', 40, $w, $h * 2, 1, 32, 0, strlen($xor), 0, 0, 0, 0) . $xor . $and;
    return pack('vvv', 0, 1, 1) . pack('CCCCvvVV', $w, $h, 0, 0, 1, 32, strlen($dib), 22) . $dib;
}
$im = Icons::Decode(ico32());
eq($im !== null, true, 'the ICO decodes');
eq([imagesx($im), imagesy($im)], [4, 4], 'its size');
eq((imagecolorat($im, 1, 1) >> 16) & 0xff, 255, 'a red pixel');
eq((imagecolorat($im, 0, 3) >> 24) & 0x7f, 127, 'the alpha-0 pixel (bottom-left in the file) is transparent');
eq((imagecolorat($im, 1, 1) >> 24) & 0x7f, 0, 'the others are opaque');
$png = Icons::Png(Icons::Square($im, 16));
eq(substr($png, 0, 4), "\x89PNG", 'squared to a PNG');
eq(getimagesizefromstring($png)[0], 16, 'at the asked size');
$big = imagecreatetruecolor(180, 120);
eq(imagesx(Icons::Square($big)), 128, 'a 180-wide picture fits the biggest standard size below it');
eq(imagesx(Icons::Square(imagecreatetruecolor(512, 512))), 256, 'at most 256');
eq(imagesx(Icons::Square(imagecreatetruecolor(20, 20))), 16, 'a tiny one is not blown up');
$letter = Icons::Letter('g', '#123456');
eq([imagesx($letter), imagesy($letter)], [256, 256], 'a letter icon is 256 px');
eq((imagecolorat($letter, 128, 128) >> 24) & 0x7f, 0, 'its middle is painted');
eq((imagecolorat($letter, 1, 1) >> 24) & 0x7f, 127, 'its corner is transparent (rounded)');
eq(Icons::Hex(' #ABC '), '#aabbcc', 'a short hex colour');
eq(Icons::Hex('red'), null, 'a colour name is not accepted');
eq((bool)preg_match('/^#[0-9a-f]{6}$/', Icons::Color('example.org')), true, 'a hashed colour');
eq(Icons::Color('example.org'), Icons::Color('EXAMPLE.org'), 'the same host, the same colour');
$icoPng = pack('vvv', 0, 1, 1) . pack('CCCCvvVV', 16, 16, 0, 0, 1, 32, strlen($png), 22) . $png;
eq(imagesx(Icons::Decode($icoPng)), 16, 'a PNG inside an ICO');
eq(Icons::Decode('not an image at all, really'), null, 'rubbish decodes to nothing');

// ---- A lookup from fixtures ----
$pngIcon = function (int $size, int $rgb): string {
    $i = imagecreatetruecolor($size, $size);
    imagefill($i, 0, 0, $rgb);
    return Icons::Png($i);
};
$pages = [
    'https://example.org' => ['url' => 'https://www.example.org/', 'type' => 'text/html; charset=utf-8', 'body' => '<!doctype html><html><head><meta charset="utf-8"><title>Example Home - Example Site</title><meta name="description" content="  An example   site.  "><meta name="theme-color" content="#336699"><link rel="manifest" href="/app.webmanifest"><link rel="icon" type="image/png" sizes="32x32" href="/icons/32.png"><link rel="apple-touch-icon" href="/icons/touch.png"><link rel="icon" href="/logo.svg" type="image/svg+xml"></head><body>hi</body></html>'],
    'https://www.example.org/app.webmanifest' => ['url' => 'https://www.example.org/app.webmanifest', 'type' => 'application/manifest+json', 'body' => json_encode(['name' => 'Example', 'short_name' => 'Ex', 'icons' => [['src' => 'icons/192.png', 'sizes' => '192x192', 'type' => 'image/png'], ['src' => 'icons/mono.png', 'sizes' => '512x512', 'purpose' => 'monochrome']]])],
    'https://www.example.org/icons/32.png' => ['url' => 'https://www.example.org/icons/32.png', 'type' => 'image/png', 'body' => $pngIcon(32, 0x336699)],
    'https://www.example.org/icons/touch.png' => ['url' => 'https://www.example.org/icons/touch.png', 'type' => 'image/png', 'body' => $pngIcon(180, 0x993366)],
    'https://www.example.org/icons/192.png' => ['url' => 'https://www.example.org/icons/192.png', 'type' => 'image/png', 'body' => $pngIcon(192, 0x339966)],
    'https://www.example.org/favicon.ico' => ['url' => 'https://www.example.org/favicon.ico', 'type' => 'image/x-icon', 'body' => ico32()],
    'http://plain.test' => ['url' => 'http://plain.test/', 'type' => 'text/html', 'body' => '<html><head><title>Plain</title></head><body></body></html>'],
];
$fetched = [];
Http::$transport = function (string $url, int $max) use (&$pages, &$fetched): ?array {
    $fetched[] = $url;
    return $pages[$url] ?? null;
};

$sites = Sites::Make();
$l = $sites->Lookup('example.org');
eq($l['url'], 'https://www.example.org/', 'the lookup follows the redirect');
eq($l['host'], 'www.example.org', 'the final host');
eq($l['name'], 'Example', 'the manifest name wins over the title');
eq($l['description'], 'An example site.', 'the description, tidied');
eq($l['color'], '#336699', 'the theme colour');
eq(array_column($l['icons'], 'size'), [192, 180, 32], 'icons by size: manifest, touch, link (the svg and the monochrome one skipped, the 4 px favicon.ico too small)');
eq(in_array('https://www.example.org/favicon.ico', $fetched, true), true, 'favicon.ico was tried last');
eq(in_array('https://www.example.org/icons/mono.png', $fetched, true), false, 'the monochrome icon was never downloaded');
eq(in_array('https://www.example.org/logo.svg', $fetched, true), false, 'the svg was never downloaded');
eq($l['fetched'], true, 'the page loaded');
eq($l['slug'], 'example-org', 'the slug it would get');
eq($l['existing'], null, 'nothing at that host yet');
eq(SiteInfo::ValidId($l['id']), true, 'a lookup id');
eq(is_file($sites->Info()->IconFile($l['id'], '1')), true, 'the first icon is stored');
eq(getimagesizefromstring((string)file_get_contents($sites->Info()->IconFile($l['id'], '1')))[0], 192, 'at its standard size');
eq(is_file($sites->Info()->IconFile($l['id'], 'letter')), true, 'and the letter icon');
eq($sites->Info()->IconFile($l['id'], '../x'), null, 'no path tricks');

// A site that can't be reached (https fails, http tried since no scheme was typed, fails too).
$dead = $sites->Lookup('nowhere.test');
eq($dead['fetched'], false, 'not fetched');
eq($dead['name'], 'Nowhere', 'named from the host');
eq($dead['icons'], [], 'no icons');
eq(in_array('http://nowhere.test', $fetched, true), true, 'http was tried');
$plain = $sites->Lookup('plain.test');
eq([$plain['url'], $plain['name'], $plain['fetched']], ['http://plain.test/', 'Plain', true], 'an http-only site found by its second try');
throws(fn() => $sites->Lookup('not a site'), 400, 'a bad address is refused');

// ---- Adding ----
$site = $sites->Add(['lookup' => $l['id'], 'icon' => '2', 'name' => '  Example  ', 'menu' => true]);
eq($site['slug'], 'example-org', 'added under its slug');
eq($site['name'], 'Example', 'the name, trimmed');
eq($site['class'], 'com.acidtumbleweed.xeweb.example-org', 'its WM class');
$profile = "$home/.local/share/com.acidtumbleweed.xeweb/profiles/example-org";
eq(is_file("$profile/icon.png"), true, 'the profile folder has the icon');
eq(getimagesizefromstring((string)file_get_contents("$profile/icon.png"))[0], 128, 'the picked 180 px icon at 128 (a standard size)');
eq(is_file("$profile/site.json"), true, 'and a copy of the record');
eq($site['running'], false, 'not running');
eq($site['storage'], ['cache' => 0, 'data' => filesize("$profile/icon.png") + filesize("$profile/site.json"), 'total' => filesize("$profile/icon.png") + filesize("$profile/site.json"), 'human' => $site['storage']['human']], 'its storage so far');
$entry = "$home/.local/share/applications/com.acidtumbleweed.xeweb.example-org.desktop";
eq($site['menuEntry'], true, 'a menu entry');
eq(is_file($entry), true, 'the .desktop file exists');
$desktop = (string)file_get_contents($entry);
eq(str_contains($desktop, "\nName=Example\n"), true, 'its name');
eq(str_contains($desktop, "\nExec=\"/apps/xe-web\" --profile=example-org\n"), true, 'its Exec runs the app file with the profile');
eq(str_contains($desktop, "\nStartupWMClass=com.acidtumbleweed.xeweb.example-org\n"), true, 'its WM class');
eq(str_contains($desktop, "\nIcon=com.acidtumbleweed.xeweb.example-org\n"), true, 'its icon name');
eq(str_contains($desktop, "\nComment=An example site.\n"), true, 'its comment');
eq(is_file("$home/.local/share/icons/hicolor/128x128/apps/com.acidtumbleweed.xeweb.example-org.png"), true, 'the hicolor icon at its size');
eq(DesktopEntry::Quote('/a b/c"d$e'), '"/a b/c\\\\"d\\\\$e"', 'exec quoting like phpxe-desktop');
eq(DesktopEntry::Quote('/x/50%'), '"/x/50%%"', 'percent doubled');

$all = $sites->All();
eq(count($all['sites']), 1, 'one site listed');
eq($all['leftovers'], [], 'no leftovers');
eq($all['canStart'], true, 'this run can start sites (an app file)');
eq($all['canMenu'], true, 'and write menu entries');
$l2 = $sites->Lookup('https://www.example.org/');
eq($l2['existing'], ['slug' => 'example-org', 'name' => 'Example'], 'a second lookup knows the site is there');
eq($l2['slug'], 'example-org-2', 'and would get -2');

// ---- Opening ----
$started = [];
$r = $sites->Open('example-org');
eq($r['started'], true, 'started');
eq($started, [['/apps/xe-web', '--profile=example-org']], 'the app file with the profile');
$sites->Open('example-org', 'https://www.example.org/a?b=1');
eq($started[1], ['/apps/xe-web', '--profile=example-org', '--page=/?url=https%3A%2F%2Fwww.example.org%2Fa%3Fb%3D1'], 'a page of the site rides in --page');
throws(fn() => $sites->Open('example-org', 'javascript:1'), 400, 'not a web address');
throws(fn() => $sites->Open('nope'), 404, 'an unknown site');
$sites->Manage();
eq(end($started), ['/apps/xe-web'], 'the manager is the app without a profile');
$launcher = $sites->Launcher();
eq($launcher->ControlPath('github-com'), "$home/run/phpxe-desktop/230df62cd685.sock", 'the control socket path phpxe-desktop uses for the profile');
eq($launcher->ControlPath(null), "$home/run/phpxe-desktop/adc30d4e7362.sock", 'and for the app itself');
eq($launcher->Running('example-org'), false, 'not running (no socket)');
eq($launcher->Command(), '/apps/xe-web', 'no installed command: the app file');
mkdir("$home/.local/share/phpxe-desktop/apps/com.acidtumbleweed.xeweb", 0775, true);
mkdir("$home/.local/bin", 0775, true);
file_put_contents("$home/.local/share/phpxe-desktop/apps/com.acidtumbleweed.xeweb/installed.json", json_encode(['command' => 'xe-web']));
touch("$home/.local/bin/xe-web");
eq($launcher->Command(), "$home/.local/bin/xe-web", 'the installed command when there is one');
$dev = new Launcher('com.acidtumbleweed.xeweb', null, 'phpxe-desktop', '/src/xe-web', true);
eq($dev->Argv('a-site', '/x'), ['phpxe-desktop', 'run', '/src/xe-web', '--', '--profile=a-site', '--page=/x'], 'a development run uses the tool on the project');
eq($dev->ControlPath('a-site'), "$home/run/phpxe-desktop/" . basename($launcher->ControlPath('a-site'), '.sock') . '-dev.sock', 'a dev socket has the -dev tail');
eq((new Launcher('x', null, null, null, false))->Argv(null), null, 'no file, no tool: no way');

// ---- Storage, cache, running ----
mkdir("$profile/webview/WebKitCache/Version 16", 0775, true);
file_put_contents("$profile/webview/WebKitCache/Version 16/blob", str_repeat('c', 5000));
mkdir("$profile/webview/CacheStorage", 0775, true);
file_put_contents("$profile/webview/CacheStorage/x", str_repeat('c', 1000));
mkdir("$profile/webview/localstorage", 0775, true);
file_put_contents("$profile/webview/localstorage/db", str_repeat('d', 3000));
file_put_contents("$profile/webview/cookies.sqlite", str_repeat('k', 2000));
$s = Storage::Of($profile);
eq($s['cache'], 6000, 'the cache folders');
eq($s['data'] - (filesize("$profile/icon.png") + filesize("$profile/site.json")), 5000, 'the rest is site data');
eq(Storage::Human(6000), '6 KB', 'human sizes');
eq(Storage::Human(12_345_678), '12.3 MB', 'megabytes');
eq(Storage::Human(0), '0 B', 'nothing');
$cleared = $sites->ClearCache('example-org');
eq($cleared['storage']['cache'], 0, 'the cache is gone');
eq(is_file("$profile/webview/cookies.sqlite") && is_file("$profile/webview/localstorage/db"), true, 'the site data stays');
eq(is_dir("$profile/webview/WebKitCache"), false, 'the cache folder itself is gone');

// A "running" site: a socket at its control path.
$sockPath = $launcher->ControlPath('example-org');
mkdir(dirname($sockPath), 0700, true);
$server = stream_socket_server('unix://' . $sockPath, $errno, $errstr);
eq(is_resource($server), true, 'a stand-in control socket');
eq($launcher->Running('example-org'), true, 'now it is running');
eq($sites->View($sites->Get('example-org'))['running'], true, 'the view says so');
throws(fn() => $sites->ClearCache('example-org'), 409, 'no clearing while it runs');
throws(fn() => $sites->Remove('example-org', false), 409, 'no taking out while it runs');
$started = [];
// Activation: answer the app.activate line like the launcher would.
$pid = pcntl_fork();
if ($pid === 0)
{
    // The Running() checks above left connections in the backlog (opened and closed at once): answer the first one with a line.
    for ($i = 0; $i < 10; $i++)
    {
        $conn = @stream_socket_accept($server, 5);
        if (!$conn)
            break;
        $line = fgets($conn);
        if (is_string($line) && $line !== '')
        {
            fwrite($conn, json_encode(['ok' => true, 'value' => null, 'got' => json_decode($line, true)]) . "\n");
            fclose($conn);
            break;
        }
        fclose($conn);
    }
    exit(0);
}
$r = $sites->Open('example-org', 'https://www.example.org/x');
pcntl_waitpid($pid, $status);
eq([$r['activated'], $r['started'], $started], [true, false, []], 'a running site is activated, not started again');
eq($r['note'], 'The site is already open; its window came forward.', 'and the page asked for is noted');
fclose($server);
unlink($sockPath);
eq($launcher->Running('example-org'), false, 'gone again');

// ---- Changing ----
$u = $sites->Update('example-org', ['name' => 'Ex', 'menu' => false]);
eq([$u['name'], $u['menu'], $u['menuEntry']], ['Ex', false, false], 'renamed and out of the menu');
eq([is_file($entry), str_contains((string)file_get_contents($entry), "\nNoDisplay=true\n")], [true, true], 'the .desktop file stays, hidden from the menu: the desktop takes the window icon from it');
eq(is_file("$home/.local/share/icons/hicolor/128x128/apps/com.acidtumbleweed.xeweb.example-org.png"), true, 'with the icon in the theme');
// A site from before 0.1.3, out of the menu, has no entry at all: opening it writes the hidden one first, so the window gets its icon.
unlink($entry);
$started = [];
$r = $sites->Open('example-org');
eq([$r['started'], is_file($entry), str_contains((string)file_get_contents($entry), "\nNoDisplay=true\n")], [true, true, true], 'opening a site writes the entry it lacks, hidden since the site is out of the menu');
eq(str_contains((string)file_get_contents($entry), "\nName=Ex\n"), true, 'with the site\'s current name');
eq(is_file("$home/.local/share/icons/hicolor/128x128/apps/com.acidtumbleweed.xeweb.example-org.png"), true, 'and the icon back in the theme');
$sites->Open('example-org');
eq(count($started), 2, 'an entry that\'s there is left alone (no error, started as usual)');
throws(fn() => $sites->Update('example-org', ['name' => '  ']), 400, 'a name is needed');
throws(fn() => $sites->Update('example-org', ['url' => 'ftp://x']), 400, 'a web address is needed');
$u = $sites->Update('example-org', ['url' => 'https://app.example.org/start', 'menu' => true]);
eq([$u['url'], $u['host'], $u['menuEntry']], ['https://app.example.org/start', 'app.example.org', true], 'a new start address and back in the menu');
eq(str_contains((string)file_get_contents($entry), 'NoDisplay'), false, 'shown again');
eq(str_contains((string)file_get_contents($entry), "\nName=Ex\n"), true, 'the entry carries the new name');
$pages['https://app.example.org/start'] = ['url' => 'https://app.example.org/start', 'type' => 'text/html', 'body' => '<html><head><title>App</title><meta name="description" content="Fresh words"><link rel="icon" sizes="64x64" href="/i64.png"></head></html>'];
$pages['https://app.example.org/i64.png'] = ['url' => 'https://app.example.org/i64.png', 'type' => 'image/png', 'body' => $pngIcon(64, 0x112233)];
$rf = $sites->Refresh('example-org');
eq([$rf['description'], $rf['iconChanged'], $rf['name']], ['Fresh words', true, 'Ex'], 'refreshed: description and icon, the name kept');
eq(getimagesizefromstring((string)file_get_contents("$profile/icon.png"))[0], 64, 'the new icon');
eq(is_file("$home/.local/share/icons/hicolor/64x64/apps/com.acidtumbleweed.xeweb.example-org.png"), true, 'the hicolor icon moved to its new size');
eq(is_file("$home/.local/share/icons/hicolor/128x128/apps/com.acidtumbleweed.xeweb.example-org.png"), false, 'the old size is gone');

// ---- Taking out, keeping the data; the leftover; adding back ----
$sites->Remove('example-org', true);
eq($sites->All()['sites'], [], 'no sites');
eq(is_file($entry), false, 'the menu entry is gone');
eq(is_file("$profile/webview/cookies.sqlite"), true, 'the data stays');
$left = $sites->All()['leftovers'];
eq(count($left), 1, 'one leftover');
eq([$left[0]['slug'], $left[0]['name'], $left[0]['url'], $left[0]['host']], ['example-org', 'Ex', 'https://app.example.org/start', 'app.example.org'], 'it remembers its site');
eq($left[0]['storage']['data'] >= 5000, true, 'and its size');
eq($sites->Me('example-org')['url'], 'https://app.example.org/start', 'a window still open knows its site from the folder');
eq($sites->Me(null), null, 'the app itself is no site');
eq($sites->Me('nothing-here'), null, 'an unknown profile neither');
// Adding the same host again gets the same slug and the folder back.
$l3 = $sites->Lookup('https://www.example.org/');
eq($l3['slug'], 'example-org', 'the slug is free again');
$back = $sites->Add(['lookup' => $l3['id'], 'icon' => 'letter', 'menu' => false]);
eq($back['reused'], true, 'the kept folder is used again');
eq(is_file("$profile/webview/cookies.sqlite"), true, 'with its data');
eq($back['name'], 'Example', 'named by the lookup');
$sites->Remove('example-org', true);
$restored = $sites->Restore('example-org');
eq([$restored['slug'], $restored['name'], $restored['url']], ['example-org', 'Example', 'https://www.example.org/'], 'a leftover comes back as it was');
eq($restored['menuEntry'], false, 'it was out of the menu');
throws(fn() => $sites->Restore('example-org'), 404, 'not a leftover any more');

// ---- Taking out for good ----
$sites->Remove('example-org', false);
eq(is_dir($profile), false, 'the folder is gone');
eq($sites->All()['leftovers'], [], 'no leftover');
throws(fn() => $sites->Get('example-org'), 404, 'and no site');
// A leftover folder with nothing in it but data: can be deleted; a bad slug can't reach outside.
mkdir("$home/.local/share/com.acidtumbleweed.xeweb/profiles/old-site/webview", 0775, true);
file_put_contents("$home/.local/share/com.acidtumbleweed.xeweb/profiles/old-site/webview/x", 'x');
$left = $sites->All()['leftovers'];
eq([$left[0]['slug'], $left[0]['name'], $left[0]['url']], ['old-site', 'old-site', null], 'a folder without a record is listed by its name');
throws(fn() => $sites->Restore('old-site'), 409, 'it cannot come back by itself');
throws(fn() => $sites->RemoveLeftover('../../etc'), 404, 'no path tricks');
$sites->RemoveLeftover('old-site');
eq(is_dir("$home/.local/share/com.acidtumbleweed.xeweb/profiles/old-site"), false, 'the leftover is deleted');
throws(fn() => $sites->Add(['lookup' => 'nope']), 400, 'a stale lookup');
throws(fn() => $sites->Add(['lookup' => $l3['id'], 'icon' => '99']), 400, 'an icon that is not there');

// ---- Browsers: sites that play protected media open in an installed browser's app window ----
// Fakes: Chrome and Firefox on the PATH, Brave as a snap (its command under the snap root), Edge as a Flatpak export.
$bin = "$home/bin";
mkdir($bin, 0755, true);
foreach (['google-chrome', 'firefox', 'flatpak'] as $cmd)
{
    file_put_contents("$bin/$cmd", "#!/bin/sh\nexit 0\n");
    chmod("$bin/$cmd", 0755);
}
mkdir("$home/snap-root/bin", 0755, true);
file_put_contents("$home/snap-root/bin/brave", "#!/bin/sh\nexit 0\n");
chmod("$home/snap-root/bin/brave", 0755);
mkdir("$home/.local/share/flatpak/exports/bin", 0755, true);
file_put_contents("$home/.local/share/flatpak/exports/bin/com.microsoft.Edge", '');
$oldPath = (string)getenv('PATH');
putenv("PATH=$bin:$home/snap-root/bin");
Browsers::$snapRoot = "$home/snap-root/";
Browsers::Forget();
eq(array_column(Browsers::Detected(), 'id'), ['google-chrome', 'brave', 'microsoft-edge', 'firefox'], 'the browsers found, in order of preference');
eq(array_column(Browsers::Detected(), 'kind'), ['path', 'snap', 'flatpak', 'path'], 'how each is installed');
eq(Browsers::Find('google-chrome')['program'], "$bin/google-chrome", 'the command found');
eq(Browsers::Find('brave')['snap'], 'brave', 'the snap known by name');
eq(Browsers::Find('microsoft-edge')['program'], 'com.microsoft.Edge', 'a Flatpak by its id');
eq(Browsers::Find('vivaldi'), null, 'one that is not here');
eq(array_column(Browsers::Listed(), 'drm'), ['yes', 'yes', 'yes', 'fetches'], 'what the page is told about protected media');
eq(Browsers::Protected('open.spotify.com'), 'Spotify', 'a protected-media host');
eq(Browsers::Protected('www.netflix.com'), 'Netflix', 'another');
eq(Browsers::Protected('notspotify.com'), null, 'a suffix match needs the dot');
eq(Browsers::Protected('github.com'), null, 'an ordinary site');
$chrome = Browsers::Find('google-chrome');
eq(Browsers::Argv($chrome, '/p/google-chrome', 'https://open.spotify.com/', 'x.y.spotify'), ["$bin/google-chrome", '--app=https://open.spotify.com/', '--user-data-dir=/p/google-chrome', '--class=x.y.spotify', '--no-first-run', '--no-default-browser-check'], 'Chrome in app mode on its own profile');
eq(Browsers::Argv(Browsers::Find('microsoft-edge'), '/p/edge', 'https://a.b/', 'c'), ['flatpak', 'run', '--filesystem=/p/edge', 'com.microsoft.Edge', '--app=https://a.b/', '--user-data-dir=/p/edge', '--class=c', '--no-first-run', '--no-default-browser-check'], 'a Flatpak with access to the profile folder');
eq(Browsers::Argv(Browsers::Find('firefox'), '/p/firefox', 'https://a.b/', 'c'), ["$bin/firefox", '--class', 'c', '--name', 'c', '--profile', '/p/firefox', '--new-window', 'https://a.b/'], 'Firefox as its own instance on the profile (no --no-remote: started again, it hands the address to that instance)');
eq(Browsers::DataDir($chrome, '/profiles/s', 's'), '/profiles/s/google-chrome', 'the profile inside the site folder');
eq(Browsers::DataDir(Browsers::Find('brave'), '/profiles/s', 's'), "$home/snap/brave/common/xe-web/s", 'a snap keeps it in its own area');
// Ubuntu's /usr/bin/firefox is a shell script that runs the snap: the browser is the snap, with its profile in the snap's area.
mkdir("$home/wrap", 0755, true);
file_put_contents("$home/wrap/firefox", "#!/bin/sh\nif ! [ -x $home/snap-root/bin/firefox ]; then exit 1; fi\nexec $home/snap-root/bin/firefox \"\$@\"\n");
chmod("$home/wrap/firefox", 0755);
putenv("PATH=$home/wrap:$bin:$home/snap-root/bin");
Browsers::Forget();
eq([Browsers::Find('firefox')['kind'], Browsers::Find('firefox')['snap'], Browsers::Find('firefox')['program']], ['snap', 'firefox', "$home/wrap/firefox"], 'a script on the PATH that runs the snap counts as the snap');
eq(Browsers::DataDir(Browsers::Find('firefox'), '/profiles/s', 's'), "$home/snap/firefox/common/xe-web/s", 'so its profile goes where the snap can write');
eq(Browsers::SnapLauncher("$bin/google-chrome"), false, 'a plain script is not one');
putenv("PATH=$bin:$home/snap-root/bin");
Browsers::Forget();
eq(Browsers::Find('firefox')['kind'], 'path', 'the real Firefox again');
// A Flatpak's lock names the process as the sandbox numbers it (pid 2 is alive on any Linux): flatpak ps decides.
mkdir("$home/edge-profile", 0755, true);
symlink('host-2', "$home/edge-profile/SingletonLock");
eq(Browsers::Running(Browsers::Find('microsoft-edge'), "$home/edge-profile"), false, 'a Flatpak with a lock but not in flatpak ps is not running');
file_put_contents("$bin/flatpak", "#!/bin/sh\n[ \"\$1\" = ps ] && echo com.microsoft.Edge\nexit 0\n");
eq(Browsers::Running(Browsers::Find('microsoft-edge'), "$home/edge-profile"), true, 'listed by flatpak ps: running');
file_put_contents("$bin/flatpak", "#!/bin/sh\nexit 0\n");
eq(DesktopEntry::Exec(['/a b/chrome', '--app=https://x.y/?a=1&b=2', '--user-data-dir=/p q/c', '--class=x.y']), '"/a b/chrome" "--app=https://x.y/?a=1&b=2" "--user-data-dir=/p q/c" --class=x.y', 'an Exec line: plain arguments bare, the rest quoted');

$pages['https://open.spotify.com'] = ['url' => 'https://open.spotify.com/', 'type' => 'text/html', 'body' => '<html><head><title>Spotify – Web Player</title></head><body></body></html>'];
$ls = $sites->Lookup('open.spotify.com');
eq($ls['protected'], 'Spotify', 'the lookup says the site plays protected media');
eq($l3['protected'], null, 'an ordinary site has none');
throws(fn() => $sites->Add(['lookup' => $ls['id'], 'icon' => 'letter', 'engine' => 'browser', 'browser' => 'vivaldi']), 400, 'a browser that is not installed');
throws(fn() => $sites->Add(['lookup' => $ls['id'], 'icon' => 'letter', 'engine' => 'tabs']), 400, 'an engine that is not one');
$sp = $sites->Add(['lookup' => $ls['id'], 'icon' => 'letter', 'name' => 'Spotify', 'menu' => true, 'engine' => 'browser', 'browser' => 'google-chrome']);
eq([$sp['slug'], $sp['engine'], $sp['browser'], $sp['browserName'], $sp['browserMissing'], $sp['canStart']], ['open-spotify-com', 'browser', 'google-chrome', 'Google Chrome', false, true], 'added to open in Chrome');
$spProfile = "$home/.local/share/com.acidtumbleweed.xeweb/profiles/open-spotify-com";
$spEntry = "$home/.local/share/applications/com.acidtumbleweed.xeweb.open-spotify-com.desktop";
eq($sp['menuEntry'], true, 'a menu entry');
$desktop = (string)file_get_contents($spEntry);
eq(str_contains($desktop, "\nExec=\"$bin/google-chrome\" --app=https://open.spotify.com/ --user-data-dir=$spProfile/google-chrome --class=com.acidtumbleweed.xeweb.open-spotify-com --no-first-run --no-default-browser-check\n"), true, 'its Exec starts Chrome in app mode on its own profile');
eq(str_contains($desktop, "\nStartupWMClass=com.acidtumbleweed.xeweb.open-spotify-com\n"), true, 'the class the browser window gets');
eq(json_decode((string)file_get_contents("$spProfile/site.json"), true)['browser'], 'google-chrome', 'the folder remembers the browser');
// Opening: the browser starts on a profile folder made for it; a page of the site opens there.
$started = [];
$r = $sites->Open('open-spotify-com');
eq([$r['started'], $r['activated']], [true, false], 'started');
eq($started, [["$bin/google-chrome", '--app=https://open.spotify.com/', "--user-data-dir=$spProfile/google-chrome", '--class=com.acidtumbleweed.xeweb.open-spotify-com', '--no-first-run', '--no-default-browser-check']], 'Chrome started in app mode');
eq(is_dir("$spProfile/google-chrome"), true, 'the profile folder is made');
$started = [];
$r = $sites->Open('open-spotify-com', 'https://open.spotify.com/playlist/1');
eq([$r['started'], $r['note'], $started], [false, 'Google Chrome is still starting.', []], 'opened again at once, before the browser has made its lock: not started twice (two instances would fight over the profile)');
unlink("$spProfile/google-chrome/.xe-web-starting");
$started = [];
$sites->Open('open-spotify-com', 'https://open.spotify.com/playlist/1');
eq($started[0][1], '--app=https://open.spotify.com/playlist/1', 'a page of the site opens there (the start a moment ago is over)');
// Running: Chrome's SingletonLock is a link naming host-pid.
symlink('host-' . getmypid(), "$spProfile/google-chrome/SingletonLock");
eq($sites->View($sites->Get('open-spotify-com'))['running'], true, 'running while its lock names a live process');
eq($sites->Running()['open-spotify-com'] ?? null, true, 'the cheap running map the page polls says so too');
throws(fn() => $sites->ClearCache('open-spotify-com'), 409, 'no clearing while it runs');
throws(fn() => $sites->Update('open-spotify-com', ['engine' => 'xe-web']), 409, 'no changing the engine while it runs');
throws(fn() => $sites->Remove('open-spotify-com', false), 409, 'no taking out while it runs');
$started = [];
$r = $sites->Open('open-spotify-com');
eq([$r['started'], $r['activated'], count($started), $r['note']], [false, false, 1, 'The site is already open in Google Chrome; the address opened as another window.'], "a running Chrome whose window can't be brought forward (no X tools here) gets the address as another window");
unlink("$spProfile/google-chrome/SingletonLock");
symlink('host-2147483000', "$spProfile/google-chrome/SingletonLock");
eq($sites->View($sites->Get('open-spotify-com'))['running'], false, 'not running when the lock names a dead process');
unlink("$spProfile/google-chrome/SingletonLock");
// Storage: the browser's cache folders count as cache, the rest as site data.
mkdir("$spProfile/google-chrome/Default/Cache", 0775, true);
file_put_contents("$spProfile/google-chrome/Default/Cache/f", str_repeat('c', 4000));
mkdir("$spProfile/google-chrome/Default/Service Worker/CacheStorage", 0775, true);
file_put_contents("$spProfile/google-chrome/Default/Service Worker/CacheStorage/f", str_repeat('c', 1000));
file_put_contents("$spProfile/google-chrome/Default/Cookies", str_repeat('k', 2500));
$v = $sites->View($sites->Get('open-spotify-com'));
eq($v['storage']['cache'], 5000, "the browser's cache folders");
eq($v['storage']['data'] - (filesize("$spProfile/icon.png") + filesize("$spProfile/site.json")), 2500, 'the rest is site data');
$cleared = $sites->ClearCache('open-spotify-com');
eq($cleared['storage']['cache'], 0, 'the cache is gone');
eq(is_file("$spProfile/google-chrome/Default/Cookies"), true, 'the sign-ins stay');
// Changing what opens it: back to xe-web's window (the menu entry follows), then Firefox.
$u = $sites->Update('open-spotify-com', ['engine' => 'xe-web']);
eq([$u['engine'], $u['browser'], $u['browserName'], $u['browserMissing']], ['xe-web', null, null, false], "back to xe-web's own window");
eq(str_contains((string)file_get_contents($spEntry), "\nExec=" . DesktopEntry::Quote((string)$launcher->Command()) . " --profile=open-spotify-com\n"), true, 'the menu entry follows (xe-web\'s installed command with the profile)');
$u = $sites->Update('open-spotify-com', ['engine' => 'browser', 'browser' => 'firefox']);
eq($u['browserName'], 'Firefox', 'and to Firefox');
mkdir("$spProfile/firefox", 0700, true);
file_put_contents("$spProfile/firefox/user.js", "// written by an older xe-web\n");
$started = [];
$sites->Open('open-spotify-com');
eq($started[0][0], "$bin/firefox", 'Firefox started');
eq(is_file("$spProfile/firefox/user.js") && is_file("$spProfile/firefox/chrome/userChrome.css"), true, 'its profile is made an app window: no toolbars');
$userJs = (string)file_get_contents("$spProfile/firefox/user.js");
eq(str_contains($userJs, 'user_pref("media.gmp-widevinecdm.enabled", true);'), true, 'protected media allowed');
eq(str_contains($userJs, 'user_pref("browser.tabs.inTitlebar", 0);'), true, "the window manager's title bar, since Firefox's own (the tab strip) is hidden");
eq(str_contains($userJs, 'older xe-web'), false, 'an older profile\'s user.js is written anew on each start');
symlink('127.0.1.1:+' . getmypid(), "$spProfile/firefox/lock");
eq($sites->View($sites->Get('open-spotify-com'))['running'], true, 'Firefox running by its lock');
$started = [];
$r = $sites->Open('open-spotify-com');
eq([$r['started'], $r['activated'], $started, $r['note']], [false, false, [["$bin/firefox", '--class', 'com.acidtumbleweed.xeweb.open-spotify-com', '--name', 'com.acidtumbleweed.xeweb.open-spotify-com', '--profile', "$spProfile/firefox", '--new-window', 'https://open.spotify.com/']], 'The site is already open in Firefox; the address opened as another window.'], "a running Firefox is run again without --no-remote: it hands the address to its instance on that profile");
unlink("$spProfile/firefox/lock");
unlink("$spProfile/firefox/.xe-web-starting");
// Taking out with the data kept: the leftover remembers the browser and comes back with it.
$sites->Remove('open-spotify-com', true);
$left = $sites->All()['leftovers'];
eq([$left[0]['slug'], $left[0]['storage']['data'] >= 2500], ['open-spotify-com', true], "a leftover, counting the browser's data");
$restored = $sites->Restore('open-spotify-com');
eq([$restored['engine'], $restored['browserName'], $restored['menuEntry']], ['browser', 'Firefox', true], 'it comes back opening in Firefox, in the menu');
$sites->Remove('open-spotify-com', false);
eq(is_dir($spProfile), false, 'deleted with the folder');
// A snap keeps the profile in its own area: counted, and deleted with the site.
$ls = $sites->Lookup('open.spotify.com');
$sp = $sites->Add(['lookup' => $ls['id'], 'icon' => 'letter', 'menu' => false, 'engine' => 'browser', 'browser' => 'brave']);
$snapDir = "$home/snap/brave/common/xe-web/open-spotify-com";
$started = [];
$sites->Open('open-spotify-com');
eq($started[0][2], "--user-data-dir=$snapDir", 'Brave (a snap) gets its profile in the snap area');
eq(is_dir($snapDir), true, 'made');
mkdir("$snapDir/Default/Cache", 0775, true);
file_put_contents("$snapDir/Default/Cache/f", str_repeat('c', 3000));
file_put_contents("$snapDir/Default/Cookies", str_repeat('k', 700));
$v = $sites->View($sites->Get('open-spotify-com'));
eq([$v['storage']['cache'], $v['storage']['data'] - (filesize("$spProfile/icon.png") + filesize("$spProfile/site.json"))], [3000, 700], 'counted though outside the site folder');
$sites->Remove('open-spotify-com', false);
eq([is_dir($spProfile), is_dir($snapDir)], [false, false], 'both folders deleted');
// A browser that's gone: the site stays, says so, and can't open until it's back or changed.
$ls = $sites->Lookup('open.spotify.com');
$sites->Add(['lookup' => $ls['id'], 'icon' => 'letter', 'menu' => true, 'engine' => 'browser', 'browser' => 'google-chrome']);
unlink("$bin/google-chrome");
Browsers::Forget();
$v = $sites->View($sites->Get('open-spotify-com'));
eq([$v['browserMissing'], $v['canStart'], $v['running'], $v['browserName']], [true, false, false, 'Google Chrome'], 'the browser is missing');
throws(fn() => $sites->Open('open-spotify-com'), 409, 'so the site cannot open');
throws(fn() => $sites->Update('open-spotify-com', ['menu' => true]), 409, 'nor get a menu entry');
eq($sites->All()['browsers'][0]['id'], 'brave', 'the page is told which browsers are here');
$u = $sites->Update('open-spotify-com', ['engine' => 'xe-web']);
eq([$u['browserMissing'], $u['canStart'], $u['menuEntry']], [false, true, true], "changed to xe-web's window, it works again");
$sites->Remove('open-spotify-com', false);
putenv("PATH=$oldPath");
Browsers::$snapRoot = '/snap/';
Browsers::Forget();

// ---- Development run: no app file, and the app not installed ----
unlink("$home/.local/share/phpxe-desktop/apps/com.acidtumbleweed.xeweb/installed.json");
putenv('PHPXE_APP_FILE=');
putenv('PHPXE_APP_ROOT=/src/xe-web');
$devSites = Sites::Make();
$all = $devSites->All();
eq([$all['canStart'], $all['canMenu']], [true, false], 'a dev run can start (the tool) but not write menu entries');
$l4 = $devSites->Lookup('plain.test');
$added = $devSites->Add(['lookup' => $l4['id'], 'icon' => 'letter', 'menu' => true]);
eq($added['menuEntry'], false, 'asked for a menu entry, none without a command');
eq(is_file("$home/.local/share/applications/com.acidtumbleweed.xeweb.plain-test.desktop"), false, 'not even a hidden one: nothing could start the site from it');
throws(fn() => $devSites->Update('plain-test', ['menu' => true]), 409, 'and it says why');
$started = [];
$devSites->Open('plain-test');
eq($started, [['phpxe-desktop', 'run', '/src/xe-web', '--', '--profile=plain-test']], 'started through the tool');
$devSites->Remove('plain-test', false);

// Tidy up.
Storage::DeleteTree($home);
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
