<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\Exceptions\FormatCannotMergeException;
use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use EugeneErg\IcuI18nTranslator\Exceptions\UnwritableMessagesException;
use EugeneErg\IcuI18nTranslator\ImportMode;
use EugeneErg\IcuI18nTranslator\Translator;

use function is_file;

/**
 * One file in one language: what people changed in it goes to the translator, what the translator has goes to it.
 *
 * @internal
 */
final readonly class Translations
{
    public function __construct(
        private Translator $translator,
        private Folder $folder,
    ) {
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
    public function read(CatalogFile $file, string $locale, ImportMode $mode, array $except = []): string|null
    {
        $path = $this->folder->path($file->path($locale));

        if (!is_file($path)) {
            return null;
        }

        $content = $this->folder->read($path);
        $this->translator->importTranslations($file->pattern->format, $file->name(), $content, $locale, mode: $mode, except: $except);

        return $content;
    }

    /**
     * Translates what the file misses, as the format of its source reads it: with its markup kept (inline code of
     * Markdown), which the format of the translations may not have. What cannot be written is reported by the format of
     * the translations.
     *
     * @throws TranslatorExceptionInterface
     */
    public function translate(CatalogFile $file, string $locale): void
    {
        try {
            $this->translator->getFile($file->pattern->sourceFormat(), $file->name(), $locale);
        } catch (UnwritableMessagesException) {
        }
    }

    /**
     * @return list<string>
     *
     * @throws TranslatorExceptionInterface
     */
    public function machineKeys(CatalogFile $file, string $locale): array
    {
        return $this->translator->getMachineKeys($file->name(), $locale);
    }

    /**
     * @param list<string> $again keys that are to be translated again
     *
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    public function write(CatalogFile $file, string $locale, array $again): SyncedFile
    {
        $path = $this->folder->path($file->path($locale));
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
            $this->folder->write($path, $content);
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
                : $this->fromTemplate($format, $file->name(), $base, $this->folder->read($this->folder->path($file->sourcePath($locale))), $locale);
        }

        // a new file over its template (a .pot), as msginit makes one: the comments, references and
        // flags of the template stay; without a template, written anew
        return !$file->pattern->hasTemplate()
            ? $this->translator->getFile($format, $file->name(), $locale)
            : $this->updated($format, $file->name(), $this->folder->read($this->folder->path($file->sourcePath($locale))), $locale);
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
