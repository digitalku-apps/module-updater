<?php

declare(strict_types=1);

namespace Digitalku\Modules\Updater;

use Closure;
use Digitalku\Core\Access\PermissionRegistry;
use Digitalku\Core\Audit\Audit;
use Digitalku\Core\Auth\Users;
use Digitalku\Core\Modules\ModuleManager;
use Digitalku\Modules\Updater\Contracts\BackupDriver;
use Digitalku\Modules\Updater\Notifications\UpdateAvailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Throwable;
use ZipArchive;

/**
 * Self-update (spec 09 §5).
 *
 * Two phases, so post-update work runs on the new code in a fresh PHP process:
 *   prepare()  pre-check → maintenance → backup → download → checksum + signature
 *              → extract → replace files (old ones kept for rollback)
 *   finish()   migrate → sync permissions/modules → clear caches → maintenance off
 * Any failure after files were replaced rolls back files (and the database when a
 * BackupDriver made a backup).
 */
class Updater
{
    public const string API = 'https://api.github.com';

    // ---------------------------------------------------------------- versions

    public function root(): string
    {
        return rtrim((string) (config('dk-updater.root') ?: base_path()), '/');
    }

    /** @return array<string, mixed> */
    public function appJson(): array
    {
        $file = $this->root().'/app.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : [];
    }

    public function appName(): string
    {
        return (string) ($this->appJson()['name'] ?? config('dk.app', 'app'));
    }

    public function currentVersion(): string
    {
        return Release::normalizeVersion((string) ($this->appJson()['version'] ?? '0.0.0'));
    }

    public function repository(): string
    {
        return (string) (config('dk-updater.repository') ?: 'digitalku-apps/'.$this->appName());
    }

    public function publicKey(): string
    {
        return trim((string) config('dk-updater.public_key'));
    }

    public function workDir(string $path = ''): string
    {
        return rtrim(storage_path('dk-update/'.$path), '/');
    }

    // ------------------------------------------------------------------ checks

    /** @return array{release: Release|null, manifest: array<string, mixed>, checked_at: string|null, notified: string|null, error: string|null} */
    public function stored(): array
    {
        $file = $this->workDir('latest.json');
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $data = is_array($data) ? $data : [];

        return [
            'release' => is_array($data['release'] ?? null) ? Release::fromArray($data['release']) : null,
            'manifest' => is_array($data['manifest'] ?? null) ? $data['manifest'] : [],
            'checked_at' => isset($data['checked_at']) ? (string) $data['checked_at'] : null,
            'notified' => isset($data['notified']) ? (string) $data['notified'] : null,
            'error' => isset($data['error']) ? (string) $data['error'] : null,
        ];
    }

    /** The stored release when it is newer than the running version. */
    public function available(): ?Release
    {
        $release = $this->stored()['release'];

        return $release !== null && $release->newerThan($this->currentVersion()) ? $release : null;
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return $this->stored()['manifest'];
    }

    /**
     * Ask GitHub for the latest release and store it. Notifies Super Admins once per new version.
     *
     * @throws UpdateFailed when GitHub cannot be reached
     */
    public function check(bool $notify = true): ?Release
    {
        $stored = $this->stored();

        try {
            $response = $this->http()->get(self::API.'/repos/'.$this->repository().'/releases/latest');
            if ($response->status() === 404) {
                $this->store(null, [], $stored['notified']);

                return null;
            }
            if ($response->failed()) {
                throw new UpdateFailed(__('updater::updater.errors.github', ['status' => $response->status()]));
            }

            $release = Release::fromGitHub((array) $response->json(), $this->appName());
            $manifest = [];
            if ($release !== null && isset($release->assets['manifest'])) {
                $manifest = (array) $this->http()->get($release->assets['manifest'])->throw()->json();
            }
        } catch (ConnectionException|RequestException $e) {
            $this->store($stored['release'], $stored['manifest'], $stored['notified'], $e->getMessage());

            throw new UpdateFailed(__('updater::updater.errors.github', ['status' => $e->getMessage()]), previous: $e);
        }

        $notified = $stored['notified'];
        if ($notify && $release !== null && $release->newerThan($this->currentVersion()) && $notified !== $release->version) {
            $this->notifyAdmins(new UpdateAvailable($release->version, $this->currentVersion()));
            $notified = $release->version;
        }
        $this->store($release, $manifest, $notified);

        return $release;
    }

    /**
     * Things that stop an update (errors) or deserve a second look (warnings).
     *
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public function precheck(Release $release): array
    {
        $errors = [];
        $warnings = [];
        $manifest = $this->manifest();
        $requires = (array) ($manifest['requires'] ?? []);

        if (! $release->complete()) {
            $errors[] = __('updater::updater.precheck.assets');
        }
        if ($this->publicKey() === '') {
            $errors[] = __('updater::updater.precheck.key');
        }
        if (! class_exists(ZipArchive::class)) {
            $errors[] = __('updater::updater.precheck.zip');
        }
        $php = (string) ($requires['php'] ?? '');
        if ($php !== '' && version_compare(PHP_VERSION, ltrim($php, '^>=~ '), '<')) {
            $errors[] = __('updater::updater.precheck.php', ['required' => $php, 'current' => PHP_VERSION]);
        }
        $missing = array_values(array_filter(array_map('strval', (array) ($requires['extensions'] ?? [])), fn (string $ext) => ! extension_loaded($ext)));
        if ($missing !== []) {
            $errors[] = __('updater::updater.precheck.extensions', ['list' => implode(', ', $missing)]);
        }
        $free = @disk_free_space($this->root());
        if ($free !== false && $release->size > 0 && $free < $release->size * 4) {
            $errors[] = __('updater::updater.precheck.disk', ['needed' => $this->bytes($release->size * 4), 'free' => $this->bytes((int) $free)]);
        }
        if (($notWritable = $this->notWritable()) !== []) {
            $errors[] = __('updater::updater.precheck.writable', ['list' => implode(', ', array_slice($notWritable, 0, 5))]);
        }
        if (! app()->bound(BackupDriver::class)) {
            $warnings[] = __('updater::updater.precheck.no_backup');
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /** @return list<string> top-level entries of the app that cannot be replaced */
    public function notWritable(): array
    {
        return (new FileSwap($this->root(), $this->preserve()))->notWritable($this->root());
    }

    // ----------------------------------------------------------------- update

    /**
     * Swapped and waiting for finish().
     *
     * @return array<string, mixed>|null
     */
    public function pending(): ?array
    {
        $file = $this->workDir('state.json');
        $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($state) ? $state : null;
    }

    /**
     * Phase 1. Afterwards the new files are in place; call finish() in a new request/process.
     *
     * @param  Closure(string): void|null  $progress  receives translated step labels
     *
     * @throws UpdateFailed
     */
    public function prepare(Release $release, bool $withoutDatabaseBackup = false, ?Closure $progress = null): void
    {
        $say = function (string $step) use ($progress) {
            $this->log($step);
            if ($progress !== null) {
                $progress(__('updater::updater.steps.'.$step));
            }
        };

        if ($this->pending() !== null) {
            throw new UpdateFailed(__('updater::updater.errors.pending'));
        }
        if (! $release->newerThan($this->currentVersion())) {
            throw new UpdateFailed(__('updater::updater.errors.not_newer'));
        }
        $check = $this->precheck($release);
        if ($check['errors'] !== []) {
            throw new UpdateFailed(implode(' ', $check['errors']));
        }
        $driver = app()->bound(BackupDriver::class) ? app(BackupDriver::class) : null;
        if ($driver === null && ! $withoutDatabaseBackup) {
            throw new UpdateFailed(__('updater::updater.errors.backup_confirm'));
        }

        @set_time_limit(0);
        ignore_user_abort(true);
        $from = $this->currentVersion();
        $this->log("Update {$from} → {$release->version} started");
        $maintenanceWas = (bool) setting('system.maintenance.enabled', false);
        $download = $this->workDir('download');
        $extract = $this->workDir('extract');
        $rollback = $this->workDir('rollback');

        try {
            $say('maintenance');
            settings()->set('system.maintenance.enabled', true);

            $backupId = null;
            if ($driver !== null) {
                $say('backup');
                $backupId = $driver->backup('pre-update');
            }

            $say('download');
            File::deleteDirectory($download);
            File::ensureDirectoryExists($download);
            $zip = $download.'/release.zip';
            $this->http()->timeout(600)->sink($zip)->get((string) $release->assets['zip'])->throw();
            $sums = (string) $this->http()->get((string) $release->assets['sha256'])->throw()->body();
            $signature = (string) $this->http()->get((string) $release->assets['sig'])->throw()->body();

            $say('verify');
            $expected = strtolower((string) strtok(trim($sums), " \t\n"));
            $actual = (string) hash_file('sha256', $zip);
            if ($expected === '' || ! hash_equals($expected, $actual)) {
                throw new UpdateFailed(__('updater::updater.errors.checksum'));
            }
            if (! Signature::verify($actual, $signature, $this->publicKey())) {
                throw new UpdateFailed(__('updater::updater.errors.signature'));
            }

            $say('extract');
            $source = $this->extract($zip, $extract, $release);

            $say('replace');
            File::deleteDirectory($rollback);
            $manifest = (new FileSwap($this->root(), $this->preserve()))->swap($source, $rollback);
        } catch (Throwable $e) {
            settings()->set('system.maintenance.enabled', $maintenanceWas);
            File::deleteDirectory($download);
            File::deleteDirectory($extract);
            $this->failed($release->version, $e);

            throw $e instanceof UpdateFailed ? $e : new UpdateFailed($e->getMessage(), previous: $e);
        }

        File::deleteDirectory($download);
        File::deleteDirectory($extract);
        $this->saveState([
            'from' => $from,
            'to' => $release->version,
            'files' => $manifest,
            'backup' => $backupId,
            'maintenance_was' => $maintenanceWas,
            'user_id' => auth()->id(),
            'swapped_at' => now()->toIso8601String(),
        ]);
        $this->log('Files replaced; waiting for finish');
    }

    /**
     * Phase 2: runs on the new code.
     *
     * @param  Closure(string): void|null  $progress
     *
     * @throws UpdateFailed (after rolling back)
     */
    public function finish(?Closure $progress = null): string
    {
        $state = $this->pending() ?? throw new UpdateFailed(__('updater::updater.errors.nothing_pending'));
        $say = function (string $step) use ($progress) {
            $this->log($step);
            if ($progress !== null) {
                $progress(__('updater::updater.steps.'.$step));
            }
        };

        try {
            $say('migrate');
            if (Artisan::call('migrate', ['--force' => true]) !== 0) {
                throw new UpdateFailed(trim(Artisan::output()));
            }
            $say('sync');
            app(PermissionRegistry::class)->sync();
            app(ModuleManager::class)->sync();
            $say('cache');
            Artisan::call('optimize:clear');
        } catch (Throwable $e) {
            $this->rollback($state, $e);
        }

        settings()->set('system.maintenance.enabled', (bool) ($state['maintenance_was'] ?? false));
        File::delete($this->workDir('state.json'));
        File::deleteDirectory($this->workDir('rollback'));
        Audit::record('system.updated', log: 'updater', properties: ['from' => $state['from'] ?? null, 'to' => $state['to'] ?? null], causer: $state['user_id'] ?? null);
        $this->log("Update to {$state['to']} finished");

        return (string) ($state['to'] ?? '');
    }

    /**
     * Put the previous version back (files, and database when backed up).
     *
     * @param  array<string, mixed>  $state
     *
     * @throws UpdateFailed always
     */
    public function rollback(array $state, ?Throwable $reason = null): never
    {
        $this->log('Rolling back'.($reason !== null ? ': '.$reason->getMessage() : ''));
        $problems = [];

        try {
            /** @var array{replaced: list<string>, added: list<string>, nested: list<string>} $files */
            $files = $state['files'];
            (new FileSwap($this->root(), $this->preserve()))->restore($files, $this->workDir('rollback'));
        } catch (Throwable $e) {
            $problems[] = $e->getMessage();
        }

        if (is_string($state['backup'] ?? null) && app()->bound(BackupDriver::class)) {
            try {
                app(BackupDriver::class)->restoreDatabase($state['backup']);
            } catch (Throwable $e) {
                $problems[] = $e->getMessage();
            }
        }

        settings()->set('system.maintenance.enabled', (bool) ($state['maintenance_was'] ?? false));
        File::delete($this->workDir('state.json'));
        if ($problems === []) {
            File::deleteDirectory($this->workDir('rollback'));
        }
        $this->failed((string) ($state['to'] ?? ''), $reason, rolledBack: $problems === []);

        $message = __('updater::updater.errors.rolled_back', ['reason' => $reason?->getMessage() ?? '-']);
        if ($problems !== []) {
            $message = __('updater::updater.errors.rollback_failed', ['reason' => implode(' ', $problems)]);
        }

        throw new UpdateFailed($message, previous: $reason);
    }

    // ---------------------------------------------------------------- helpers

    /** @return list<string> */
    public function preserve(): array
    {
        return array_values(array_map('strval', (array) config('dk-updater.preserve', [])));
    }

    public function log(string $message): void
    {
        File::ensureDirectoryExists(storage_path('logs'));
        File::append(storage_path('logs/update.log'), '['.now()->toDateTimeString().'] '.$message.PHP_EOL);
    }

    public function notifyAdmins(object $notification): void
    {
        try {
            $admins = (new (Users::model()))->newQuery()
                ->whereHas('roles', fn ($q) => $q->where('name', PermissionRegistry::SUPER_ADMIN))->get();
            Notification::send($admins, $notification);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function http(): PendingRequest
    {
        $request = Http::acceptJson()->timeout(30)->withUserAgent('Digitalku-Updater');
        $token = (string) config('dk-updater.github_token');

        return $token !== '' ? $request->withToken($token) : $request;
    }

    /** Extract and return the folder that holds app.json. */
    private function extract(string $zip, string $target, Release $release): string
    {
        File::deleteDirectory($target);
        File::ensureDirectoryExists($target);
        $archive = new ZipArchive;
        if ($archive->open($zip) !== true) {
            throw new UpdateFailed(__('updater::updater.errors.zip'));
        }
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $name = (string) $archive->getNameIndex($i);
            if (str_contains($name, '..') || str_starts_with($name, '/')) {
                $archive->close();

                throw new UpdateFailed(__('updater::updater.errors.zip'));
            }
        }
        $ok = $archive->extractTo($target);
        $archive->close();
        if (! $ok) {
            throw new UpdateFailed(__('updater::updater.errors.zip'));
        }

        $source = $target;
        if (! is_file($source.'/app.json')) {
            $dirs = File::directories($target);
            $source = count($dirs) === 1 && is_file($dirs[0].'/app.json') ? $dirs[0] : '';
        }
        $app = $source !== '' ? json_decode((string) file_get_contents($source.'/app.json'), true) : null;
        if (! is_array($app) || ($app['name'] ?? null) !== $this->appName() || Release::normalizeVersion((string) ($app['version'] ?? '')) !== $release->version) {
            throw new UpdateFailed(__('updater::updater.errors.wrong_app'));
        }

        return $source;
    }

    /** @param  array<string, mixed>  $manifest */
    private function store(?Release $release, array $manifest, ?string $notified, ?string $error = null): void
    {
        File::ensureDirectoryExists($this->workDir());
        File::put($this->workDir('latest.json'), (string) json_encode([
            'release' => $release?->toArray(),
            'manifest' => $manifest,
            'checked_at' => now()->toIso8601String(),
            'notified' => $notified,
            'error' => $error,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @param  array<string, mixed>  $state */
    private function saveState(array $state): void
    {
        File::ensureDirectoryExists($this->workDir());
        File::put($this->workDir('state.json'), (string) json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function failed(string $version, ?Throwable $e, bool $rolledBack = false): void
    {
        $this->log('Failed: '.($e?->getMessage() ?? '-'));
        try {
            Audit::record('system.update_failed', log: 'updater', properties: ['to' => $version, 'error' => $e?->getMessage(), 'rolled_back' => $rolledBack]);
        } catch (Throwable) {
            // the audit table may be unavailable mid-update
        }
    }

    private function bytes(int $bytes): string
    {
        return $bytes >= 1073741824 ? round($bytes / 1073741824, 1).' GB' : round($bytes / 1048576).' MB';
    }
}
