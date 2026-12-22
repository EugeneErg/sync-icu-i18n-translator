<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

use function count;
use function sprintf;

/**
 * A SyncResult in words, for a command of any framework: it prints the lines, the warnings, then the summary, and
 * fails with the error when there is one.
 */
final readonly class SyncReport
{
    /**
     * @param list<string> $lines a line per file, the keys to review under it
     * @param list<string> $warnings what was left out of the files and why, contexts without messages
     * @param string|null $summary null for a dry run
     * @param string|null $error translations were left out: the command must fail, so CI sees it
     */
    private function __construct(
        public array $lines,
        public array $warnings,
        public string|null $summary,
        public string|null $error,
    ) {
    }

    /**
     * @param bool $dryRun whether the result is the plan of a dry run
     * @param bool $showMachine whether to list the keys a provider translated
     */
    public static function of(SyncResult $result, bool $dryRun = false, bool $showMachine = false): self
    {
        $lines = [];
        $warnings = [];
        $written = 0;
        $machine = 0;
        $unwritten = 0;

        foreach ($result->files as $file) {
            $keys = count($file->machineKeys);
            $lines[] = sprintf(
                '%-9s %s%s',
                ($dryRun ? 'would be ' : '') . $file->action->value,
                $file->path,
                $keys === 0 ? '' : " ({$keys} machine)",
            );

            if ($keys > 0 && $showMachine) {
                $lines[] = '          ' . implode(', ', $file->machineKeys);
            }

            foreach ($file->unwritten as $message) {
                $warnings[] = 'Not written: ' . $message->key() . ' of ' . $file->path . ' — ' . $message->reason->getMessage();
            }

            $written += $file->action === SyncAction::Unchanged ? 0 : 1;
            $machine += $keys;
            $unwritten += count($file->unwritten);
        }

        foreach ($result->skipped as $path => $messages) {
            foreach ($messages as $key => $reason) {
                $warnings[] = "Not read: {$key} of {$path} — {$reason}";
            }
        }

        if ($result->unusedContexts !== []) {
            $warnings[] = 'No message has these keys of the contexts: ' . implode(', ', $result->unusedContexts) . '.';
        }

        $again = array_sum(array_map(count(...), $result->retranslated));

        return new self(
            $lines,
            $warnings,
            $dryRun ? null : "{$written} file(s) written; {$machine} text(s) by a provider" . ($machine > 0 ? ' to review (--show-machine).' : '.')
                . ($again === 0 ? '' : " Translated again: {$again}."),
            $unwritten === 0 ? null : "{$unwritten} translation(s) were left out: write them into the files by hand, the next sync keeps what you write.",
        );
    }
}
