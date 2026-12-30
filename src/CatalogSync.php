<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\Exceptions\FormatNotFoundException;
use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use EugeneErg\IcuI18nTranslator\Translator;

use function array_filter;
use function array_map;
use function array_values;
use function implode;

/**
 * Keeps a folder of translation files in step with the files of its source language.
 *
 * Every file of the source language is given to the translator; for every language its file is
 * written: a new one from the translator, an existing one over itself (brought up to date with its template when
 * it has one) — what a person changed there is read in first and kept as theirs, and only what is missing is
 * translated. A translation the format cannot write is left out of its file, as if it were not translated yet, and
 * reported in SyncedFile::$unwritten; the rest is written.
 */
final readonly class CatalogSync
{
    private Folder $folder;

    private Translations $translations;

    private Retranslation $retranslation;

    private Derivation $derivation;

    /**
     * @param string $root the folder; the templates of the patterns are relative to it
     * @param list<FilePattern> $patterns where the files of each format are; a file matching several is taken by the first
     * @param array<array-key, string> $contexts what a message is about, by its key with that of its file before it (see
     *                                           FilePattern::$keys): ['orders.status.*' => 'state of an order']; "*" is
     *                                           any part of a key, and the first that fits counts
     */
    public function __construct(
        private Translator $translator,
        string $root,
        private array $patterns,
        private array $contexts = [],
    ) {
        $this->folder = new Folder($root);
        $this->translations = new Translations($translator, $this->folder);
        $this->retranslation = new Retranslation($translator, $this->folder, $this->translations);
        $this->derivation = new Derivation($translator, $this->folder);
    }

    /**
     * The files of the source language, sorted by path.
     *
     * @return list<CatalogFile>
     */
    public function files(string $source): array
    {
        $files = [];

        foreach ($this->folder->files(array_map(static fn (FilePattern $pattern): string => $pattern->directory(), $this->patterns)) as $path) {
            foreach ($this->patterns as $pattern) {
                $values = $pattern->match($path, $source);

                if ($values !== null) {
                    $files[$path] = new CatalogFile($pattern, $values);

                    break;
                }
            }
        }

        return array_values($files);
    }

    /**
     * @param list<string> $locales the languages to write; the source among them is skipped
     * @param list<string> $retranslate words whose messages a provider translates again, after a change of the glossary
     *                                  say; what people wrote stays. A dry run does not look at them
     *
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    public function sync(string $source, array $locales, bool $dryRun = false, array $retranslate = []): SyncResult
    {
        $locales = array_values(array_filter($locales, static fn (string $locale): bool => $locale !== $source));
        $files = $this->files($source);

        if ($files === []) {
            throw new SyncException(
                'No files of the source language "' . $source . '" in ' . $this->folder->path('') . ': '
                . implode(', ', array_map(static fn (FilePattern $pattern): string => $pattern->sourcePath([], $source), $this->patterns)) . '.',
            );
        }

        if ($dryRun) {
            return new SyncResult($this->writeAll($files, $source, $locales, true, []));
        }

        $skipped = [];
        $contexts = new KeyContexts($this->contexts);

        foreach ($files as $file) {
            $left = $this->add($file, $source, $contexts);

            if ($left !== []) {
                $skipped[$this->folder->path($file->sourcePath($source))] = $left;
            }
        }

        $again = $retranslate === [] ? [] : $this->retranslation->of($files, $locales, $retranslate);

        return new SyncResult($this->writeAll($files, $source, $locales, false, $again), $skipped, $contexts->unused(), $again);
    }

    /**
     * @param list<CatalogFile> $files
     * @param list<string> $locales
     * @param array<string, list<string>> $again keys that were translated again, by path
     *
     * @return list<SyncedFile>
     *
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    private function writeAll(array $files, string $source, array $locales, bool $dryRun, array $again): array
    {
        $results = [];

        foreach ($files as $file) {
            foreach ($locales as $locale) {
                $path = $this->folder->path($file->path($locale));
                $results[] = $dryRun ? $this->folder->plan($path) : $this->translations->write($file, $locale, $again[$path] ?? []);

                foreach ($file->pattern->derived as $derived) {
                    if ($derived instanceof DerivedFiles) {
                        $results = [...$results, ...$this->derivation->files($file, $derived, $source, $locale, $dryRun)];

                        continue;
                    }

                    $path = $this->folder->path($file->pattern->derivedPath($derived, $file->values, $locale));
                    $results[] = $dryRun ? $this->folder->plan($path) : $this->derivation->file($file, $derived, $path, $source, $locale);
                }
            }
        }

        return $results;
    }

    /**
     * @return array<string, string> the messages that were not taken and why, by key
     *
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    private function add(CatalogFile $file, string $source, KeyContexts $contexts): array
    {
        $content = $this->folder->read($this->folder->path($file->sourcePath($source)));
        $skipped = [];

        try {
            $contexts->give($file->keyPrefix(), function (array $own) use ($file, $content, $source, &$skipped): array {
                $result = $this->translator->addFile($file->pattern->sourceFormat(), $file->name(), $content, $source, contexts: $own);
                $skipped = $result->skipped;

                return $result->unusedContexts;
            });
        } catch (FormatNotFoundException $exception) {
            throw new SyncException(
                'The translator has no formatter "' . $file->pattern->sourceFormat() . '" for ' . $file->pattern->template . '.',
                0,
                $exception,
            );
        }

        return $skipped;
    }
}
