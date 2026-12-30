<?php

declare(strict_types=1);

namespace EugeneErg\SyncIcuI18nTranslator;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function array_unique;
use function array_values;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_file;
use function mkdir;
use function rtrim;
use function sort;
use function str_replace;
use function strlen;
use function substr;

/**
 * The files on the disk under the root of a sync.
 *
 * @internal
 */
final readonly class Folder
{
    private string $root;

    public function __construct(string $root)
    {
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
    }

    public function path(string $relative): string
    {
        return $relative === '' ? $this->root : $this->root . '/' . $relative;
    }

    /**
     * Every file under the folders, relative to the root, sorted.
     *
     * @param list<string> $directories relative to the root
     *
     * @return list<string>
     */
    public function files(array $directories): array
    {
        $paths = [];

        foreach ($directories as $directory) {
            $directory = $this->path($directory);

            if (!is_dir($directory)) {
                continue;
            }

            /** @var iterable<SplFileInfo> $iterator */
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $paths[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($this->root) + 1);
                }
            }
        }

        $paths = array_values(array_unique($paths));
        sort($paths);

        return $paths;
    }

    /**
     * @throws SyncException
     */
    public function read(string $path): string
    {
        $content = is_file($path) ? @file_get_contents($path) : false;

        return $content === false ? throw new SyncException('Cannot read ' . $path . '.') : $content;
    }

    /**
     * Writes the file beside its place and moves it there: a sync that is stopped, or a full disk, leaves the old file
     * whole, not half a new one.
     *
     * @throws SyncException
     */
    public function write(string $path, string $content): void
    {
        $directory = dirname($path);

        if (!is_dir($directory) && !@mkdir($directory, 0o777, true)) {
            throw new SyncException('Cannot write ' . $path . '.');
        }

        $target = is_link($path) ? (string) realpath($path) : $path; // the file a link leads to, not the link
        $temporary = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (@file_put_contents($temporary, $content) !== strlen($content)) {
            @unlink($temporary);

            throw new SyncException('Cannot write ' . $path . '.');
        }

        if (is_file($target)) {
            @chmod($temporary, (int) fileperms($target)&0o777);
        }

        if (!@rename($temporary, $target)) {
            @unlink($temporary);

            throw new SyncException('Cannot write ' . $path . '.');
        }
    }

    /**
     * Writes a file made anew, unless it is there as it is.
     *
     * @throws SyncException
     */
    public function update(string $path, string $content): SyncAction
    {
        $exists = is_file($path);

        if ($exists && $this->read($path) === $content) {
            return SyncAction::Unchanged;
        }

        $this->write($path, $content);

        return $exists ? SyncAction::Updated : SyncAction::Created;
    }

    /**
     * What a dry run says of a file.
     */
    public function plan(string $path): SyncedFile
    {
        return new SyncedFile($path, is_file($path) ? SyncAction::Updated : SyncAction::Created);
    }
}
