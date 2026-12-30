<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\UnwrittenMessage;
use EugeneErg\IcuI18nTranslator\Entities\Group;
use EugeneErg\IcuI18nTranslator\Exceptions\TranslationFailedException;
use EugeneErg\IcuI18nTranslator\Testing\InMemoryGroupRepository;
use EugeneErg\IcuI18nTranslator\Testing\InMemoryGroupTranslateRepository;
use EugeneErg\IcuI18nTranslator\Testing\InMemoryPathRepository;
use EugeneErg\IcuI18nTranslator\Testing\InMemoryTranslateRepository;
use EugeneErg\IcuI18nTranslator\Testing\InMemoryTranslator;
use EugeneErg\IcuI18nTranslator\Translator;
use EugeneErg\ICUMessageFormatParser\Parser;
use EugeneErg\JsonFormatterIcuI18nTranslator\JsonFormatter;
use EugeneErg\PoFormatterIcuI18nTranslator\PoFormatter;
use EugeneErg\SyncIcuI18nTranslator\CatalogSync;
use EugeneErg\SyncIcuI18nTranslator\DerivedFile;
use EugeneErg\SyncIcuI18nTranslator\FilePattern;
use EugeneErg\SyncIcuI18nTranslator\SyncAction;
use EugeneErg\SyncIcuI18nTranslator\SyncedFile;
use EugeneErg\SyncIcuI18nTranslator\SyncException;
use EugeneErg\SyncIcuI18nTranslator\SyncResult;
use EugeneErg\YamlFormatterIcuI18nTranslator\YamlFormatter;
use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function array_map;
use function chmod;
use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function is_dir;
use function json_decode;
use function mkdir;
use function posix_geteuid;
use function rmdir;
use function str_replace;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const GLOB_BRACE;

/**
 * @internal
 */
final class CatalogSyncTest extends TestCase
{
    private const DICTIONARY = ['Hello' => 'Привет', 'Bye' => 'Пока', 'Save' => 'Сохранить', 'Users' => 'Пользователи'];

    private string $root = '';

    private InMemoryTranslator $memory;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/catalog-sync-' . uniqid();
        $this->memory = new InMemoryTranslator(['json' => new JsonFormatter(), 'yaml' => new YamlFormatter(), 'po' => new PoFormatter()], self::DICTIONARY);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }

        /** @var iterable<SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($files as $file) {
            chmod($file->getPathname(), 0o777);
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($this->root);
    }

    private static function split(string|null $name = null): SplitByKey
    {
        return new SplitByKey($name);
    }

    #[Test]
    public function createsTheFilesOfEveryLanguage(): void
    {
        $this->source();

        $this->assertSame(
            [
                ['lang/ru/admin/users.json', 'Created', ['title']],
                ['lang/ru/messages.json', 'Created', ['hello', 'nested.save']],
                ['translations/messages.ru.yaml', 'Created', ['bye']],
            ],
            $this->shown($this->sync()->sync('en', ['en', 'ru'])),
        );
        $this->assertSame("{\n" . '    "hello": "Привет",' . "\n" . '    "nested": {' . "\n" . '        "save": "Сохранить"' . "\n    }\n}\n", $this->get('lang/ru/messages.json'));
        $this->assertSame("bye: Пока\n", $this->get('translations/messages.ru.yaml'));
        $this->assertNotNull($this->memory->translator->findFile('lang/messages.json'), 'kept under its name');
        $this->assertNotNull($this->memory->translator->findFile('translations/messages.*.yaml'));
    }

    #[Test]
    public function keepsWhatAPersonWroteAndTranslatesOnlyWhatIsMissing(): void
    {
        $this->source();
        $this->sync()->sync('en', ['ru']);
        $this->put('lang/ru/messages.json', '{"hello": "Здравствуйте", "nested": {"save": "Сохранить"}}');
        $this->put('translations/messages.ru.yaml', "bye: До свидания\n");
        $this->put('lang/en/messages.json', '{"hello": "Hello", "nested": {"save": "Save"}, "bye": "Bye"}');
        $requests = $this->memory->machine->requests;

        $this->assertSame(
            [
                ['lang/ru/admin/users.json', 'Unchanged', ['title']],
                ['lang/ru/messages.json', 'Updated', ['nested.save', 'bye']],
                ['translations/messages.ru.yaml', 'Updated', []],
            ],
            $this->shown($this->sync()->sync('en', ['ru'])),
        );
        $this->assertStringContainsString('"hello": "Здравствуйте"', $this->get('lang/ru/messages.json'));
        $this->assertSame("bye: 'До свидания'\n", $this->get('translations/messages.ru.yaml'), 'a format that cannot write over a file is written anew, with its texts');
        $this->assertSame([...$requests], $this->memory->machine->requests, '"Bye" was translated before and is reused');
    }

    #[Test]
    public function aDryRunSaysWhatWouldBeWrittenAndTouchesNothing(): void
    {
        $this->source();
        $this->put('lang/ru/messages.json', '{}');

        $this->assertSame(
            [
                ['lang/ru/admin/users.json', 'Created', []],
                ['lang/ru/messages.json', 'Updated', []],
                ['translations/messages.ru.yaml', 'Created', []],
            ],
            $this->shown($this->sync()->sync('en', ['ru'], dryRun: true)),
        );
        $this->assertSame('{}', $this->get('lang/ru/messages.json'));
        $this->assertNull($this->memory->translator->findFile('lang/messages.json'));
    }

    #[Test]
    public function aFileOfTwoPatternsBelongsToTheFirst(): void
    {
        $this->put('en.json', '{"hello": "Hello"}');

        $files = $this->sync([new FilePattern('{locale}.json', 'json', 'first'), new FilePattern('{locale}.json', 'json', 'second')])->files('en');

        $this->assertCount(1, $files);
        $this->assertSame('first', $files[0]->name());
    }

    #[Test]
    public function noSourceFilesAreAnError(): void
    {
        $this->expectException(SyncException::class);
        $this->expectExceptionMessage('No files of the source language "en" in ' . $this->root . ': lang/en/{path}.json, translations/{domain}.en.yaml.');

        $this->sync()->sync('en', ['ru']);
    }

    #[Test]
    public function aFormatTheTranslatorDoesNotHaveIsNamed(): void
    {
        $this->put('en.xlf', '');

        $this->expectException(SyncException::class);
        $this->expectExceptionMessage('The translator has no formatter "xliff" for {locale}.xlf.');

        $this->sync([new FilePattern('{locale}.xlf', 'xliff')])->sync('en', ['ru']);
    }

    #[Test]
    public function aFileThatCannotBeWrittenIsNamed(): void
    {
        $this->put('en.json', '{"hello": "Hello"}');
        $this->put('ru.json/.keep', ''); // a folder where the file should be

        $this->expectException(SyncException::class);
        $this->expectExceptionMessage('Cannot write ' . $this->root . '/ru.json.');

        $this->sync([new FilePattern('{locale}.json', 'json')])->sync('en', ['ru']);
    }

    /**
     * The new file is written beside the old one and takes its place: with its mode, through a link, leaving nothing.
     */
    #[Test]
    public function aFileIsReplacedAsAWhole(): void
    {
        $this->put('en.json', '{"hello": "Hello"}');
        $this->put('shared/ru.json', '{}');
        chmod($this->root . '/shared/ru.json', 0o640);
        symlink($this->root . '/shared/ru.json', $this->root . '/ru.json');
        $before = fileinode($this->root . '/shared/ru.json');

        $this->sync([new FilePattern('{locale}.json', 'json')])->sync('en', ['ru']);

        clearstatcache();
        $this->assertTrue(is_link($this->root . '/ru.json'));
        $this->assertStringContainsString('Привет', $this->get('shared/ru.json'));
        $this->assertNotSame($before, fileinode($this->root . '/shared/ru.json'), 'not written in place');
        $this->assertSame(0o640, (int) fileperms($this->root . '/shared/ru.json')&0o777);
        $this->assertSame([], glob($this->root . '/{,shared/}*.tmp', GLOB_BRACE));
        unlink($this->root . '/ru.json');
    }

    /**
     * As a full disk does: nothing is left beside the file. Here its name is as long as a name can be.
     */
    #[Test]
    public function aFileThatCannotBeWrittenBesideIsNamed(): void
    {
        $name = str_repeat('a', 248);
        $this->put('en/' . $name . '.json', '{"hello": "Hello"}');

        $this->expectException(SyncException::class);
        $this->expectExceptionMessage('Cannot write ' . $this->root . '/ru/' . $name . '.json.');

        $this->sync([new FilePattern('{locale}/{path}.json', 'json')])->sync('en', ['ru']);
    }

    #[Test]
    public function aFolderThatCannotBeMadeIsNamed(): void
    {
        $this->put('en/a.json', '{"hello": "Hello"}');
        $this->put('ru', 'a file where the folder should be');

        $this->expectException(SyncException::class);
        $this->expectExceptionMessage('Cannot write ' . $this->root . '/ru/a.json.');

        $this->sync([new FilePattern('{locale}/{path}.json', 'json')])->sync('en', ['ru']);
    }

    #[Test]
    public function aFileThatCannotBeReadIsNamed(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root reads every file');
        }

        $this->put('en.json', '{"hello": "Hello"}');
        chmod($this->root . '/en.json', 0o000);

        $this->expectException(SyncException::class);
        $this->expectExceptionMessage('Cannot read ' . $this->root . '/en.json.');

        $this->sync([new FilePattern('{locale}.json', 'json')])->sync('en', ['ru']);
    }

    #[Test]
    public function aSourceOfItsOwnIsReadAndNeverWritten(): void
    {
        $this->put('i18n/shop.json', '{"greeting": "Hello"}');
        $sync = $this->sync([new FilePattern('i18n/shop.{locale}.json', 'json', 'shop', 'i18n/shop.json')]);

        $results = $sync->sync('en', ['en', 'ru']);

        $this->assertSame([['i18n/shop.ru.json', 'Created', ['greeting']]], $this->shown($results));
        $this->assertSame("{\n    \"greeting\": \"Привет\"\n}", $this->get('i18n/shop.ru.json'), 'written over the source, in its layout');
        $this->assertFileDoesNotExist($this->root . '/i18n/shop.en.json');
        $this->assertSame('{"greeting": "Hello"}', $this->get('i18n/shop.json'));
    }

    #[Test]
    public function aNewFileIsWrittenOverItsTemplate(): void
    {
        // as WordPress's make-pot writes it: references, notes for translators, php-format
        $this->put('languages/shop.pot', "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\n"
            . "#. translators: on the front page\n#: shop.php:12\nmsgid \"Hello\"\nmsgstr \"\"\n\n"
            . "#: shop.php:20\n#, php-format\nmsgid \"Bye %s\"\nmsgstr \"\"\n");
        $sync = $this->sync([new FilePattern('languages/{domain}-{locale}.po', 'po', '{domain}', 'languages/{domain}.pot')]);

        $this->assertSame([['languages/shop-ru.po', 'Created', ['Hello', 'Bye %s']]], $this->shown($sync->sync('en', ['ru'])));
        $this->assertStringEndsWith(
            "#. translators: on the front page\n#: shop.php:12\n#, fuzzy\nmsgid \"Hello\"\nmsgstr \"Привет\"\n\n"
            . "#: shop.php:20\n#, fuzzy, php-format\nmsgid \"Bye %s\"\nmsgstr \"Пока %s\"\n",
            $this->get('languages/shop-ru.po'),
        );
        $this->assertStringContainsString('"Language: ru\\n"', $this->get('languages/shop-ru.po'));
    }

    #[Test]
    public function aFileIsBroughtUpToDateWithItsTemplate(): void
    {
        $this->put('languages/shop.pot', "#: shop.php:12\nmsgid \"Hello\"\nmsgstr \"\"\n");
        $sync = $this->sync([new FilePattern('languages/{domain}-{locale}.po', 'po', '{domain}', 'languages/{domain}.pot')]);
        $sync->sync('en', ['ru']);
        $this->put('languages/shop-ru.po', "# a translator's comment\n" . $this->get('languages/shop-ru.po'));

        // the code moved and a text came: references and notes come from the .pot, as msgmerge takes them
        $this->put('languages/shop.pot', "#: shop.php:40\nmsgid \"Hello\"\nmsgstr \"\"\n\n#. translators: a button\n#: cart.php:3\nmsgid \"Save\"\nmsgstr \"\"\n");

        $this->assertSame([['languages/shop-ru.po', 'Updated', ['Hello', 'Save']]], $this->shown($sync->sync('en', ['ru'])));
        $this->assertStringEndsWith(
            "# a translator's comment\n#: shop.php:40\n#, fuzzy\nmsgid \"Hello\"\nmsgstr \"Привет\"\n\n"
            . "#. translators: a button\n#: cart.php:3\n#, fuzzy\nmsgid \"Save\"\nmsgstr \"Сохранить\"\n",
            $this->get('languages/shop-ru.po'),
        );
    }

    #[Test]
    public function aSourceInAnotherFormatIsTranslatedThroughTheCatalog(): void
    {
        // as a Markdown page through PO catalogs: the source in its format, the catalog in another, and the
        // page in the language written over the source page
        $this->put('src/shop.json', '{"greeting": "Hello", "farewell": "Bye"}');
        $sync = $this->sync([new FilePattern('i18n/shop.{locale}.yaml', 'yaml', 'shop', 'src/shop.json', [new DerivedFile('build/shop.{locale}.json', 'json', overSource: true)], 'json')]);

        $this->assertSame([['i18n/shop.ru.yaml', 'Created', ['greeting', 'farewell']], ['build/shop.ru.json', 'Created', []]], $this->shown($sync->sync('en', ['ru'])));
        $this->assertSame(['greeting' => 'Привет', 'farewell' => 'Пока'], json_decode($this->get('build/shop.ru.json'), true), 'the source file in the language');

        // a person corrects the catalog: the page follows
        $this->put('i18n/shop.ru.yaml', str_replace('Пока', 'До встречи', $this->get('i18n/shop.ru.yaml')));
        $sync->sync('en', ['ru']);

        $this->assertSame(['greeting' => 'Привет', 'farewell' => 'До встречи'], json_decode($this->get('build/shop.ru.json'), true));
    }

    #[Test]
    public function textsAreTranslatedAsTheirSourceFormatReadsThem(): void
    {
        // the markup of the source format is kept: the provider gets the words, the code is a placeholder
        $memory = new InMemoryTranslator(['markup' => new MarkupJsonFormatter(), 'yaml' => new YamlFormatter()], ['Run ' => 'Запустите ', ' now' => ' сейчас']);
        $this->put('src/shop.json', '{"run": "Run <code>make</code> now"}');

        (new CatalogSync($memory->translator, $this->root . '/', [new FilePattern('i18n/shop.{locale}.yaml', 'yaml', 'shop', 'src/shop.json', sourceFormat: 'markup')]))->sync('en', ['ru']);

        $this->assertSame(['Run {0} now'], $memory->machine->requests);
        $this->assertSame("run: 'Запустите <code>make</code> сейчас'\n", $this->get('i18n/shop.ru.yaml'));

        // a text the catalog has is not asked again, by a translator that remembers nothing between runs
        $fresh = new InMemoryTranslator(['markup' => new MarkupJsonFormatter(), 'yaml' => new YamlFormatter()], ['Run ' => 'Бегите ', ' now' => ' теперь']);
        (new CatalogSync($fresh->translator, $this->root . '/', [new FilePattern('i18n/shop.{locale}.yaml', 'yaml', 'shop', 'src/shop.json', sourceFormat: 'markup')]))->sync('en', ['ru']);

        $this->assertSame([], $fresh->machine->requests);
        $this->assertSame("run: 'Запустите <code>make</code> сейчас'\n", $this->get('i18n/shop.ru.yaml'));
    }

    #[Test]
    public function aSourceInAnotherFormatNeedsAFileOfItsOwn(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The source of "i18n/{locale}.yaml" in another format must have a file of its own: give $source.');

        new FilePattern('i18n/{locale}.yaml', 'yaml', 'shop', sourceFormat: 'json');
    }

    #[Test]
    public function aFormatThatCannotWriteOverTheSourceIsNamed(): void
    {
        $this->put('src/shop.json', '{"greeting": "Hello"}');

        $this->expectException(SyncException::class);
        $this->expectExceptionMessage('The format "yaml" of build/shop.{locale}.yaml cannot write over the source file.');

        $this->sync([new FilePattern('i18n/shop.{locale}.json', 'json', 'shop', 'src/shop.json', [new DerivedFile('build/shop.{locale}.yaml', 'yaml', overSource: true)])])->sync('en', ['ru']);
    }

    #[Test]
    public function aMissingSourceOfItsOwnIsNamed(): void
    {
        $this->expectException(SyncException::class);
        $this->expectExceptionMessage('No files of the source language "en" in ' . $this->root . ': i18n/shop.json.');

        $this->sync([new FilePattern('i18n/shop.{locale}.json', 'json', 'shop', 'i18n/shop.json')])->sync('en', ['ru']);
    }

    #[Test]
    public function aDerivedFileIsWrittenAnewAfterItsFileAndNeverRead(): void
    {
        $this->put('i18n/shop.json', '{"greeting": "Hello"}');
        $sync = $this->sync([new FilePattern('i18n/shop.{locale}.json', 'json', 'shop', 'i18n/shop.json', [new DerivedFile('build/shop.{locale}.yaml', 'yaml')])]);

        $this->assertSame([['i18n/shop.ru.json', 'Created', ['greeting']], ['build/shop.ru.yaml', 'Created', []]], $this->shown($sync->sync('en', ['ru'])));
        $this->assertSame("greeting: Привет\n", $this->get('build/shop.ru.yaml'));

        $this->assertSame([['i18n/shop.ru.json', 'Unchanged', ['greeting']], ['build/shop.ru.yaml', 'Unchanged', []]], $this->shown($sync->sync('en', ['ru'])));

        // an edit of the derived file is not taken: it is made from the file again
        $this->put('build/shop.ru.yaml', "greeting: Здравствуйте\n");
        $this->assertSame([['i18n/shop.ru.json', 'Unchanged', ['greeting']], ['build/shop.ru.yaml', 'Updated', []]], $this->shown($sync->sync('en', ['ru'])));
        $this->assertSame("greeting: Привет\n", $this->get('build/shop.ru.yaml'));

        // an edit of the file is
        $this->put('i18n/shop.ru.json', '{"greeting": "Здравствуйте"}');
        $sync->sync('en', ['ru']);
        $this->assertSame("greeting: Здравствуйте\n", $this->get('build/shop.ru.yaml'));
    }

    #[Test]
    public function aDryRunPlansTheDerivedFiles(): void
    {
        $this->put('i18n/shop.json', '{"greeting": "Hello"}');
        $this->put('build/shop.ru.yaml', 'old');
        $sync = $this->sync([new FilePattern('i18n/shop.{locale}.json', 'json', 'shop', 'i18n/shop.json', [new DerivedFile('build/shop.{locale}.yaml', 'yaml')])]);

        $this->assertSame([['i18n/shop.ru.json', 'Created', []], ['build/shop.ru.yaml', 'Updated', []]], $this->shown($sync->sync('en', ['ru'], true)));
        $this->assertSame('old', $this->get('build/shop.ru.yaml'));
    }

    #[Test]
    public function aDerivedFileOfAnUnknownFormatIsNamed(): void
    {
        $this->put('i18n/shop.json', '{"greeting": "Hello"}');

        $this->expectException(SyncException::class);
        $this->expectExceptionMessage('The translator has no formatter "mo" for build/shop.{locale}.mo.');

        $this->sync([new FilePattern('i18n/shop.{locale}.json', 'json', 'shop', 'i18n/shop.json', [new DerivedFile('build/shop.{locale}.mo', 'mo')])])->sync('en', ['ru']);
    }

    #[Test]
    public function derivedFilesAreMadeFromTheFileAndItsTemplate(): void
    {
        $this->put('i18n/shop.json', '{"greeting": "Hello", "farewell": "Bye"}');
        $split = self::split();
        $sync = $this->sync([new FilePattern('i18n/shop.{locale}.json', 'json', 'shop', 'i18n/shop.json', [$split])]);

        $this->assertSame(
            [['i18n/shop.ru.json', 'Created', ['greeting', 'farewell']], ['build/ru/farewell.txt', 'Created', []], ['build/ru/greeting.txt', 'Created', []]],
            $this->shown($sync->sync('en', ['ru'])),
        );
        $this->assertSame('Пока', $this->get('build/ru/farewell.txt'));
        $this->assertSame([['i18n/shop.ru.json', '{"greeting": "Hello", "farewell": "Bye"}']], $split->calls);

        $this->put('build/ru/greeting.txt', 'edited');
        $this->assertSame(
            [['i18n/shop.ru.json', 'Unchanged', ['greeting', 'farewell']], ['build/ru/farewell.txt', 'Unchanged', []], ['build/ru/greeting.txt', 'Updated', []]],
            $this->shown($sync->sync('en', ['ru'])),
        );
        $this->assertSame('Привет', $this->get('build/ru/greeting.txt'));
    }

    #[Test]
    public function derivedFilesOfAPatternWithoutATemplateHaveNone(): void
    {
        $this->put('lang/en/shop.json', '{"greeting": "Hello"}');
        $split = self::split();

        $this->sync([new FilePattern('lang/{locale}/shop.json', 'json', 'shop', derived: [$split])])->sync('en', ['ru']);

        $this->assertSame([['lang/ru/shop.json', null]], $split->calls);
        $this->assertSame('Привет', $this->get('build/ru/greeting.txt'));
    }

    #[Test]
    public function aDryRunPlansDerivedFilesFromTheFileAsItIs(): void
    {
        $this->put('i18n/shop.json', '{"greeting": "Hello", "farewell": "Bye"}');
        $sync = $this->sync([new FilePattern('i18n/shop.{locale}.json', 'json', 'shop', 'i18n/shop.json', [self::split()])]);

        // nothing for a file not written yet: the derived files depend on its texts
        $this->assertSame([['i18n/shop.ru.json', 'Created', []]], $this->shown($sync->sync('en', ['ru'], true)));

        $this->put('i18n/shop.ru.json', '{"greeting": "Привет"}');
        $this->put('build/ru/greeting.txt', 'Привет');
        $this->assertSame(
            [['i18n/shop.ru.json', 'Updated', []], ['build/ru/farewell.txt', 'Created', []], ['build/ru/greeting.txt', 'Updated', []]],
            $this->shown($sync->sync('en', ['ru'], true)),
        );
        $this->assertSame('Привет', $this->get('build/ru/greeting.txt'));
    }

    #[Test]
    public function aDerivedFileOutsideTheFolderIsRefused(): void
    {
        $this->put('i18n/shop.json', '{"greeting": "Hello"}');

        $this->expectException(SyncException::class);
        $this->expectExceptionMessage('A derived file of i18n/shop.ru.json must be inside the folder, "../evil.txt" given.');

        $this->sync([new FilePattern('i18n/shop.{locale}.json', 'json', 'shop', 'i18n/shop.json', [self::split('../evil.txt')])])->sync('en', ['ru']);
    }

    #[Test]
    public function aTranslationTheFormatCannotWriteIsLeftOutAndTheRestIsWritten(): void
    {
        $this->memory = new InMemoryTranslator(['json' => new JsonFormatter(new PipeRefusingSyntax())], ['Hello' => 'Привет', 'Bye' => 'Пока | до встречи']);
        $this->put('lang/en/messages.json', '{"hello": "Hello", "bye": "Bye"}');
        $sync = $this->sync([new FilePattern('lang/{locale}/{path}.json', 'json')]);

        $created = $sync->sync('en', ['ru'])->files[0];
        $this->assertSame(SyncAction::Created, $created->action);
        $this->assertSame(['bye'], array_map(static fn (UnwrittenMessage $message): string => $message->key(), $created->unwritten));
        $this->assertSame("{\n    \"hello\": \"Привет\"\n}\n", $this->get('lang/ru/messages.json'));

        // the next sync asks again: still left out, the file as it was
        $again = $sync->sync('en', ['ru'])->files[0];
        $this->assertSame(SyncAction::Unchanged, $again->action);
        $this->assertCount(1, $again->unwritten);
    }

    #[Test]
    public function aDerivedFileAndAFileOfAnotherFormatToo(): void
    {
        $this->memory = new InMemoryTranslator(
            ['json' => new JsonFormatter(new PipeRefusingSyntax()), 'yaml' => new YamlFormatter()],
            ['Hello' => 'Привет', 'Bye' => 'Пока | до встречи'],
        );
        $this->put('src/shop.json', '{"hello": "Hello", "bye": "Bye"}');
        // read as JSON, written as YAML (which can write "|"), and made into JSON again (which cannot)
        $files = $this->sync([new FilePattern('i18n/shop.{locale}.yaml', 'yaml', 'shop', 'src/shop.json', [new DerivedFile('build/shop.{locale}.json', 'json', overSource: true)], 'json')])
            ->sync('en', ['ru'])->files;

        $this->assertSame([[], ['bye']], array_map(static fn (SyncedFile $file): array => array_map(static fn (UnwrittenMessage $message): string => $message->key(), $file->unwritten), $files));
        $this->assertSame("hello: Привет\nbye: 'Пока | до встречи'\n", $this->get('i18n/shop.ru.yaml'));
        $this->assertSame("{\n    \"hello\": \"Привет\"\n}", $this->get('build/shop.ru.json'), 'over the source, which ends without a new line');
    }

    #[Test]
    public function contextsAreGivenByTheKeysOfTheFolder(): void
    {
        $this->memory = new InMemoryTranslator(['json' => new JsonFormatter()], ['Open' => 'Открыть']);
        $this->put('lang/en/menu.json', '{"open": "Open", "file": {"open": "Open"}}');
        $this->put('lang/en/orders.json', '{"open": "Open", "status": {"open": "Open"}}');
        $this->put('lang/en.json', '{"Open": "Open"}');
        $patterns = [new FilePattern('lang/{locale}/{path}.json', 'json', keys: '{path}.'), new FilePattern('lang/{locale}.json', 'json')];

        $result = (new CatalogSync($this->memory->translator, $this->root, $patterns, [
            'orders.status.*' => 'state of an order',
            'order.*' => 'a typo',
            '*.open' => 'command',
            'orders.*' => 'never first',
        ]))->sync('en', ['ru']);

        $this->assertSame(['order.*', 'orders.*'], $result->unusedContexts);
        $this->assertEqualsCanonicalizing(
            ['command', null, 'state of an order'],
            array_values(array_map(static fn (Group $group): string|null => $group->context, $this->memory->store->groups)),
        );

        $this->assertSame([], (new CatalogSync($this->memory->translator, $this->root, $patterns, ['no' => 'dry']))->sync('en', ['ru'], true)->unusedContexts);
    }

    #[Test]
    public function messagesOfTheSourceThatAreNotTakenAreReported(): void
    {
        $this->memory = new InMemoryTranslator(['markup' => new MarkupJsonFormatter()]);
        $this->put('en.json', '{"good": "<b>Hi</b>", "bad": "<b>Hi"}');

        $result = $this->sync([new FilePattern('{locale}.json', 'markup')])->sync('en', ['ru']);

        $this->assertSame([$this->root . '/en.json'], array_keys($result->skipped));
        $this->assertSame(['bad'], array_keys($result->skipped[$this->root . '/en.json']));
    }

    #[Test]
    public function theMessagesOfAWordAreTranslatedAgain(): void
    {
        $this->source();
        $this->put('lang/en/shop.json', '{"save": "Save", "all": "Save all"}');
        $this->sync()->sync('en', ['ru']);
        $this->put('lang/ru/shop.json', '{"save": "Сохранить", "all": "Записать всё"}');
        $before = count($this->memory->machine->requests);

        // the provider translates otherwise now: the same storage, another dictionary
        $this->memory = $this->memory(['Save' => 'Записать']);
        $result = $this->sync()->sync('en', ['ru'], retranslate: ['save']);

        $this->assertSame(['Save'], $this->memory->machine->requests, 'once, though two files have it; what a person wrote is not asked');
        $this->assertGreaterThan(0, $before);
        $this->assertSame(['save' => 'Записать', 'all' => 'Записать всё'], json_decode($this->get('lang/ru/shop.json'), true));
        $this->assertSame(['hello' => 'Привет', 'nested' => ['save' => 'Записать']], json_decode($this->get('lang/ru/messages.json'), true));
        $this->assertSame(
            [$this->root . '/lang/ru/messages.json' => ['nested.save'], $this->root . '/lang/ru/shop.json' => ['save']],
            $result->retranslated,
        );

        $this->assertSame(['save'], $this->sync()->sync('en', ['ru'])->files[2]->machineKeys, 'still a machine translation');
        $this->assertSame([], $this->sync()->sync('en', ['ru'], retranslate: ['nothing'])->retranslated);
    }

    #[Test]
    public function aFailedRetranslationIsNotTakenForAPersonsText(): void
    {
        $this->put('a.en.json', '{"a": "Save", "b": "Users"}');
        $this->put('b.en.json', '{"c": "Save"}');
        $patterns = [new FilePattern('{name}.{locale}.json', 'json')];
        $this->sync($patterns)->sync('en', ['ru']);
        $file = $this->get('a.ru.json');

        $down = null;

        try {
            $this->sync($patterns, $this->translator(['Save', 'Users'], partial: false))->sync('en', ['ru'], retranslate: ['save', 'users']);
        } catch (TranslationFailedException $down) {
        }

        $this->assertNotNull($down);
        $this->assertSame($file, $this->get('a.ru.json'));

        $this->memory = $this->memory(['Save' => 'Записать', 'Users' => 'Люди']);
        $this->assertSame([['a', 'b'], ['c']], array_map(static fn (SyncedFile $file): array => $file->machineKeys, $this->sync($patterns)->sync('en', ['ru'])->files));
        $this->sync($patterns)->sync('en', ['ru'], retranslate: ['save', 'users']);
        $this->assertSame(['a' => 'Записать', 'b' => 'Люди'], json_decode($this->get('a.ru.json'), true));
        $this->assertSame(['c' => 'Записать'], json_decode($this->get('b.ru.json'), true));
    }

    #[Test]
    public function aTextNoProviderTranslatesAgainKeepsItsTranslation(): void
    {
        $this->put('a.en.json', '{"a": "Save", "b": "Save users"}');
        $patterns = [new FilePattern('{name}.{locale}.json', 'json')];
        $this->sync($patterns)->sync('en', ['ru']);

        $result = $this->sync($patterns, $this->translator(['Save users'], partial: true))->sync('en', ['ru'], retranslate: ['save']);

        $this->assertSame([$this->root . '/a.ru.json' => ['a']], $result->retranslated);
        $this->assertSame([['a', 'b'], []], [$result->files[0]->machineKeys, $result->files[0]->unwritten]);
        $this->assertSame(['a' => '[ru] Save', 'b' => 'Сохранить users'], json_decode($this->get('a.ru.json'), true));
    }

    /**
     * A translator over the same storage whose only provider refuses some texts.
     *
     * @param list<string> $refused
     */
    private function translator(array $refused, bool $partial): Translator
    {
        $groups = new InMemoryGroupRepository($this->memory->store);
        $translates = new InMemoryTranslateRepository($this->memory->store);
        $paths = new InMemoryPathRepository($this->memory->store);

        return new Translator(
            $groups,
            $groups,
            $translates,
            $translates,
            new InMemoryGroupTranslateRepository($this->memory->store),
            $paths,
            $paths,
            new Parser(),
            [new RefusingTranslator($refused, $partial)],
            ['json' => new JsonFormatter()],
        );
    }

    /**
     * A translator over the same storage.
     *
     * @param array<string, string> $dictionary
     */
    private function memory(array $dictionary): InMemoryTranslator
    {
        return new InMemoryTranslator(
            ['json' => new JsonFormatter(), 'yaml' => new YamlFormatter(), 'po' => new PoFormatter()],
            $dictionary,
            store: $this->memory->store,
        );
    }

    /**
     * @param list<FilePattern>|null $patterns
     */
    private function sync(array|null $patterns = null, Translator|null $translator = null): CatalogSync
    {
        return new CatalogSync($translator ?? $this->memory->translator, $this->root . '/', $patterns ?? [
            new FilePattern('lang/{locale}/{path}.json', 'json', 'lang/{path}.json'),
            new FilePattern('translations/{domain}.{locale}.yaml', 'yaml'),
        ]);
    }

    private function put(string $path, string $content): void
    {
        $full = $this->root . '/' . $path;

        if (!is_dir(dirname($full))) {
            mkdir(dirname($full), 0o777, true);
        }

        file_put_contents($full, $content);
    }

    private function get(string $path): string
    {
        return (string) file_get_contents($this->root . '/' . $path);
    }

    /**
     * @return list<array{string, string, list<string>}>
     */
    private function shown(SyncResult $result): array
    {
        return array_map(
            fn (SyncedFile $file): array => [str_replace($this->root . '/', '', $file->path), $file->action->name, $file->machineKeys],
            $result->files,
        );
    }

    private function source(): void
    {
        $this->put('lang/en/messages.json', '{"hello": "Hello", "nested": {"save": "Save"}}');
        $this->put('lang/en/admin/users.json', '{"title": "Users"}');
        $this->put('translations/messages.en.yaml', "bye: Bye\n");
        $this->put('lang/ru/stray.json', '{"a": "b"}'); // not a source file: another language
        $this->put('lang/en/notes.txt', 'not a file of a pattern');
    }
}
