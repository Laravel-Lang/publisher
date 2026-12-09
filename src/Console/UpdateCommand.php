<?php

declare(strict_types=1);

namespace LaravelLang\Publisher\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LaravelLang\Exceptions\DirectoryOperationException;
use LaravelLang\Exceptions\FileWriteException;
use LaravelLang\Exceptions\InvalidTranslationKeyException;
use LaravelLang\Exceptions\InvalidTranslationSkipPatternException;
use LaravelLang\Exceptions\SourcePathException;
use LaravelLang\Filesystem\Filesystem;
use LaravelLang\Locales\Facades\Locales;
use LaravelLang\Publisher\Collectors\PluginCollector;
use LaravelLang\Publisher\Collectors\SourceCollector;
use LaravelLang\Publisher\Contracts\Decorator;
use LaravelLang\Publisher\Loaders\TranslationLoader;
use LaravelLang\Publisher\PublicationLock;
use LaravelLang\Publisher\TranslationPath;
use LaravelLang\Publisher\TranslationPublication;
use Stringable;
use Throwable;

use function array_replace;
use function array_replace_recursive;
use function basename;
use function config;
use function is_array;
use function ksort;
use function Laravel\Prompts\task;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

/** @phpstan-import-type TranslationSource from SourceCollector */
final class UpdateCommand extends Command
{
    protected $signature = 'lang:update';

    protected $description = 'Updating installed localizations';

    public function __invoke(
        Filesystem $filesystem,
        PluginCollector $pluginCollector,
        SourceCollector $sourceCollector,
        TranslationLoader $translationLoader,
        Decorator $decorator,
        TranslationPublication $publication,
        PublicationLock $lock,
    ): int {
        $plugins = task('Find plugins', $pluginCollector->find(...));
        $source  = task('Collecting source', fn (): array => $sourceCollector->all($plugins));

        if ($source === []) {
            return self::SUCCESS;
        }

        try {
            return $lock->run(function () use ($filesystem, $translationLoader, $decorator, $publication, $source): int {
                try {
                    task('Updating locales', fn () => $this->updateLocales($filesystem, $translationLoader, $decorator, $publication, $source));
                } catch (Throwable $exception) {
                    $publication->rollback($exception);

                    throw $exception;
                }

                $publication->commit();

                return self::SUCCESS;
            });
        } catch (DirectoryOperationException|FileWriteException|SourcePathException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /** @param  array<string, list<TranslationSource>>  $source */
    protected function updateLocales(
        Filesystem $filesystem,
        TranslationLoader $loader,
        Decorator $decorator,
        TranslationPublication $publication,
        array $source,
    ): void {
        $libraryPath = $filesystem->libraryPath();
        $locales     = Locales::installed(false);

        $targets = [];
        foreach ($locales as $locale) {
            $dictionaries = $libraryPath === null ? [] : [$libraryPath => true];

            foreach ($source as $filename => $translatable) {
                $target = str_replace('{locale}', $locale, $filename);

                if ($this->needSkip($filesystem->langPath($target))) {
                    continue;
                }

                TranslationPath::within($filesystem->langPath(), $target);
                $targets[$locale][$filename] = $target;

                foreach ($translatable as $data) {
                    $dictionaries[$data['directory']] = true;
                }
            }

            foreach ($dictionaries as $directory => $_) {
                $loader->validate($directory, $locale);
            }
        }

        foreach ($locales as $locale) {
            $library  = $libraryPath === null ? [] : $loader->get($libraryPath, $locale);
            $packages = [];

            foreach ($targets[$locale] ?? [] as $filename => $target) {
                foreach ($source[$filename] as $data) {
                    $package = $packages[$data['directory']] ??= $loader->get($data['directory'], $locale);

                    $filled = $this->fill($decorator, $locale, $library, $package, $data['items']);

                    $publication->write($target, fn (string $path) => $this->store($filesystem, $filename, $path, $filled));
                }
            }
        }
    }

    /** @param array<array-key, mixed> $filled */
    protected function store(Filesystem $filesystem, string $filename, string $path, array $filled): void
    {
        if (basename($filename) !== 'validation.php') {
            $filesystem->storeArray($path, $filled, true);

            return;
        }

        $dottedAttributes = config()->boolean('localization_main.dotted_validation_attributes', false);
        $filled           = array_replace_recursive(
            $this->normalizeValidation($filesystem->fromPhp($path), $dottedAttributes),
            $this->normalizeValidation($filled, $dottedAttributes),
        );
        $trailingKeys    = $filename === '{locale}/validation.php' ? ['custom', 'attributes'] : [];
        $literalSections = [];

        if ($dottedAttributes && is_array($filled['attributes'] ?? null)) {
            $attributes = $filled['attributes'];
            ksort($attributes, SORT_STRING);

            $literalSections['attributes'] = $attributes;
            // Reserve the section's position before rendering its keys literally.
            $filled['attributes'] = [];
        }

        $filesystem->storePhpArrayWithTrailingKeys($path, $filled, $trailingKeys, literalSections: $literalSections);
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    protected function normalizeValidation(array $items, bool $dottedAttributes): array
    {
        $items = Arr::dot($items);
        $key   = 'custom.attribute-name.rule-name';

        if (($items[$key] ?? null) === 'custom-message') {
            unset($items[$key]);
        }

        ksort($items);

        if ($dottedAttributes) {
            $prefix     = 'attributes.';
            $attributes = [];

            foreach ($items as $name => $value) {
                if (is_string($name) && str_starts_with($name, $prefix)) {
                    $attributes[substr($name, strlen($prefix))] = $value;
                    unset($items[$name]);
                }
            }

            if ($attributes !== []) {
                $items['attributes'] = $attributes;
            }
        }

        return Arr::undot($items);
    }

    /**
     * @param  array<array-key, mixed>  $library
     * @param  array<array-key, mixed>  $package
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    protected function fill(Decorator $decorator, string $locale, array $library, array $package, array $items): array
    {
        return $this->translate($decorator, $locale, array_replace($library, $package), $items);
    }

    /**
     * @param  array<array-key, mixed>  $library
     * @param  array<array-key, mixed>  $items
     * @return array<array-key, mixed>
     */
    protected function translate(Decorator $decorator, string $locale, array $library, array $items): array
    {
        foreach ($items as &$value) {
            if (is_array($value)) {
                $value = $this->translate($decorator, $locale, $library, $value);

                continue;
            }

            $key = match (true) {
                is_int($value), is_string($value) => $value,
                is_bool($value), is_float($value) => (int) $value,
                $value === null                   => '',
                default                           => throw new InvalidTranslationKeyException,
            };

            $value = $library[$key] ?? $value;

            if (is_string($value)) {
                $value = $decorator->convert($locale, $value);
            }
        }

        return $items;
    }

    protected function needSkip(string $path): bool
    {
        $prepared = str_replace('\\', '/', $path);

        foreach (config()->array('localization_main.skip') as $pattern) {
            if (! is_scalar($pattern) && ! $pattern instanceof Stringable && $pattern !== null) {
                throw new InvalidTranslationSkipPatternException;
            }

            if (Str::is((string) $pattern, $prepared, true)) {
                return true;
            }
        }

        return false;
    }
}
