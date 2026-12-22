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
     * What stands before the keys of the file in the keys of the folder: "orders." for the keys of Laravel's orders.php.
     */
    public function keyPrefix(): string
    {
        return $this->pattern->keyPrefix($this->values);
    }

    /**
     * The file of the source language $locale, relative to the folder: a template of its own (a .pot) or the
     * file in $locale.
     */
    public function sourcePath(string $locale): string
    {
        return $this->pattern->sourcePath($this->values, $locale);
    }

    /**
     * The file in $locale, relative to the folder.
     */
    public function path(string $locale): string
    {
        return $this->pattern->path($this->values, $locale);
    }
}
