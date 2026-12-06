<?php

declare(strict_types=1);

namespace LaravelLang\Publisher;

use Closure;
use Illuminate\Filesystem\Filesystem;
use LaravelLang\Exceptions\DirectoryOperationException;
use LaravelLang\Exceptions\FileWriteException;
use LaravelLang\Exceptions\InvalidTranslationPathException;
use LaravelLang\Exceptions\TranslationRollbackException;
use LaravelLang\Filesystem\FileWriter;
use Throwable;

use function array_key_exists;
use function array_reverse;
use function basename;
use function chmod;
use function clearstatcache;
use function dirname;
use function fileperms;
use function filesize;
use function is_dir;
use function is_file;
use function lang_path;
use function lstat;
use function realpath;
use function rename;
use function rmdir;
use function rtrim;
use function stat;

/** @internal */
class TranslationPublication
{
    /** @var array<string, array{relative: string, file: string|null}> */
    protected array $backups = [];

    /** @var array<string, array{dev: int, ino: int, mtime: int, size: int}|false> */
    protected array $published = [];

    /** @var array<string, string> */
    protected array $directories = [];

    public function __construct(protected Filesystem $filesystem) {}

    public function createLocale(string $locale): void
    {
        $this->ensureDirectory(TranslationPath::within(lang_path(), $locale));
    }

    /** @param Closure(string): void $write */
    public function write(string $relative, Closure $write): void
    {
        $path = TranslationPath::within(lang_path(), $relative);

        $this->ensureDirectory(dirname($path));

        $directory = realpath(dirname($path));

        if ($directory === false) {
            throw FileWriteException::forPath($path);
        }

        $key = realpath($path) ?: rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($path);
        $this->backups[$key] ??= ['relative' => $relative, 'file' => $this->backup($path)];

        $write($path);

        clearstatcache(true, $path);
        $this->published[$key] = @stat($path);
    }

    public function commit(): void
    {
        foreach ($this->backups as ['file' => $backup]) {
            if ($backup !== null) {
                $this->filesystem->delete($backup);
            }
        }
    }

    public function rollback(?Throwable $cause = null): void
    {
        $failed = [];

        foreach (array_reverse($this->backups, preserve_keys: true) as $key => ['relative' => $relative, 'file' => $backup]) {
            if (! array_key_exists($key, $this->published)) {
                if ($backup !== null) {
                    $this->filesystem->delete($backup);
                }

                continue;
            }

            try {
                $path     = TranslationPath::within(lang_path(), $relative);
                $resolved = realpath($path);
                $expected = $this->published[$key];
                $actual   = @stat($path);

                $unchanged = $resolved === $key
                    && $actual   !== false
                    && $expected !== false
                    && $actual['dev']   === $expected['dev']
                    && $actual['ino']   === $expected['ino']
                    && $actual['mtime'] === $expected['mtime']
                    && $actual['size']  === $expected['size'];

                if (! $unchanged || ! ($backup === null ? $this->filesystem->delete($key) : @rename($backup, $key))) {
                    $failed[] = $backup === null ? $path : "$path (backup: $backup)";
                }
            } catch (InvalidTranslationPathException $exception) {
                $failed[] = $backup === null ? $exception->getMessage() : "$relative (backup: $backup)";
            }
        }

        foreach (array_reverse($this->directories, preserve_keys: true) as $path => $original) {
            clearstatcache(true, $path);

            if (realpath($path) === $original && ! TranslationPath::isLink($path) && ! @rmdir($path)) {
                $failed[] = $path;
            }
        }

        if ($failed !== []) {
            throw new TranslationRollbackException($failed, $cause);
        }
    }

    protected function ensureDirectory(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        $parent = dirname($path);

        if ($parent === $path || @lstat($path) !== false) {
            throw DirectoryOperationException::forCreation($path);
        }

        $this->ensureDirectory($parent);

        if ($this->filesystem->makeDirectory($path, 0o755, false, true)) {
            $this->directories[$path] = realpath($path) ?: $path;
        } elseif (! is_dir($path)) {
            throw DirectoryOperationException::forCreation($path);
        }
    }

    protected function backup(string $path): ?string
    {
        if (@lstat($path) === false) {
            return null;
        }

        $directory = realpath(dirname($path));
        $temporary = $directory !== false && is_file($path) ? FileWriter::createTemporaryFile($directory) : false;

        if ($temporary === false) {
            throw FileWriteException::forPath($path);
        }

        $mode = @fileperms($path);
        $size = @filesize($path);

        if ($size === false || ! @$this->filesystem->copy($path, $temporary) || @filesize($temporary) !== $size
                            || (PHP_OS_FAMILY !== 'Windows' && ($mode === false || ! @chmod($temporary, $mode & 0o777)))) {
            $this->filesystem->delete($temporary);

            throw FileWriteException::forPath($path);
        }

        return $temporary;
    }
}
