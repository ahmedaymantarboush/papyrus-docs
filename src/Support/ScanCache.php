<?php

namespace AhmedTarboush\PapyrusDocs\Support;

/**
 * ScanCache — the scanned schema, kept on disk until the source changes.
 *
 * The docs UI and the exporters only need the scan result, so a deployment
 * does not have to re-parse every controller on every request. The fingerprint
 * covers the files the scan actually reads: if any of them changes, the cache
 * is ignored and the next scan replaces it.
 */
class ScanCache
{
    protected ?string $resolvedPath;

    public function __construct(?string $path = null)
    {
        $this->resolvedPath = $path;
    }

    public function enabled(): bool
    {
        return (bool) config('papyrus.cache.enabled', true);
    }

    public function path(): string
    {
        $configured = $this->resolvedPath
            ?? config('papyrus.cache.path')
            ?? (function_exists('storage_path') ? storage_path('framework/cache/papyrus-docs.json') : null);

        return $configured ?? sys_get_temp_dir() . '/papyrus-docs.json';
    }

    /**
     * A hash of every source file the scan reads, by path and modification time.
     */
    public function fingerprint(): string
    {
        $parts = [];

        foreach ($this->directories() as $directory) {
            foreach ($this->filesIn($directory) as $file) {
                $parts[] = $file . ':' . @filemtime($file) . ':' . @filesize($file);
            }
        }

        $config = config('papyrus', []);
        unset($config['cache']);

        $parts[] = 'config:' . md5(json_encode($config) ?: '');

        return md5(implode('|', $parts));
    }

    /**
     * Every PHP file under a directory, recursively and in a stable order.
     *
     * @return string[]
     */
    protected function filesIn(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /** @return string[] */
    protected function directories(): array
    {
        $candidates = [];

        foreach (['app_path', 'config_path', 'database_path'] as $helper) {
            if (function_exists($helper)) {
                $candidates[] = $helper();
            }
        }

        if (function_exists('base_path')) {
            $candidates[] = base_path('routes');
            $candidates[] = base_path('bootstrap');
            $candidates[] = base_path('database/migrations');
        }

        // The package's own parser is part of the input too: a new version of
        // Papyrus changes what the same source scans to.
        $candidates[] = dirname(__DIR__);

        return array_values(array_unique(array_filter($candidates, fn ($path) => is_string($path) && is_dir($path))));
    }

    /**
     * The cached scan result, or null when there is none or it is stale.
     */
    public function read(): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $path = $this->path();
        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($path), true);
        if (! is_array($data) || ! isset($data['fingerprint'], $data['payload'])) {
            return null;
        }

        if ($data['fingerprint'] !== $this->fingerprint()) {
            return null;
        }

        return is_array($data['payload']) ? $data['payload'] : null;
    }

    /**
     * Store a scan result. Returns the path written, or null when caching is off.
     */
    public function write(array $payload): ?string
    {
        if (! $this->enabled()) {
            return null;
        }

        $path = $this->path();
        $directory = dirname($path);
        if (! is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }

        $encoded = json_encode([
            'fingerprint' => $this->fingerprint(),
            'built_at'    => date('c'),
            'payload'     => $payload,
        ]);

        if ($encoded === false) {
            return null;
        }

        return @file_put_contents($path, $encoded) === false ? null : $path;
    }

    public function clear(): bool
    {
        $path = $this->path();

        return is_file($path) && @unlink($path);
    }

    /**
     * @return array{path: string, exists: bool, fresh: bool, built_at: ?string}
     */
    public function status(): array
    {
        $path = $this->path();
        $builtAt = null;

        if (is_file($path)) {
            $data = json_decode((string) @file_get_contents($path), true);
            $builtAt = is_array($data) ? ($data['built_at'] ?? null) : null;
        }

        return [
            'path'     => $path,
            'exists'   => is_file($path),
            'fresh'    => $this->read() !== null,
            'built_at' => $builtAt,
        ];
    }
}
