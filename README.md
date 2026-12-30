# sync-icu-i18n-translator

Keeps a folder of translation files in step with its source language, through
[eugene-erg/icu-i18n-translator](https://github.com/EugeneErg/icu-i18n-translator): every file of the source
language is given to the translator, and the file of every other language is written — a new one from the
translator, an existing one over itself, so what a person wrote there is kept and only what is missing is
translated.

It knows nothing of frameworks: a layout is a list of path templates. The Laravel and Symfony packages are built
on it.

```bash
composer require eugene-erg/sync-icu-i18n-translator
```

```php
use EugeneErg\SyncIcuI18nTranslator\CatalogSync;
use EugeneErg\SyncIcuI18nTranslator\FilePattern;

$sync = new CatalogSync($translator, __DIR__, [
    new FilePattern('lang/{locale}/{path}.php', 'php', 'lang/{path}.php'),   // Laravel
    new FilePattern('lang/{locale}.json', 'json', 'lang/*.json'),
    new FilePattern('translations/{domain}+intl-icu.{locale}.yaml', 'yaml'), // Symfony
]);

foreach ($sync->sync('en', ['de', 'fr'])->files as $file) {
    echo $file->path, ' ', $file->action->name, ' ', count($file->machineKeys), " machine\n";
}
```

## Patterns

A template is a path relative to the folder, with placeholders:

| Placeholder | Matches |
|---|---|
| `{locale}` | the language; every template has it once |
| `{path}` | any part of a path, folders included: `admin/users` |
| any other, e.g. `{domain}` | one part of a file or folder name, without `/` |

The second argument is the name of the formatter in the translator (`formatters: ['php' => …]`). The third is the
name the translator keeps the file under — the same for every language, so it has every placeholder of the
template but `{locale}`. By default it is the template with `*` for the locale (`translations/messages+intl-icu.*.yaml`).
Keep it stable: the translator keeps the keys of a file under its name.

Only the folder before the first placeholder is scanned (`lang/`, `translations/`). A file that matches several
patterns belongs to the first.

### A source of its own

When the source language has a file of its own, not where the template puts the others — a gettext `.pot` beside
the `.po` files — the fourth argument is its template, with the placeholders of the template but `{locale}`:

```php
new FilePattern('languages/{domain}-{locale}.po', 'po', '{domain}', source: 'languages/{domain}.pot');
```

The source file is read and never written; the files of the other languages are written from it. A new file is
written over it, as `msginit` makes a `.po` of a `.pot`: the references, notes for translators and flags of the
template stay, in its layout (a format that cannot write over a file writes it anew). A file already there is
brought up to date with it, as `msgmerge` updates a `.po` from its `.pot`: the references, notes and flags are
taken anew from the template, the translator's comments and the header of the file stay
(`updateFileFromTemplate()`; a format without templates is written over the file alone).

### A source in another format

Documents are translated as po4a translates them: the source page is read into its texts, a person corrects the
translations in a catalog (PO), and the page in a language is the source page with its texts translated. The source
is in its own format (`sourceFormat`), the catalog is the pattern's, and the page is a derived file written over the
source (`overSource`, `updateFile()` over the source file):

```php
new FilePattern('i18n/{locale}/{page}.po', 'po', '{page}', 'docs/{page}.md', [
    new DerivedFile('docs/{locale}/{page}.md', 'markdown', overSource: true),
], sourceFormat: 'markdown');
```

The texts are translated as the source format reads them, before the catalog is written: the markup of that format
(inline code of Markdown) is kept from providers, while the catalog's format may have none. The source is not a
template of the catalog: a new catalog is written anew, an existing one over itself (`updateFile()`), and a
`DerivedFiles` gets no template.

### Derived files

A file made from another one for a program to read — a gettext `.mo` beside its `.po`, WordPress's `.l10n.php` —
is a `DerivedFile` of the pattern, with the placeholders of its template:

```php
new FilePattern('languages/{domain}-{locale}.po', 'po', '{domain}', 'languages/{domain}.pot', [
    new DerivedFile('languages/{domain}-{locale}.mo', 'mo'),
    new DerivedFile('languages/{domain}-{locale}.l10n.php', 'l10n-php'),
]);
```

It is written anew from the translator after its file in every language, and never read back: a compiled format may
not say which texts a person checked, so reading it would take machine texts for theirs. An edit of it is replaced on
the next sync; edit its file instead.

Files made from one file as many as it holds — WordPress's JSON translations of scripts, one per script the texts
of a `.po` come from — are made by a `DerivedFiles` among the derived files. After the file is written in a language,
`files()` gets its path, what it holds and the template of the pattern (`null` without one) and gives the files by
their paths relative to the folder:

```php
use EugeneErg\SyncIcuI18nTranslator\DerivedFiles;

final class ScriptTranslations implements DerivedFiles
{
    public function files(string $path, string $content, string|null $template, string $locale): array
    {
        // languages/shop-de_DE.po → ['languages/shop-de_DE-<md5 of the script>.json' => '{…}', …]
    }
}
```

They are written like a `DerivedFile`: anew, never read back. A path outside the folder is an error. A dry run
plans them from the file as it is, so none for a file that is not there yet. A file no longer made (a script that
is gone) stays: a sync does not delete files.

## Contexts

One text may need two translations: "Open" of a menu and "Open" of an order. PHP arrays, JSON and YAML have no place
to say it; the sync takes it by keys:

```php
$sync = new CatalogSync($translator, __DIR__, [
    new FilePattern('lang/{locale}/{path}.php', 'php', keys: '{path}.'),   // orders.php: "orders.status.open"
    new FilePattern('lang/{locale}.json', 'json'),
], contexts: [
    'orders.status.*' => 'state of an order',
    '*.button' => 'command on a button',
]);
```

`keys` of a pattern is what stands before the keys of its files. `*` is any part of a key, dots included, and the first
pattern that fits a key counts. Patterns no message has come back in `SyncResult::$unusedContexts`: a typo, perhaps.

A message that gets a new context is translated again: a translation a provider made without it is not taken back from
the file. With a translator that remembers nothing between runs, nothing tells who made that text, and it is kept:
delete its line from the translated files once.

## What a sync does

For each file of the source language:

1. the file is given to the translator (`addFile()`): its messages are what the translator keeps for the name;
2. for each language:
   - **no file yet:** it is written from the translator (`getFile()`), missing texts translated first;
   - **a file:** what a person changed in it is read in first (`importTranslations()` with `ImportMode::Changes`),
     so it becomes theirs and is never sent to a provider; then the file is written over itself
     (`updateFile()`): comments, order and layout stay. With a template of its own (a `.pot`), it is brought up to
     date with it instead (`updateFileFromTemplate()`), as `msgmerge` does. A format that cannot write over a file
     is written anew, its texts kept.

A file is written beside its place and then moved there, so a sync that is stopped leaves the old file whole.

The result, a `SyncResult`, has `files`. Each `SyncedFile` says its `path`, its `action` (`Created`, `Updated`, `Unchanged`) and the `machineKeys`: keys
(joined with dots) whose text a provider made and no person has approved — review them before you commit.

A translation the format cannot write (a provider put `|` into a Laravel line, say) does not stop the sync: it is
left out of its file, as if it were not translated yet, the rest of the file is written, and it is listed in
`unwritten` (`UnwrittenMessage`: `key()`, `locale`, `reason`). The next sync asks again. A tool should report them
and fail, so CI sees it.

Messages of a source file that cannot be taken (broken markup in an XLIFF) are in `SyncResult::$skipped`, by file and
key, with the reason: what was stored for them before stays.

`sync($source, $locales, dryRun: true)` only says which files would be created or updated: nothing is read into
the translator and nothing is written.

A command prints it with `SyncReport`, so none forgets what was left out:

```php
$report = SyncReport::of($result, dryRun: false, showMachine: true);
// $report->lines, $report->warnings, $report->summary (null for a dry run), $report->error (not null: exit with 1)
```

Errors are a `SyncException` naming the file or the pattern: no files of the source language, a file that cannot
be read or written, a format the translator has no formatter for.

## Translating again

A changed [glossary](https://github.com/EugeneErg/ICU-i18n-translator/blob/main/docs/providers.md#glossary) changes nothing that is translated already.
`retranslate` has the machine translations of the messages with some words in their source text made again:

```php
$result = $sync->sync('en', ['de', 'fr'], retranslate: ['checkout', 'Acme Pay']);
$result->retranslated;   // keys by file
```

- Words are whole and in any case. What people wrote stays.
- The providers are asked before any file is written. What none of them translates keeps its old translation, and when
  they are down, everything does.
- Who made a text is what the translator remembers between runs: with an empty storage every text of the files is a
  person's, and nothing is translated again.

## Development

```bash
composer check    # pint --test, phpstan (level max, strict rules) and phpunit
composer coverage
```

## Upgrading to 2.x

For `eugene-erg/icu-i18n-translator` 5. `sync()` returns a `SyncResult`: what it returned is in its `files`.

## Supported versions

| Version | Since | Bug fixes | Security fixes |
|---|---|---|---|
| 2.x — LTS | 2026-12-22 | until 3.0 | until 2028-12-22 |
| 1.x | 2026-12-02 | — | until 2027-12-02 |

What the rows promise, and how to report a vulnerability: the [support policy](https://github.com/EugeneErg/.github/blob/main/SUPPORT.md) and the [security policy](https://github.com/EugeneErg/.github/blob/main/SECURITY.md).

What changed in each version: [releases](https://github.com/EugeneErg/sync-icu-i18n-translator/releases).

## License

MIT
