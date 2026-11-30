<?php

declare(strict_types=1);

namespace LaravelLang\Publisher\Data;

use LaravelLang\Publisher\TranslationPath;

final readonly class FileData
{
    public function __construct(
        public string $source,
        public string $target,
    ) {
        TranslationPath::validateMapping($source, $target);
    }
}
