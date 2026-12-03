<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

/**
 * Files made from a file of a pattern, as many as it holds: WordPress's translations of scripts, a JSON per
 * script the texts of a .po come from. Like a DerivedFile, they are written anew after their file in every
 * language and never read back.
 */
interface DerivedFiles
{
    /**
     * The files made from the file of a pattern in $locale.
     *
     * @param string $path the file, relative to the folder
     * @param string $content what the file holds
     * @param string|null $template the file of the source language when the pattern has one of its own (a .pot)
     *
     * @return array<int|string, string> what each file holds, by its path relative to the folder (an int
     *                                   when PHP makes a numeric path one)
     *
     * @throws SyncException when the file cannot be read for them
     */
    public function files(string $path, string $content, string|null $template, string $locale): array;
}
