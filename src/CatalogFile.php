<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

/**
 * A file of the source language and where its translations go.
 */
final readonly class CatalogFile
{
    /**
     * @param array<string, string> $values the placeholders of the pattern but {locale}
     */
    public function __construct(
        public FilePattern $pattern,
        public array $values,
    ) {
    }

    /**
     * What the translator keeps the file under: one name whatever the language.
     */
    public function name(): string
    {
        return $this->pattern->name($this->values);
    }

    /**
     * The file in $locale, relative to the folder.
     */
    public function path(string $locale): string
    {
        return $this->pattern->path($this->values, $locale);
    }
}
