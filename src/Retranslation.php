<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use EugeneErg\IcuI18nTranslator\ImportMode;
use EugeneErg\IcuI18nTranslator\Translator;
use Throwable;

use function array_diff;
use function array_filter;
use function array_intersect;
use function array_intersect_key;
use function array_map;
use function array_values;

/**
 * Machine translations made again after a change of the glossary.
 *
 * @internal
 */
final readonly class Retranslation
{
    public function __construct(
        private Translator $translator,
        private Folder $folder,
        private Translations $translations,
    ) {
    }

    /**
     * Has the machine translations of the messages that have one of the words made again, before any file is written:
     * files share the translations of a text, and all of them must get the new one.
     *
     * What no provider translates keeps its old translation; so does everything when the providers fail.
     *
     * @param list<CatalogFile> $files
     * @param list<string> $locales
     * @param list<string> $words
     *
     * @return array<string, list<string>> the keys translated again, by the path of the file
     *
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    public function of(array $files, array $locales, array $words): array
    {
        $translations = [];

        foreach ($files as $file) {
            foreach ($locales as $locale) {
                $translations[$this->folder->path($file->path($locale))] = [$file, $locale];
            }
        }

        // what people changed in the files is theirs, before anything is removed
        foreach ($translations as [$file, $locale]) {
            $this->translations->read($file, $locale, ImportMode::Changes);
        }

        $machine = array_map(fn (array $translation): array => $this->translations->machineKeys(...$translation), $translations);

        foreach ($translations as [$file, $locale]) {
            $this->translator->deleteMachineTranslationsOfFile($file->name(), $locale, $words);
        }

        $removed = [];

        foreach ($translations as $path => $translation) {
            $removed[$path] = array_values(array_diff($machine[$path], $this->translations->machineKeys(...$translation)));
        }

        $removed = array_filter($removed, static fn (array $keys): bool => $keys !== []);
        $changed = array_intersect_key($translations, $removed);

        try {
            foreach ($changed as [$file, $locale]) {
                $this->translations->translate($file, $locale);
            }
        } catch (Throwable $exception) {
            foreach ($changed as [$file, $locale]) {
                $this->translations->read($file, $locale, ImportMode::Machine);
            }

            throw $exception;
        }

        $again = [];

        foreach ($changed as $path => [$file, $locale]) {
            $translated = $this->translations->machineKeys($file, $locale);
            $this->translations->read($file, $locale, ImportMode::Machine, $translated);
            $again[$path] = array_values(array_intersect($removed[$path], $translated));
        }

        return array_filter($again, static fn (array $keys): bool => $keys !== []);
    }
}
