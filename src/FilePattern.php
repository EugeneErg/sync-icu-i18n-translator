<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

use InvalidArgumentException;

use function array_diff;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_string;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function preg_replace_callback;
use function preg_split;
use function str_replace;
use function strpos;
use function strrpos;
use function substr;

use const PREG_SPLIT_DELIM_CAPTURE;

/**
 * Where the files of one format are, for every language.
 *
 * The template is a path relative to the folder, with placeholders in braces:
 * - `{locale}`, required, the language: `lang/{locale}/…`, `messages.{locale}.yaml`;
 * - `{path}`, any part of a path, folders included: `lang/{locale}/{path}.php`;
 * - any other name, one part of a file or folder name without "/": `{domain}+intl-icu.{locale}.yaml`.
 *
 * The name is what the translator keeps the file under, the same for every language: a template of the same
 * placeholders without `{locale}` (`lang/{path}.php`). It must tell the files apart, so it has all of them.
 */
final readonly class FilePattern
{
    private const PLACEHOLDER = '/\\{([a-z_][a-z0-9_]*)\\}/i';

    /**
     * @param string $template where a file is, relative to the folder
     * @param string $format the name of the formatter in the translator
     * @param string|null $name what the translator keeps the file under; the template with `{locale}` as "*" when null
     * @param string|null $source where the file of the source language is when it is not where the template puts it:
     *                            a template of the same placeholders without `{locale}`, as a gettext .pot beside
     *                            the .po files (`languages/{domain}.pot` for `languages/{domain}-{locale}.po`)
     * @param list<DerivedFile|DerivedFiles> $derived files made from this one in every language: a .mo beside a .po,
     *                                                a JSON per script of WordPress
     * @param string|null $sourceFormat the formatter of the source file when it is not $format: Markdown pages
     *                                  translated through PO catalogs; null for $format
     * @param string|null $keys what stands before the keys of a file in the contexts of a sync, with placeholders of the
     *                          template: "{path}." for Laravel's PHP files; null for nothing, as in its lang/{locale}.json
     */
    public function __construct(
        public string $template,
        public string $format,
        public string|null $name = null,
        public string|null $source = null,
        public array $derived = [],
        public string|null $sourceFormat = null,
        public string|null $keys = null,
    ) {
        $placeholders = self::placeholders($template);

        if (!in_array('locale', $placeholders, true)) {
            throw new InvalidArgumentException('The template "' . $template . '" has no {locale}.');
        }

        if (count($placeholders) !== count(array_unique($placeholders))) {
            throw new InvalidArgumentException('The template "' . $template . '" has a placeholder twice.');
        }

        if ($sourceFormat !== null && $sourceFormat !== $format && $source === null) {
            throw new InvalidArgumentException('The source of "' . $template . '" in another format must have a file of its own: give $source.');
        }

        if ($source !== null) {
            $sourced = self::placeholders($source);

            if (in_array('locale', $sourced, true) || array_diff($sourced, $placeholders) !== [] || array_diff($placeholders, $sourced, ['locale']) !== []) {
                throw new InvalidArgumentException(
                    'The source "' . $source . '" must have the placeholders of the template but {locale}: '
                    . implode(', ', array_values(array_diff($placeholders, ['locale']))) . '.',
                );
            }
        }

        foreach ($derived as $file) {
            if ($file instanceof DerivedFiles) {
                continue;
            }

            $own = self::placeholders($file->template);

            if (array_diff($own, $placeholders) !== [] || array_diff($placeholders, $own) !== []) {
                throw new InvalidArgumentException(
                    'The derived file "' . $file->template . '" must have the placeholders of the template: '
                    . implode(', ', $placeholders) . '.',
                );
            }
        }

        if (array_diff(self::placeholders((string) $keys), $placeholders) !== []) {
            throw new InvalidArgumentException('The keys "' . $keys . '" must have only placeholders of the template: ' . implode(', ', $placeholders) . '.');
        }

        $named = self::placeholders($this->nameTemplate());
        $missing = array_diff(array_diff($placeholders, ['locale']), $named);

        if ($missing !== [] || in_array('locale', $named, true) || array_diff($named, $placeholders) !== []) {
            throw new InvalidArgumentException(
                'The name "' . $this->nameTemplate() . '" must have the placeholders of the template but {locale}: '
                . implode(', ', array_values(array_diff($placeholders, ['locale']))) . '.',
            );
        }
    }

    /**
     * @return list<string>
     */
    private static function placeholders(string $template): array
    {
        preg_match_all(self::PLACEHOLDER, $template, $matches);

        return $matches[1];
    }

    /**
     * @param array<string, string> $values
     */
    private static function fill(string $template, array $values): string
    {
        return (string) preg_replace_callback(self::PLACEHOLDER, static fn (array $match): string => $values[$match[1]] ?? $match[0], $template);
    }

    /**
     * The folder under which the files are, relative to the folder of the sync: the template up to the
     * last "/" before its first placeholder ('' for the folder itself).
     */
    public function directory(): string
    {
        $template = $this->source ?? $this->template;
        $first = strpos($template, '{');
        $slash = strrpos($first === false ? $template : substr($template, 0, $first), '/');

        return $slash === false ? '' : substr($template, 0, $slash);
    }

    /**
     * The values of the placeholders if $path (relative, with "/") is a file of the pattern in $locale, the
     * language of the source: with a source template, a file of that template.
     *
     * @return array<string, string>|null
     */
    public function match(string $path, string $locale): array|null
    {
        $regex = '';
        $parts = preg_split(self::PLACEHOLDER, $this->source ?? $this->template, -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts === false ? [] : $parts as $index => $part) {
            $regex .= match (true) {
                $index % 2 === 0 => preg_quote($part, '#'),
                $part === 'locale' => preg_quote($locale, '#'),
                $part === 'path' => '(?<path>[^/].*?)',
                default => '(?<' . $part . '>[^/]+?)',
            };
        }

        if (preg_match('#\\A' . $regex . '\\z#', $path, $match) !== 1) {
            return null;
        }

        $values = [];

        foreach ($match as $key => $value) {
            if (is_string($key)) {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    /**
     * Where the file of $values is in $locale, relative to the folder.
     *
     * @param array<string, string> $values
     */
    public function path(array $values, string $locale): string
    {
        return self::fill($this->template, [...$values, 'locale' => $locale]);
    }

    /**
     * Where a derived file of $values is in $locale, relative to the folder.
     *
     * @param array<string, string> $values
     */
    public function derivedPath(DerivedFile $file, array $values, string $locale): string
    {
        return self::fill($file->template, [...$values, 'locale' => $locale]);
    }

    /**
     * Where the file of $values in the source language is, relative to the folder.
     *
     * @param array<string, string> $values
     */
    public function sourcePath(array $values, string $locale): string
    {
        return $this->source === null ? $this->path($values, $locale) : self::fill($this->source, $values);
    }

    /**
     * What the translator keeps the file of $values under.
     *
     * @param array<string, string> $values
     */
    public function name(array $values): string
    {
        return self::fill($this->nameTemplate(), $values);
    }

    /**
     * What stands before the keys of the file of $values.
     *
     * @param array<string, string> $values
     */
    public function keyPrefix(array $values): string
    {
        return self::fill((string) $this->keys, $values);
    }

    /**
     * The formatter that reads the source file.
     */
    public function sourceFormat(): string
    {
        return $this->sourceFormat ?? $this->format;
    }

    /**
     * Whether the source file is a template of the files (a .pot of .po files): of its own, in their format.
     */
    public function hasTemplate(): bool
    {
        return $this->source !== null && $this->sourceFormat() === $this->format;
    }

    private function nameTemplate(): string
    {
        return $this->name ?? str_replace('{locale}', '*', $this->template);
    }
}
