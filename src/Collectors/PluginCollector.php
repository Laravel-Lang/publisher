<?php

declare(strict_types=1);

namespace LaravelLang\Publisher\Collectors;

use Illuminate\Container\Attributes\Config;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LaravelLang\Exceptions\InvalidTranslationPluginException;
use LaravelLang\Exceptions\SourcePathException;
use LaravelLang\Filesystem\Composer;
use LaravelLang\Filesystem\DirectoryRemoval;
use LaravelLang\Filesystem\Filesystem;
use LaravelLang\Filesystem\ProjectPath;
use LaravelLang\Publisher\Data\FileData;
use LaravelLang\Publisher\TranslationPath;

use function basename;
use function dirname;
use function is_file;
use function sort;
use function str_replace;

class PluginCollector
{
    /** @param array<string> $skip */
    public function __construct(
        #[Config('localization_main.skip')]
        protected array $skip,
        protected Filesystem $filesystem,
        protected Composer $composer,
        protected ProjectPath $paths = new ProjectPath,
    ) {}

    /** @return array<string, FileData[]> */
    public function find(): array
    {
        $plugins = [];

        foreach ($this->settings() as $setting) {
            $directory = $this->paths->resolve(dirname($setting));
            $path      = TranslationPath::within($directory, basename($setting));

            if (! is_file($path)) {
                continue;
            }

            $items = $this->filesystem->fromJson($path, 'plugins');

            $items = $this->filter($items);
            $items = $this->collapse($items);

            $plugins[$directory] = $this->map($directory, $items);
        }

        return $plugins;
    }

    /**
     * @param  array<array-key, mixed>  $files
     * @return array<FileData>
     */
    protected function map(string $directory, array $files): array
    {
        $included = [];

        foreach ($files as $key => $file) {
            if (! is_array($file) || ! is_string($file['source'] ?? null)) {
                throw InvalidTranslationPluginException::invalidSourcePath();
            }

            $target = $file['target'] ?? null;

            if (! is_string($target)) {
                throw InvalidTranslationPluginException::invalidTargetPath();
            }

            $data = new FileData(source: $file['source'], target: $target);

            if (! $this->needSkip($directory . '/source/' . $data->source)) {
                $included[$key] = $data;
            }
        }

        return $included;
    }

    /**
     * @param  array<array-key, mixed>  $plugins
     * @return list<array<array-key, mixed>>
     */
    protected function filter(array $plugins): array
    {
        $items = [];

        foreach ($plugins as $plugin) {
            if (! is_array($plugin)) {
                continue;
            }

            $isProject = $plugin['project'] ?? false;
            $vendor    = $plugin['vendor']  ?? null;
            $files     = $plugin['files']   ?? null;

            if ($vendor !== null && ! is_string($vendor)) {
                throw InvalidTranslationPluginException::invalidVendor();
            }

            if ($isProject) {
                if ($this->composer->hasProject($vendor)) {
                    $items[] = is_array($files) ? $files : [];
                }

                continue;
            }

            if (! $this->composer->hasPackage($vendor)) {
                continue;
            }

            $version = $plugin['version'] ?? null;

            if ($version !== null && ! is_string($version)) {
                throw InvalidTranslationPluginException::invalidVersion();
            }

            if (! $this->composer->hasVersion($vendor, $version)) {
                continue;
            }

            $items[] = is_array($files) ? $files : [];
        }

        return $items;
    }

    /**
     * @param  list<array<array-key, mixed>>  $items
     * @return array<array-key, mixed>
     */
    protected function collapse(array $items): array
    {
        return Arr::collapse($items);
    }

    /** @return array<string> */
    protected function settings(): array
    {
        $settings = [];

        foreach ($this->composer->installedPaths() as $directory) {
            try {
                $directory = $this->paths->resolve($directory);
            } catch (SourcePathException) {
                continue;
            }

            $path = $directory . '/laravel_lang.json';

            if (DirectoryRemoval::exists($path)) {
                $settings[] = $path;
            }
        }

        sort($settings, SORT_STRING);

        return $settings;
    }

    protected function needSkip(string $path): bool
    {
        $prepared = str_replace('\\', '/', $path);

        return Str::is($this->skip, $prepared, true);
    }
}
