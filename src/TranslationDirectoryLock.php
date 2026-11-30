<?php

declare(strict_types=1);

namespace LaravelLang\Publisher;

use Closure;
use LaravelLang\Exceptions\FileWriteException;

use function fclose;
use function flock;
use function fopen;
use function fstat;
use function is_dir;
use function is_file;
use function lang_path;
use function lstat;
use function mkdir;

/** @internal */
class TranslationDirectoryLock
{
    protected bool $held = false;

    /** @param Closure(): int $command */
    public function run(Closure $command): int
    {
        if ($this->held) {
            return $command();
        }

        $root = lang_path();
        TranslationPath::validateRoot($root);

        if (! is_dir($root) && ! @mkdir($root, 0o755, true) && ! is_dir($root)) {
            throw FileWriteException::forDirectory($root);
        }

        $path = TranslationPath::within($root, '.mona-publisher.lock');
        $file = @lstat($path) === false || is_file($path) ? @fopen($path, 'c+b') : false;

        if ($file === false) {
            throw FileWriteException::forLock($path);
        }

        try {
            if (! @flock($file, LOCK_EX)) {
                throw FileWriteException::forLock($path);
            }

            TranslationPath::within($root, '.mona-publisher.lock');
            $opened  = fstat($file);
            $current = @lstat($path);

            if ($opened === false || $current === false || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']) {
                throw FileWriteException::forLock($path);
            }

            $this->held = true;

            return $command();
        } finally {
            $this->held = false;
            // Keep the lock file so waiting processes retain the same filesystem entry.
            fclose($file);
        }
    }
}
