<?php

use AhmedTarboush\PapyrusDocs\Support\ScanCache;

beforeEach(function () {
    $this->cacheFile = sys_get_temp_dir() . '/papyrus-cache-test-' . bin2hex(random_bytes(4)) . '.json';
    config()->set('papyrus.cache.enabled', true);
    config()->set('papyrus.cache.path', $this->cacheFile);
});

afterEach(function () {
    @unlink($this->cacheFile);
});

it('returns the payload it wrote', function () {
    $cache = new ScanCache();
    $payload = [['name' => 'Users', 'routes' => [['uri' => 'api/users', 'methods' => ['GET']]]]];

    $path = $cache->write($payload);

    expect($path)->toBe($this->cacheFile)
        ->and(is_file($path))->toBeTrue()
        ->and($cache->read())->toBe($payload);
});

it('ignores a cache whose fingerprint no longer matches the source', function () {
    $cache = new ScanCache();
    $cache->write([['name' => 'Stale', 'routes' => []]]);

    $raw = json_decode(file_get_contents($this->cacheFile), true);
    $raw['fingerprint'] = 'a-different-source-tree';
    file_put_contents($this->cacheFile, json_encode($raw));

    expect($cache->read())->toBeNull();
});

it('reports a stale cache as not fresh but still present', function () {
    $cache = new ScanCache();
    $cache->write([['name' => 'Users', 'routes' => []]]);

    $raw = json_decode(file_get_contents($this->cacheFile), true);
    $raw['fingerprint'] = 'stale';
    file_put_contents($this->cacheFile, json_encode($raw));

    $status = $cache->status();

    expect($status['exists'])->toBeTrue()
        ->and($status['fresh'])->toBeFalse();
});

it('clears the cache file', function () {
    $cache = new ScanCache();
    $cache->write([['name' => 'Users', 'routes' => []]]);

    expect($cache->clear())->toBeTrue()
        ->and(is_file($this->cacheFile))->toBeFalse()
        ->and($cache->clear())->toBeFalse();
});

it('does nothing when caching is disabled', function () {
    config()->set('papyrus.cache.enabled', false);

    $cache = new ScanCache();

    expect($cache->write([['name' => 'Users', 'routes' => []]]))->toBeNull()
        ->and($cache->read())->toBeNull()
        ->and(is_file($this->cacheFile))->toBeFalse();
});

it('changes its fingerprint when a scanned file changes', function () {
    $directory = sys_get_temp_dir() . '/papyrus-fingerprint-' . bin2hex(random_bytes(4));
    mkdir($directory);
    $file = $directory . '/Controller.php';
    file_put_contents($file, "<?php // one\n");

    $cache = new class($this->cacheFile, $directory) extends ScanCache {
        public function __construct(string $path, protected string $directory)
        {
            parent::__construct($path);
        }

        protected function directories(): array
        {
            return [$this->directory];
        }
    };

    $first = $cache->fingerprint();

    touch($file, time() + 5);
    clearstatcache();
    $second = $cache->fingerprint();

    expect($second)->not->toBe($first);

    unlink($file);
    rmdir($directory);
});

it('changes its fingerprint when the papyrus config changes', function () {
    $cache = new ScanCache();
    $first = $cache->fingerprint();

    config()->set('papyrus.title', 'A different title');

    expect($cache->fingerprint())->not->toBe($first);
});

it('fingerprints the package source, not only the application', function () {
    $cache = new ScanCache();
    $method = (new ReflectionClass($cache))->getMethod('directories');
    $method->setAccessible(true);
    $directories = $method->invoke($cache);

    $packageSrc = realpath(dirname(__DIR__, 2) . '/src');

    expect(array_map('realpath', $directories))->toContain($packageSrc);
});
