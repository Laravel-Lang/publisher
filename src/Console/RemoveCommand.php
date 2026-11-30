<?php

declare(strict_types=1);

namespace LaravelLang\Publisher\Console;

use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Laravel\Prompts\Concerns\Colors;
use LaravelLang\Exceptions\FileWriteException;
use LaravelLang\Exceptions\InvalidLocalesArgumentException;
use LaravelLang\Exceptions\InvalidTranslationPathException;
use LaravelLang\Exceptions\PathSearchException;
use LaravelLang\LocaleList\Locale;
use LaravelLang\Locales\Facades\Locales;
use LaravelLang\Publisher\TranslationDirectoryLock;
use LaravelLang\Publisher\TranslationPath;
use UnexpectedValueException;

use function app;
use function clearstatcache;
use function is_array;
use function is_dir;
use function is_string;
use function lang_path;
use function Laravel\Prompts\confirm;
use function lstat;
use function rmdir;

final class RemoveCommand extends Command
{
    use Colors;

    protected $signature = 'lang:rm {locales?* : Space-separated list of, eg: de tk it}';

    protected $description = 'Deleting localizations';

    public function __invoke(Filesystem $filesystem, TranslationDirectoryLock $lock): int
    {
        if (! $locales = $this->locales()) {
            return self::SUCCESS;
        }

        try {
            TranslationPath::validateRoot(lang_path());

            return is_dir(lang_path())
                ? $lock->run(fn (): int => $this->perform($filesystem, $locales))
                : $this->perform($filesystem, $locales, hasRoot: false);
        } catch (FileWriteException|InvalidTranslationPathException $exception) {
            $this->components->twoColumnDetail(lang_path(), $this->red('FAILED'));
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /** @param array<array-key, mixed> $locales */
    protected function perform(Filesystem $filesystem, array $locales, bool $hasRoot = true): int
    {
        $protected = Locales::protects(false)->merge([
            app()->getLocale(),
            app()->getFallbackLocale(),
        ]);
        $result = self::SUCCESS;

        foreach ($locales as $locale) {
            if (! is_string($locale)) {
                throw InvalidLocalesArgumentException::expectedStrings();
            }

            $code = Locales::fromAlias($locale);

            if ($code === null || Locale::tryFrom($code) === null) {
                $this->components->twoColumnDetail($locale, $this->red('INVALID'));

                continue;
            }

            if ($protected->containsStrict($code)) {
                $this->components->twoColumnDetail($locale, $this->yellow('PROTECTED'));

                continue;
            }

            $remaining = $hasRoot ? $this->remove($filesystem, $code) : null;

            if ($remaining === null) {
                $this->components->twoColumnDetail($locale, $this->gray('SKIP'));

                continue;
            }

            if ($remaining !== []) {
                $this->components->twoColumnDetail($locale, $this->red('FAILED'));

                foreach ($remaining as $path) {
                    $this->components->error("Unable to remove translation path [$path].");
                }

                $result = self::FAILURE;

                continue;
            }

            $this->components->twoColumnDetail($locale, $this->green('DONE'));
        }

        return $result;
    }

    /** @return list<string>|null */
    protected function remove(Filesystem $filesystem, string $code): ?array
    {
        $application = lang_path();
        $vendor      = lang_path('vendor');
        $remaining   = [];

        try {
            TranslationPath::validateRoot($application);
        } catch (InvalidTranslationPathException) {
            return [$application];
        }

        try {
            TranslationPath::validateRoot($vendor);

            $namespaces = $filesystem->glob(lang_path('vendor/*'), GLOB_ONLYDIR);

            if ($namespaces === false) {
                throw PathSearchException::forVendorTranslations();
            }
        } catch (InvalidTranslationPathException) {
            $namespaces  = [];
            $remaining[] = $vendor;
        }

        $found = false;

        foreach ([$application, ...$namespaces] as $root) {
            try {
                TranslationPath::validateRoot($application);

                if ($root !== $application) {
                    TranslationPath::validateRoot($vendor);
                    TranslationPath::validateRoot($root);
                }
            } catch (InvalidTranslationPathException) {
                $remaining[] = $root;

                continue;
            }

            foreach (["$root/$code", "$root/$code.json"] as $path) {
                if (! $this->entryExists($path)) {
                    continue;
                }

                $found = true;

                if ($path === "$root/$code") {
                    $this->removeDirectoryEntry($filesystem, $path, removeFile: false);
                } elseif (TranslationPath::isLink($path)) {
                    $this->removeLink($filesystem, $path);
                } else {
                    $filesystem->delete($path);
                }

                if ($this->entryExists($path)) {
                    $remaining[] = $path;
                }
            }
        }

        return $found || $remaining !== [] ? $remaining : null;
    }

    protected function removeDirectoryEntry(Filesystem $filesystem, string $path, bool $removeFile): void
    {
        if (TranslationPath::isLink($path)) {
            $this->removeLink($filesystem, $path);

            return;
        }

        if (! $filesystem->isDirectory($path)) {
            if ($removeFile) {
                $filesystem->delete($path);
            }

            return;
        }

        try {
            $entries = new FilesystemIterator($path);
        } catch (UnexpectedValueException) {
            return;
        }

        foreach ($entries as $entryPath => $_entry) {
            $this->removeDirectoryEntry($filesystem, $entryPath, removeFile: true);
        }

        unset($entries);
        @rmdir($path);
    }

    protected function removeLink(Filesystem $filesystem, string $path): void
    {
        if (! $filesystem->delete($path) && TranslationPath::isLink($path)) {
            // Windows removes directory symlinks and junctions with rmdir().
            @rmdir($path);
        }
    }

    protected function entryExists(string $path): bool
    {
        clearstatcache(true, $path);

        return @lstat($path) !== false;
    }

    /** @return array<array-key, mixed> */
    protected function locales(): array
    {
        if ($locales = $this->argument('locales')) {
            if (! is_array($locales)) {
                throw InvalidLocalesArgumentException::expectedArray();
            }

            return $locales;
        }

        if (confirm('Do you want to remove all localizations?', default: false)) {
            return Locale::values();
        }

        return [];
    }
}
