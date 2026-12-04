<?php

use Digitalku\Core\Access\PermissionRegistry;
use Digitalku\Modules\Updater\Signature;
use Digitalku\Modules\Updater\Tests\Fixtures\User;
use Digitalku\Modules\Updater\Tests\TestCase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

function superAdmin(): User
{
    static $n = 0;
    $n++;
    $user = User::create(['name' => 'Admin '.$n, 'username' => 'admin'.$n, 'email' => "admin{$n}@example.test", 'password' => 'Secret123']);
    app(PermissionRegistry::class)->sync();
    $user->assignRole(PermissionRegistry::SUPER_ADMIN);
    $user->enableTwoFactor('totp', ['aaaaa-bbbbb'], 'JBSWY3DPEHPK3PXP');

    return $user;
}

/** Write files (path => content) under $dir. */
function makeTree(string $dir, array $files): void
{
    foreach ($files as $path => $content) {
        File::ensureDirectoryExists(dirname($dir.'/'.$path));
        File::put($dir.'/'.$path, $content);
    }
}

function appJson(string $version, string $name = 'app-test'): string
{
    return json_encode(['name' => $name, 'version' => $version]);
}

/**
 * Build a release zip and fake GitHub for it.
 *
 * @param  array<string, string>  $files
 * @param  array{secret?: string, checksum?: string, manifest?: array<string, mixed>}  $options
 */
function fakeRelease(string $version, array $files, string $secret, array $options = []): void
{
    $tmp = sys_get_temp_dir().'/dk-release-'.getmypid().'.zip';
    @unlink($tmp);
    $zip = new ZipArchive;
    $zip->open($tmp, ZipArchive::CREATE);
    foreach (['app.json' => appJson($version)] + $files as $path => $content) {
        $zip->addFromString($path, $content);
    }
    $zip->close();
    $body = (string) file_get_contents($tmp);
    @unlink($tmp);
    $hash = hash('sha256', $body);
    $base = "https://github.com/digitalku-apps/app-test/releases/download/v{$version}/app-test-v{$version}";

    Http::fake([
        'api.github.com/repos/digitalku-apps/app-test/releases/latest' => Http::response([
            'tag_name' => "v{$version}", 'name' => "v{$version}", 'body' => "## Baru\n- fitur", 'draft' => false, 'prerelease' => false,
            'published_at' => '2026-12-01T00:00:00Z', 'html_url' => 'https://github.com/digitalku-apps/app-test/releases/tag/v'.$version,
            'assets' => [
                ['name' => "app-test-v{$version}.zip", 'browser_download_url' => "{$base}.zip", 'size' => strlen($body)],
                ['name' => "app-test-v{$version}.zip.sha256", 'browser_download_url' => "{$base}.zip.sha256"],
                ['name' => "app-test-v{$version}.zip.sig", 'browser_download_url' => "{$base}.zip.sig"],
                ['name' => "app-test-v{$version}.json", 'browser_download_url' => "{$base}.json"],
            ],
        ]),
        "{$base}.zip" => Http::response($body),
        "{$base}.zip.sha256" => Http::response(($options['checksum'] ?? $hash)."  app-test-v{$version}.zip\n"),
        "{$base}.zip.sig" => Http::response(Signature::sign($hash, $options['secret'] ?? $secret)),
        "{$base}.json" => Http::response($options['manifest'] ?? ['version' => $version, 'requires' => ['php' => '8.4', 'extensions' => ['json']]]),
    ]);
}
