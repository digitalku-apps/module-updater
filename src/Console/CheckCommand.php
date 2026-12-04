<?php

declare(strict_types=1);

namespace Digitalku\Modules\Updater\Console;

use Digitalku\Modules\Updater\UpdateFailed;
use Digitalku\Modules\Updater\Updater;
use Illuminate\Console\Command;

class CheckCommand extends Command
{
    protected $signature = 'dk:update:check {--quiet-notify : Do not notify Super Admins}';

    protected $description = 'Check GitHub for a newer release';

    public function handle(Updater $updater): int
    {
        try {
            $release = $updater->check(notify: ! $this->option('quiet-notify'));
        } catch (UpdateFailed $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->twoColumnDetail(__('updater::updater.current'), $updater->currentVersion());
        $this->components->twoColumnDetail(__('updater::updater.latest'), $release->version ?? '—');

        if ($release !== null && $release->newerThan($updater->currentVersion())) {
            $this->components->info(__('updater::updater.available', ['version' => $release->version]));
        } else {
            $this->components->info(__('updater::updater.up_to_date'));
        }

        return self::SUCCESS;
    }
}
