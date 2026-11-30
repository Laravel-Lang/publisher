<?php

declare(strict_types=1);

namespace LaravelLang\Publisher;

use LaravelLang\Exceptions\InvalidTranslationPathException;

use function basename;
use function clearstatcache;
use function dirname;
use function explode;
use function in_array;
use function is_dir;
use function is_link;
use function lstat;
use function pathinfo;
use function preg_match;
use function realpath;
use function rtrim;
use function str_contains;
use function str_replace;
use function strcasecmp;
use function strtolower;

/** @internal */
class TranslationPath
{
    public static function validateMapping(string $source, string $target): void
    {
        static::validateRelative($source);
        static::validateRelative($target);

        $format = strtolower(pathinfo($source, PATHINFO_EXTENSION));

        if (! in_array($format, ['json', 'php'], true)) {
            throw InvalidTranslationPathException::invalid($source);
        }

        if (! str_contains($target, '{locale}') || strtolower(pathinfo($target, PATHINFO_EXTENSION)) !== $format) {
            throw InvalidTranslationPathException::invalid($target);
        }
    }

    public static function within(string $root, string $relative): string
    {
        static::validateRelative($relative);
        static::validateRoot($root);

        $path = rtrim($root, '/\\');

        foreach (explode('/', $relative) as $segment) {
            $path .= '/' . $segment;

            if (static::isLink($path)) {
                throw InvalidTranslationPathException::linked($path);
            }
        }

        return $path;
    }

    public static function validateRoot(string $root): void
    {
        if (static::isLink($root)) {
            throw InvalidTranslationPathException::linked($root);
        }

        if (@lstat($root) !== false && ! is_dir($root)) {
            throw InvalidTranslationPathException::invalid($root);
        }
    }

    public static function isLink(string $path): bool
    {
        clearstatcache(true, $path);

        if (is_link($path)) {
            return true;
        }

        // NTFS junctions can resolve to a different path even when is_link() is false.
        $parent = realpath(dirname($path));
        $target = realpath($path);

        if ($parent === false || $target === false) {
            return false;
        }

        $expected = rtrim(str_replace('\\', '/', $parent), '/') . '/' . basename($path);
        $actual   = str_replace('\\', '/', $target);

        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($actual, $expected) !== 0 : $actual !== $expected;
    }

    protected static function validateRelative(string $path): void
    {
        if (preg_match('~[\x00-\x1f\x7f\\\\:<>"|?*]|(?:^|/)(?:/|$)|[. ](?:/|$)~', $path) === 1) {
            throw InvalidTranslationPathException::invalid($path);
        }

        foreach (explode('/', $path) as $segment) {
            if (preg_match('/^(?:con|prn|aux|nul|com[1-9¹²³]|lpt[1-9¹²³]|conin\$|conout\$) *(?:\.|$)/iu', $segment) !== 0) {
                throw InvalidTranslationPathException::invalid($path);
            }
        }
    }
}
