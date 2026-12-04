<?php

declare(strict_types=1);

namespace Digitalku\Modules\Updater;

/**
 * One published release. Built from the GitHub API response and stored in
 * storage/dk-update/latest.json between checks.
 *
 * Release assets (made by tools/build/release.sh):
 *   <app>-v<version>.zip          the application
 *   <app>-v<version>.zip.sha256   "<hash>  <file>"
 *   <app>-v<version>.zip.sig      base64 Ed25519 signature of the sha256 hex
 *   <app>-v<version>.json         manifest: version, requires.php, requires.extensions
 */
final class Release
{
    /**
     * @param  array{zip?: string, sha256?: string, sig?: string, manifest?: string}  $assets  download URLs
     */
    public function __construct(
        public readonly string $version,
        public readonly string $tag,
        public readonly string $name,
        public readonly string $changelog,
        public readonly ?string $publishedAt,
        public readonly ?string $url,
        public readonly array $assets,
        public readonly int $size = 0,
    ) {}

    public static function normalizeVersion(string $version): string
    {
        return ltrim(trim($version), 'vV');
    }

    /**
     * @param  array<string, mixed>  $data  GitHub "release" object
     */
    public static function fromGitHub(array $data, string $app): ?self
    {
        $tag = (string) ($data['tag_name'] ?? '');
        if ($tag === '' || ($data['draft'] ?? false) || ($data['prerelease'] ?? false)) {
            return null;
        }
        $version = self::normalizeVersion($tag);
        $base = "{$app}-v{$version}";
        $assets = [];
        $size = 0;

        foreach ((array) ($data['assets'] ?? []) as $asset) {
            if (! is_array($asset)) {
                continue;
            }
            $file = (string) ($asset['name'] ?? '');
            $url = (string) ($asset['browser_download_url'] ?? '');
            $key = match ($file) {
                "{$base}.zip" => 'zip',
                "{$base}.zip.sha256" => 'sha256',
                "{$base}.zip.sig" => 'sig',
                "{$base}.json" => 'manifest',
                default => null,
            };
            if ($key !== null && $url !== '') {
                $assets[$key] = $url;
                if ($key === 'zip') {
                    $size = (int) ($asset['size'] ?? 0);
                }
            }
        }

        return new self(
            version: $version,
            tag: $tag,
            name: (string) ($data['name'] ?? $tag) ?: $tag,
            changelog: (string) ($data['body'] ?? ''),
            publishedAt: isset($data['published_at']) ? (string) $data['published_at'] : null,
            url: isset($data['html_url']) ? (string) $data['html_url'] : null,
            assets: $assets,
            size: $size,
        );
    }

    /** All four assets are attached. */
    public function complete(): bool
    {
        return isset($this->assets['zip'], $this->assets['sha256'], $this->assets['sig'], $this->assets['manifest']);
    }

    public function newerThan(string $version): bool
    {
        return version_compare($this->version, self::normalizeVersion($version), '>');
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'tag' => $this->tag,
            'name' => $this->name,
            'changelog' => $this->changelog,
            'published_at' => $this->publishedAt,
            'url' => $this->url,
            'assets' => $this->assets,
            'size' => $this->size,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        /** @var array{zip?: string, sha256?: string, sig?: string, manifest?: string} $assets */
        $assets = array_map('strval', (array) ($data['assets'] ?? []));

        return new self(
            version: (string) ($data['version'] ?? '0.0.0'),
            tag: (string) ($data['tag'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            changelog: (string) ($data['changelog'] ?? ''),
            publishedAt: isset($data['published_at']) ? (string) $data['published_at'] : null,
            url: isset($data['url']) ? (string) $data['url'] : null,
            assets: $assets,
            size: (int) ($data['size'] ?? 0),
        );
    }
}
