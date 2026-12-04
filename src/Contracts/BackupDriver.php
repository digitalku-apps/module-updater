<?php

declare(strict_types=1);

namespace Digitalku\Modules\Updater\Contracts;

/**
 * Full backup before an update (spec 09 §5 step 4), restored when the update
 * fails. Bound by module-backup; without it the updater keeps only its own
 * copy of the replaced files and asks for confirmation to go on without a
 * database backup.
 */
interface BackupDriver
{
    /** Make a full backup; returns an id that restore() understands. */
    public function backup(string $trigger): string;

    /** Restore the database from a backup made by backup(). */
    public function restoreDatabase(string $id): void;
}
