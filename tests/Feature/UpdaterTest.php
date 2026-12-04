<?php

use Digitalku\Modules\Updater\Contracts\BackupDriver;
use Digitalku\Modules\Updater\Notifications\UpdateAvailable;
use Digitalku\Modules\Updater\Signature;
use Digitalku\Modules\Updater\Tests\Fixtures\User;
use Digitalku\Modules\Updater\UpdateFailed;
use Digitalku\Modules\Updater\Updater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    makeTree($this->root, [
        'app.json' => appJson('0.1.0'),
        '.env' => 'APP_KEY=keep',
        'src/old.php' => 'old',
        'storage/app/data.txt' => 'data',
        'public/index.php' => 'old',
        'public/storage/logo.png' => 'logo',
    ]);
});

function newFiles(): array
{
    return ['src/new.php' => 'new', 'public/index.php' => 'new', '.env' => 'APP_KEY=from-zip'];
}

it('checks for a new release and notifies super admins once', function () {
    Notification::fake();
    $admin = superAdmin();
    fakeRelease('0.2.0', newFiles(), $this->keys['secret']);
    $updater = app(Updater::class);

    $release = $updater->check();
    $updater->check();

    expect($release->version)->toBe('0.2.0')
        ->and($release->complete())->toBeTrue()
        ->and($updater->available()?->version)->toBe('0.2.0')
        ->and($updater->manifest()['requires']['php'])->toBe('8.4');
    Notification::assertSentToTimes($admin, UpdateAvailable::class, 1);
    $this->artisan('dk:update:check')->assertSuccessful()->expectsOutputToContain('0.2.0');
});

it('reports no release and github errors', function () {
    Http::fake(['api.github.com/*' => Http::sequence()->push([], 404)->push([], 500)]);
    expect(app(Updater::class)->check())->toBeNull()
        ->and(app(Updater::class)->available())->toBeNull();

    expect(fn () => app(Updater::class)->check())->toThrow(UpdateFailed::class);
});

it('blocks the update when pre-checks fail', function () {
    fakeRelease('0.2.0', newFiles(), $this->keys['secret'], ['manifest' => ['requires' => ['php' => '99.0', 'extensions' => ['no_such_ext']]]]);
    $updater = app(Updater::class);
    $release = $updater->check(notify: false);
    config(['dk-updater.public_key' => '']);

    $errors = $updater->precheck($release)['errors'];

    expect($errors)->toHaveCount(3)
        ->and(implode(' ', $errors))->toContain('99.0')->toContain('no_such_ext')->toContain('DK_UPDATE_PUBLIC_KEY');
    expect(fn () => $updater->prepare($release, true))->toThrow(UpdateFailed::class);
    expect(file_get_contents($this->root.'/src/old.php'))->toBe('old');
});

it('updates the application in two phases', function () {
    fakeRelease('0.2.0', newFiles(), $this->keys['secret']);
    $updater = app(Updater::class);
    $release = $updater->check(notify: false);

    expect(fn () => $updater->prepare($release))->toThrow(UpdateFailed::class, __('updater::updater.errors.backup_confirm'));

    $steps = [];
    $updater->prepare($release, withoutDatabaseBackup: true, progress: function ($s) use (&$steps) {
        $steps[] = $s;
    });

    expect($updater->pending()['to'])->toBe('0.2.0')
        ->and($updater->pending()['from'])->toBe('0.1.0')
        ->and(setting('system.maintenance.enabled'))->toBeTrue()
        ->and($steps)->toContain(__('updater::updater.steps.verify'))
        ->and(file_get_contents($this->root.'/src/new.php'))->toBe('new')
        ->and(is_file($this->root.'/src/old.php'))->toBeFalse()
        ->and(file_get_contents($this->root.'/.env'))->toBe('APP_KEY=keep')
        ->and(file_get_contents($this->root.'/public/storage/logo.png'))->toBe('logo')
        ->and(file_get_contents($this->root.'/storage/app/data.txt'))->toBe('data');

    $this->artisan('dk:update:finish')->assertSuccessful();

    expect($updater->pending())->toBeNull()
        ->and($updater->currentVersion())->toBe('0.2.0')
        ->and($updater->available())->toBeNull()
        ->and(setting('system.maintenance.enabled'))->toBeFalse()
        ->and(is_dir(storage_path('dk-update/rollback')))->toBeFalse();
    $this->assertDatabaseHas('dk_audit_log', ['event' => 'system.updated']);
});

it('rejects a release with a wrong checksum or signature', function (array $options) {
    fakeRelease('0.2.0', newFiles(), $this->keys['secret'], $options);
    $updater = app(Updater::class);
    $release = $updater->check(notify: false);

    expect(fn () => $updater->prepare($release, true))->toThrow(UpdateFailed::class);
    expect(file_get_contents($this->root.'/src/old.php'))->toBe('old')
        ->and($updater->pending())->toBeNull()
        ->and(setting('system.maintenance.enabled', false))->toBeFalse();
    $this->assertDatabaseHas('dk_audit_log', ['event' => 'system.update_failed']);
})->with([
    'checksum' => [['checksum' => str_repeat('0', 64)]],
    'signature' => [['secret' => Signature::keypair()['secret']]],
]);

it('rolls back files and database when finishing fails', function () {
    $driver = new class implements BackupDriver
    {
        public array $calls = [];

        public function backup(string $trigger): string
        {
            $this->calls[] = "backup:{$trigger}";

            return 'b1';
        }

        public function restoreDatabase(string $id): void
        {
            $this->calls[] = "restore:{$id}";
        }
    };
    app()->instance(BackupDriver::class, $driver);
    fakeRelease('0.2.0', newFiles(), $this->keys['secret']);
    $updater = app(Updater::class);
    $updater->prepare($updater->check(notify: false));

    // A migration from the "new version" that fails.
    $dir = $this->root.'-migrations';
    makeTree($dir, ['2099_01_01_000000_boom.php' => '<?php return new class extends Illuminate\Database\Migrations\Migration { public function up(): void { throw new RuntimeException("boom"); } };']);
    app('migrator')->path($dir);

    $this->artisan('dk:update:finish')->assertFailed();

    expect($driver->calls)->toBe(['backup:pre-update', 'restore:b1'])
        ->and($updater->currentVersion())->toBe('0.1.0')
        ->and(file_get_contents($this->root.'/src/old.php'))->toBe('old')
        ->and(is_file($this->root.'/src/new.php'))->toBeFalse()
        ->and(file_get_contents($this->root.'/public/storage/logo.png'))->toBe('logo')
        ->and($updater->pending())->toBeNull()
        ->and(setting('system.maintenance.enabled', false))->toBeFalse();
    File::deleteDirectory($dir);
});

it('shows the update page and runs the update from the browser', function () {
    $this->actingAs(superAdmin());
    fakeRelease('0.2.0', newFiles(), $this->keys['secret']);
    app(Updater::class)->check(notify: false);

    $this->get(route('dk.updater.admin.index'))->assertOk()
        ->assertSee(__('updater::updater.available', ['version' => '0.2.0']))
        ->assertSee(__('updater::updater.precheck.no_backup'));

    // Needs a recent password confirmation.
    $this->post(route('dk.updater.admin.run'), ['version' => '0.2.0', 'without_db_backup' => 1])->assertRedirect(route('dk.password.confirm'));

    session()->put('auth.password_confirmed_at', now()->getTimestamp());
    $this->post(route('dk.updater.admin.run'), ['version' => '0.2.0', 'without_db_backup' => 1])->assertRedirect(route('dk.updater.admin.finishing'));
    $this->get(route('dk.updater.admin.index'))->assertRedirect(route('dk.updater.admin.finishing'));
    $this->get(route('dk.updater.admin.finishing'))->assertOk()->assertSee(route('dk.updater.admin.finish'));
    $this->post(route('dk.updater.admin.finish'))->assertRedirect(route('dk.updater.admin.index'))
        ->assertSessionHas('dk.toast.message', __('updater::updater.done', ['version' => '0.2.0']));
});

it('is for super admins only', function () {
    $user = User::create(['name' => 'U', 'username' => 'u', 'email' => 'u@example.test', 'password' => 'Secret123']);
    $this->actingAs($user)->get(route('dk.updater.admin.index'))->assertForbidden();
});
