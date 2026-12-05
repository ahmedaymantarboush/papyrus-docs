<?php

namespace AhmedTarboush\PapyrusDocs\Console\Commands;

use AhmedTarboush\PapyrusDocs\PapyrusGenerator;
use AhmedTarboush\PapyrusDocs\Support\ScanCache;
use Illuminate\Console\Command;

class PapyrusCacheCommand extends Command
{
    protected $signature = 'papyrus:cache {--clear : Delete the cached scan instead of building it}';

    protected $description = 'Build (or clear) the cached Papyrus scan so the docs do not re-parse on every request';

    public function handle(PapyrusGenerator $generator, ScanCache $cache): int
    {
        if ($this->option('clear')) {
            $cleared = $cache->clear();
            $this->info($cleared ? 'Papyrus scan cache cleared.' : 'No Papyrus scan cache to clear.');

            return self::SUCCESS;
        }

        if (! $cache->enabled()) {
            $this->warn('Caching is disabled (papyrus.cache.enabled = false); nothing written.');

            return self::SUCCESS;
        }

        $started = microtime(true);
        $schema = $generator->scan(fresh: true);
        $routes = collect($schema)->sum(fn ($group) => count($group['routes'] ?? []));

        $path = $cache->write(is_array($schema) ? $schema : $schema->toArray());
        $elapsed = (int) round((microtime(true) - $started) * 1000);

        if ($path === null) {
            $this->error('The scan could not be cached: the payload did not encode as JSON.');

            return self::FAILURE;
        }

        $this->info(sprintf('Cached %d routes in %d ms.', $routes, $elapsed));
        $this->line('  ' . $path);

        return self::SUCCESS;
    }
}
