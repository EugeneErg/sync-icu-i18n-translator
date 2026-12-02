<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

use EugeneErg\IcuI18nTranslator\Exceptions\TranslatorExceptionInterface;
use RuntimeException;

/**
 * The folder cannot be synced: no source files, a file that cannot be read or written, a format the
 * translator does not have.
 */
final class SyncException extends RuntimeException implements TranslatorExceptionInterface
{
}
