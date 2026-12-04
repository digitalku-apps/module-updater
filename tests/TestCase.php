<?php

declare(strict_types=1);

namespace Digitalku\Modules\Updater\Tests;

use BladeUI\Icons\BladeIconsServiceProvider;
use Digitalku\Core\CoreServiceProvider;
use Digitalku\Modules\Updater\Signature;
use Illuminate\Support\Facades\File;
use Livewire\LivewireServiceProvider;
use MallardDuck\LucideIcons\BladeLucideIconsServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\Permission\PermissionServiceProvider;

abstract class TestCase extends Orchestra
{
    /** Fake application root that updates replace. */
    protected string $root;

    /** @var array{public: string, secret: string} */
    protected array $keys;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/dk-updater-test-'.getmypid();
        $this->keys = Signature::keypair();
        parent::setUp();
        $this->withoutVite();
        File::deleteDirectory($this->root);
        File::deleteDirectory(storage_path('dk-update'));
        File::ensureDirectoryExists($this->root);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        File::deleteDirectory(storage_path('dk-update'));
        @unlink(base_path('bootstrap/cache/dk-modules.php'));
        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [
            PermissionServiceProvider::class,
            LivewireServiceProvider::class,
            BladeIconsServiceProvider::class,
            BladeLucideIconsServiceProvider::class,
            CoreServiceProvider::class,
        ];
    }

    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('dk.modules.paths', [dirname(__DIR__)]);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('auth.providers.users.model', Fixtures\User::class);
        $app['config']->set('dk-updater.root', $this->root);
        $app['config']->set('dk-updater.public_key', $this->keys['public']);
        $app['config']->set('dk-updater.repository', 'digitalku-apps/app-test');
        $app['config']->set('dk-updater.finish_in_new_process', false);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Fixtures/database/migrations');
    }
}
