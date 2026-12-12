<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\DataTransferObjects\UnwrittenMessage;

/**
 * A file of a translation after a sync, or the plan for it in a dry run.
 */
final readonly class SyncedFile
{
    /**
     * @param list<string> $machineKeys keys of the file (joined with dots) whose text a provider made and no
     *                                  person approved yet; empty in a dry run
     * @param list<UnwrittenMessage> $unwritten translations the format cannot write: left out of the file, as if
     *                                          they were not translated yet; the rest of it is written
     */
    public function __construct(
        public string $path,
        public SyncAction $action,
        public array $machineKeys = [],
        public array $unwritten = [],
    ) {
    }
}
