<?php

final class logArchive
{
    private const FOLDERS = [
        'archive' => 'loghogBackupArchiveLogs',
        'history' => 'loghogBackupHistoryLogs',
    ];

    public static function type($value): ?string
    {
        return match ($value) {
            'archive', 'tmp/loghogBackupArchiveLogs/' => 'archive',
            'history', 'temp', 'tmp', 'tmp/loghogBackupHistoryLogs/' => 'history',
            default => null,
        };
    }

    public static function directory(string $type, bool $create = false): ?string
    {
        $root = __DIR__.'/../../../tmp';
        $folder = $root.'/'.self::FOLDERS[$type];
        if (is_link($root) || is_link($folder)) {
            return null;
        }
        if ($create && !is_dir($folder)) {
            @mkdir($folder, 0750);
        }
        return is_dir($folder) && !is_link($folder) ? (realpath($folder) ?: null) : null;
    }

    public static function entry(string $directory, $name): ?string
    {
        if (!is_string($name) || strpbrk($name, "/\\\0") !== false
            || (DIRECTORY_SEPARATOR === '\\' && str_contains($name, ':'))
            || !preg_match('/\ABackup.+\.(?:json|php)(?:-\d{4}(?:-\d{2}){5}(?:-[0-9a-f]+)?)?\z/su', $name)) {
            return null;
        }
        $entry = $directory.DIRECTORY_SEPARATOR.$name;
        return !is_link($entry) && is_file($entry) ? $entry : null;
    }

    public static function names(string $directory): array
    {
        return array_values(array_filter(@scandir($directory) ?: [], static function ($name) use ($directory) {
            return self::entry($directory, $name) !== null;
        }));
    }

    public static function content($data)
    {
        if (is_string($data)) {
            return htmlspecialchars($data, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
        }
        if (is_array($data) && array_is_list($data)) {
            return array_map(static function ($line) {
                if (!is_string($line)) {
                    throw new UnexpectedValueException('Invalid saved log line');
                }
                return self::content($line);
            }, $data);
        }
        throw new UnexpectedValueException('Invalid saved log content');
    }

    public static function read(string $entry)
    {
        $source = @file_get_contents($entry);
        if ($source === false) {
            throw new RuntimeException('Could not read saved log');
        }
        if (preg_match('/\.php(?:-\d{4}(?:-\d{2}){5}(?:-[0-9a-f]+)?)?\z/', basename($entry))) {
            // Older Log-Hog versions wrote JSON inside a PHP assignment.
            if (preg_match('/\A<\?php\s+\$logData\s*=\s*(.*?)\s*;\s*(?:\?>)?\s*\z/s', $source, $match)) {
                try {
                    return self::content(json_decode($match[1], true, 8, JSON_THROW_ON_ERROR));
                } catch (JsonException) {
                    // Accept literal PHP arrays and strings used by older or hand-written archives.
                }
            }
            return self::content((new legacySettingsReader($source))->read(['logData'])['logData']);
        }
        return self::content(json_decode($source, true, 8, JSON_THROW_ON_ERROR));
    }

    public static function save(string $directory, string $key, $data, ?int $limit): bool
    {
        $key = str_replace(['/', '\\'], '_DIR_', $key);
        if ($key === '' || str_contains($key, "\0") || !preg_match('//u', $key)) {
            return false;
        }
        if (strlen($key) > 200) {
            preg_match('/\A.{32}/su', $key, $prefix);
            $key = $prefix[0].'-'.hash('sha256', $key);
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            $key = str_replace(':', '_', $key);
        }
        $prefix = 'Backup'.$key.'.json-';
        $suffix = (new DateTimeImmutable())->format('Y-m-d-H-i-s-u').bin2hex(random_bytes(5));
        $destination = $directory.'/'.$prefix.$suffix;
        $json = json_encode(self::content($data), JSON_THROW_ON_ERROR);
        $lock = self::lock($directory);
        $pending = $directory.'/.archive-'.$suffix;
        try {
            $stream = @fopen($pending, 'xb');
            if ($stream === false) {
                return false;
            }
            $written = fwrite($stream, $json);
            $closed = fclose($stream);
            if (!$closed || $written !== strlen($json) || !@rename($pending, $destination)) {
                @unlink($pending);
                return false;
            }
            if ($limit !== null) {
                $older = array_filter(self::names($directory), static function ($name) use ($prefix, $destination) {
                    return str_starts_with($name, $prefix) && $name !== basename($destination);
                });
                rsort($older, SORT_STRING);
                foreach (array_slice($older, max(0, $limit - 1)) as $name) {
                    if (!self::delete($directory, $name)) {
                        return false;
                    }
                }
            }
            return true;
        } finally {
            fclose($lock);
        }
    }

    public static function delete(string $directory, $name): bool
    {
        $entry = self::entry($directory, $name);
        return $entry !== null && @unlink($entry);
    }

    public static function lock(string $directory)
    {
        $path = $directory.'/.archive-lock';
        $stream = is_link($path) ? false : @fopen($path, 'c');
        if ($stream === false || !flock($stream, LOCK_EX)) {
            throw new RuntimeException('Could not lock saved logs');
        }
        return $stream;
    }
}
