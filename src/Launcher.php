<?php

namespace App;

/**
 * Starting a site: xe-web's own file (Desktop::AppFile(), PHPXE_APP_FILE) with --profile=<slug>, which phpxe-desktop
 * runs as a separate instance (its own windows, storage and WM class); a second start of a running profile goes to its
 * window. Programs (xe-web itself, or a site's browser: Run()) are argv lists (never a shell), started on their own
 * (setsid) in an environment without this run's PHPXE_* variables. While developing (`phpxe-desktop run`, no file) it runs the tool on the project instead.
 * Tests set $runner = fn(array $argv): bool.
 */
final class Launcher
{
    public static ?\Closure $runner = null;

    public function __construct(private string $id, private ?string $file, private ?string $tool, private ?string $project, private bool $dev)
    {
    }

    public static function Make(): self
    {
        $file = (string)getenv('PHPXE_APP_FILE');
        $tool = (string)getenv('PHPXE_DESKTOP_COMMAND');
        return new self((string)getenv('PHPXE_APP_ID') ?: 'com.acidtumbleweed.xeweb', $file !== '' ? $file : null, $tool !== '' ? $tool : 'phpxe-desktop', (string)getenv('PHPXE_APP_ROOT') ?: null, getenv('PHPXE_DEV') === '1');
    }

    /** The installed command people's menu entries run (xe-web in ~/.local/bin), else the app's file; null while developing. */
    public function Command(): ?string
    {
        $share = getenv('XDG_DATA_HOME') ?: rtrim((string)getenv('HOME'), '/') . '/.local/share';
        foreach (["$share/phpxe-desktop/apps/{$this->id}/installed.json", "/opt/phpxe-desktop/{$this->id}/installed.json"] as $json)
        {
            $rec = is_file($json) ? json_decode((string)file_get_contents($json), true) : null;
            $command = (string)($rec['command'] ?? '');
            if ($command === '')
                continue;
            $bin = str_starts_with($json, '/opt/') ? '/usr/local/bin' : rtrim((string)getenv('HOME'), '/') . '/.local/bin';
            $path = str_contains($command, '/') ? $command : "$bin/$command";
            if (is_file($path) || is_link($path))
                return $path;
        }
        return $this->file;
    }

    /** How to start this app with $profile (null = the plain app), at $page (a path of the app) when given; null when there's no way. */
    public function Argv(?string $profile, ?string $page = null): ?array
    {
        $own = [];
        if ($profile !== null)
            $own[] = "--profile=$profile";
        if ($page !== null)
            $own[] = "--page=$page";
        if ($this->file !== null)
            return [$this->file, ...$own];
        if ($this->project !== null && $this->tool !== null && !str_starts_with($this->project, 'phar://'))
            return [$this->tool, 'run', $this->project, '--', ...$own];
        return null;
    }

    /** Starts it on its own (it outlives this request). Throws when it can't. */
    public function Start(?string $profile, ?string $page = null): void
    {
        $argv = $this->Argv($profile, $page);
        if ($argv === null)
            throw new \RuntimeException('xe-web doesn\'t know its own file here, so it can\'t start a site. Run the built app (or install it).');
        $this->Run($argv);
    }

    /** Starts any program (an argv list, never a shell) on its own: detached, without this run's PHPXE_* variables. Throws when it can't. */
    public function Run(array $argv): void
    {
        if (self::$runner)
        {
            if (!(self::$runner)($argv))
                throw new \RuntimeException('It couldn\'t be started.');
            return;
        }
        $env = [];
        foreach (getenv() as $k => $v)
            if (!str_starts_with((string)$k, 'PHPXE_'))
                $env[$k] = $v;
        $setsid = is_executable('/usr/bin/setsid') ? '/usr/bin/setsid' : (is_executable('/bin/setsid') ? '/bin/setsid' : null);
        $full = $setsid !== null ? [$setsid, '-f', ...$argv] : $argv;
        $null = ['file', '/dev/null', 'r+'];
        $p = @proc_open($full, [0 => $null, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $env);
        if (!is_resource($p))
            throw new \RuntimeException('It couldn\'t be started.');
        if ($setsid !== null)
            proc_close($p);
    }

    /** Is that profile (null = the plain app) running now (its control socket answers)? */
    public function Running(?string $profile): bool
    {
        return $this->Send($profile, null) !== null;
    }

    /** Brings a running profile's window forward (phpxe-desktop's app.activate, which needs no token). False when it isn't running. */
    public function Activate(?string $profile): bool
    {
        return $this->Send($profile, ['cmd' => 'app.activate', 'args' => ['args' => []]]) !== null;
    }

    /** The control socket of a profile of this app, or of the app itself (phpxe-desktop's control_path: FNV-1a of "<id>@<profile>" or the id, in the runtime dir). */
    public function ControlPath(?string $profile): string
    {
        $dir = getenv('XDG_RUNTIME_DIR') ? rtrim((string)getenv('XDG_RUNTIME_DIR'), '/') . '/phpxe-desktop' : sys_get_temp_dir() . '/phpxe-desktop-' . (function_exists('posix_getuid') ? posix_getuid() : getmyuid());
        $name = $profile === null ? $this->id : "{$this->id}@$profile";
        $h = -3750763034362895579; // 0xcbf29ce484222325, which PHP would read as a float
        foreach (unpack('C*', $name) as $b)
            $h = self::FnvStep($h ^ $b);
        $low = $h & 0xffffffffffff;
        return sprintf('%s/%012x%s.sock', $dir, $low, $this->dev ? '-dev' : '');
    }

    /** Opens the profile's socket and, with a message, sends it and reads the reply; null when it isn't running or doesn't answer. */
    private function Send(?string $profile, ?array $message): ?array
    {
        $path = $this->ControlPath($profile);
        if (!file_exists($path))
            return null;
        $conn = @stream_socket_client('unix://' . $path, $code, $error, 2);
        if ($conn === false)
            return null;
        if ($message === null)
        {
            fclose($conn);
            return [];
        }
        stream_set_timeout($conn, 10);
        @fwrite($conn, json_encode($message, JSON_UNESCAPED_SLASHES) . "\n");
        $line = fgets($conn);
        fclose($conn);
        $reply = is_string($line) ? json_decode($line, true) : null;
        return is_array($reply) && !empty($reply['ok']) ? $reply : null;
    }

    /** One FNV-1a step: h × the 64-bit prime (2^40 + 0x1b3) mod 2^64, on PHP's signed ints (an overflowing + becomes a float, so the halves are added by hand). */
    private static function FnvStep(int $h): int
    {
        $lo = $h & 0xffffffff;
        $hi = ($h >> 32) & 0xffffffff;
        $times = self::Add64($lo * 0x1b3, (($hi * 0x1b3) & 0xffffffff) << 32);
        return self::Add64($h << 40, $times);
    }

    /** (a + b) mod 2^64. */
    private static function Add64(int $a, int $b): int
    {
        $lo = ($a & 0xffffffff) + ($b & 0xffffffff);
        $hi = (($a >> 32) & 0xffffffff) + (($b >> 32) & 0xffffffff) + ($lo >> 32);
        return (($hi & 0xffffffff) << 32) | ($lo & 0xffffffff);
    }
}
