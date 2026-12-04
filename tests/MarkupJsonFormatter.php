<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\TranslationFile;
use EugeneErg\IcuI18nTranslator\FileLanguages;
use EugeneErg\IcuI18nTranslator\Markup\Markup;
use EugeneErg\IcuI18nTranslator\MarkupFormatterInterface;
use EugeneErg\JsonFormatterIcuI18nTranslator\JsonFormatter;

/**
 * JSON whose texts are XML, `<code>` a code: as Markdown reads inline code.
 *
 * @internal
 */
final readonly class MarkupJsonFormatter implements MarkupFormatterInterface
{
    public function __construct(private JsonFormatter $json = new JsonFormatter())
    {
    }

    public function markup(): Markup
    {
        return new Markup(['code']);
    }

    public function languages(): FileLanguages
    {
        return $this->json->languages();
    }

    public function parse(string $content, string $locale): TranslationFile
    {
        return $this->json->parse($content, $locale);
    }

    public function format(TranslationFile $file): string
    {
        return $this->json->format($file);
    }
}
