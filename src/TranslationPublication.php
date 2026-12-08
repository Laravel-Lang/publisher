<?php

declare(strict_types=1);

namespace LaravelLang\Publisher;

use Closure;
use Illuminate\Filesystem\Filesystem;
use LaravelLang\Exceptions\DirectoryOperationException;
use LaravelLang\Exceptions\FileWriteException;
use LaravelLang\Exceptions\InvalidTranslationPathException;
use LaravelLang\Exceptions\TranslationRollbackException;
use LaravelLang\Filesystem\Filesystem as ProjectFilesystem;
use LaravelLang\Filesystem\FileWriter;
use LaravelLang\Filesystem\ProjectPath;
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

    public function __construct(
        protected Filesystem $filesystem,
        protected ProjectFilesystem $projectFilesystem,
        protected ProjectPath $paths = new ProjectPath,
    ) {}

    public function validateLocale(string $locale): void
    {
        TranslationPath::within($this->projectFilesystem->langPath(), $locale);
    }

    public function createLocale(string $locale): void
    {
        $root = $this->projectFilesystem->langPath();
        $this->ensureDirectory(TranslationPath::within($root, $locale), $root);
    }

    /** @param Closure(string): void $write */
    public function write(string $relative, Closure $write): void
    {
        $root = $this->projectFilesystem->langPath();
        $path = TranslationPath::within($root, $relative);

        $this->ensureDirectory(dirname($path), $root);

        $path      = TranslationPath::within($root, $relative);
        $directory = realpath(dirname($path));

        if ($directory === false) {
            throw FileWriteException::forPath($path);
        }

        $key = realpath($path) ?: rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($path);
        $this->backups[$key] ??= ['relative' => $relative, 'file' => $this->backup($relative)];

        $write(TranslationPath::within($root, $relative));

        TranslationPath::within($root, $relative);
        clearstatcache(true, $path);
        $this->published[$key] = @stat($path);
    }

    public function commit(): void
    {
        foreach ($this->backups as ['relative' => $relative, 'file' => $backup]) {
            if ($backup !== null) {
                $this->filesystem->delete($this->validateBackup($relative, $backup));
            }
        }
    }

    public function rollback(?Throwable $cause = null): void
    {
        $failed = [];

        foreach (array_reverse($this->backups, preserve_keys: true) as $key => ['relative' => $relative, 'file' => $backup]) {
            try {
                if (! array_key_exists($key, $this->published)) {
                    if ($backup !== null) {
                        $this->filesystem->delete($this->validateBackup($relative, $backup));
                    }

                    continue;
                }

                $path     = TranslationPath::within($this->projectFilesystem->langPath(), $relative);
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

                if (! $unchanged || ! $this->restore($relative, $key, $backup)) {
                    $failed[] = $backup === null ? $path : "$path (backup: $backup)";
                }
            } catch (InvalidTranslationPathException $exception) {
                $failed[] = $backup === null ? $exception->getMessage() : "$relative (backup: $backup)";
            }
        }

        foreach (array_reverse($this->directories, preserve_keys: true) as $path => $original) {
            try {
                TranslationPath::validateProject($path);
            } catch (InvalidTranslationPathException) {
                $failed[] = $path;

                continue;
            }

            clearstatcache(true, $path);

            if (realpath($path) === $original && ! TranslationPath::isLink($path) && ! @rmdir($path)) {
                $failed[] = $path;
            }
        }

        if ($failed !== []) {
            throw new TranslationRollbackException($failed, $cause);
        }
    }

    protected function restore(string $relative, string $target, ?string $backup): bool
    {
        TranslationPath::validateProject($target, $this->projectFilesystem->langPath());

        return $backup === null
            ? $this->filesystem->delete($target)
            : @rename($this->validateBackup($relative, $backup), $target);
    }

    protected function ensureDirectory(string $path, ?string $within): void
    {
        TranslationPath::validateProject($path, $within);

        if (is_dir($path)) {
            return;
        }

        $parent = dirname($path);

        if ($parent === $path || @lstat($path) !== false) {
            throw DirectoryOperationException::forCreation($path);
        }

        $isScopeRoot = $within !== null && rtrim($within, '/\\') === rtrim($path, '/\\');
        $this->ensureDirectory($parent, $isScopeRoot ? null : $within);
        TranslationPath::validateProject($path, $within);

        if ($this->filesystem->makeDirectory($path, 0o755, false, true)) {
            TranslationPath::validateProject($path, $within);
            $this->directories[$path] = realpath($path) ?: $path;
        } elseif (! is_dir($path)) {
            throw DirectoryOperationException::forCreation($path);
        }
    }

    protected function backup(string $relative): ?string
    {
        $path = TranslationPath::within($this->projectFilesystem->langPath(), $relative);

        if (@lstat($path) === false) {
            return null;
        }

        $directory = realpath(dirname($path));
        $temporary = $directory !== false && is_file($path) ? FileWriter::createTemporaryFile($directory, $this->paths) : false;

        if ($temporary === false) {
            throw FileWriteException::forPath($path);
        }

        $complete = false;
        try {
            $mode = @fileperms($path);
            $size = @filesize($path);
            $this->validateBackup($relative, $temporary);

            if ($size === false || ! @$this->filesystem->copy($path, $temporary)) {
                throw FileWriteException::forPath($path);
            }

            $this->validateBackup($relative, $temporary);
            if (@filesize($temporary) !== $size
                || (PHP_OS_FAMILY !== 'Windows' && ($mode === false || ! @chmod($temporary, $mode & 0o777)))) {
                throw FileWriteException::forPath($path);
            }

            $complete = true;
        } finally {
            if (! $complete) {
                $this->filesystem->delete($this->validateBackup($relative, $temporary));
            }
        }

        return $temporary;
    }

    protected function validateBackup(string $relative, string $backup): string
    {
        $parent = dirname($relative);
        $path   = TranslationPath::within($this->projectFilesystem->langPath(), ($parent === '.' ? '' : "$parent/") . basename($backup));

        TranslationPath::validateProject($backup, $this->projectFilesystem->langPath());

        if (realpath($path) !== realpath($backup)) {
            throw InvalidTranslationPathException::invalid($backup);
        }

        return $backup;
    }
}
