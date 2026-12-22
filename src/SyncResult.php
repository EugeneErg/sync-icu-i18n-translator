<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

/**
 * What a sync did.
 */
final readonly class SyncResult
{
    /**
     * @param list<SyncedFile> $files the files of the translations; with a dry run, the plan for them
     * @param array<string, array<string, string>> $skipped messages of the source files that were not taken and why, by
     *                                                      the path of the file and the key
     * @param list<string> $unusedContexts the patterns of the contexts that no message has: a typo, perhaps
     * @param array<string, list<string>> $retranslated the keys whose machine translation was made again, by the path of the
     *                                                  file
     */
    public function __construct(
        public array $files,
        public array $skipped = [],
        public array $unusedContexts = [],
        public array $retranslated = [],
    ) {
    }
}
