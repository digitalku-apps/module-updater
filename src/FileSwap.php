<?php

declare(strict_types=1);

namespace Digitalku\Modules\Updater;

use Illuminate\Support\Facades\File;

/**
 * Replaces the application files with an extracted release, one top-level
 * entry at a time (rename, so each swap is quick), keeping the old entries in
 * a rollback folder. Preserved paths (.env, storage, public/storage, ...) are
 * never touched: top-level ones are skipped, nested ones are moved back into
 * the new tree.
 */
final class FileSwap
{
    /**
     * @param  list<string>  $preserve  relative paths
     */
    public function __construct(
        private readonly string $root,
        private readonly array $preserve,
    ) {}

    /**
     * Entries in $root that cannot be replaced (not writable).
     *
     * @return list<string>
     */
    public function notWritable(string $source): array
    {
        $problems = is_writable($this->root) ? [] : ['.'];
        foreach ($this->entries($source) as $entry) {
            $path = $this->root.'/'.$entry;
            if (file_exists($path) && ! is_writable($path)) {
                $problems[] = $entry;
            }
        }

        return $problems;
    }

    /**
     * Move the release in $source into the root. Returns the manifest needed by restore().
     *
     * @return array{replaced: list<string>, added: list<string>, nested: list<string>}
     */
    public function swap(string $source, string $rollback): array
    {
        File::ensureDirectoryExists($rollback);
        $done = ['replaced' => [], 'added' => [], 'nested' => []];

        try {
            foreach ($this->entries($source) as $entry) {
                $target = $this->root.'/'.$entry;
                if (file_exists($target) || is_link($target)) {
                    $this->move($target, $rollback.'/'.$entry);
                    $done['replaced'][] = $entry;
                } else {
                    $done['added'][] = $entry;
                }
                $this->move($source.'/'.$entry, $target);

                foreach ($this->nestedPreserved($entry) as $path) {
                    $old = $rollback.'/'.$path;
                    if (! file_exists($old) && ! is_link($old)) {
                        continue;
                    }
                    $new = $this->root.'/'.$path;
                    if (file_exists($new) || is_link($new)) {
                        $this->delete($new);
                    }
                    File::ensureDirectoryExists(dirname($new));
                    $this->move($old, $new);
                    $done['nested'][] = $path;
                }
            }
        } catch (\Throwable $e) {
            $this->restore($done, $rollback);

            throw $e;
        }

        return $done;
    }

    /**
     * Put the old files back.
     *
     * @param  array{replaced: list<string>, added: list<string>, nested: list<string>}  $manifest
     */
    public function restore(array $manifest, string $rollback): void
    {
        // Preserved nested paths go back into the old tree first.
        foreach ($manifest['nested'] as $path) {
            $current = $this->root.'/'.$path;
            if (file_exists($current) || is_link($current)) {
                File::ensureDirectoryExists(dirname($rollback.'/'.$path));
                $this->move($current, $rollback.'/'.$path);
            }
        }
        foreach ($manifest['added'] as $entry) {
            $this->delete($this->root.'/'.$entry);
        }
        foreach ($manifest['replaced'] as $entry) {
            $old = $rollback.'/'.$entry;
            if (! file_exists($old) && ! is_link($old)) {
                continue;
            }
            $current = $this->root.'/'.$entry;
            if (file_exists($current) || is_link($current)) {
                $this->delete($current);
            }
            $this->move($old, $current);
        }
    }

    /** @return list<string> top-level entries of the release, minus preserved ones */
    private function entries(string $source): array
    {
        $entries = [];
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($entry, $this->preserve, true)) {
                continue;
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    /** @return list<string> */
    private function nestedPreserved(string $entry): array
    {
        return array_values(array_filter($this->preserve, fn (string $p) => str_starts_with($p, $entry.'/')));
    }

    private function move(string $from, string $to): void
    {
        File::ensureDirectoryExists(dirname($to));
        if (! @rename($from, $to)) {
            throw new UpdateFailed(__('updater::updater.errors.move', ['path' => $from]));
        }
    }

    private function delete(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            File::deleteDirectory($path);
        } else {
            @unlink($path);
        }
    }
}
