<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\SyncIcuI18nTranslator\DerivedFile;
use EugeneErg\SyncIcuI18nTranslator\FilePattern;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class FilePatternTest extends TestCase
{
    #[Test]
    public function laravelFiles(): void
    {
        $pattern = new FilePattern('lang/{locale}/{path}.php', 'php', 'lang/{path}.php');

        $this->assertSame('lang', $pattern->directory());
        $this->assertSame(['path' => 'admin/users'], $pattern->match('lang/en/admin/users.php', 'en'));
        $this->assertNull($pattern->match('lang/ru/admin/users.php', 'en'), 'another language');
        $this->assertNull($pattern->match('lang/en.json', 'en'));
        $this->assertSame('lang/ru/admin/users.php', $pattern->path(['path' => 'admin/users'], 'ru'));
        $this->assertSame('lang/admin/users.php', $pattern->name(['path' => 'admin/users']));
    }

    #[Test]
    public function symfonyDomains(): void
    {
        $pattern = new FilePattern('translations/{domain}+intl-icu.{locale}.yaml', 'yaml');

        $this->assertSame('translations', $pattern->directory());
        $this->assertSame(['domain' => 'messages'], $pattern->match('translations/messages+intl-icu.en.yaml', 'en'));
        $this->assertNull($pattern->match('translations/admin/messages+intl-icu.en.yaml', 'en'), 'a name part has no "/"');
        $this->assertNull($pattern->match('translations/messages.en.yaml', 'en'));
        $this->assertSame('translations/validators+intl-icu.*.yaml', $pattern->name(['domain' => 'validators']), 'the template with "*" for the locale');
    }

    #[Test]
    public function aFileInTheFolderItself(): void
    {
        $pattern = new FilePattern('{locale}.json', 'json');

        $this->assertSame('', $pattern->directory());
        $this->assertSame([], $pattern->match('en.json', 'en'));
        $this->assertSame('ru.json', $pattern->path([], 'ru'));
        $this->assertSame('*.json', $pattern->name([]));
    }

    #[Test]
    public function aSourceOfItsOwn(): void
    {
        $pattern = new FilePattern('languages/{domain}-{locale}.po', 'po', '{domain}', 'languages/{domain}.pot');

        $this->assertSame('languages', $pattern->directory());
        $this->assertSame(['domain' => 'shop'], $pattern->match('languages/shop.pot', 'en_US'));
        $this->assertNull($pattern->match('languages/shop-en_US.po', 'en_US'), 'the source is the template of its own');
        $this->assertSame('languages/shop.pot', $pattern->sourcePath(['domain' => 'shop'], 'en_US'));
        $this->assertSame('languages/shop-de_DE.po', $pattern->path(['domain' => 'shop'], 'de_DE'));
        $this->assertSame('shop', $pattern->name(['domain' => 'shop']));
        $this->assertSame('', (new FilePattern('{locale}.json', 'json', source: 'source.json'))->directory());
        $this->assertSame('lang/en/a.php', (new FilePattern('lang/{locale}/{path}.php', 'php'))->sourcePath(['path' => 'a'], 'en'));
    }

    #[Test]
    public function derivedFiles(): void
    {
        $mo = new DerivedFile('languages/{domain}-{locale}.mo', 'mo');
        $pattern = new FilePattern('languages/{domain}-{locale}.po', 'po', '{domain}', 'languages/{domain}.pot', [$mo]);

        $this->assertSame([$mo], $pattern->derived);
        $this->assertSame('languages/shop-de_DE.mo', $pattern->derivedPath($mo, ['domain' => 'shop'], 'de_DE'));
    }

    #[Test]
    public function aDerivedFileHasThePlaceholdersOfItsTemplate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The derived file "{domain}.mo" must have the placeholders of the template: domain, locale.');

        new FilePattern('{domain}-{locale}.po', 'po', derived: [new DerivedFile('{domain}.mo', 'mo')]);
    }

    #[Test]
    public function keysOfAFile(): void
    {
        $this->assertSame('admin/users.', (new FilePattern('lang/{locale}/{path}.php', 'php', keys: '{path}.'))->keyPrefix(['path' => 'admin/users']));
        $this->assertSame('', (new FilePattern('lang/{locale}.json', 'json'))->keyPrefix([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The keys "{domain}." must have only placeholders of the template: locale, path.');

        new FilePattern('lang/{locale}/{path}.php', 'php', keys: '{domain}.');
    }

    #[Test]
    #[DataProvider('provideInvalidCases')]
    public function invalid(string $template, string|null $name, string $message, string|null $source = null): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new FilePattern($template, 'php', $name, $source);
    }

    /**
     * @return iterable<string, array{0: string, 1: string|null, 2: string, 3?: string}>
     */
    public static function provideInvalidCases(): iterable
    {
        yield 'no locale' => ['lang/{path}.php', null, 'has no {locale}'];

        yield 'a placeholder twice' => ['{locale}/{path}/{path}.php', null, 'has a placeholder twice'];

        yield 'a name without a placeholder' => ['lang/{locale}/{path}.php', 'lang/all.php', 'must have the placeholders of the template but {locale}: path'];

        yield 'a name with the locale' => ['lang/{locale}/{path}.php', 'lang/{locale}/{path}', 'must have the placeholders'];

        yield 'a name with an unknown placeholder' => ['lang/{locale}/{path}.php', 'lang/{path}/{domain}', 'must have the placeholders'];

        yield 'a source with the locale' => ['{domain}-{locale}.po', null, 'The source "{locale}.pot" must have the placeholders of the template but {locale}: domain', '{locale}.pot'];

        yield 'a source without a placeholder' => ['{domain}-{locale}.po', null, 'must have the placeholders', 'all.pot'];

        yield 'a source with an unknown placeholder' => ['{domain}-{locale}.po', null, 'must have the placeholders', '{domain}/{path}.pot'];
    }
}
