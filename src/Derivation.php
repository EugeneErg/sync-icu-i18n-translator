<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\Exceptions\FormatCannotMergeException;
use EugeneErg\IcuI18nTranslator\Exceptions\FormatNotFoundException;
use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use EugeneErg\IcuI18nTranslator\Exceptions\UnwritableMessagesException;
use EugeneErg\IcuI18nTranslator\Translator;

use function explode;
use function in_array;
use function is_file;
use function str_replace;
use function str_starts_with;

/**
 * The files made from a translated one for programs to read: a gettext `.mo` beside its `.po`.
 *
 * @internal
 */
final readonly class Derivation
{
    public function __construct(
        private Translator $translator,
        private Folder $folder,
    ) {
    }

    /**
     * A derived file written anew from the translator, after the file it is made from.
     *
     * @throws SyncException
     * @throws TranslatorExceptionInterface
     */
    public function file(CatalogFile $file, DerivedFile $derived, string $path, string $source, string $locale): SyncedFile
    {
        $unwritten = [];

        try {
            $content = $derived->overSource
                ? $this->translator->updateFile($derived->format, $file->name(), $this->folder->read($this->folder->path($file->sourcePath($source))), $locale)
                : $this->translator->getFile($derived->format, $file->name(), $locale);
        } catch (UnwritableMessagesException $exception) {
            $content = $exception->content;
            $unwritten = $exception->messages;
        } catch (FormatNotFoundException $exception) {
            throw new SyncException('The translator has no formatter "' . $derived->format . '" for ' . $derived->template . '.', 0, $exception);
        } catch (FormatCannotMergeException $exception) {
            throw new SyncException('The format "' . $derived->format . '" of ' . $derived->template . ' cannot write over the source file.', 0, $exception);
        }

        return new SyncedFile($path, $this->folder->update($path, $content), unwritten: $unwritten);
    }

    /**
     * The files made from the file in $locale, written anew after it. A dry run plans them from the file as it
     * is: none for a file not written yet, as they depend on its texts.
     *
     * @return list<SyncedFile>
     *
     * @throws SyncException
     */
    public function files(CatalogFile $file, DerivedFiles $derived, string $source, string $locale, bool $dryRun): array
    {
        $relative = $file->path($locale);
        $path = $this->folder->path($relative);

        if ($dryRun && !is_file($path)) {
            return [];
        }

        $template = $file->pattern->hasTemplate() ? $this->folder->read($this->folder->path($file->sourcePath($source))) : null;
        $results = [];

        foreach ($derived->files($relative, $this->folder->read($path), $template, $locale) as $name => $content) {
            $name = (string) $name;

            if ($name === '' || str_starts_with($name, '/') || in_array('..', explode('/', str_replace('\\', '/', $name)), true)) {
                throw new SyncException('A derived file of ' . $relative . ' must be inside the folder, "' . $name . '" given.');
            }

            $target = $this->folder->path($name);

            if ($dryRun) {
                $results[] = $this->folder->plan($target);

                continue;
            }

            $results[] = new SyncedFile($target, $this->folder->update($target, $content));
        }

        return $results;
    }
}
