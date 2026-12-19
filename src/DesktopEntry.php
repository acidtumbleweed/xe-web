<?php

namespace App;

/**
 * A site's place in the applications menu: ~/.local/share/applications/<class>.desktop (Exec = xe-web's installed
 * command with --profile=<slug>, or the site's browser in app mode; StartupWMClass = the class the site's windows
 * get, so the dock groups them under this entry) and its icon in the hicolor theme, the way phpxe-desktop installs
 * an app's own.
 */
final class DesktopEntry
{
    public function __construct(private string $applications, private string $icons)
    {
    }

    public static function Make(): self
    {
        $share = getenv('XDG_DATA_HOME') ?: rtrim((string)getenv('HOME'), '/') . '/.local/share';
        return new self("$share/applications", "$share/icons/hicolor");
    }

    public function Exists(string $class): bool
    {
        return is_file($this->File($class));
    }

    public function File(string $class): string
    {
        return "{$this->applications}/$class.desktop";
    }

    /**
     * Writes the entry and the icon ($iconPng = a PNG file, square; none = no Icon line). $argv is what starts the
     * site: xe-web's installed command with --profile=<slug>, or a browser with its app-window arguments.
     */
    public function Write(array $site, string $class, array $argv, ?string $iconPng): void
    {
        $field = fn(string $s) => trim(str_replace(["\n", "\r"], ' ', $s));
        $lines = [
            '[Desktop Entry]',
            'Type=Application',
            'Name=' . $field($site['name']),
            'Comment=' . $field($site['description'] !== '' ? $site['description'] : $site['host']),
            'Exec=' . self::Exec($argv),
            'Terminal=false',
            'StartupWMClass=' . $class,
            'Categories=Network;',
            'X-Xe-Web-Site=' . $field($site['url']),
        ];
        $this->DropIcons($class);
        if ($iconPng !== null && ($size = getimagesize($iconPng)) && $size[0] > 0)
        {
            $n = $size[0];
            $to = "{$this->icons}/{$n}x{$n}/apps/$class.png";
            if (!is_dir(dirname($to)))
                mkdir(dirname($to), 0775, true);
            copy($iconPng, $to);
            array_splice($lines, 5, 0, ["Icon=$class"]);
        }
        if (!is_dir($this->applications))
            mkdir($this->applications, 0775, true);
        $file = $this->File($class);
        file_put_contents("$file.tmp", implode("\n", $lines) . "\n");
        chmod("$file.tmp", 0755);
        rename("$file.tmp", $file);
        $this->Refresh();
    }

    public function Delete(string $class): void
    {
        @unlink($this->File($class));
        $this->DropIcons($class);
        $this->Refresh();
    }

    private function DropIcons(string $class): void
    {
        foreach (glob("{$this->icons}/*/apps/" . $class . '.png') ?: [] as $f)
            @unlink($f);
    }

    /** Tells the desktop about the change (quietly; nothing happens without the tools). */
    private function Refresh(): void
    {
        foreach ([['update-desktop-database', $this->applications], ['gtk-update-icon-cache', '-q', '-t', '-f', $this->icons]] as $argv)
        {
            $null = ['file', '/dev/null', 'w'];
            $p = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => $null, 2 => $null], $pipes);
            if (is_resource($p))
                proc_close($p);
        }
    }

    /** An Exec line: the program quoted (as phpxe-desktop writes it), the arguments as they are when they're plain, else quoted too. */
    public static function Exec(array $argv): string
    {
        $out = [];
        foreach (array_values($argv) as $i => $a)
            $out[] = $i > 0 && preg_match('~^[A-Za-z0-9_@+=:,./-]+$~', $a) ? $a : self::Quote($a);
        return implode(' ', $out);
    }

    /** A program path in an Exec line, as phpxe-desktop writes it: quoted, with " ` $ \ escaped and % doubled, then the .desktop escaping of \. */
    public static function Quote(string $path): string
    {
        $out = '"';
        foreach (mb_str_split($path) as $c)
        {
            if (in_array($c, ['"', '`', '$', '\\'], true))
                $out .= '\\';
            if ($c === '%')
                $out .= '%';
            $out .= $c;
        }
        return str_replace('\\', '\\\\', $out . '"');
    }
}
