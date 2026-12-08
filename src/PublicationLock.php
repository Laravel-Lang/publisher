<?php

declare(strict_types=1);

namespace LaravelLang\Publisher;

use Closure;
use LaravelLang\Exceptions\DirectoryOperationException;
use LaravelLang\Exceptions\InvalidTranslationPathException;
use LaravelLang\Filesystem\DirectoryLock;
use LaravelLang\Filesystem\DirectoryRemoval;
use LaravelLang\Filesystem\Filesystem;

use function dirname;
use function is_dir;
use function storage_path;

/** @internal */
final class PublicationLock
{
    /** @var array<string, DirectoryLock> */
    protected array $locks = [];

    public function __construct(
        protected readonly DirectoryRemoval $removal,
        protected readonly Filesystem $filesystem,
    ) {}

    /** @param Closure(): int $command */
    public function run(Closure $command): int
    {
        $root = $this->filesystem->langPath();

        try {
            TranslationPath::validateRoot($root);
        } catch (InvalidTranslationPathException $exception) {
            $parent = dirname($root);
            TranslationPath::validateProject($parent);

            if (DirectoryRemoval::exists($parent) && ! is_dir($parent)) {
                throw DirectoryOperationException::forCreation($root);
            }

            throw $exception;
        }

        return $this->lock()->run($command);
    }

    public function clear(): void
    {
        $this->lock()->clear();
    }

    protected function lock(): DirectoryLock
    {
        $storage = storage_path('app/framework');

        return $this->locks[$storage] ??= new DirectoryLock(
            $this->removal,
            "$storage/laravel-lang/.mona-publisher.lock",
            "$storage/.mona-publisher-cleanup.lock",
        );
    }
}
