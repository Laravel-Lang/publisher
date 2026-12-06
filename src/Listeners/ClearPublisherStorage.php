<?php

declare(strict_types=1);

namespace LaravelLang\Publisher\Listeners;

use LaravelLang\Publisher\PublicationLock;

/** @internal */
readonly class ClearPublisherStorage
{
    public function __construct(protected PublicationLock $lock) {}

    public function handle(): void
    {
        $this->lock->clear();
    }
}
