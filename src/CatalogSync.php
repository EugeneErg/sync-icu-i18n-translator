<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\Translate;
use EugeneErg\IcuI18nTranslator\Entities\Path;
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

use function array_filter;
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
     */
    public function __construct(
        private Translator $translator,
        string $root,
        private array $patterns,
    ) {
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
    }

    /**
     * @throws SyncException
     */
    private static function read(string $path): string
    {
        $content = is_file($path) ? @file_get_contents($path) : false;

        return $content === false ? throw new SyncException('Cannot read ' . $path . '.') : $content;
    }

    /**
     * @throws SyncException
     */
    private static function put(string $path, string $content): void
    {
        $directory = dirname($path);

        if ((!is_dir($directory) && !@mkdir($directory, 0o777, true)) || @file_put_contents($path, $content) === false) {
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
     *
     * @return list<SyncedFile> what was done, or with $dryRun what would be
     *
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    public function sync(string $source, array $locales, bool $dryRun = false): array
    {
        $locales = array_values(array_filter($locales, static fn (string $locale): bool => $locale !== $source));
        $files = $this->files($source);

        if ($files === []) {
            throw new SyncException(
                'No files of the source language "' . $source . '" in ' . $this->root . ': '
                . implode(', ', array_map(static fn (FilePattern $pattern): string => $pattern->sourcePath([], $source), $this->patterns)) . '.',
            );
        }

        $results = [];

        foreach ($files as $file) {
            if (!$dryRun) {
                $this->add($file, $source);
            }

            foreach ($locales as $locale) {
                $results[] = $dryRun ? $this->plan($this->absolute($file->path($locale))) : $this->write($file, $locale);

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
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    private function add(CatalogFile $file, string $source): void
    {
        $path = $this->absolute($file->sourcePath($source));

        try {
            $this->translator->addFile($file->pattern->sourceFormat(), $file->name(), self::read($path), $source);
        } catch (FormatNotFoundException $exception) {
            throw new SyncException(
                'The translator has no formatter "' . $file->pattern->sourceFormat() . '" for ' . $file->pattern->template . '.',
                0,
                $exception,
            );
        }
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
                ? $this->translator->updateFile($derived->format, $file->name(), self::read($this->absolute($file->sourcePath($source))), $locale)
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

        if ($exists && self::read($path) === $content) {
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

        $template = $file->pattern->hasTemplate() ? self::read($this->absolute($file->sourcePath($source))) : null;
        $results = [];

        foreach ($derived->files($relative, self::read($path), $template, $locale) as $name => $content) {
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

            if ($exists && self::read($target) === $content) {
                $results[] = new SyncedFile($target, SyncAction::Unchanged);

                continue;
            }

            self::put($target, $content);
            $results[] = new SyncedFile($target, $exists ? SyncAction::Updated : SyncAction::Created);
        }

        return $results;
    }

    /**
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    private function write(CatalogFile $file, string $locale): SyncedFile
    {
        $path = $this->absolute($file->path($locale));
        $format = $file->pattern->format;

        $base = is_file($path) ? self::read($path) : null;

        if ($base !== null) {
            // what a person changed in the file becomes theirs and is not asked again; the texts the
            // translator wrote there keep who made them
            $this->translator->importTranslations($format, $file->name(), $base, $locale, mode: ImportMode::Changes);
        }

        if ($file->pattern->sourceFormat() !== $format) {
            // what is still missing is translated as its own format reads it — its markup kept (inline code
            // of Markdown) — before the catalog, whose format may have none; what that format cannot write is
            // reported by the catalog's own
            try {
                $this->translator->getFile($file->pattern->sourceFormat(), $file->name(), $locale);
            } catch (UnwritableMessagesException) {
            }
        }

        try {
            $content = $this->content($file, $format, $base, $locale);
            $unwritten = [];
        } catch (UnwritableMessagesException $exception) {
            $content = $exception->content;
            $unwritten = $exception->messages;
        }

        $action = $base === null ? SyncAction::Created : ($content === $base ? SyncAction::Unchanged : SyncAction::Updated);

        if ($action !== SyncAction::Unchanged) {
            self::put($path, $content);
        }

        return new SyncedFile($path, $action, $this->machineKeys($file->name(), $locale), $unwritten);
    }

    /**
     * The file in $locale: over $base when the file exists.
     *
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    private function content(CatalogFile $file, string $format, string|null $base, string $locale): string
    {
        if ($base !== null) {
            return !$file->pattern->hasTemplate()
                ? $this->updated($format, $file->name(), $base, $locale)
                : $this->fromTemplate($format, $file->name(), $base, self::read($this->absolute($file->sourcePath($locale))), $locale);
        }

        // a new file over its template (a .pot), as msginit makes one: the comments, references and
        // flags of the template stay; without a template, written anew
        return !$file->pattern->hasTemplate()
            ? $this->translator->getFile($format, $file->name(), $locale)
            : $this->updated($format, $file->name(), self::read($this->absolute($file->sourcePath($locale))), $locale);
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

    /**
     * Keys of the file whose text in $locale a provider made.
     *
     * @return list<string>
     */
    private function machineKeys(string $name, string $locale): array
    {
        $root = $this->translator->findFile($name);

        return $root === null ? [] : $this->machineBranch($root, $locale, '');
    }

    /**
     * @return list<string>
     */
    private function machineBranch(Path $parent, string $locale, string $prefix): array
    {
        $keys = [];

        foreach ($this->translator->getFileBranch($parent->id) as $path) {
            $key = $prefix === '' ? $path->value : $prefix . '.' . $path->value;

            if ($path->groupId === null) {
                $keys = [...$keys, ...$this->machineBranch($path, $locale, $key)];
            } elseif (in_array(true, array_map(static fn (Translate $translate): bool|null => $translate->machine, $this->translator->getTranslates($path->groupId, $locale)), true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }
}
