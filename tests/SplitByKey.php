<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\SyncIcuI18nTranslator\DerivedFiles;

use function is_string;
use function json_decode;
use function ksort;

/**
 * A file per key of a JSON file: build/{locale}/{key}.txt with its text, the keys taken from the template
 * when there is one.
 *
 * @internal
 */
final class SplitByKey implements DerivedFiles
{
    /**
     * @var list<array{string, string|null}> the files and templates it was given
     */
    public array $calls = [];

    public function __construct(private readonly string|null $name = null)
    {
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        /** @var array<string, mixed> */
        return (array) json_decode($json, true);
    }

    public function files(string $path, string $content, string|null $template, string $locale): array
    {
        $this->calls[] = [$path, $template];
        $texts = self::decode($content);
        $files = [];

        foreach ($template === null ? $texts : self::decode($template) as $key => $unused) {
            $text = $texts[$key] ?? null;
            $files[$this->name ?? "build/{$locale}/{$key}.txt"] = is_string($text) ? $text : '';
        }

        ksort($files);

        return $files;
    }
}
