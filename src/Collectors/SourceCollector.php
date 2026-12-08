<?php

declare(strict_types=1);

namespace LaravelLang\Publisher\Collectors;

use Illuminate\Support\Arr;
use LaravelLang\Exceptions\InvalidTranslationPathException;
use LaravelLang\Filesystem\Filesystem;
use LaravelLang\Filesystem\ProjectPath;
use LaravelLang\Publisher\Data\FileData;
use LaravelLang\Publisher\TranslationPath;

use function is_file;

/** @phpstan-type TranslationSource array{directory: string, items: array<array-key, mixed>} */
class SourceCollector
{
    public function __construct(
        protected Filesystem $filesystem,
        protected ProjectPath $paths = new ProjectPath,
    ) {}

    /**
     * @param  array<string, FileData[]>  $plugins
     * @return array<string, list<TranslationSource>>
     */
    public function all(array $plugins): array
    {
        $result = [];

        foreach ($plugins as $directory => $files) {
            foreach ($files as $file) {
                $data = $this->load($directory, $file->source);

                if ($data === []) {
                    continue;
                }

                $result[$file->target][] = [
                    'directory' => $directory,
                    'items'     => $data,
                ];
            }
        }

        return $result;
    }

    /** @return array<array-key, mixed> */
    protected function load(string $directory, string $filename): array
    {
        $package = $this->paths->resolve($directory);
        $path    = TranslationPath::within($package . '/source', $filename);

        if (! is_file($path)) {
            throw InvalidTranslationPathException::missingSource($path);
        }

        if ($this->filesystem->isJson($path)) {
            return $this->filesystem->fromJson($path);
        }

        return Arr::dot(
            $this->filesystem->fromPhp($path)
        );
    }
}
