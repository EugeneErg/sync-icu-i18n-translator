<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

/**
 * What happened to a file of a translation.
 */
enum SyncAction: string
{
    /**
     * the file did not exist and was written.
     */
    case Created = 'created';

    /**
     * the file existed and its content changed.
     */
    case Updated = 'updated';

    /**
     * the file existed and already said everything.
     */
    case Unchanged = 'unchanged';
}
