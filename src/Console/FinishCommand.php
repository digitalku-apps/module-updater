<?php

declare(strict_types=1);

namespace Digitalku\Modules\Updater\Console;

use Digitalku\Modules\Updater\UpdateFailed;
use Digitalku\Modules\Updater\Updater;
use Illuminate\Console\Command;

class FinishCommand extends Command
{
    protected $signature = 'dk:update:finish';

    protected $description = 'Finish an update whose files were replaced (migrations, caches)';

    public function handle(Updater $updater): int
    {
        if ($updater->pending() === null) {
            $this->components->info(__('updater::updater.errors.nothing_pending'));

            return self::SUCCESS;
        }

        try {
            $version = $updater->finish(fn (string $step) => $this->components->twoColumnDetail($step, '<fg=green>OK</>'));
        } catch (UpdateFailed $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(__('updater::updater.done', ['version' => $version]));

        return self::SUCCESS;
    }
}
