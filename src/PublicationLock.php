<?php

declare(strict_types=1);

namespace LaravelLang\Publisher;

use Closure;
use LaravelLang\Exceptions\DirectoryOperationException;
use LaravelLang\Filesystem\DirectoryLock;
use LaravelLang\Filesystem\DirectoryRemoval;

use function is_dir;
use function lang_path;
use function mkdir;
use function storage_path;

/** @internal */
final class PublicationLock
{
    /** @var array<string, DirectoryLock> */
    protected array $locks = [];

    public function __construct(protected readonly DirectoryRemoval $removal) {}

    /** @param Closure(): int $command */
    public function run(Closure $command): int
    {
        $root = lang_path();
        TranslationPath::validateRoot($root);

        if (! is_dir($root) && ! @mkdir($root, 0o755, true) && ! is_dir($root)) {
            throw DirectoryOperationException::forCreation($root);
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
