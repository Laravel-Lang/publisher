<?php

declare(strict_types=1);

namespace LaravelLang\Publisher\Console;

use Illuminate\Console\Command;
use LaravelLang\Exceptions\DirectoryOperationException;
use LaravelLang\Exceptions\FileWriteException;
use LaravelLang\Exceptions\InvalidLocalesArgumentException;
use LaravelLang\Exceptions\SourcePathException;
use LaravelLang\Exceptions\UnknownLocaleException;
use LaravelLang\LocaleList\Locale;
use LaravelLang\Locales\Facades\Locales;
use LaravelLang\Publisher\PublicationLock;
use LaravelLang\Publisher\TranslationPublication;
use Throwable;

use function is_array;
use function is_string;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\task;

final class AddCommand extends Command
{
    protected $signature = 'lang:add {locales?* : Space-separated list of, eg: de tk it}';

    protected $description = 'Install new localizations';

    public function __invoke(TranslationPublication $publication, PublicationLock $lock): int
    {
        if (! $locales = $this->locales()) {
            return self::SUCCESS;
        }

        $locales = $this->normalize($locales);

        try {
            return $lock->run(fn (): int => $this->add($publication, $locales));
        } catch (DirectoryOperationException|FileWriteException|SourcePathException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /** @param list<string> $locales */
    protected function add(TranslationPublication $publication, array $locales): int
    {
        try {
            task('Adding localization', static function () use ($publication, $locales): void {
                foreach ($locales as $locale) {
                    $publication->validateLocale($locale);
                }

                foreach ($locales as $locale) {
                    $publication->createLocale($locale);
                }
            });
            $result = task('Updating localizations', fn (): int => $this->call(UpdateCommand::class));
        } catch (Throwable $exception) {
            $publication->rollback($exception);

            throw $exception;
        }

        if ($result !== self::SUCCESS) {
            $publication->rollback();
        }

        return $result;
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

        if (confirm('Do you want to install all localizations?')) {
            return Locale::values();
        }

        return [];
    }

    /**
     * @param  array<array-key, mixed>  $locales
     * @return list<string>
     */
    protected function normalize(array $locales): array
    {
        $normalized = [];

        foreach ($locales as $locale) {
            if (! is_string($locale)) {
                throw InvalidLocalesArgumentException::expectedStrings();
            }

            $code = Locales::fromAlias($locale);

            if ($code === null || Locale::tryFrom($code) === null) {
                throw new UnknownLocaleException($locale);
            }

            $normalized[] = $code;
        }

        return $normalized;
    }
}
