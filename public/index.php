<?php

/*
 * xe-web's front controller. Two pages: the manager (the app started on its own) and a site's window (the app started
 * with --profile=<slug>: a bar of tabs over the site), and the JSON API behind them. Changes are POSTs with a header
 * only this app's own pages send, from this computer. The API's answers go through App\Api, so they stay JSON when
 * PHP has something to say (a warning or a fatal error would otherwise be printed into them).
 */

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Pipeline\Import\PhpImporter;
use App\Api;
use App\Problem;
use App\Sites;
use Phpxe\Desktop\Desktop;

$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

// PHP's built-in server hands every request to this file: let it serve the files in public/ itself.
if (PHP_SAPI === 'cli-server' && $path !== '/' && !str_ends_with($path, '.php') && is_file(__DIR__ . $path))
    return false;

require __DIR__ . '/../vendor/autoload.php';

header('X-Content-Type-Options: nosniff');

if (str_starts_with($path, '/api/'))
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    Api::Guard();
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $body = [];
    if ($method === 'POST')
    {
        $host = (string)preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
        if (($_SERVER['HTTP_X_XE_WEB'] ?? '') !== '1' || !in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true))
        {
            Api::Send(['error' => 'Not allowed.'], 403);
            exit;
        }
        $body = json_decode((string)file_get_contents('php://input'), true);
        $body = is_array($body) ? $body : [];
    }
    try
    {
        $sites = Sites::Make();
        $answer = null;
        $slug = fn(string $s) => $s;
        if ($method === 'GET' && $path === '/api/sites')
            $answer = $sites->All() + ['args' => array_values(array_filter(Desktop::IsDesktop() ? Desktop::Args() : [], fn($a) => is_string($a) && App\Http::IsWeb($a)))];
        elseif ($method === 'GET' && $path === '/api/lookup')
            $answer = $sites->Lookup((string)($_GET['url'] ?? ''));
        elseif ($method === 'GET' && $path === '/api/running')
            $answer = ['running' => $sites->Running()];
        elseif ($method === 'GET' && $path === '/api/me')
        {
            $profile = Desktop::IsDesktop() ? Desktop::Profile() : ((string)($_GET['site'] ?? '') ?: null);
            $me = $sites->Me($profile);
            if ($me === null)
                throw new Problem('This window isn\'t a site\'s.', 404);
            $answer = $me + ['dev' => Desktop::IsDev(), 'desktop' => Desktop::IsDesktop()];
        }
        elseif ($method === 'POST' && $path === '/api/sites')
            $answer = $sites->Add($body);
        elseif ($method === 'POST' && $path === '/api/manage')
            $answer = $sites->Manage();
        elseif ($method === 'POST' && preg_match('~^/api/sites/([^/]+)/(open|update|refresh|clear|remove)$~', $path, $m))
        {
            $s = rawurldecode($m[1]);
            $answer = match ($m[2])
            {
                'open' => $sites->Open($s, isset($body['url']) ? (string)$body['url'] : null),
                'update' => $sites->Update($s, $body),
                'refresh' => $sites->Refresh($s),
                'clear' => $sites->ClearCache($s),
                'remove' => (function () use ($sites, $s, $body) { $sites->Remove($s, !empty($body['keepData'])); return ['ok' => true]; })(),
            };
        }
        elseif ($method === 'POST' && preg_match('~^/api/leftovers/([^/]+)/(remove|restore)$~', $path, $m))
        {
            $s = rawurldecode($m[1]);
            if ($m[2] === 'restore')
                $answer = $sites->Restore($s);
            else
            {
                $sites->RemoveLeftover($s);
                $answer = ['ok' => true];
            }
        }
        if ($answer === null)
            throw new Problem('Not found.', 404);
        Api::Send($answer);
    }
    catch (Problem $e)
    {
        Api::Send(['error' => $e->getMessage()], $e->status);
    }
    catch (Throwable $e)
    {
        Api::Send(['error' => Api::Thrown($e)], 500);
    }
    exit;
}

if ($path === '/icon')
{
    $sites = Sites::Make();
    $file = null;
    if (isset($_GET['slug']))
        $file = $sites->IconFile((string)$_GET['slug']);
    elseif (isset($_GET['leftover']))
        $file = $sites->IconFile((string)$_GET['leftover'], true);
    elseif (isset($_GET['lookup']))
        $file = $sites->Info()->IconFile((string)$_GET['lookup'], (string)($_GET['n'] ?? 'letter'));
    if ($file === null)
    {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/png');
    header('Cache-Control: private, max-age=' . (isset($_GET['v']) ? 31536000 : 0));
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

$page = match (true)
{
    $path === '/window' => 'window',
    $path === '/' || $path === '/index.php' => (Desktop::IsDesktop() && Desktop::Profile() !== null) ? 'window' : 'index',
    default => null,
};
if ($page === null)
{
    http_response_code(404);
    echo 'Not found';
    exit;
}
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https: http:; style-src 'self'; script-src 'self'; connect-src 'self'; frame-ancestors 'none'");
header('Cache-Control: no-store');
$loader = new AssemblyLoader(__DIR__ . '/../build', new PhpImporter());
$loader->Context($page)->Execute();
