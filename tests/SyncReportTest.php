<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\UnwrittenMessage;
use EugeneErg\IcuI18nTranslator\Exceptions\TranslationFailedException;
use EugeneErg\SyncIcuI18nTranslator\SyncAction;
use EugeneErg\SyncIcuI18nTranslator\SyncedFile;
use EugeneErg\SyncIcuI18nTranslator\SyncReport;
use EugeneErg\SyncIcuI18nTranslator\SyncResult;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class SyncReportTest extends TestCase
{
    #[Test]
    public function everythingASyncDidIsSaid(): void
    {
        $report = SyncReport::of(new SyncResult(
            [
                new SyncedFile('/ru.json', SyncAction::Created, ['a', 'b.c'], [new UnwrittenMessage(['d', 'e'], 'ru', new TranslationFailedException('refused'))]),
                new SyncedFile('/de.json', SyncAction::Unchanged),
            ],
            ['/en.json' => ['f' => 'broken markup']],
            ['orders.*', 'x'],
            ['/ru.json' => ['a']],
        ), showMachine: true);

        $this->assertSame(['created   /ru.json (2 machine)', '          a, b.c', 'unchanged /de.json'], $report->lines);
        $this->assertSame([
            'Not written: d.e of /ru.json — refused',
            'Not read: f of /en.json — broken markup',
            'No message has these keys of the contexts: orders.*, x.',
        ], $report->warnings);
        $this->assertSame('1 file(s) written; 2 text(s) by a provider to review (--show-machine). Translated again: 1.', $report->summary);
        $this->assertSame('1 translation(s) were left out: write them into the files by hand, the next sync keeps what you write.', $report->error);
    }

    #[Test]
    public function aPlanHasNoSummary(): void
    {
        $report = SyncReport::of(new SyncResult([new SyncedFile('/ru.json', SyncAction::Created)]), dryRun: true);

        $this->assertSame(['would be created /ru.json'], $report->lines);
        $this->assertSame([], $report->warnings);
        $this->assertNull($report->summary);
        $this->assertNull($report->error);
    }

    #[Test]
    public function nothingToReview(): void
    {
        $report = SyncReport::of(new SyncResult([new SyncedFile('/ru.json', SyncAction::Updated)]));

        $this->assertSame('1 file(s) written; 0 text(s) by a provider.', $report->summary);
    }
}
