<?php

declare(strict_types=1);

namespace LaravelLang\Publisher;

use LaravelLang\Exceptions\InvalidTranslationPathException;
use LaravelLang\Exceptions\SourcePathException;
use LaravelLang\Filesystem\Filesystem;
use LaravelLang\Filesystem\ProjectPath;

use function explode;
use function in_array;
use function is_dir;
use function lstat;
use function pathinfo;
use function preg_match;
use function rtrim;
use function str_contains;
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

        static::validateProject($path, $root);

        return $path;
    }

    public static function validateRoot(string $root): void
    {
        static::validateProject($root);

        if (static::isLink($root)) {
            throw InvalidTranslationPathException::linked($root);
        }

        if (@lstat($root) !== false && ! is_dir($root)) {
            throw InvalidTranslationPathException::invalid($root);
        }
    }

    public static function validateProject(string $path, ?string $within = null): void
    {
        try {
            (new ProjectPath)->resolve($path, $within);
        } catch (SourcePathException) {
            throw InvalidTranslationPathException::invalid($path);
        }
    }

    public static function isLink(string $path): bool
    {
        return Filesystem::isLink($path);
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
