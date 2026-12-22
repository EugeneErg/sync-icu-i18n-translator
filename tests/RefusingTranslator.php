<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\SourceText;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationRequest;
use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationResult;
use EugeneErg\IcuI18nTranslator\TranslatorInterface;
use EugeneErg\IcuI18nTranslator\ValueObjects\Translated;
use RuntimeException;

use function array_map;
use function in_array;

/**
 * A provider that puts the language before a text and cannot translate some: it says so of each, or is down whole.
 */
final readonly class RefusingTranslator implements TranslatorInterface
{
    /**
     * @param list<string> $refused
     */
    public function __construct(private array $refused, private bool $partial)
    {
    }

    public function canTranslate(string $toLocale, string|null $fromLocale = null): bool
    {
        return true;
    }

    public function translate(TranslationRequest $request): TranslationResult
    {
        $refused = array_filter($request->texts, fn (SourceText $text): bool => in_array($text->pattern[0], $this->refused, true));

        if ($refused !== [] && !$this->partial) {
            throw new RuntimeException('The provider is down.');
        }

        return new TranslationResult(array_map(
            static fn (SourceText $text): Translated => new Translated(['[' . $request->toLocale . '] ', ...$text->pattern], 'en'),
            array_diff_key($request->texts, $refused),
        ));
    }
}
