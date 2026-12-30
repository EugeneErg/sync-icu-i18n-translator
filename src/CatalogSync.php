<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\Exceptions\FormatCannotMergeException;
use EugeneErg\IcuI18nTranslator\Exceptions\FormatNotFoundException;
use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use EugeneErg\IcuI18nTranslator\Exceptions\UnwritableMessagesException;
use EugeneErg\IcuI18nTranslator\ImportMode;
use EugeneErg\IcuI18nTranslator\Translator;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

use function array_diff;
use function array_filter;
use function array_intersect;
use function array_intersect_key;
use function array_map;
use function array_unique;
use function array_values;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function in_array;
use function is_dir;
use function is_file;
use function mkdir;
use function rtrim;
use function sort;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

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
    private string $root;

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
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
    }

    /**
     * @throws SyncException
     */
    private static function content(string $path): string
    {
        $content = is_file($path) ? @file_get_contents($path) : false;

        return $content === false ? throw new SyncException('Cannot read ' . $path . '.') : $content;
    }

    /**
     * Writes the file beside its place and moves it there: a sync that is stopped, or a full disk, leaves the old file
     * whole, not half a new one.
     *
     * @throws SyncException
     */
    private static function put(string $path, string $content): void
    {
        $directory = dirname($path);

        if (!is_dir($directory) && !@mkdir($directory, 0o777, true)) {
            throw new SyncException('Cannot write ' . $path . '.');
        }

        $target = is_link($path) ? (string) realpath($path) : $path; // the file a link leads to, not the link
        $temporary = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (@file_put_contents($temporary, $content) !== strlen($content)) {
            @unlink($temporary);

            throw new SyncException('Cannot write ' . $path . '.');
        }

        if (is_file($target)) {
            @chmod($temporary, (int) fileperms($target)&0o777);
        }

        if (!@rename($temporary, $target)) {
            @unlink($temporary);

            throw new SyncException('Cannot write ' . $path . '.');
        }
    }

    /**
     * The files of the source language, sorted by path.
     *
     * @return list<CatalogFile>
     */
    public function files(string $source): array
    {
        $files = [];

        foreach ($this->paths() as $path) {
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
                'No files of the source language "' . $source . '" in ' . $this->root . ': '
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
                $skipped[$this->absolute($file->sourcePath($source))] = $left;
            }
        }

        $again = $retranslate === [] ? [] : $this->retranslate($files, $locales, $retranslate);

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
                $path = $this->absolute($file->path($locale));
                $results[] = $dryRun ? $this->plan($path) : $this->write($file, $locale, $again[$path] ?? []);

                foreach ($file->pattern->derived as $derived) {
                    if ($derived instanceof DerivedFiles) {
                        $results = [...$results, ...$this->deriveFiles($file, $derived, $source, $locale, $dryRun)];

                        continue;
                    }

                    $path = $this->absolute($file->pattern->derivedPath($derived, $file->values, $locale));
                    $results[] = $dryRun ? $this->plan($path) : $this->derive($file, $derived, $path, $source, $locale);
                }
            }
        }

        return $results;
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
    private function retranslate(array $files, array $locales, array $words): array
    {
        $translations = [];

        foreach ($files as $file) {
            foreach ($locales as $locale) {
                $translations[$this->absolute($file->path($locale))] = [$file, $locale];
            }
        }

        // what people changed in the files is theirs, before anything is removed
        foreach ($translations as [$file, $locale]) {
            $this->read($file, $locale, ImportMode::Changes);
        }

        $machine = array_map(fn (array $translation): array => $this->machineKeys(...$translation), $translations);

        foreach ($translations as [$file, $locale]) {
            $this->translator->deleteMachineTranslationsOfFile($file->name(), $locale, $words);
        }

        $removed = [];

        foreach ($translations as $path => $translation) {
            $removed[$path] = array_values(array_diff($machine[$path], $this->machineKeys(...$translation)));
        }

        $removed = array_filter($removed, static fn (array $keys): bool => $keys !== []);
        $changed = array_intersect_key($translations, $removed);

        try {
            foreach ($changed as [$file, $locale]) {
                $this->translate($file, $locale);
            }
        } catch (Throwable $exception) {
            foreach ($changed as [$file, $locale]) {
                $this->read($file, $locale, ImportMode::Machine);
            }

            throw $exception;
        }

        $again = [];

        foreach ($changed as $path => [$file, $locale]) {
            $translated = $this->machineKeys($file, $locale);
            $this->read($file, $locale, ImportMode::Machine, $translated);
            $again[$path] = array_values(array_intersect($removed[$path], $translated));
        }

        return array_filter($again, static fn (array $keys): bool => $keys !== []);
    }

    /**
     * @return list<string>
     *
     * @throws TranslatorExceptionInterface
     */
    private function machineKeys(CatalogFile $file, string $locale): array
    {
        return $this->translator->getMachineKeys($file->name(), $locale);
    }

    /**
     * Translates what the file misses, as the format of its source reads it: with its markup kept (inline code of
     * Markdown), which the format of the translations may not have. What cannot be written is reported by the format of
     * the translations.
     *
     * @throws TranslatorExceptionInterface
     */
    private function translate(CatalogFile $file, string $locale): void
    {
        try {
            $this->translator->getFile($file->pattern->sourceFormat(), $file->name(), $locale);
        } catch (UnwritableMessagesException) {
        }
    }

    /**
     * Reads the file of a translation in, when it is there.
     *
     * @param list<string> $except keys that are to be translated again
     *
     * @return string|null what the file holds
     *
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    private function read(CatalogFile $file, string $locale, ImportMode $mode, array $except = []): string|null
    {
        $path = $this->absolute($file->path($locale));

        if (!is_file($path)) {
            return null;
        }

        $content = self::content($path);
        $this->translator->importTranslations($file->pattern->format, $file->name(), $content, $locale, mode: $mode, except: $except);

        return $content;
    }

    /**
     * Every file under the folders of the patterns, relative to the root, sorted.
     *
     * @return list<string>
     */
    private function paths(): array
    {
        $paths = [];

        foreach ($this->patterns as $pattern) {
            $directory = $this->absolute($pattern->directory());

            if (!is_dir($directory)) {
                continue;
            }

            /** @var iterable<SplFileInfo> $iterator */
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $paths[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($this->root) + 1);
                }
            }
        }

        $paths = array_values(array_unique($paths));
        sort($paths);

        return $paths;
    }

    private function absolute(string $relative): string
    {
        return $relative === '' ? $this->root : $this->root . '/' . $relative;
    }

    /**
     * @return array<string, string> the messages that were not taken and why, by key
     *
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    private function add(CatalogFile $file, string $source, KeyContexts $contexts): array
    {
        $content = self::content($this->absolute($file->sourcePath($source)));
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

    private function plan(string $path): SyncedFile
    {
        return new SyncedFile($path, is_file($path) ? SyncAction::Updated : SyncAction::Created);
    }

    /**
     * A derived file written anew from the translator, after the file it is made from.
     *
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    private function derive(CatalogFile $file, DerivedFile $derived, string $path, string $source, string $locale): SyncedFile
    {
        $unwritten = [];

        try {
            $content = $derived->overSource
                ? $this->translator->updateFile($derived->format, $file->name(), self::content($this->absolute($file->sourcePath($source))), $locale)
                : $this->translator->getFile($derived->format, $file->name(), $locale);
        } catch (UnwritableMessagesException $exception) {
            $content = $exception->content;
            $unwritten = $exception->messages;
        } catch (FormatNotFoundException $exception) {
            throw new SyncException('The translator has no formatter "' . $derived->format . '" for ' . $derived->template . '.', 0, $exception);
        } catch (FormatCannotMergeException $exception) {
            throw new SyncException('The format "' . $derived->format . '" of ' . $derived->template . ' cannot write over the source file.', 0, $exception);
        }

        $exists = is_file($path);

        if ($exists && self::content($path) === $content) {
            return new SyncedFile($path, SyncAction::Unchanged, unwritten: $unwritten);
        }

        self::put($path, $content);

        return new SyncedFile($path, $exists ? SyncAction::Updated : SyncAction::Created, unwritten: $unwritten);
    }

    /**
     * The files made from the file in $locale, written anew after it. A dry run plans them from the file as it
     * is: none for a file not written yet, as they depend on its texts.
     *
     * @return list<SyncedFile>
     *
     * @throws SyncException
     */
    private function deriveFiles(CatalogFile $file, DerivedFiles $derived, string $source, string $locale, bool $dryRun): array
    {
        $relative = $file->path($locale);
        $path = $this->absolute($relative);

        if ($dryRun && !is_file($path)) {
            return [];
        }

        $template = $file->pattern->hasTemplate() ? self::content($this->absolute($file->sourcePath($source))) : null;
        $results = [];

        foreach ($derived->files($relative, self::content($path), $template, $locale) as $name => $content) {
            $name = (string) $name;

            if ($name === '' || str_starts_with($name, '/') || in_array('..', explode('/', str_replace('\\', '/', $name)), true)) {
                throw new SyncException('A derived file of ' . $relative . ' must be inside the folder, "' . $name . '" given.');
            }

            $target = $this->absolute($name);

            if ($dryRun) {
                $results[] = $this->plan($target);

                continue;
            }

            $exists = is_file($target);

            if ($exists && self::content($target) === $content) {
                $results[] = new SyncedFile($target, SyncAction::Unchanged);

                continue;
            }

            self::put($target, $content);
            $results[] = new SyncedFile($target, $exists ? SyncAction::Updated : SyncAction::Created);
        }

        return $results;
    }

    /**
     * @param list<string> $again keys that are to be translated again
     *
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    private function write(CatalogFile $file, string $locale, array $again): SyncedFile
    {
        $path = $this->absolute($file->path($locale));
        $format = $file->pattern->format;

        // what a person changed in the file becomes theirs and is not asked again; the texts the
        // translator wrote there keep who made them
        $base = $this->read($file, $locale, ImportMode::Changes, $again);

        if ($file->pattern->sourceFormat() !== $format) {
            $this->translate($file, $locale); // before the catalog, whose format may have no markup
        }

        try {
            $content = $this->written($file, $format, $base, $locale);
            $unwritten = [];
        } catch (UnwritableMessagesException $exception) {
            $content = $exception->content;
            $unwritten = $exception->messages;
        }

        $action = $base === null ? SyncAction::Created : ($content === $base ? SyncAction::Unchanged : SyncAction::Updated);

        if ($action !== SyncAction::Unchanged) {
            self::put($path, $content);
        }

        return new SyncedFile($path, $action, $this->machineKeys($file, $locale), $unwritten);
    }

    /**
     * The file in $locale: over $base when the file exists.
     *
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    private function written(CatalogFile $file, string $format, string|null $base, string $locale): string
    {
        if ($base !== null) {
            return !$file->pattern->hasTemplate()
                ? $this->updated($format, $file->name(), $base, $locale)
                : $this->fromTemplate($format, $file->name(), $base, self::content($this->absolute($file->sourcePath($locale))), $locale);
        }

        // a new file over its template (a .pot), as msginit makes one: the comments, references and
        // flags of the template stay; without a template, written anew
        return !$file->pattern->hasTemplate()
            ? $this->translator->getFile($format, $file->name(), $locale)
            : $this->updated($format, $file->name(), self::content($this->absolute($file->sourcePath($locale))), $locale);
    }

    /**
     * The file written over itself; a format that cannot do it is written anew: its texts are kept,
     * since they were read in, its layout and comments are not.
     *
     * @throws TranslatorExceptionInterface
     */
    private function updated(string $format, string $name, string $base, string $locale): string
    {
        try {
            return $this->translator->updateFile($format, $name, $base, $locale);
        } catch (FormatCannotMergeException) {
            return $this->translator->getFile($format, $name, $locale);
        }
    }

    /**
     * The file brought up to date with its template, as msgmerge brings a .po up to date with its .pot: what
     * the template says of each message (references, notes, flags) is taken anew. A format without templates
     * writes over the file alone.
     *
     * @throws TranslatorExceptionInterface
     */
    private function fromTemplate(string $format, string $name, string $base, string $template, string $locale): string
    {
        try {
            return $this->translator->updateFileFromTemplate($format, $name, $base, $template, $locale);
        } catch (FormatCannotMergeException) {
            return $this->updated($format, $name, $base, $locale);
        }
    }
}
