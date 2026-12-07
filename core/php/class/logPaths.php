<?php

final class logPaths
{
    public static function roots(): array
    {
        static $roots;
        if ($roots === null) {
            $roots = [];
            $configured = getenv('LOGHOG_LOG_ROOTS');
            foreach (explode(PATH_SEPARATOR, $configured === false ? '/var/www/logs' : $configured) as $path) {
                $resolved = self::absolutePath(trim($path));
                if ($resolved !== null && is_dir($resolved) && dirname($resolved) !== $resolved) {
                    $roots[$resolved] = $resolved;
                }
            }
        }
        return array_values($roots);
    }

    public static function resolve($path): ?string
    {
        $resolved = self::absolutePath($path);
        if ($resolved === null) {
            return null;
        }
        foreach (self::roots() as $root) {
            $candidate = $resolved;
            if (DIRECTORY_SEPARATOR === '\\') {
                $root = strtolower($root);
                $candidate = strtolower($candidate);
            }
            if ($candidate === $root || str_starts_with($candidate, $root.DIRECTORY_SEPARATOR)) {
                return $resolved;
            }
        }
        return null;
    }

    public static function file($path): ?string
    {
        $resolved = self::resolve($path);
        return $resolved !== null && is_file($resolved) ? $resolved : null;
    }

    public static function deleteFile(string $path): bool
    {
        $parent = self::resolve(dirname($path));
        if ($parent === null) {
            return false;
        }
        $entry = $parent.DIRECTORY_SEPARATOR.basename($path);
        return self::file($entry) !== null && @unlink($entry);
    }

    private static function absolutePath($path): ?string
    {
        if (!is_string($path) || str_contains($path, "\0")) {
            return null;
        }
        $absolute = DIRECTORY_SEPARATOR === '\\'
            ? preg_match('~\A[A-Za-z]:[\\\\/]~', $path)
            : str_starts_with($path, '/');
        if (!$absolute) {
            return null;
        }
        clearstatcache(true);
        $resolved = realpath($path);
        return $resolved === false ? null : $resolved;
    }
}
