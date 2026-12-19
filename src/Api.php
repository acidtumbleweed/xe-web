<?php

namespace App;

/**
 * Keeps the JSON API's answers JSON whatever PHP has to say. The bundled PHP runs without a php.ini, so it prints
 * errors into the output: a warning would come before the answer and a fatal error instead of it, and the page would
 * read a 200 that isn't JSON. Guard() buffers the output, turns warnings into log lines (the server's stderr: the
 * launcher's php.log) that also ride along in the answer as `warnings`, and makes a fatal error a 500 saying what
 * happened; Json() writes an answer that no stray byte can spoil.
 */
final class Api
{
    public const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
    /** What the API should have for decoding images: GD keeps a big picture uncompressed. */
    public const MEMORY = '256M';

    /** The warnings PHP raised while answering ("Warning: … (File.php:12)"). */
    public static array $warnings = [];
    /** Where a warning is written (error_log: the server's log); tests replace it. */
    public static $log = 'error_log';

    /** Buffers the output and takes over PHP's errors for the rest of the request. */
    public static function Guard(): void
    {
        ini_set('display_errors', '0');
        ini_set('html_errors', '0');
        ini_set('log_errors', '1');
        $limit = self::Bytes((string)ini_get('memory_limit'));
        if ($limit >= 0 && $limit < self::Bytes(self::MEMORY))
            ini_set('memory_limit', self::MEMORY);
        ob_start();
        set_error_handler([self::class, 'Warning']);
        register_shutdown_function([self::class, 'Shutdown']);
    }

    /** PHP's error handler: a warning, notice or deprecation is noted and logged, never printed; one hushed with @ is ignored, as PHP would. */
    public static function Warning(int $level, string $message, string $file = '', int $line = 0): bool
    {
        if (!(error_reporting() & $level))
            return true;
        $note = self::Describe($level, $message, $file, $line);
        self::$warnings[] = $note;
        (self::$log)("xe-web: $note");
        return true;
    }

    /** After a fatal error, which nothing else gets to answer: whatever was printed goes, for a 500 that says what stopped PHP. */
    public static function Shutdown(): void
    {
        $e = error_get_last();
        if ($e === null || !($e['type'] & self::FATAL))
            return;
        while (ob_get_level() > 0)
            ob_end_clean();
        if (!headers_sent())
            http_response_code(500);
        echo json_encode(['error' => 'PHP stopped: ' . self::Describe($e['type'], $e['message'], $e['file'], $e['line'])], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** "Warning: the message (File.php:12)". */
    public static function Describe(int $level, string $message, string $file = '', int $line = 0): string
    {
        $kind = match (true)
        {
            ($level & self::FATAL) !== 0 => 'Fatal error',
            $level === E_WARNING || $level === E_USER_WARNING => 'Warning',
            $level === E_NOTICE || $level === E_USER_NOTICE => 'Notice',
            $level === E_DEPRECATED || $level === E_USER_DEPRECATED => 'Deprecated',
            default => 'Error',
        };
        return "$kind: $message" . ($file !== '' ? ' (' . basename($file) . ":$line)" : '');
    }

    /** An exception that got out: its class, message and place, for the answer. */
    public static function Thrown(\Throwable $e): string
    {
        return 'PHP stopped: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
    }

    /**
     * The answer as [status, JSON]: a string with bytes that aren't UTF-8 has them substituted rather than failing
     * the whole answer, and an answer that still can't be written is a 500 saying so. The warnings noted so far ride
     * along in a good answer as `warnings`.
     * @return array{int, string}
     */
    public static function Json(array $answer, int $status = 200): array
    {
        if ($status < 400 && self::$warnings !== [])
            $answer['warnings'] = self::$warnings;
        $json = json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false)
            return [500, (string)json_encode(['error' => 'The answer couldn\'t be written as JSON: ' . json_last_error_msg()])];
        return [$status, $json];
    }

    /** Sends an answer; anything printed before it (nothing, normally) is dropped. */
    public static function Send(array $answer, int $status = 200): void
    {
        [$status, $json] = self::Json($answer, $status);
        if (ob_get_level() > 0)
            ob_clean();
        http_response_code($status);
        echo $json;
    }

    /** A php.ini size ("128M", "1G", "-1" = no limit → -1) in bytes. */
    public static function Bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1')
            return -1;
        $n = (int)$value;
        return match (strtoupper(substr($value, -1)))
        {
            'G' => $n << 30,
            'M' => $n << 20,
            'K' => $n << 10,
            default => $n,
        };
    }
}
