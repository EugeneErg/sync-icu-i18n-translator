<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

/**
 * A file made from another one for a program to read, never edited by hand: a gettext .mo beside its .po,
 * WordPress's .l10n.php. It is written anew from the translator after its file, and never read back — a
 * compiled format may not say which texts a person checked, so reading it would take machine texts for theirs.
 */
final readonly class DerivedFile
{
    /**
     * @param string $template where the file is, with the placeholders of the template of its pattern
     * @param string $format the name of the formatter in the translator
     */
    public function __construct(
        public string $template,
        public string $format,
    ) {
    }
}
