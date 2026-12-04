<?php

declare(strict_types=1);

namespace Digitalku\Modules\Updater;

use Digitalku\Core\Access\PermissionRegistry;
use Digitalku\Core\Health\HealthRegistry;
use Digitalku\Core\Health\Result;
use Digitalku\Core\Menu\MenuRegistry;
use Digitalku\Core\Modules\ModuleServiceProvider;
use Digitalku\Core\Notifications\NotificationRegistry;
use Illuminate\Console\Scheduling\Schedule;

class UpdaterServiceProvider extends ModuleServiceProvider
{
    public function name(): string
    {
        return 'updater';
    }

    public function register(): void
    {
        parent::register();

        $this->app->singleton(Updater::class);
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\CheckCommand::class,
                Console\UpdateCommand::class,
                Console\FinishCommand::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if (config('dk-updater.check_daily', true)) {
                $schedule->command('dk:update:check')->dailyAt('05:30');
            }
        });
    }

    public function permissions(PermissionRegistry $permissions): void
    {
        // Super Admin only by default (no grant to Admin).
        $permissions->group('updater', 'updater::updater.permissions.group')
            ->resource('update', ['view', 'run'], 'updater::updater.permissions.update');
    }

    public function menus(MenuRegistry $menu): void
    {
        $menu->item('updates')->label('updater::updater.menu')->route('dk.updater.admin.index')
            ->can('updater.update.view')->parent('tools')->order(40)
            ->badge(fn () => app(Updater::class)->available() !== null ? '1' : null);
    }

    public function notifications(NotificationRegistry $notifications): void
    {
        $notifications->type('updater.available', 'updater::updater.notification.type')
            ->description('updater::updater.notification.type_help')->group('system');
    }

    public function health(HealthRegistry $health): void
    {
        $health->group('update', 'updater::updater.health.group', 85)
            ->check('update', 'update', 'updater::updater.health.check', function (): Result {
                $updater = app(Updater::class);
                $stored = $updater->stored();
                if ($stored['checked_at'] === null) {
                    return Result::warning(__('updater::updater.health.never'), null, route('dk.updater.admin.index'));
                }
                if (($release = $updater->available()) !== null) {
                    return Result::warning(__('updater::updater.available', ['version' => $release->version]), null, route('dk.updater.admin.index'));
                }

                return Result::ok(__('updater::updater.health.current', ['version' => $updater->currentVersion()]));
            });
    }
}
