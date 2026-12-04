<?php

declare(strict_types=1);

namespace Digitalku\Modules\Updater\Console;

use Digitalku\Modules\Updater\UpdateFailed;
use Digitalku\Modules\Updater\Updater;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use Throwable;

use function Laravel\Prompts\confirm;

class UpdateCommand extends Command
{
    protected $signature = 'dk:update
        {--yes : Do not ask for confirmation}
        {--without-db-backup : Continue when no backup module is installed}';

    protected $description = 'Update the application to the latest release';

    public function handle(Updater $updater): int
    {
        try {
            if ($updater->pending() !== null) {
                return $this->finish($updater);
            }

            $this->components->task(__('updater::updater.steps.check'), fn () => $updater->check(notify: false));
            $release = $updater->available();
            if ($release === null) {
                $this->components->info(__('updater::updater.up_to_date'));

                return self::SUCCESS;
            }

            $this->components->info(__('updater::updater.available', ['version' => $release->version]).' ('.$updater->currentVersion().' → '.$release->version.')');
            $check = $updater->precheck($release);
            foreach ($check['warnings'] as $warning) {
                $this->components->warn($warning);
            }
            if ($check['errors'] !== []) {
                foreach ($check['errors'] as $error) {
                    $this->components->error($error);
                }

                return self::FAILURE;
            }

            $withoutBackup = (bool) $this->option('without-db-backup');
            if (! $this->option('yes') && ! confirm(__('updater::updater.cli.confirm', ['version' => $release->version]), default: false)) {
                return self::FAILURE;
            }

            $updater->prepare($release, $withoutBackup, fn (string $step) => $this->components->twoColumnDetail($step, '<fg=green>OK</>'));
        } catch (UpdateFailed $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        return $this->finish($updater);
    }

    /** Post-update work runs on the new code, so in a fresh process when possible. */
    private function finish(Updater $updater): int
    {
        if (config('dk-updater.finish_in_new_process', true) && function_exists('proc_open') && is_file(base_path('artisan'))) {
            try {
                $result = Process::path(base_path())->timeout(1800)
                    ->run([PHP_BINARY, 'artisan', 'dk:update:finish'], fn (string $type, string $output) => $this->output->write($output));

                return $result->successful() ? self::SUCCESS : self::FAILURE;
            } catch (Throwable $e) {
                $this->components->warn($e->getMessage());
            }
        }

        return $this->call('dk:update:finish');
    }
}
