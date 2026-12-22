<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

/**
 * The contexts of the messages of a folder, by keys with what stands before the keys of each file
 * ("orders.status.*"), as the contexts of one file ("status.*").
 *
 * @internal
 */
final class KeyContexts
{
    /**
     * @var array<array-key, true> the patterns some message has
     */
    private array $used = [];

    /**
     * @param array<array-key, string> $contexts
     */
    public function __construct(private readonly array $contexts)
    {
    }

    /**
     * What is left of a pattern after it matched $prefix: a "*" may take any part of it, so there may be several.
     * ("*.open" after "menu." is "*.open", for menu.file.open, and "open", for menu.open.).
     *
     * @return list<string>
     */
    private static function rests(string $pattern, string $prefix): array
    {
        $positions = self::afterStars($pattern, [0 => true]);

        foreach ($prefix === '' ? [] : str_split($prefix) as $character) {
            $next = [];

            foreach (array_keys($positions) as $position) {
                if (($pattern[$position] ?? '') === '*') {
                    $next[$position] = true;
                } elseif (($pattern[$position] ?? '') === $character) {
                    $next[$position + 1] = true;
                }
            }

            $positions = self::afterStars($pattern, $next);
        }

        ksort($positions);

        return array_map(static fn (int $position): string => substr($pattern, $position), array_keys($positions));
    }

    /**
     * A "*" may match nothing: where one stands, what is after it may match as well.
     *
     * @param array<int, true> $positions
     *
     * @return array<int, true>
     */
    private static function afterStars(string $pattern, array $positions): array
    {
        foreach (array_keys($positions) as $position) {
            while (($pattern[$position] ?? '') === '*') {
                $positions[++$position] = true;
            }
        }

        return $positions;
    }

    /**
     * Gives $add the contexts of a file whose keys come after $prefix.
     *
     * @param callable(array<array-key, string>): list<string> $add returns those of them that no message has
     */
    public function give(string $prefix, callable $add): void
    {
        $contexts = [];
        $patterns = [];

        foreach ($this->contexts as $pattern => $context) {
            foreach (self::rests((string) $pattern, $prefix) as $rest) {
                if ($rest !== '' && !isset($contexts[$rest])) {
                    $contexts[$rest] = $context;
                    $patterns[$rest] = $pattern;
                }
            }
        }

        foreach (array_diff_key($patterns, array_flip($add($contexts))) as $pattern) {
            $this->used[$pattern] = true;
        }
    }

    /**
     * @return list<string>
     */
    public function unused(): array
    {
        return array_map('strval', array_keys(array_diff_key($this->contexts, $this->used)));
    }
}
