<?php

namespace {
    function app(string $class): object
    {
        return $GLOBALS['bindingHostServices'][$class] ?? throw new \RuntimeException("No fixture service for {$class}");
    }

    function now(): object
    {
        return new class { public function toIso8601String(): string { return '2026-10-02T23:00:00+00:00'; } };
    }

    function storage_path(string $path = ''): string
    {
        return sys_get_temp_dir().'/epg-enricher-provider-binding-host';
    }
}

namespace App\Plugins\Contracts {
    interface ApiEndpointPluginInterface {}
    interface EpgProcessorPluginInterface {}
    interface HookablePluginInterface {}
    interface PluginSelectOptionsProviderInterface { public function selectOptions(string $provider, \App\Plugins\Support\PluginSelectOptionsContext $context): array; }
}

namespace App\Plugins\Support {
    class PluginSelectOptionsContext {}
    class PluginActionResult
    {
        public function __construct(public readonly string $status, public readonly bool $success, public readonly string $summary, public readonly array $data = []) {}
        public static function success(string $summary, array $data = []): self { return new self('completed', true, $summary, $data); }
        public static function failure(string $summary, array $data = []): self { return new self('failed', false, $summary, $data); }
        public static function cancelled(string $summary, array $data = []): self { return new self('cancelled', false, $summary, $data); }
    }
    class PluginExecutionContext
    {
        public array $settings = [
            'enrich_from_tmdb' => true,
            'overwrite_existing' => true,
            'enrich_categories' => false,
            'enrich_descriptions' => false,
            'enrich_posters' => true,
            'enrich_backdrops' => false,
            'map_genres_to_epg_categories' => false,
            'map_genres_to_kodi_guide_genres' => false,
            'keyword_category_detection' => false,
            'enrich_episode_details' => false,
            'tmdb_language' => 'de-DE',
        ];
        public array $messages = [];
        public array $logs = [];
        public array $checkpoints = [];
        public bool $dryRun = false;
        public int $cancellationChecks = 0;
        public int $cancelAfterChecks = PHP_INT_MAX;
        public function cancellationRequested(): bool { return ++$this->cancellationChecks >= $this->cancelAfterChecks; }
        public function heartbeat(string $message, ?int $progress = null, array $state = []): void { $this->messages[] = $message; }
        public function info(string $message): void { $this->logs[] = ['level' => 'info', 'message' => $message]; }
        public function warning(string $message): void { $this->logs[] = ['level' => 'warning', 'message' => $message]; }
        public function error(string $message): void { $this->logs[] = ['level' => 'error', 'message' => $message]; }
        public function checkpoint(int $progress, string $message, array $state = [], bool $log = false): void { $this->checkpoints[] = compact('progress', 'message', 'state', 'log'); $this->heartbeat($message, $progress); if ($log) { $this->info($message); } }
    }
}

namespace App\Models {
    class FakeCollection
    {
        public function __construct(private array $values) {}
        public function filter(): self { return $this; }
        public function unique(): self { return $this; }
        public function values(): self { return $this; }
        public function all(): array { return $this->values; }
    }
    class FakeQuery
    {
        public function __call(string $name, array $arguments): self { return $this; }
        public function pluck(string $column): FakeCollection { return new FakeCollection($column === 'channel_id' ? ['target'] : [1]); }
    }
    class Channel { public static function query(): FakeQuery { return new FakeQuery(); } }
    class EpgChannel { public static function query(): FakeQuery { return new FakeQuery(); } }
    class Playlist {}
    class Epg
    {
        public string $name = 'Synthetic binding EPG';
        public function __construct(public int $id = 1) {}
        public static function find(int $id): self { return new self($id); }
    }
}

namespace App\Settings {
    class GeneralSettings
    {
        public string $tmdb_api_key = 'synthetic-key';
        public string $tmdb_language = 'de-DE';
    }
}

namespace Illuminate\Support\Facades {
    class Storage
    {
        public static array $files = [];
        public static function disk(string $name): self { return new self(); }
        public function makeDirectory(string $path): void { @mkdir($this->path($path), 0777, true); }
        public function path(string $path): string { return sys_get_temp_dir().'/epg-enricher-provider-binding-host/'.str_replace('/', '-', $path); }
        public function exists(string $path): bool { return array_key_exists($path, self::$files); }
        public function get(string $path): string { return self::$files[$path] ?? '{}'; }
        public function put(string $path, string $contents): bool { self::$files[$path] = $contents; return true; }
    }
    class FakeHttpResponse
    {
        public function __construct(private array $data) {}
        public function successful(): bool { return true; }
        public function json(): array { return $this->data; }
    }
    class Http
    {
        public static array $calls = [];
        public static array $posterOverrides = [];
        public static function timeout(int $seconds): self { return new self(); }
        public function get(string $url, array $query): FakeHttpResponse
        {
            self::$calls[] = compact('url', 'query');
            preg_match('~/tv/(\d+)/images$~', $url, $match);
            $id = (int) ($match[1] ?? 0);
            $poster = match ($id) {
                101 => ['/selected-101.jpg', 732, 1200],
                201 => ['/selected-201.jpg', 810, 1200],
                202 => ['/selected-202.jpg', 744, 1200],
                default => ["/selected-{$id}.jpg", 800, 1200],
            };
            if (array_key_exists($id, self::$posterOverrides)) {
                $image = self::$posterOverrides[$id];
            } else {
                $image = [
                    'file_path' => $poster[0],
                    'width' => $poster[1],
                    'height' => $poster[2],
                    'aspect_ratio' => $poster[1] / $poster[2],
                    'iso_639_1' => 'de',
                    'vote_average' => 6.0,
                    'vote_count' => 1,
                ];
            }
            return new FakeHttpResponse([
                'posters' => [$image],
                'backdrops' => [],
                'logos' => [],
            ]);
        }
    }
    class Log { public static function __callStatic(string $name, array $arguments): void {} }
}

namespace App\Services {
    class EpgCacheService { public function isCacheValid(object $epg): bool { return true; } }

    class TmdbService
    {
        protected string $language = '';
        public array $calls = [];
        public int $atlasSearchMissesRemaining = 0;
        public function isConfigured(): bool { return true; }

        public function searchTvSeriesCandidates(string $name, ?int $year = null, int $limit = 5): array
        {
            $this->calls[] = ['tv-candidates', $name];
            if ($name === 'Atlas' && $this->atlasSearchMissesRemaining > 0) {
                $this->atlasSearchMissesRemaining--;
                return [];
            }
            return match ($name) {
                'Atlas' => [$this->candidate(101, 'Atlas'), $this->candidate(102, 'Atlas')],
                'Conflict One' => [$this->candidate(201, 'Conflict One'), $this->candidate(211, 'Conflict One')],
                'Conflict Two' => [$this->candidate(202, 'Conflict Two'), $this->candidate(212, 'Conflict Two')],
                'Direct Show' => [$this->candidate(301, 'Direct Show')],
                default => [],
            };
        }

        public function searchMovieCandidates(string $title, ?int $year = null, int $limit = 5): array
        {
            $this->calls[] = ['movie-candidates', $title];
            if ($title !== 'Movie Only') { return []; }
            return [['tmdb_id' => 401, 'title' => 'Movie Only', 'original_title' => 'Movie Only', 'release_date' => '2020-01-01', 'overview' => 'Synthetic movie.']];
        }

        public function getSeasonDetails(int $tmdbId, int $season): ?array
        {
            $this->calls[] = ['season', $tmdbId, $season];
            $titles = [101 => 'Seed Episode', 102 => null, 201 => 'Conflict A', 211 => null, 202 => 'Conflict B', 212 => null];
            $title = $titles[$tmdbId] ?? null;
            return ['episodes' => $title === null ? [] : [['episode_number' => 2, 'name' => $title]]];
        }

        public function getSeasonDetailsResult(int $tmdbId, int $season): array
        {
            $details = $this->getSeasonDetails($tmdbId, $season);

            return [
                'status' => 'found',
                'payload' => ['season_number' => $season] + $details,
            ];
        }

        public function getTvSeriesDetails(int $tmdbId): ?array
        {
            $this->calls[] = ['tv-details', $tmdbId];
            $names = [101 => 'Atlas', 201 => 'Conflict One', 202 => 'Conflict Two', 301 => 'Direct Show'];
            return isset($names[$tmdbId]) ? $this->tvDetails($tmdbId, $names[$tmdbId]) : null;
        }

        public function getMovieDetails(int $tmdbId): ?array
        {
            $this->calls[] = ['movie-details', $tmdbId];
            return $tmdbId === 401 ? [
                'tmdb_id' => 401, 'imdb_id' => null, 'title' => 'Movie Only', 'original_title' => 'Movie Only',
                'overview' => 'Synthetic movie.', 'poster_url' => 'https://image.tmdb.org/t/p/w500/movie.jpg', 'backdrop_url' => null,
                'release_date' => null, 'genres' => '', 'vote_average' => null, 'vote_count' => null, 'runtime' => null,
                'status' => null, 'cast' => [], 'director' => [], 'youtube_trailer' => null,
            ] : null;
        }

        private function candidate(int $id, string $name): array
        {
            return ['tmdb_id' => $id, 'name' => $name, 'original_name' => $name, 'first_air_date' => '2020-01-01', 'overview' => 'Synthetic series.'];
        }

        private function tvDetails(int $id, string $name): array
        {
            return [
                'tmdb_id' => $id, 'tvdb_id' => null, 'imdb_id' => null, 'name' => $name, 'original_name' => $name,
                'overview' => 'Synthetic series.', 'poster_url' => "https://image.tmdb.org/t/p/original/details-{$id}.jpg", 'backdrop_url' => null,
                'first_air_date' => null, 'genres' => '', 'vote_average' => null, 'vote_count' => null, 'status' => null,
                'number_of_seasons' => null, 'number_of_episodes' => null, 'cast' => null, 'director' => null, 'youtube_trailer' => null,
            ];
        }
    }

    class EpgCacheEnrichmentService
    {
        public array $records;
        public array $guardedSnapshots = [];
        public array $guardedApplies = [];
        public array $snapshots = [];
        public array $applies = [];
        public array $applyStatuses = [];
        public int $generation = 1;
        public int $pageSize = 1;
        public ?int $mutateBeforeGuardedSnapshot = null;
        public ?int $mutateBeforeGuardedApply = null;
        public ?int $forceUnsupportedGuardedSnapshotAt = null;
        public ?string $forcedGuardedSnapshotStatus = null;
        public ?string $forcedGuardedApplyStatus = null;
        public bool $omitEvidence = false;
        public bool $omitApplyEvidence = false;

        public function __construct(array $records) { $this->records = array_column($records, null, 'id'); }

        public function snapshot(object $context, object $epg, int $afterId = 0, int $limit = 500): array
        {
            $this->snapshots[] = compact('afterId', 'limit');
            return $this->page($afterId);
        }

        public function guardedSnapshot(object $context, object $epg, int $afterId = 0, int $limit = 500, ?string $evidence = null): array
        {
            $call = count($this->guardedSnapshots) + 1;
            if ($this->mutateBeforeGuardedSnapshot === $call) { $this->generation++; }
            $this->guardedSnapshots[] = compact('afterId', 'limit', 'evidence');
            if ($this->forceUnsupportedGuardedSnapshotAt === $call) { return ['status' => 'unsupported']; }
            if ($this->forcedGuardedSnapshotStatus !== null) { return ['status' => $this->forcedGuardedSnapshotStatus]; }
            if ($evidence !== null && $evidence !== $this->token()) { return ['status' => 'stale']; }
            $page = $this->page($afterId);
            return $this->omitEvidence ? $page : $page + ['evidence' => $this->token()];
        }

        public function apply(object $context, object $epg, array $patches): array
        {
            if (! $this->patchesMatchPr1605Contract($patches)) { return ['status' => 'invalid_request']; }
            $status = array_shift($this->applyStatuses) ?? 'applied';
            $this->applies[] = compact('patches', 'status');
            if ($status === 'applied') {
                $this->applyPatches($patches);
            }
            return ['status' => $status];
        }

        public function guardedApply(object $context, object $epg, array $patches, string $evidence): array
        {
            $call = count($this->guardedApplies) + 1;
            if ($this->mutateBeforeGuardedApply === $call) { $this->generation++; }
            $this->guardedApplies[] = compact('patches', 'evidence');
            if (! $this->patchesMatchPr1605Contract($patches)) { return ['status' => 'invalid_request']; }
            if ($this->forcedGuardedApplyStatus !== null) { return ['status' => $this->forcedGuardedApplyStatus]; }
            if ($evidence !== $this->token()) { return ['status' => 'stale']; }
            $this->applyPatches($patches);
            $this->generation++;
            $evidenceNeutral = array_all($patches, static function (array $patch): bool {
                return array_diff(array_keys($patch['changes'] ?? []), ['icon', 'images']) === [];
            });
            return $this->omitApplyEvidence || ! $evidenceNeutral
                ? ['status' => 'applied']
                : ['status' => 'applied', 'evidence' => $this->token()];
        }

        private function token(): string { return 'source-1:g'.$this->generation; }

        private function patchesMatchPr1605Contract(array $patches): bool
        {
            foreach ($patches as $patch) {
                $changes = $patch['changes'] ?? [];
                if (isset($changes['images_append'])) { return false; }
                foreach ($changes['images'] ?? [] as $image) {
                    if (! is_array($image)) { return false; }
                    $keys = array_keys($image);
                    sort($keys);
                    if ($keys !== ['height', 'orient', 'size', 'type', 'url', 'width']) { return false; }
                }
            }
            return true;
        }

        private function page(int $afterId): array
        {
            $eligible = array_values(array_filter($this->records, fn (array $row): bool => $row['id'] > $afterId));
            usort($eligible, fn (array $a, array $b): int => $a['id'] <=> $b['id']);
            $rows = array_slice($eligible, 0, $this->pageSize);
            $next = count($eligible) > count($rows) ? end($rows)['id'] : null;
            return ['status' => 'ok', 'programmes' => $rows, 'next' => $next];
        }

        private function applyPatches(array $patches): void
        {
            foreach ($patches as $patch) {
                $id = (int) $patch['id'];
                if (! isset($this->records[$id]) || $this->records[$id]['hash'] !== $patch['hash']) { continue; }
                $this->records[$id]['programme'] = array_replace($this->records[$id]['programme'], $patch['changes']);
                $this->records[$id]['hash'] = 'applied-'.$id.'-'.$this->generation;
            }
        }
    }

    class LegacyEpgCacheEnrichmentService
    {
        public array $records;
        public array $snapshots = [];
        public array $applies = [];
        public function __construct(array $records) { $this->records = array_column($records, null, 'id'); }
        public function snapshot(object $context, object $epg, int $afterId = 0, int $limit = 500): array
        {
            $this->snapshots[] = compact('afterId', 'limit');
            $eligible = array_values(array_filter($this->records, fn (array $row): bool => $row['id'] > $afterId));
            usort($eligible, fn (array $a, array $b): int => $a['id'] <=> $b['id']);
            $rows = array_slice($eligible, 0, 1);
            return ['status' => 'ok', 'programmes' => $rows, 'next' => count($eligible) > 1 ? end($rows)['id'] : null];
        }
        public function apply(object $context, object $epg, array $patches): array
        {
            $this->applies[] = compact('patches');
            foreach ($patches as $patch) {
                $id = (int) $patch['id'];
                $this->records[$id]['programme'] = array_replace($this->records[$id]['programme'], $patch['changes']);
            }
            return ['status' => 'applied'];
        }
    }
}

namespace Tests {
    require_once __DIR__.'/../Plugin.php';

    use App\Plugins\Support\PluginExecutionContext;
    use App\Services\EpgCacheEnrichmentService;
    use App\Services\EpgCacheService;
    use App\Services\LegacyEpgCacheEnrichmentService;
    use App\Services\TmdbService;
    use App\Settings\GeneralSettings;
    use AppLocalPlugins\EpgEnricher\Plugin;
    use Illuminate\Support\Facades\Http;
    use Illuminate\Support\Facades\Storage;
    use ReflectionMethod;

    function same(mixed $expected, mixed $actual, string $message): void
    {
        if ($expected !== $actual) {
            fwrite(STDERR, $message."\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
            exit(1);
        }
    }

    function row(int $id, array $programme): array
    {
        return ['id' => $id, 'hash' => "hash-{$id}", 'programme' => $programme + ['channel' => 'target']];
    }

    function seriesId(string $value = 'gracenote:SH123456780000'): array
    {
        return ['system' => 'm3u-editor:series-id', 'value' => $value];
    }

    function seed(int $id = 2, string $title = 'Atlas', string $subtitle = 'Seed Episode', string $provider = 'gracenote:SH123456780000'): array
    {
        return row($id, [
            'title' => $title,
            'subtitle' => $subtitle,
            'desc' => 'Original seed description',
            'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.1.'], seriesId($provider)],
            'images' => [[
                'url' => 'https://image.tmdb.org/t/p/w500/foreign-identity.jpg', 'type' => 'poster', 'width' => 500,
                'height' => 750, 'orient' => 'P', 'size' => 2, 'source' => 'tmdb', 'scope' => 'programme',
            ]],
        ]);
    }

    function target(int $id = 1, string $provider = 'gracenote:SH123456780000', string $channel = 'target'): array
    {
        return row($id, [
            'channel' => $channel,
            'title' => 'Atlas', 'subtitle' => 'Unmatched Episode', 'desc' => 'Keep target description',
            'content_id' => 'content-keep', 'series_id' => 'series-keep',
            'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.8.'], seriesId($provider)],
            'images' => [[
                'url' => 'https://provider.invalid/trusted-backdrop.jpg', 'type' => 'backdrop', 'width' => 1600,
                'height' => 900, 'orient' => 'L', 'size' => 1, 'source' => 'provider', 'scope' => 'programme',
            ]],
            'icon' => 'https://provider.invalid/trusted-backdrop.jpg',
        ]);
    }

    function execute(array $rows, ?callable $configure = null, ?PluginExecutionContext $context = null, bool $preserveCache = false): array
    {
        Http::$calls = [];
        if (! $preserveCache) { Storage::$files = []; }
        $host = new EpgCacheEnrichmentService($rows);
        $tmdb = new TmdbService();
        $settings = new GeneralSettings();
        $GLOBALS['bindingHostServices'] = [
            EpgCacheService::class => new EpgCacheService(),
            EpgCacheEnrichmentService::class => $host,
            \AppLocalPlugins\EpgEnricher\Services\IdentityTmdbService::class => $tmdb,
            GeneralSettings::class => $settings,
        ];
        if ($configure !== null) { $configure($host, $tmdb, $settings); }
        $context ??= new PluginExecutionContext();
        $method = new ReflectionMethod(Plugin::class, 'doEnrich');
        $method->setAccessible(true);
        $result = $method->invoke(new Plugin(), 1, [1], $context);
        return [$result, $host, $tmdb, $context];
    }

    function imageUrls(array $programme): array { return array_column($programme['images'] ?? [], 'url'); }

    // Target-before-seed and seed-before-target cross page boundaries and must converge.
    foreach ([[target(1), seed(2)], [seed(1), target(2)]] as $order => $rows) {
        [$result, $host, $tmdb, $context] = execute($rows);
        same(true, $result->success, 'A guarded fresh binding run must succeed.');
        $targetId = $order === 0 ? 1 : 2;
        $programme = $host->records[$targetId]['programme'];
        same(true, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($programme), true), 'The target must receive artwork from the selected identity image response.');
        same(false, in_array('https://image.tmdb.org/t/p/w500/foreign-identity.jpg', imageUrls($programme), true), 'Pre-existing seed artwork from a different identity must never propagate.');
        $selected = array_values(array_filter($programme['images'], fn (array $image): bool => ($image['url'] ?? null) === 'https://image.tmdb.org/t/p/w500/selected-101.jpg'))[0] ?? [];
        same([500, 820], [$selected['width'] ?? null, $selected['height'] ?? null], 'Selected image-response geometry must retain its non-standard aspect instead of a fixed 500x750 fallback.');
        same(['Unmatched Episode', 'Keep target description', 'content-keep', 'series-keep'], [$programme['subtitle'], $programme['desc'], $programme['content_id'], $programme['series_id']], 'Binding must preserve target episode, description, content, and grouping fields.');
        same('https://image.tmdb.org/t/p/w500/selected-101.jpg', $programme['icon'], 'Explicit overwrite must promote the selected programme poster in the binding path.');
        same(true, count($host->guardedSnapshots) >= 4, 'Both bounded passes must use guarded snapshots when a binding exists.');
        same(true, count($context->messages) >= 4, 'Both passes must emit visible heartbeats.');
    }

    // The same fresh binding must honor preservation mode at the real host boundary.
    $preserveContext = new PluginExecutionContext();
    $preserveContext->settings['overwrite_existing'] = false;
    $cleanSeed = seed(2);
    unset($cleanSeed['programme']['images'], $cleanSeed['programme']['icon']);
    [$preserveResult, $preserveHost] = execute([target(1), $cleanSeed], context: $preserveContext);
    same(true, $preserveResult->success, 'A no-overwrite fresh binding run must complete.');
    same('https://provider.invalid/trusted-backdrop.jpg', $preserveHost->records[1]['programme']['icon'], 'No-overwrite binding must preserve the existing target Primary.');
    same(false, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($preserveHost->records[1]['programme']), true), 'No-overwrite binding must not add a competing poster that consumers promote ahead of the protected Primary.');

    foreach ([false, true] as $metadataOverwrite) {
        foreach ([false, true] as $artworkOverwrite) {
            $stillTarget = target(1);
            $stillUrl = 'https://provider.invalid/keep-still.jpg';
            $stillTarget['programme']['icon'] = $stillUrl;
            $stillTarget['programme']['images'][0]['url'] = $stillUrl;
            $stillTarget['programme']['images'][0]['type'] = 'still';
            $stillBefore = $stillTarget['programme']['images'][0];
            $stillContext = new PluginExecutionContext();
            $stillContext->settings['overwrite_existing'] = $metadataOverwrite;
            $stillContext->settings['replace_existing_artwork'] = $artworkOverwrite;
            $stillContext->settings['enrich_backdrops'] = true;
            [$stillResult, $stillHost] = execute([$stillTarget, $cleanSeed], context: $stillContext);
            same(true, $stillResult->success, 'Fresh binding with a still Primary must succeed for all overwrite settings.');
            $replace = $metadataOverwrite || $artworkOverwrite;
            $publishedStill = $stillHost->records[1]['programme'];
            same($replace ? 'https://image.tmdb.org/t/p/w500/selected-101.jpg' : $stillUrl, $publishedStill['icon'], 'Fresh binding must preserve or replace the visible still Primary according to effective overwrite.');
            same('Keep target description', $publishedStill['desc'], 'Artwork binding must retain target description.');
            same(true, in_array($stillUrl, imageUrls($publishedStill), true), 'Fresh binding must preserve the original still role.');
            if (! $replace) {
                same(false, array_any($publishedStill['images'], static fn (array $image): bool => in_array($image['type'] ?? '', ['poster', 'backdrop'], true)), 'Fresh binding must not add a competing poster or backdrop ahead of the protected still.');
                same(true, in_array($stillBefore, $publishedStill['images'], true), 'Fresh preserve binding must keep all source image fields.');
            }
            [$replayResult, $replayHost] = execute([$stillTarget, $cleanSeed], context: $stillContext, preserveCache: true);
            same(true, $replayResult->success, 'Cached host replay must complete.');
            same($publishedStill, $replayHost->records[1]['programme'], 'A host cache replay must not alter the artwork policy.');
        }
    }

    $artworkContext = new PluginExecutionContext();
    $artworkContext->settings['overwrite_existing'] = false;
    $artworkContext->settings['replace_existing_artwork'] = true;
    [$artworkResult, $artworkHost] = execute([target(1), $cleanSeed], context: $artworkContext);
    same(true, $artworkResult->success, 'An artwork-only fresh binding run must complete.');
    same('https://image.tmdb.org/t/p/w500/selected-101.jpg', $artworkHost->records[1]['programme']['icon'], 'Artwork-only binding must promote the selected poster at the real host boundary.');
    same('Keep target description', $artworkHost->records[1]['programme']['desc'], 'Artwork-only binding must preserve provider text.');

    $editionTarget = target();
    $editionTarget['programme']['title'] = 'Atlas Weekend Edition';
    [$editionResult, $editionHost] = execute([$editionTarget, seed(2)]);
    same(true, $editionResult->success, 'An edition with a guarded provider-series identity must complete normally.');
    same(true, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($editionHost->records[1]['programme']), true), 'A distinct edition title may reuse artwork only through the exact source-scoped provider-series identity.');
    same('Atlas Weekend Edition', $editionHost->records[1]['programme']['title'], 'Edition binding must not rewrite programme identity text.');

    $spinOffTarget = target(provider: 'gracenote:SH876543210000');
    $spinOffTarget['programme']['title'] = 'Atlas Origins';
    [$spinOffResult, $spinOffHost] = execute([$spinOffTarget, seed(2)]);
    same(true, $spinOffResult->success, 'A same-base spin-off with a different provider-series identity must abstain without failing the run.');
    same(false, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($spinOffHost->records[1]['programme']), true), 'A shared base title must never bridge different provider-series identities.');

    $unboundEdition = target();
    $unboundEdition['programme']['title'] = 'Atlas Weekend Edition';
    $unboundEdition['programme']['episode_nums'] = [['system' => 'xmltv_ns', 'value' => '0.8.']];
    [$unboundEditionResult, $unboundEditionHost] = execute([$unboundEdition, seed(2)]);
    same(true, $unboundEditionResult->success, 'An edition without provider identity must preserve conservative abstention.');
    same(false, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($unboundEditionHost->records[1]['programme']), true), 'Title similarity alone must not release series artwork to an edition.');

    $untypedTarget = target();
    $legacyImage = ['url' => 'https://provider.invalid/legacy-untyped.jpg', 'type' => '', 'orient' => 'L', 'width' => 960, 'height' => 540, 'size' => 1];
    $untypedTarget['programme']['images'] = [$legacyImage];
    unset($untypedTarget['programme']['icon']);
    [$untypedResult, $untypedHost] = execute([$untypedTarget, seed(2)]);
    same(true, $untypedResult->success, 'A fresh binding with untyped source artwork must complete through the guarded host path.');
    same(2, $untypedResult->data['posters_added'] ?? null, 'Only applied patches that actually contain posters may contribute to the run-wide poster count.');
    same(true, in_array($legacyImage, $untypedHost->records[1]['programme']['images'], true), 'A fresh binding must retain the untyped source object unchanged.');
    same(true, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($untypedHost->records[1]['programme']), true), 'A fresh binding must persist validated poster artwork alongside untyped source artwork.');
    same(false, array_any($untypedHost->guardedApplies, static fn (array $apply): bool => array_any($apply['patches'], static fn (array $patch): bool => isset($patch['changes']['images_append']))), 'Fresh bindings must never send the unsupported images_append field to a PR1605 host.');
    same(true, array_any($untypedHost->guardedApplies, static fn (array $apply): bool => array_any($apply['patches'], static fn (array $patch): bool => in_array($legacyImage, $patch['changes']['images'] ?? [], true))), 'Fresh bindings must preserve the original untyped image value-for-value inside the supported images replacement, after the qualified primary poster.');

    $backdropOnlyContext = new PluginExecutionContext();
    $backdropOnlyContext->settings['enrich_posters'] = false;
    [$backdropOnlyResult] = execute([target(1), seed(2)], context: $backdropOnlyContext);
    same(0, $backdropOnlyResult->data['posters_added'] ?? null, 'An applied fresh-binding patch containing only backdrop artwork must not count as a poster.');

    // Normal metadata writes consume evidence in Core. Binding artwork must therefore
    // finish in evidence-neutral guarded batches before those writes begin.
    $normalContext = new PluginExecutionContext();
    $normalContext->settings['enrich_descriptions'] = true;
    [$normalResult, $normalHost] = execute([seed(1), target(2)], context: $normalContext);
    same(true, $normalResult->success, 'Normal metadata enrichment alongside a binding must succeed.');
    same(true, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($normalHost->records[2]['programme']), true), 'A later target must retain safe reuse after an earlier normal metadata write consumes evidence.');
    same(true, count($normalHost->applies) >= 1, 'Evidence-changing metadata must use the ordinary conditional apply path after binding artwork is complete.');
    $previousProgress = 0;
    foreach ($normalContext->checkpoints as $checkpoint) {
        same(true, $checkpoint['progress'] >= $previousProgress, 'Binding artwork phases must not make the visible run progress regress before ordinary enrichment.');
        same(true, $checkpoint['log'], 'Every visible binding artwork phase must create a Live Activity log entry.');
        same($checkpoint['message'], $checkpoint['state']['summary'] ?? null, 'Visible binding artwork phases must refresh the Current Signal summary.');
        $previousProgress = $checkpoint['progress'];
    }
    foreach (['Checking programme details and artwork.', 'Applying validated series artwork.', 'Saving validated series artwork.'] as $message) {
        same(true, in_array($message, array_column($normalContext->checkpoints, 'message'), true), "Binding artwork runs must expose the {$message} phase.");
        same(true, in_array(['level' => 'info', 'message' => $message], $normalContext->logs, true), "Binding artwork runs must log the {$message} phase.");
    }
    foreach ($normalHost->guardedApplies as $guardedApply) {
        foreach ($guardedApply['patches'] as $patch) {
            same([], array_values(array_diff(array_keys($patch['changes']), ['icon', 'images'])), 'Guarded successor-token batches must contain artwork changes only.');
        }
    }

    // Unknown, square, or internally conflicting response geometry cannot become reusable portrait evidence.
    foreach ([
        'unknown' => ['file_path' => '/unknown.jpg', 'iso_639_1' => 'de'],
        'square' => ['file_path' => '/square.jpg', 'width' => 1000, 'height' => 1000, 'iso_639_1' => 'de'],
        'conflicting' => ['file_path' => '/conflicting.jpg', 'width' => 1000, 'height' => 1000, 'aspect_ratio' => 0.6, 'iso_639_1' => 'de'],
    ] as $label => $image) {
        Http::$posterOverrides = [101 => $image];
        [$geometryResult, $geometryHost] = execute([target(1), seed(2)]);
        same(true, $geometryResult->success, "{$label} geometry must abstain without failing ordinary enrichment.");
        $selectedUrl = 'https://image.tmdb.org/t/p/w500/'.ltrim($image['file_path'], '/');
        same(false, in_array($selectedUrl, imageUrls($geometryHost->records[1]['programme']), true), "{$label} geometry must not propagate to the target.");
    }
    Http::$posterOverrides = [];

    // A late fresh conflict poisons the key before any target propagation.
    [$conflictResult, $conflictHost] = execute([
        target(1, 'gracenote:SH999999990000'),
        seed(2, 'Conflict One', 'Conflict A', 'gracenote:SH999999990000'),
        seed(3, 'Conflict Two', 'Conflict B', 'gracenote:SH999999990000'),
    ]);
    same(true, $conflictResult->success, 'A conflict must abstain rather than fail the whole run.');
    same(false, in_array('https://image.tmdb.org/t/p/w500/selected-201.jpg', imageUrls($conflictHost->records[1]['programme']), true), 'A late conflicting identity must prevent earlier cross-row propagation.');
    same([], $conflictHost->guardedApplies, 'A poisoned binding must not use the evidence-bearing apply path.');

    // A direct title winner, wrong media type, and malformed provider identities cannot seed.
    foreach ([
        row(2, ['title' => 'Direct Show', 'subtitle' => 'Direct Episode', 'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.1.'], seriesId()]]),
        row(2, ['title' => 'Movie Only', 'episode_nums' => [seriesId()]]),
        seed(2, provider: 'other:SH123456780000'),
        row(2, [
            'title' => 'Atlas', 'subtitle' => 'Seed Episode',
            'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.1.'], seriesId(), seriesId()],
        ]),
    ] as $nonSeed) {
        [$nonSeedResult, $nonSeedHost] = execute([target(1), $nonSeed]);
        same(true, $nonSeedResult->success, 'A non-seed control must retain ordinary per-row enrichment.');
        same(false, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($nonSeedHost->records[1]['programme']), true), 'Direct, non-TV, or untrusted results must not seed a provider binding.');
    }

    // Scope and invocation state are isolated.
    [$scopeResult, $scopeHost] = execute([target(1, channel: 'off-scope'), seed(2)]);
    same(true, $scopeResult->success, 'Off-scope rows must not break a selected run.');
    same(false, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($scopeHost->records[1]['programme']), true), 'Off-playlist targets must remain unchanged.');
    [$isolatedResult, $isolatedHost] = execute([target(1)]);
    same(true, $isolatedResult->success, 'A later invocation without a seed must complete safely.');
    same(false, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($isolatedHost->records[1]['programme']), true), 'Bindings must not leak across invocations.');

    $legacyHost = new LegacyEpgCacheEnrichmentService([target(1), seed(2)]);
    $GLOBALS['bindingHostServices'] = [
        EpgCacheService::class => new EpgCacheService(), EpgCacheEnrichmentService::class => $legacyHost,
        \AppLocalPlugins\EpgEnricher\Services\IdentityTmdbService::class => new TmdbService(), GeneralSettings::class => new GeneralSettings(),
    ];
    Storage::$files = [];
    $legacyMethod = new ReflectionMethod(Plugin::class, 'doEnrich');
    $legacyMethod->setAccessible(true);
    $legacyResult = $legacyMethod->invoke(new Plugin(), 1, [1], new PluginExecutionContext());
    same(true, $legacyResult->success, 'A host without the additive guard must retain safe ordinary per-row enrichment.');
    same(false, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($legacyHost->records[1]['programme']), true), 'An old host must fail closed for cross-row reuse.');

    // A persisted cache entry is not provenance, but a later invocation must be able to
    // perform a fresh candidate/episode/image validation and establish new provenance.
    execute([seed(1)]);
    [$cachedResult, $cachedHost, $cachedTmdb] = execute([target(1), seed(2)], preserveCache: true);
    same(true, $cachedResult->success, 'Cached per-row enrichment must remain usable.');
    same(true, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($cachedHost->records[1]['programme']), true), 'A warm-cache invocation must establish a binding only after fresh revalidation.');
    same(true, in_array(['tv-candidates', 'Atlas'], $cachedTmdb->calls, true), 'Warm-cache binding provenance must include a fresh candidate lookup.');
    same(true, in_array(['season', 101, 1], $cachedTmdb->calls, true), 'Warm-cache binding provenance must include fresh episode validation.');
    same(true, count(Http::$calls) >= 1, 'Warm-cache binding provenance must include a fresh selected-identity image response.');

    // Guard failures fail closed without a legacy retry or token laundering.
    [$busyResult, $busyHost] = execute([target(1), seed(2)], function (EpgCacheEnrichmentService $host): void { $host->forcedGuardedSnapshotStatus = 'busy'; });
    same(false, $busyResult->success, 'A busy guarded snapshot must fail closed.');
    same([], $busyHost->applies, 'A busy guard must not fall back to ordinary apply.');

    [$unsupportedResult, $unsupportedHost] = execute([target(1), seed(2)], function (EpgCacheEnrichmentService $host): void { $host->forcedGuardedSnapshotStatus = 'unsupported'; });
    same(true, $unsupportedResult->success, 'Initial unsupported capability must retain ordinary per-row enrichment.');
    same([], $unsupportedHost->guardedApplies, 'An unsupported host must fail closed for cross-row reuse.');
    same(false, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($unsupportedHost->records[1]['programme']), true), 'Unsupported capability must not propagate a provider binding.');

    [$midUnsupportedResult, $midUnsupportedHost] = execute([target(1), seed(2)], function (EpgCacheEnrichmentService $host): void { $host->forceUnsupportedGuardedSnapshotAt = 2; });
    same(false, $midUnsupportedResult->success, 'Unsupported capability after the census starts must fail closed.');
    same([], $midUnsupportedHost->guardedApplies, 'Mid-census unsupported capability must not apply or fall back.');
    [$missingTokenResult, $missingTokenHost] = execute([target(1), seed(2)], function (EpgCacheEnrichmentService $host): void { $host->omitEvidence = true; });
    same(false, $missingTokenResult->success, 'A guarded snapshot without a token must fail closed.');
    same([], $missingTokenHost->applies, 'A missing token must not reach apply.');

    [$driftResult, $driftHost] = execute([target(1), seed(2)], function (EpgCacheEnrichmentService $host): void { $host->mutateBeforeGuardedSnapshot = 3; });
    same(false, $driftResult->success, 'Drift between the evidence pass and apply traversal must fail closed.');
    same([], $driftHost->guardedApplies, 'Snapshot drift must prevent guarded apply.');

    [$lateStaleResult, $lateStaleHost] = execute([target(1), target(2), seed(3)], function (EpgCacheEnrichmentService $host): void { $host->mutateBeforeGuardedApply = 2; });
    same(false, $lateStaleResult->success, 'A later guarded apply becoming stale must fail without retrying against refreshed evidence.');
    same(2, count($lateStaleHost->guardedApplies), 'The stale guarded page must be attempted once only.');
    same([], $lateStaleHost->applies, 'A guarded stale result must never fall back to unguarded apply.');
    same('source-1:g2', $lateStaleHost->guardedSnapshots[4]['evidence'] ?? null, 'An artwork-only accepted batch must roll its evidence-neutral successor token into the next page.');

    [$consumedResult, $consumedHost] = execute([target(1), seed(2)], function (EpgCacheEnrichmentService $host): void { $host->omitApplyEvidence = true; });
    same(true, $consumedResult->success, 'An accepted evidence-changing batch must continue safe ordinary per-row enrichment.');
    same(1, count($consumedHost->guardedApplies), 'A consumed evidence token must never be reused on a later page.');
    same(1, count($consumedHost->applies), 'After token consumption, the later page must use ordinary conditional apply without re-queuing its successful provider match.');

    // Exercise cache replay through the complete doEnrich flow. Row 1 misses before
    // row 3 establishes the same source-bound cache identity; unrelated row 2 stays a miss.
    $cacheReplayIdentity = static fn (int $id): array => row($id, [
        'channel' => 'target', 'title' => 'Atlas', 'subtitle' => 'Seed Episode',
        'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.1.'], seriesId()],
        'images' => [],
    ]);
    $cacheReplayRows = [
        $cacheReplayIdentity(1),
        row(2, [
            'channel' => 'target', 'title' => 'Unknown Programme', 'subtitle' => 'Unknown Episode',
            'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.1.'], seriesId('gracenote:SH000000020000')],
            'images' => [],
        ]),
        $cacheReplayIdentity(3),
    ];
    $runCacheReplay = static function (array $statuses) use ($cacheReplayRows): array {
        return execute($cacheReplayRows, function (EpgCacheEnrichmentService $host) use ($statuses): void {
            $host->forceUnsupportedGuardedSnapshotAt = 1;
            $host->applyStatuses = $statuses;
            $GLOBALS['bindingHostServices'][\AppLocalPlugins\EpgEnricher\Services\IdentityTmdbService::class]->atlasSearchMissesRemaining = 1;
        });
    };

    [$replayApplied, $replayAppliedHost, $replayAppliedTmdb] = $runCacheReplay(['applied', 'applied']);
    same(true, $replayApplied->success, 'A cache hit discovered after the forward page must be repaired by one bounded replay.');
    same([[3], [1]], array_map(static fn (array $apply): array => array_column($apply['patches'], 'id'), $replayAppliedHost->applies), 'Only the later identity match and the exact earlier cache-miss ID may be applied.');
    same(2, $replayApplied->data['programmes_updated'] ?? null, 'Only the seed write and the successfully applied replay repair may increment the update counter.');
    same([0, 1, 2, 0, 1, 2], array_column($replayAppliedHost->snapshots, 'afterId'), 'Forward and replay traversals must each paginate once to completion.');
    same(true, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($replayAppliedHost->records[1]['programme']), true), 'The replay cache hit must repair the earlier source-bound row.');
    same([], imageUrls($replayAppliedHost->records[2]['programme']), 'An unrelated replay cache miss must remain unchanged.');
    same(2, count(array_filter($replayAppliedTmdb->calls, static fn (array $call): bool => $call === ['tv-candidates', 'Atlas'])), 'Replay must not add a third provider candidate request for the repaired identity.');
    same(1, count(array_filter($replayAppliedTmdb->calls, static fn (array $call): bool => $call === ['tv-candidates', 'Unknown Programme'])), 'Replay must not repeat a provider request for a cache miss.');

    foreach ([
        'noop' => [true, 1],
        'stale' => [false, 1],
        'failed' => [false, 1],
    ] as $replayStatus => [$expectedSuccess, $expectedUpdated]) {
        [$replayResult, $replayHost, $replayTmdb] = $runCacheReplay(['applied', $replayStatus]);
        same($expectedSuccess, $replayResult->success, "A {$replayStatus} replay result must retain the documented fail-closed outcome.");
        same($expectedUpdated, $replayResult->data['programmes_updated'] ?? null, "A {$replayStatus} replay result must count only applied patches.");
        same(2, count($replayHost->applies), "A {$replayStatus} replay result must be attempted once without an unguarded retry loop.");
        $expectedSnapshots = $replayStatus === 'noop' ? [0, 1, 2, 0, 1, 2] : [0, 1, 2, 0];
        same($expectedSnapshots, array_column($replayHost->snapshots, 'afterId'), "A {$replayStatus} replay result must terminate without restarting a replay traversal.");
        same([], $replayHost->guardedApplies, "A {$replayStatus} ordinary replay must not reuse a guarded evidence token.");
        same(false, in_array('https://image.tmdb.org/t/p/w500/selected-101.jpg', imageUrls($replayHost->records[1]['programme']), true), "A {$replayStatus} replay must not claim an unapplied repair.");
        same(2, count(array_filter($replayTmdb->calls, static fn (array $call): bool => $call === ['tv-candidates', 'Atlas'])), "A {$replayStatus} replay must issue no additional provider request.");
    }

    $cancelContext = new PluginExecutionContext();
    $cancelContext->cancelAfterChecks = 3;
    [$cancelResult, $cancelHost, $cancelTmdb, $cancelledContext] = execute([target(1), seed(2)], context: $cancelContext);
    same('cancelled', $cancelResult->status, 'Cancellation during the evidence pass must remain visible.');
    same([], $cancelHost->applies, 'Cancellation must not mutate host-owned data.');
    same(true, count($cancelledContext->messages) >= 1, 'The evidence pass must heartbeat before cancellation ends a longer traversal.');

    echo "Provider series binding host tests passed.\n";
}
