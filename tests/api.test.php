<?php

// The JSON API's answers stay JSON whatever PHP prints: the bundled PHP has no php.ini, so display_errors is on and a
// warning would otherwise come before the answer (a 200 the page can't read) and a fatal error instead of it. Each
// case runs in a PHP of its own with display_errors on, the way the launcher's server runs.

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Api;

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
    echo "FAIL: $what\n  want: " . var_export($want, true) . "\n  got:  " . var_export($got, true) . "\n";
}

/** Runs $code (after Api::Guard()) in a PHP with display_errors on; returns [stdout, stderr]. */
function run(string $code): array
{
    $dir = sys_get_temp_dir() . '/xe-web-api-test-' . getmypid();
    if (!is_dir($dir))
        mkdir($dir, 0700, true);
    $root = dirname(__DIR__);
    file_put_contents("$dir/case.php", "<?php\nrequire " . var_export("$root/vendor/autoload.php", true) . ";\nApp\\Api::Guard();\n$code\n");
    $p = proc_open([PHP_BINARY, '-n', '-d', 'display_errors=1', '-d', 'html_errors=1', '-d', 'error_reporting=E_ALL', '-d', 'log_errors=0', "$dir/case.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($p);
    unlink("$dir/case.php");
    rmdir($dir);
    return [$out, $err];
}

// A warning while answering: logged, not printed; the answer is JSON and carries it.
[$out, $err] = run('$a = []; $b = $a["missing"]; App\Api::Send(["ok" => true, "name" => "caf\xE9"]);');
$j = json_decode($out, true);
eq(is_array($j), true, 'a warning leaves the answer readable: ' . substr($out, 0, 120));
eq($j['ok'] ?? null, true, 'the answer itself');
eq($j['name'] ?? null, "caf\u{FFFD}", 'a byte that is not UTF-8 is substituted, not fatal to the answer');
eq(count($j['warnings'] ?? []), 1, 'the warning rides along');
eq(str_starts_with((string)($j['warnings'][0] ?? ''), 'Warning: Undefined array key "missing" (case.php:'), true, 'named with its place: ' . ($j['warnings'][0] ?? ''));
eq(str_contains($err, 'xe-web: Warning: Undefined array key "missing"'), true, 'and is logged to stderr (the launcher\'s php.log)');

// One hushed with @ is PHP's business, not ours.
[$out] = run('$a = []; $b = @$a["missing"]; App\Api::Send(["ok" => true]);');
eq(json_decode($out, true), ['ok' => true], 'a hushed warning is not reported');

// A fatal error: a JSON error saying what stopped PHP, nothing else.
[$out] = run('App\Api::Send(["never" => "sent"]); ' . "\n" . 'function f() { f(); }' . "\n" . 'echo "half an answer"; undefined_function_xe_web();');
$j = json_decode($out, true);
eq(is_array($j) && isset($j['error']), true, 'a fatal error answers with a JSON error: ' . substr($out, 0, 160));
eq(str_starts_with((string)($j['error'] ?? ''), 'PHP stopped: Fatal error: Uncaught Error: Call to undefined function undefined_function_xe_web()'), true, 'saying what: ' . ($j['error'] ?? ''));
eq(str_contains($out, 'half an answer'), false, 'what was printed before it is dropped');

// Memory: the guard asks for enough to decode an icon when the runtime gives less.
[$out] = run('App\Api::Send(["limit" => ini_get("memory_limit")]);');
eq(json_decode($out, true)['limit'] ?? null, '256M', 'the memory limit is raised to 256M when PHP\'s default (128M) is in force');

// The pieces on their own.
eq(Api::Describe(E_ERROR, 'Allowed memory size of 134217728 bytes exhausted', '/x/src/Icons.php', 40), 'Fatal error: Allowed memory size of 134217728 bytes exhausted (Icons.php:40)', 'a fatal error described');
eq(Api::Describe(E_DEPRECATED, 'old', '', 0), 'Deprecated: old', 'a deprecation without a place');
eq(Api::Json(['error' => 'x'], 404), [404, '{"error":"x"}'], 'an error answer');
eq(Api::Bytes('128M'), 134217728, '128M in bytes');
eq(Api::Bytes('1G'), 1073741824, '1G');
eq(Api::Bytes('-1'), -1, 'no limit');
eq(str_starts_with(Api::Thrown(new RuntimeException('boom')), 'PHP stopped: RuntimeException: boom (api.test.php:'), true, 'an exception that got out, with its place');
Api::$warnings = [];
$logged = [];
Api::$log = function (string $line) use (&$logged) { $logged[] = $line; };
set_error_handler([Api::class, 'Warning']);
trigger_error('something odd', E_USER_WARNING);
$silent = @trigger_error('hushed', E_USER_WARNING);
restore_error_handler();
eq(count(Api::$warnings), 1, 'the handler notes a warning and ignores a hushed one');
eq(str_starts_with(Api::$warnings[0], 'Warning: something odd (api.test.php:'), true, 'as described');
eq($logged, ['xe-web: ' . Api::$warnings[0]], 'and logs it');
Api::$warnings = [];

echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
