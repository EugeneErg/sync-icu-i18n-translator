<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\Exceptions\IncorrectTransferPatternException;
use EugeneErg\IcuI18nTranslator\Syntax\IcuSyntax;
use EugeneErg\IcuI18nTranslator\Syntax\MessageSyntaxInterface;
use EugeneErg\ICUMessageFormatParser\DataTransferObjects\Types;

use function str_contains;

/**
 * ICU where "|" has no form, as in a Laravel line.
 */
final readonly class PipeRefusingSyntax implements MessageSyntaxInterface
{
    public function __construct(private IcuSyntax $icu = new IcuSyntax())
    {
    }

    public function toIcu(string $message, string $locale): Types
    {
        return $this->icu->toIcu($message, $locale);
    }

    public function fromIcu(Types $message, string $locale): string
    {
        $text = $this->icu->fromIcu($message, $locale);

        return str_contains($text, '|') ? throw new IncorrectTransferPatternException('"|" has no form') : $text;
    }
}
