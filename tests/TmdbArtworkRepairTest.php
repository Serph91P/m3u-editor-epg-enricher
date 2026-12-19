<?php

namespace {
    function storage_path(string $path = ''): string
    {
        return '/dev/null';
    }

    function app(string $class): object
    {
        return $GLOBALS['tmdbTestSettings'];
    }
}

namespace App\Plugins\Contracts {
    interface ApiEndpointPluginInterface {}
    interface EpgProcessorPluginInterface {}
    interface HookablePluginInterface {}

    interface PluginSelectOptionsProviderInterface
    {
        public function selectOptions(string $provider, \App\Plugins\Support\PluginSelectOptionsContext $context): array;
    }
}

namespace App\Plugins\Support {
    class PluginSelectOptionsContext {}

    class PluginActionResult
    {
        public function __construct(
            public readonly string $status,
            public readonly bool $success,
            public readonly string $summary,
            public readonly array $data = [],
        ) {}

        public static function success(string $summary, array $data = []): self
        {
            return new self('completed', true, $summary, $data);
        }

        public static function failure(string $summary, array $data = []): self
        {
            return new self('failed', false, $summary, $data);
        }

        public static function cancelled(string $summary, array $data = []): self
        {
            return new self('cancelled', false, $summary, $data);
        }
    }
    class PluginExecutionContext {}
}

namespace App\Settings {
    class GeneralSettings
    {
        public string $tmdb_api_key = '';
        public string $tmdb_language = 'de-DE';
    }
}

namespace Illuminate\Support\Facades {
    // In-memory persistence boundary for image-cache regression tests; no disk IO.
    class Storage
    {
        public static array $writes = [];

        public static function disk(string $name): self
        {
            return new self();
        }

        public function makeDirectory(string $path): void {}

        public function put(string $path, string $contents): bool
        {
            self::$writes[$path] = $contents;

            return true;
        }
    }

    class FakeHttpResponse
    {
        public function __construct(private bool $successful, private array $data = []) {}

        public function successful(): bool
        {
            return $this->successful;
        }

        public function json(): array
        {
            return $this->data;
        }
    }

    class Http
    {
        public static array $calls = [];
        public static array $responses = [];

        public static function timeout(int $seconds): self
        {
            return new self();
        }

        public function get(string $url, array $query): FakeHttpResponse
        {
            self::$calls[] = ['url' => $url, 'query' => $query];

            return array_shift(self::$responses);
        }
    }

    class Log
    {
        public static function warning(string $message, array $context = []): void {}
    }
}

namespace App\Services {
    class TmdbService
    {
        protected string $language = 'de-DE';
        public int $tvSearches = 0;
        public int $movieSearches = 0;
        public int $tvDetailsRequests = 0;
        public int $movieDetailsRequests = 0;
        public int $tvAlternativeRequests = 0;
        public int $movieAlternativeRequests = 0;
        public int $seasonRequests = 0;

        public function __construct(protected string $scenario) {}

        public function searchTvSeries(string $name, ?int $year = null): ?array
        {
            $this->tvSearches++;

            return match ($this->scenario) {
                'long-walk' => [
                    'tmdb_id' => 100,
                    'name' => 'The Long Walk',
                    'original_name' => 'The Long Walk',
                    'first_air_date' => '2024-01-01',
                ],
                'illuminati' => [
                    'tmdb_id' => 101,
                    'name' => 'Secret Society',
                    'original_name' => 'Secret Society',
                    'first_air_date' => '2015-01-01',
                ],
                'bares' => [
                    'tmdb_id' => 102,
                    'name' => 'Bares für Rares',
                    'original_name' => 'Bares für Rares',
                    'first_air_date' => '2013-08-03',
                ],
                'ghosts' => [
                    'tmdb_id' => 104,
                    'name' => 'Ghosts',
                    'original_name' => 'Ghosts',
                    'first_air_date' => '2019-04-15',
                ],
                'same-name-ghosts' => [
                    'tmdb_id' => $year === 2021 ? 108 : 107,
                    'name' => 'Ghosts',
                    'original_name' => 'Ghosts',
                    'first_air_date' => ($year === 2021 ? '2021' : '2019').'-01-01',
                ],
                'german-series' => [
                    'tmdb_id' => 105,
                    'name' => 'Die Landarztpraxis',
                    'original_name' => 'Die Landarztpraxis',
                    'first_air_date' => '2023-10-16',
                ],
                'ulrich-wetzel' => [
                    'tmdb_id' => 106,
                    'name' => $name,
                    'original_name' => $name,
                    'first_air_date' => '2022-10-10',
                ],
                'ambiguous' => [
                    'tmdb_id' => 103,
                    'name' => 'Crossroads',
                    'original_name' => 'Crossroads',
                    'first_air_date' => '2020-01-01',
                ],
                'identity-tv-a' => [
                    'tmdb_id' => 109,
                    'name' => $name,
                    'original_name' => $name,
                    'first_air_date' => '',
                ],
                'identity-tv-b' => [
                    'tmdb_id' => 110,
                    'name' => $name,
                    'original_name' => $name,
                    'first_air_date' => '',
                ],
                'rote-rosen' => [
                    'tmdb_id' => 27181,
                    'name' => 'Rote Rosen',
                    'original_name' => 'Rote Rosen',
                    'first_air_date' => '2006-11-06',
                ],
                default => null,
            };
        }

        public function getTvSeriesDetails(int $tmdbId): mixed
        {
            $this->tvDetailsRequests++;

            return match ($this->scenario) {
                'long-walk' => [
                    'overview' => 'An unrelated reality competition.',
                    'poster_url' => 'https://fixture.invalid/tv-poster.jpg',
                    'backdrop_url' => 'https://fixture.invalid/tv-backdrop.jpg',
                ],
                'illuminati' => ['overview' => 'A modern secret society drama.'],
                'bares' => [
                    'overview' => 'Horst Lichter präsentiert seltene Fundstücke, die anschließend von Händlern ersteigert werden können.',
                    'poster_url' => 'https://fixture.invalid/bares-poster.jpg',
                    'backdrop_url' => 'https://fixture.invalid/bares-backdrop.jpg',
                    'genres' => 'Reality',
                ],
                'ambiguous' => [
                    'overview' => 'Several lives meet at a crossroads.',
                    'poster_url' => 'https://fixture.invalid/crossroads-tv-poster.jpg',
                    'backdrop_url' => 'https://fixture.invalid/crossroads-tv-backdrop.jpg',
                ],
                'ghosts' => [
                    'overview' => 'A young couple inherit a country estate occupied by ghosts.',
                    'poster_url' => 'https://fixture.invalid/ghosts-poster.jpg',
                    'backdrop_url' => 'https://fixture.invalid/ghosts-backdrop.jpg',
                    'genres' => 'Comedy',
                ],
                'same-name-ghosts' => [
                    'overview' => 'A comedy about ghosts.',
                    'poster_url' => 'https://fixture.invalid/ghosts-'.$tmdbId.'-poster.jpg',
                    'backdrop_url' => 'https://fixture.invalid/ghosts-'.$tmdbId.'-backdrop.jpg',
                    'genres' => 'Comedy',
                ],
                'german-series' => [
                    'overview' => 'Eine Ärztin beginnt ein neues Leben in Wiesenkirchen.',
                    'poster_url' => 'https://fixture.invalid/landarztpraxis-poster.jpg',
                    'backdrop_url' => 'https://fixture.invalid/landarztpraxis-backdrop.jpg',
                ],
                'ulrich-wetzel' => [
                    'overview' => 'A reality court programme.',
                    'backdrop_url' => 'https://fixture.invalid/court-tv-backdrop.jpg',
                ],
                'identity-tv-a' => [
                    'backdrop_url' => 'https://fixture.invalid/identity-tv-a.jpg',
                ],
                'identity-tv-b' => [
                    'backdrop_url' => 'https://fixture.invalid/identity-tv-b.jpg',
                ],
                'rote-rosen' => [
                    'overview' => 'Eine Telenovela aus Lueneburg.',
                    'poster_url' => 'https://image.tmdb.org/t/p/w500/rote-rosen-poster.jpg',
                    'backdrop_url' => 'https://image.tmdb.org/t/p/original/qZ1odCAlNZhUIeLXZXU06JxRqjo.jpg',
                    'genres' => 'Soap, Drama',
                ],
                default => null,
            };
        }

        public function searchMovie(string $title, ?int $year = null, bool $tryFallback = true, bool $skipYearExtraction = false): ?array
        {
            $this->movieSearches++;

            return match ($this->scenario) {
                'long-walk' => [
                    'tmdb_id' => 200,
                    'title' => 'The Long Walk',
                    'original_title' => 'The Long Walk',
                    'release_date' => '2025-09-11',
                ],
                'illuminati' => [
                    'tmdb_id' => 201,
                    'title' => 'Angels & Demons',
                    'original_title' => 'Angels & Demons',
                    'release_date' => '2009-05-13',
                ],
                'bares' => [
                    'tmdb_id' => 202,
                    'title' => 'Bares für Rares',
                    'original_title' => 'Bares für Rares',
                    'release_date' => '2013-01-01',
                ],
                'ambiguous' => [
                    'tmdb_id' => 203,
                    'title' => 'Crossroads',
                    'original_title' => 'Crossroads',
                    'release_date' => '2020-01-01',
                ],
                'boston' => [
                    'tmdb_id' => 204,
                    'title' => 'Boston',
                    'original_title' => 'Boston',
                    'release_date' => '2017-11-17',
                ],
                'ulrich-wetzel' => [
                    'tmdb_id' => 205,
                    'title' => $title,
                    'original_title' => $title,
                    'release_date' => '2022-10-10',
                ],
                'identity-movie-a' => [
                    'tmdb_id' => 206,
                    'title' => $title,
                    'original_title' => $title,
                    'release_date' => '',
                ],
                'identity-movie-b' => [
                    'tmdb_id' => 207,
                    'title' => $title,
                    'original_title' => $title,
                    'release_date' => '',
                ],
                'localized-poster' => [
                    'tmdb_id' => 208,
                    'title' => 'Localized Poster',
                    'original_title' => 'Localized Poster',
                    'release_date' => '2026-01-01',
                ],
                'poster-only' => [
                    'tmdb_id' => 209,
                    'title' => 'Poster Only',
                    'original_title' => 'Poster Only',
                    'release_date' => '2026-01-01',
                ],
                'backdrop-quality' => [
                    'tmdb_id' => 210,
                    'title' => 'Backdrop Quality',
                    'original_title' => 'Backdrop Quality',
                    'release_date' => '2026-01-01',
                ],
                default => null,
            };
        }

        public function getMovieDetails(int $tmdbId): mixed
        {
            $this->movieDetailsRequests++;

            return match ($this->scenario) {
                'long-walk' => [
                    'overview' => 'In a deadly annual contest, young men must keep walking.',
                    'poster_url' => 'https://fixture.invalid/movie-poster.jpg',
                    'backdrop_url' => 'https://fixture.invalid/movie-backdrop.jpg',
                    'cast' => ['Cooper Hoffman', 'David Jonsson'],
                    'director' => ['Francis Lawrence'],
                ],
                'illuminati' => [
                    'overview' => 'Robert Langdon investigates a threat against the Vatican.',
                    'poster_url' => 'https://fixture.invalid/illuminati-poster.jpg',
                    'backdrop_url' => 'https://fixture.invalid/illuminati-backdrop.jpg',
                    'cast' => ['Tom Hanks', 'Ewan McGregor', 'Ayelet Zurer'],
                    'director' => ['Ron Howard'],
                ],
                'bares' => [
                    'overview' => 'Ein deutscher Film über außergewöhnliche Antiquitäten und ihre Geschichte.',
                    'poster_url' => 'https://fixture.invalid/bares-movie-poster.jpg',
                    'backdrop_url' => 'https://fixture.invalid/bares-movie-backdrop.jpg',
                ],
                'ambiguous' => [
                    'overview' => 'Several lives meet at a crossroads.',
                    'poster_url' => 'https://fixture.invalid/crossroads-movie-poster.jpg',
                    'backdrop_url' => 'https://fixture.invalid/crossroads-movie-backdrop.jpg',
                ],
                'boston' => [
                    'overview' => 'The story of the Boston Marathon bombing and its aftermath.',
                    'poster_url' => 'https://fixture.invalid/boston-poster.jpg',
                    'backdrop_url' => 'https://fixture.invalid/boston-backdrop.jpg',
                ],
                'ulrich-wetzel' => [
                    'overview' => 'A reality court programme.',
                    'backdrop_url' => 'https://fixture.invalid/court-movie-backdrop.jpg',
                ],
                'identity-movie-a' => [
                    'backdrop_url' => 'https://fixture.invalid/identity-movie-a.jpg',
                ],
                'identity-movie-b' => [
                    'backdrop_url' => 'https://fixture.invalid/identity-movie-b.jpg',
                ],
                'localized-poster' => [
                    'overview' => 'A localized poster fixture.',
                    'poster_url' => 'https://image.tmdb.org/t/p/w500/default-poster.jpg',
                    'backdrop_url' => 'https://fixture.invalid/localized-backdrop.jpg',
                ],
                'poster-only' => [
                    'overview' => 'A programme without landscape artwork.',
                    'poster_url' => 'https://fixture.invalid/poster-only.jpg',
                ],
                'backdrop-quality' => [
                    'overview' => 'A programme used to verify backdrop quality selection.',
                    'backdrop_url' => 'https://image.tmdb.org/t/p/original/details-backdrop.jpg',
                ],
                default => null,
            };
        }

        public function getTvAlternativeTitles(int $tmdbId): array
        {
            $this->tvAlternativeRequests++;

            return [];
        }

        public function getMovieAlternativeTitles(int $tmdbId): array
        {
            $this->movieAlternativeRequests++;

            return match ($this->scenario) {
                'long-walk' => [['title' => 'The Long Walk - Der Todesmarsch', 'iso_3166_1' => 'DE']],
                'illuminati' => [['title' => 'Illuminati', 'iso_3166_1' => 'DE']],
                default => [],
            };
        }

        public function getSeasonDetails(int $tmdbId, int $season): ?array
        {
            $this->seasonRequests++;

            return match ($this->scenario) {
                'ghosts' => [
                    'episodes' => [
                        [
                            'episode_number' => 6,
                            'overview' => '',
                            'still_path' => '/ghosts-s01e06.jpg',
                        ],
                        [
                            'episode_number' => 7,
                            'overview' => '',
                            'still_path' => '/ghosts-s01e07.jpg',
                        ],
                    ],
                ],
                default => null,
            };
        }
    }

    class CandidateTmdbService extends TmdbService
    {
        public int $tvCandidateSearches = 0;
        public int $movieCandidateSearches = 0;
        public array $tvLimits = [];
        public array $movieLimits = [];
        public array $tvQueries = [];
        public array $movieQueries = [];
        public array $tvYears = [];
        public array $movieYears = [];
        public array $tvDetailIds = [];
        public array $movieDetailIds = [];

        public function __construct(
            private array $tvCandidates = [],
            private array $movieCandidates = [],
            private array $tvDetails = [],
            private array $movieDetails = [],
            private bool $throwOnTvCandidates = false,
            private bool $throwOnMovieCandidates = false,
            private array $tvCandidatesByQuery = [],
            private array $movieCandidatesByQuery = [],
            private array $seasonDetails = [],
            private array $seasonResults = [],
            private bool $throwOnSeasonDetails = false,
            private bool $throwOnMovieDetails = false,
            private array $tvCandidatesByYear = [],
            private array $movieCandidatesByYear = [],
            private array $tvAlternativeTitles = [],
            private array $movieAlternativeTitles = [],
            private bool $throwOnTvAlternativeTitles = false,
            private bool $throwOnMovieAlternativeTitles = false,
        ) {
            parent::__construct('candidate-api');
        }

        public function searchTvSeriesCandidates(string $name, ?int $year = null, int $limit = 5): array
        {
            $this->tvCandidateSearches++;
            $this->tvLimits[] = $limit;
            $this->tvQueries[] = $name;
            $this->tvYears[] = $year;
            if ($this->throwOnTvCandidates) {
                throw new \RuntimeException('synthetic TV candidate failure');
            }

            $yearKey = $name.'|'.($year ?? 'none');
            if (array_key_exists($yearKey, $this->tvCandidatesByYear)) {
                return $this->tvCandidatesByYear[$yearKey];
            }

            return array_key_exists($name, $this->tvCandidatesByQuery)
                ? $this->tvCandidatesByQuery[$name]
                : $this->tvCandidates;
        }

        public function searchMovieCandidates(string $title, ?int $year = null, int $limit = 5): array
        {
            $this->movieCandidateSearches++;
            $this->movieLimits[] = $limit;
            $this->movieQueries[] = $title;
            $this->movieYears[] = $year;
            if ($this->throwOnMovieCandidates) {
                throw new \RuntimeException('synthetic movie candidate failure');
            }

            $yearKey = $title.'|'.($year ?? 'none');
            if (array_key_exists($yearKey, $this->movieCandidatesByYear)) {
                return $this->movieCandidatesByYear[$yearKey];
            }

            return array_key_exists($title, $this->movieCandidatesByQuery)
                ? $this->movieCandidatesByQuery[$title]
                : $this->movieCandidates;
        }

        public function getTvSeriesDetails(int $tmdbId): ?array
        {
            $this->tvDetailsRequests++;
            $this->tvDetailIds[] = $tmdbId;

            return $this->tvDetails[$tmdbId] ?? null;
        }

        public function getMovieDetails(int $tmdbId): ?array
        {
            $this->movieDetailsRequests++;
            $this->movieDetailIds[] = $tmdbId;
            if ($this->throwOnMovieDetails) {
                throw new \RuntimeException('synthetic movie details failure');
            }

            return $this->movieDetails[$tmdbId] ?? null;
        }

        public function getSeasonDetails(int $tmdbId, int $season): ?array
        {
            $this->seasonRequests++;
            if ($this->throwOnSeasonDetails) {
                throw new \RuntimeException('synthetic season request failure');
            }

            return $this->seasonDetails["{$tmdbId}:{$season}"] ?? null;
        }

        public function getSeasonDetailsResult(int $tmdbId, int $season): array
        {
            $this->seasonRequests++;
            if ($this->throwOnSeasonDetails) {
                return ['status' => 'error'];
            }

            $key = "{$tmdbId}:{$season}";
            if (array_key_exists($key, $this->seasonResults)) {
                return $this->seasonResults[$key];
            }
            if (array_key_exists($key, $this->seasonDetails)) {
                return [
                    'status' => 'found',
                    'payload' => ['season_number' => $season] + $this->seasonDetails[$key],
                ];
            }

            return ['status' => 'error'];
        }

        public function getTvAlternativeTitles(int $tmdbId): array
        {
            $this->tvAlternativeRequests++;

            if ($this->throwOnTvAlternativeTitles) {
                throw new \RuntimeException('synthetic TV alternative-title failure');
            }

            return $this->tvAlternativeTitles[$tmdbId] ?? [];
        }

        public function getMovieAlternativeTitles(int $tmdbId): array
        {
            $this->movieAlternativeRequests++;

            if ($this->throwOnMovieAlternativeTitles) {
                throw new \RuntimeException('synthetic movie alternative-title failure');
            }

            return $this->movieAlternativeTitles[$tmdbId] ?? [];
        }
    }

    /**
     * Parity double for the current host boundary: a genuine empty result, HTTP
     * non-success (including 429), a transport exception and a malformed JSON
     * result are all collapsed by TmdbService to the same empty array before the
     * plugin sees them. The labels are retained only so the test can prove that
     * the observable plugin trace is identical for all four host outcomes.
     */
    class CollapsingHostTmdbService extends TmdbService
    {
        public array $calls = [];

        public function __construct(
            private string $collapsedOutcome = 'empty',
            private ?array $movieFallbackCandidate = null,
            private ?array $movieDetails = null,
        ) {
            parent::__construct('host-parity');
        }

        public function searchTvSeriesCandidates(string $name, ?int $year = null, int $limit = 5): array
        {
            $this->calls[] = ['tv', $year, $limit, $this->collapsedOutcome];

            return [];
        }

        public function searchMovieCandidates(string $title, ?int $year = null, int $limit = 5): array
        {
            $this->calls[] = ['movie', $year, $limit, $this->collapsedOutcome];
            if ($year === null && $this->movieFallbackCandidate !== null) {
                return [$this->movieFallbackCandidate];
            }

            return [];
        }

        public function getMovieDetails(int $tmdbId): ?array
        {
            return $this->movieDetails;
        }
    }

}

namespace Tests {
    require_once __DIR__.'/../Plugin.php';

    use App\Services\TmdbService;
    use App\Services\CandidateTmdbService;
    use App\Services\CollapsingHostTmdbService;
    use App\Settings\GeneralSettings;
    use AppLocalPlugins\EpgEnricher\Plugin;
    use Illuminate\Support\Facades\FakeHttpResponse;
    use Illuminate\Support\Facades\Http;
    use ReflectionClass;
    use ReflectionMethod;

    function assertSameValue(mixed $expected, mixed $actual, string $message): void
    {
        if ($expected !== $actual) {
            fwrite(STDERR, $message."\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
            exit(1);
        }
    }

    function assertTrueValue(bool $condition, string $message): void
    {
        if (! $condition) {
            fwrite(STDERR, $message."\n");
            exit(1);
        }
    }

    function enrich(
        Plugin $plugin,
        ReflectionMethod $method,
        array &$programme,
        TmdbService $tmdb,
        array &$cache,
        array $lookupContext = [],
        ?array &$seasonCache = null,
        ?array &$imagesCache = null,
        bool $enrichEpisodeDetails = false,
        bool $overwrite = false,
        bool $mapGenresToEpgCategories = false,
        bool $mapGenresToKodiGuideGenres = false,
        bool $keywordDetection = false,
        bool $enrichPosters = true,
        bool $enrichBackdrops = true,
        bool $allowProviderLookup = true,
        bool $overwriteArtwork = false,
    ): array
    {
        $seasonCache ??= [];
        $imagesCache ??= [];
        if (! array_key_exists('tmdb_language', $lookupContext)) {
            $lookupContext['tmdb_language'] = 'de-DE';
        }

        return $method->invokeArgs($plugin, [
            &$programme,
            $tmdb,
            &$cache,
            $overwrite,
            true,
            true,
            $enrichPosters,
            $enrichBackdrops,
            $mapGenresToEpgCategories,
            $mapGenresToKodiGuideGenres,
            $keywordDetection,
            $enrichEpisodeDetails,
            &$seasonCache,
            &$imagesCache,
            $lookupContext,
            $allowProviderLookup,
            $overwriteArtwork,
        ]);
    }

    function validatedSearch(
        Plugin $plugin,
        ReflectionMethod $method,
        TmdbService $tmdb,
        string $title,
        ?string $mediaType = null,
        ?int $year = null,
        string $description = '',
        ?string $tmdbLocale = 'de-DE',
    ): ?array {
        $provisionalCompoundIdentity = null;
        $episodeValidationPath = null;

        return $method->invokeArgs($plugin, [
            $tmdb,
            $title,
            $mediaType,
            $year,
            $description,
            &$provisionalCompoundIdentity,
            null,
            null,
            &$episodeValidationPath,
            $tmdbLocale,
        ]);
    }

    function normalizedTvDetailsFixture(
        int $tmdbId,
        string $name,
        ?string $overview = null,
        ?string $posterUrl = null,
        ?string $backdropUrl = null,
    ): array {
        return [
            'tmdb_id' => $tmdbId,
            'tvdb_id' => null,
            'imdb_id' => null,
            'name' => $name,
            'original_name' => $name,
            'overview' => $overview,
            'poster_url' => $posterUrl,
            'backdrop_url' => $backdropUrl,
            'first_air_date' => null,
            'genres' => '',
            'vote_average' => null,
            'vote_count' => null,
            'status' => null,
            'number_of_seasons' => null,
            'number_of_episodes' => null,
            'cast' => null,
            'director' => null,
            'youtube_trailer' => null,
        ];
    }

    function normalizedMovieDetailsFixture(
        int $tmdbId,
        string $title,
        ?string $overview = null,
        ?string $posterUrl = null,
        ?string $backdropUrl = null,
    ): array {
        return [
            'tmdb_id' => $tmdbId,
            'imdb_id' => null,
            'title' => $title,
            'original_title' => $title,
            'overview' => $overview,
            'poster_url' => $posterUrl,
            'backdrop_url' => $backdropUrl,
            'release_date' => null,
            'genres' => '',
            'vote_average' => null,
            'vote_count' => null,
            'runtime' => null,
            'status' => null,
            'cast' => [],
            'director' => [],
            'youtube_trailer' => null,
        ];
    }

    if (getenv('TMDB_FIXTURES_ONLY') === '1') {
        return;
    }

    $GLOBALS['tmdbTestSettings'] = new GeneralSettings();
    $plugin = new Plugin();
    $reflection = new ReflectionClass($plugin);
    $method = $reflection->getMethod('enrichProgrammeFromTmdb');
    $method->setAccessible(true);
    $searchMethod = $reflection->getMethod('searchTmdbWithValidation');
    $searchMethod->setAccessible(true);
    $sanitizeTmdbCacheMethod = $reflection->getMethod('sanitizeTmdbCache');
    $sanitizeTmdbCacheMethod->setAccessible(true);
    $detectSeriesSignalsMethod = $reflection->getMethod('detectSeriesSignals');
    $detectSeriesSignalsMethod->setAccessible(true);
    $canonicalHostChangesMethod = $reflection->getMethod('canonicalHostChanges');
    $canonicalHostChangesMethod->setAccessible(true);
    $patchAddsPosterMethod = $reflection->getMethod('patchAddsPoster');
    $patchAddsPosterMethod->setAccessible(true);

    $expectedLogicVersion = '2026.10.24-global-identity';
    $currentLogicVersion = $reflection->getConstant('ENRICHMENT_LOGIC_VERSION');
    // Promotions preserve release-owned metadata; releases replace the feature marker
    // with YYYY.MM.DD-v<manifest version>. Keep rejecting unrelated/stale markers.
    $manifest = json_decode(file_get_contents(__DIR__ . '/../plugin.json'), true, 512, JSON_THROW_ON_ERROR);
    $releaseLogicPattern = '/^\d{4}\.\d{2}\.\d{2}-v' . preg_quote($manifest['version'], '/') . '$/D';
    foreach (['', '2026.10.02-provider-series-provenance', '2026.10.09-horizontal-show-primar',
        '2026.09.02-v0.0.0', '2026.09.02-v' . $manifest['version'] . '-extra',
        '2026.09.02-v' . $manifest['version'] . "\n"] as $invalidReleaseMarker) {
        assertSameValue(0, preg_match($releaseLogicPattern, $invalidReleaseMarker), 'Release metadata must reject empty, stale, mismatched and malformed markers.');
    }
    assertTrueValue(
        $currentLogicVersion === $expectedLogicVersion || preg_match($releaseLogicPattern, $currentLogicVersion) === 1,
        'Horizontal show-primary artwork requires its feature marker or a release-owned marker matching the manifest version.'
    );
    $settingsHasher = $reflection->getMethod('computeSettingsHash');
    $settingsHasher->setAccessible(true);
    $legacySettingsHash = md5(json_encode([
        'logic_version' => '2026.10.02-provider-series-provenance',
        'enrich_from_tmdb' => true,
        'overwrite_existing' => false,
        'enrich_categories' => true,
        'enrich_descriptions' => true,
        'enrich_posters' => true,
        'enrich_backdrops' => true,
        'map_genres_to_epg_categories' => false,
        'map_genres_to_kodi_guide_genres' => false,
        'keyword_category_detection' => true,
        'enrich_episode_details' => true,
        'tmdb_language' => '',
    ]));
    assertTrueValue(
        $settingsHasher->invoke($plugin, []) !== $legacySettingsHash,
        'The logic-version bump must invalidate settings hashes produced before News/Sports artwork matching changed.'
    );

    $yearFallbackTitle = 'Synthetic Harbor';
    $yearFallbackMovie = [
        'tmdb_id' => 690,
        'title' => $yearFallbackTitle,
        'original_title' => $yearFallbackTitle,
        'release_date' => '2021-04-02',
        'overview' => 'Two investigators protect a coastal town.',
    ];
    $yearFallbackDetails = normalizedMovieDetailsFixture(
        690,
        $yearFallbackTitle,
        'Two investigators protect a coastal town.',
        'https://image.tmdb.org/t/p/w500/synthetic-harbor.jpg',
    );
    $yearFallbackTmdb = new CandidateTmdbService(
        movieDetails: [690 => $yearFallbackDetails],
        tvCandidatesByYear: [
            $yearFallbackTitle.'|2020' => [],
            $yearFallbackTitle.'|none' => [],
        ],
        movieCandidatesByYear: [
            $yearFallbackTitle.'|2020' => [],
            $yearFallbackTitle.'|none' => [$yearFallbackMovie],
        ],
    );
    $yearFallbackProgramme = [
        'title' => $yearFallbackTitle,
        'desc' => 'Two investigators protect a coastal town. Produced in 2020.',
    ];
    $yearFallbackCache = [];
    $yearFallbackResult = enrich($plugin, $method, $yearFallbackProgramme, $yearFallbackTmdb, $yearFallbackCache, enrichBackdrops: false);
    assertSameValue(true, $yearFallbackResult['provider_match'] ?? null, 'An empty year-filtered search must retry without the provider year and retain the original year for scoring.');
    assertSameValue(690, array_values($yearFallbackCache)[0]['tmdb_id'] ?? null, 'The original product path must persist the conservatively matched identity.');
    assertSameValue(null, $yearFallbackProgramme['images'] ?? null, 'A details URL without image geometry must not invent a qualified poster.');
    assertSameValue([2020, null], $yearFallbackTmdb->tvYears, 'TV fallback must be bounded to one no-year retry.');
    assertSameValue([2020, null], $yearFallbackTmdb->movieYears, 'Movie fallback must be bounded to one no-year retry.');
    $cachedYearProgramme = [
        'title' => $yearFallbackTitle,
        'desc' => 'Two investigators protect a coastal town. Produced in 2020.',
    ];
    $cachedYearResult = enrich($plugin, $method, $cachedYearProgramme, $yearFallbackTmdb, $yearFallbackCache, enrichBackdrops: false);
    assertSameValue(true, $cachedYearResult['cache_hit'] ?? null, 'A successful fallback must reuse only its evidence-specific result cache entry.');
    assertSameValue([2020, null], $yearFallbackTmdb->movieYears, 'A repeated identical fallback must not repeat provider calls.');

    $differentYearTmdb = new CandidateTmdbService(
        tvCandidatesByYear: [$yearFallbackTitle.'|2019' => [], $yearFallbackTitle.'|none' => []],
        movieCandidatesByYear: [$yearFallbackTitle.'|2019' => [], $yearFallbackTitle.'|none' => []],
    );
    $differentYearProgramme = ['title' => $yearFallbackTitle, 'desc' => 'Produced in 2019.'];
    enrich($plugin, $method, $differentYearProgramme, $differentYearTmdb, $yearFallbackCache, enrichBackdrops: false);
    assertSameValue([2019, null], $differentYearTmdb->movieYears, 'Different original years must not share fallback result-cache identities.');

    $directYearTmdb = new CandidateTmdbService(
        movieDetails: [690 => $yearFallbackDetails],
        tvCandidatesByYear: [$yearFallbackTitle.'|2020' => []],
        movieCandidatesByYear: [$yearFallbackTitle.'|2020' => [array_replace($yearFallbackMovie, ['release_date' => '2020-04-02'])]],
    );
    $directYearProgramme = ['title' => $yearFallbackTitle, 'desc' => 'Produced in 2020.'];
    $directYearCache = [];
    enrich($plugin, $method, $directYearProgramme, $directYearTmdb, $directYearCache, enrichBackdrops: false);
    assertSameValue([2020], $directYearTmdb->tvYears, 'A usable year-filtered hit must not issue a fallback TV request.');
    assertSameValue([2020], $directYearTmdb->movieYears, 'A usable year-filtered hit must not issue a fallback movie request.');

    $wrongYearMovie = array_replace($yearFallbackMovie, ['release_date' => '2022-04-02']);
    $wrongYearTmdb = new CandidateTmdbService(
        movieDetails: [690 => $yearFallbackDetails],
        tvCandidatesByYear: [$yearFallbackTitle.'|2020' => [], $yearFallbackTitle.'|none' => []],
        movieCandidatesByYear: [$yearFallbackTitle.'|2020' => [], $yearFallbackTitle.'|none' => [$wrongYearMovie]],
    );
    $wrongYearProgramme = ['title' => $yearFallbackTitle, 'desc' => 'Produced in 2020.'];
    $wrongYearCache = [];
    $wrongYearResult = enrich($plugin, $method, $wrongYearProgramme, $wrongYearTmdb, $wrongYearCache, enrichBackdrops: false);
    assertSameValue(false, $wrongYearResult['provider_match'] ?? null, 'A no-year fallback must abstain when the candidate differs by more than one year.');
    assertSameValue(null, $wrongYearProgramme['images'] ?? null, 'A wrong-year fallback must not release artwork.');

    $ambiguousTv = [
        'tmdb_id' => 691, 'name' => $yearFallbackTitle, 'original_name' => $yearFallbackTitle,
        'first_air_date' => '2021-01-01', 'overview' => 'A different programme.',
    ];
    $ambiguousTmdb = new CandidateTmdbService(
        tvDetails: [691 => normalizedTvDetailsFixture(691, $yearFallbackTitle)],
        movieDetails: [690 => $yearFallbackDetails],
        tvCandidatesByYear: [$yearFallbackTitle.'|2020' => [], $yearFallbackTitle.'|none' => [$ambiguousTv]],
        movieCandidatesByYear: [$yearFallbackTitle.'|2020' => [], $yearFallbackTitle.'|none' => [$yearFallbackMovie]],
    );
    $ambiguousProgramme = ['title' => $yearFallbackTitle, 'desc' => 'Produced in 2020.'];
    $ambiguousCache = [];
    $ambiguousFallbackResult = enrich($plugin, $method, $ambiguousProgramme, $ambiguousTmdb, $ambiguousCache, enrichBackdrops: false);
    assertSameValue(false, $ambiguousFallbackResult['provider_match'] ?? null, 'A same-title movie/series fallback tie must retain the existing abstention gate.');
    assertSameValue([2020, null], $ambiguousTmdb->tvYears, 'An ambiguous fallback must remain bounded.');
    assertSameValue([2020, null], $ambiguousTmdb->movieYears, 'An ambiguous fallback must remain bounded across media types.');

    $missingYearTmdb = new CandidateTmdbService();
    $missingYearProgramme = ['title' => $yearFallbackTitle, 'desc' => 'No production date is available.'];
    $missingYearCache = [];
    enrich($plugin, $method, $missingYearProgramme, $missingYearTmdb, $missingYearCache, enrichBackdrops: false);
    assertSameValue([null], $missingYearTmdb->tvYears, 'A programme without year evidence must keep the ordinary single search path.');
    assertSameValue([null], $missingYearTmdb->movieYears, 'Missing year evidence must not create duplicate no-year requests.');

    $failedYearTmdb = new CandidateTmdbService(throwOnTvCandidates: true);
    $failedYearProgramme = ['title' => $yearFallbackTitle, 'desc' => 'Produced in 2020.'];
    $failedYearCache = [];
    $failedYearResult = enrich($plugin, $method, $failedYearProgramme, $failedYearTmdb, $failedYearCache, enrichBackdrops: false);
    assertSameValue(false, $failedYearResult['provider_match'] ?? null, 'A provider failure must fail closed instead of being treated as an empty year result.');
    assertSameValue([2020], $failedYearTmdb->tvYears, 'Provider failure must not trigger fallback traffic.');
    assertSameValue([], $failedYearTmdb->movieYears, 'A failed first media request must abort the candidate transaction.');

    $collapsedTraces = [];
    foreach (['empty', 'http-429', 'exception', 'malformed-results'] as $hostOutcome) {
        $collapsedHost = new CollapsingHostTmdbService($hostOutcome);
        $collapsedResult = validatedSearch($plugin, $searchMethod, $collapsedHost, $yearFallbackTitle, null, 2020);
        assertSameValue(null, $collapsedResult, "A host-collapsed {$hostOutcome} search must abstain.");
        assertSameValue(4, count($collapsedHost->calls), "A host-collapsed {$hostOutcome} response has the bounded TV+movie, year+no-year ceiling.");
        assertSameValue(
            [['tv', 2020, 10], ['movie', 2020, 10], ['tv', null, 10], ['movie', null, 10]],
            array_map(static fn (array $call): array => array_slice($call, 0, 3), $collapsedHost->calls),
            "A host-collapsed {$hostOutcome} response must preserve the exact bounded request trace."
        );
        $collapsedTraces[$hostOutcome] = array_map(
            static fn (array $call): array => array_slice($call, 0, 3),
            $collapsedHost->calls,
        );
    }
    assertSameValue(1, count(array_unique(array_map('serialize', $collapsedTraces))), 'True empty, 429, exception and malformed host results are observationally indistinguishable to the plugin.');

    $mixedFallbackMovie = [
        'tmdb_id' => 812,
        'title' => $yearFallbackTitle,
        'original_title' => $yearFallbackTitle,
        'release_date' => '2021-04-02',
        'overview' => 'Two investigators protect a coastal town.',
    ];
    $mixedCollapsedHost = new CollapsingHostTmdbService(
        'tv-http-429/movie-success',
        $mixedFallbackMovie,
        normalizedMovieDetailsFixture(812, $yearFallbackTitle),
    );
    assertSameValue(
        812,
        validatedSearch($plugin, $searchMethod, $mixedCollapsedHost, $yearFallbackTitle, null, 2020, 'Two investigators protect a coastal town.')['tmdb_id'] ?? null,
        'A mixed collapsed-TV/successful-movie fallback can select the surviving identity; the host contract cannot prove the missing TV side was truly empty.'
    );
    assertSameValue(4, count($mixedCollapsedHost->calls), 'The unavoidable mixed host boundary must still stay within four candidate requests.');

    $nonEmptyWrongYearTmdb = new CandidateTmdbService(
        movieDetails: [690 => $yearFallbackDetails],
        tvCandidatesByYear: [
            $yearFallbackTitle.'|2020' => [],
            $yearFallbackTitle.'|none' => [],
        ],
        movieCandidatesByYear: [
            $yearFallbackTitle.'|2020' => [[
                ...$yearFallbackMovie,
                'tmdb_id' => 689,
                'title' => 'Synthetic Harbour Patrol',
                'original_title' => 'Synthetic Harbour Patrol',
                'release_date' => '2020-04-02',
            ]],
            $yearFallbackTitle.'|none' => [$yearFallbackMovie],
        ],
    );
    assertSameValue(
        690,
        validatedSearch($plugin, $searchMethod, $nonEmptyWrongYearTmdb, $yearFallbackTitle, 'movie', 2020)['tmdb_id'] ?? null,
        'A non-empty year-filtered response containing no viable identity must receive one bounded no-year recovery search.'
    );
    assertSameValue([2020, null], $nonEmptyWrongYearTmdb->movieYears, 'Unusable year-filtered candidates must not suppress the single no-year recovery request.');

    $typedEpisodeCandidate = [
        'tmdb_id' => 811,
        'name' => 'Chronicle Station',
        'original_name' => 'Chronicle Station',
        'first_air_date' => '1963-11-23',
        'overview' => 'A long-running synthetic series.',
    ];
    $typedEpisodeTmdb = new CandidateTmdbService(
        tvCandidatesByYear: ['Chronicle Station|none' => [$typedEpisodeCandidate]],
        tvDetails: [811 => normalizedTvDetailsFixture(811, 'Chronicle Station')],
        seasonDetails: ['811:23' => ['episodes' => [[
            'episode_number' => 7,
            'name' => 'The Returning Signal',
        ]]]],
    );
    $typedEpisodeCompound = null;
    $typedEpisodePath = null;
    $typedEpisodeResult = $searchMethod->invokeArgs($plugin, [
        $typedEpisodeTmdb,
        'Chronicle Station',
        'tv',
        2026,
        '',
        &$typedEpisodeCompound,
        null,
        ['season' => 23, 'episode' => 7, 'subtitle' => 'The Returning Signal'],
        &$typedEpisodePath,
        'de-DE',
    ]);
    assertSameValue(811, $typedEpisodeResult['tmdb_id'] ?? null, 'A typed episode year must not be treated as the TV series first-air year.');
    assertSameValue([null], $typedEpisodeTmdb->tvYears, 'Typed TV episodes must bypass the host first_air_date_year filter without a duplicate retry.');
    assertSameValue([], $typedEpisodeTmdb->movieYears, 'Typed TV episodes must retain the forced-media request budget.');

    $romanMovie = [
        'tmdb_id' => 810,
        'title' => 'Orbit IV',
        'original_title' => 'Orbit IV',
        'release_date' => '1985-01-01',
        'overview' => 'Synthetic provider object.',
    ];
    $romanTmdb = new CandidateTmdbService(
        movieCandidates: [$romanMovie],
        movieDetails: [810 => normalizedMovieDetailsFixture(810, 'Orbit IV', posterUrl: 'https://image.tmdb.org/t/p/w500/orbit-iv-poster.jpg')],
    );
    $titleMatchScoreMethod = $reflection->getMethod('titleMatchScore');
    $titleMatchScoreMethod->setAccessible(true);
    assertSameValue(1.0, $titleMatchScoreMethod->invoke($plugin, 'orbit 4', 'Orbit IV'), 'The bounded installment comparator must produce exact title evidence.');
    $scoreCandidateMethod = $reflection->getMethod('scoreTmdbCandidate');
    $scoreCandidateMethod->setAccessible(true);
    $romanScore = $scoreCandidateMethod->invoke($plugin, $romanMovie, 'movie', 'orbit 4', null, '', []);
    assertSameValue([80.0, true], [$romanScore['_identity_score'], $romanScore['_identity_valid']], 'Numeral equivalence must retain the ordinary identity threshold and validity gate.');
    $detailsShapeMethod = $reflection->getMethod('hasValidTmdbDetailsShape');
    $detailsShapeMethod->setAccessible(true);
    assertSameValue(true, $detailsShapeMethod->invoke($plugin, normalizedMovieDetailsFixture(810, 'Orbit IV', posterUrl: 'https://image.tmdb.org/t/p/w500/orbit-iv-poster.jpg') + ['_media_type' => 'movie'], 'movie'), 'The numeral fixture must use the real normalized detail contract.');
    assertSameValue(810, validatedSearch($plugin, $searchMethod, $romanTmdb, 'Orbit 4', 'movie')['tmdb_id'] ?? null, 'A final multi-character Roman installment token must equal its Arabic form.');

    $qualifiedInstallmentTitle = 'Nova Paw 3';
    $qualifiedInstallmentCandidate = [
        'tmdb_id' => 850,
        'title' => 'Nova Paw 3: Rhythm Clash',
        'original_title' => 'Nova Paw 3: Rhythm Clash',
        'release_date' => '2023-01-01',
        'overview' => 'A synthetic animated band enters a rhythm contest.',
    ];
    $qualifiedInstallmentTmdb = new CandidateTmdbService(
        movieCandidates: [$qualifiedInstallmentCandidate],
        movieDetails: [850 => normalizedMovieDetailsFixture(850, 'Nova Paw 3: Rhythm Clash', posterUrl: 'https://image.tmdb.org/t/p/w500/nova-paw-3-poster.jpg')],
    );
    assertSameValue(1.0, $titleMatchScoreMethod->invoke($plugin, mb_strtolower($qualifiedInstallmentTitle), $qualifiedInstallmentCandidate['title']), 'A numbered installment must retain exact title evidence when the provider appends a colon-qualified subtitle.');
    assertSameValue(850, validatedSearch($plugin, $searchMethod, $qualifiedInstallmentTmdb, $qualifiedInstallmentTitle, 'movie')['tmdb_id'] ?? null, 'A unique numbered installment with a provider-qualified subtitle must remain selectable.');
    foreach (['Nova Paw 4: Rhythm Clash', 'Nova: Paw 3 Rhythm Clash'] as $unrelatedQualifiedTitle) {
        $unrelatedQualifiedTmdb = new CandidateTmdbService(movieCandidates: [[
            ...$qualifiedInstallmentCandidate,
            'title' => $unrelatedQualifiedTitle,
            'original_title' => $unrelatedQualifiedTitle,
        ]]);
        assertSameValue(null, validatedSearch($plugin, $searchMethod, $unrelatedQualifiedTmdb, $qualifiedInstallmentTitle, 'movie'), 'A different installment or non-prefix qualifier must still abstain.');
    }

    $synopsisTitle = 'Signal Gate';
    $synopsisWinner = [
        'tmdb_id' => 870,
        'title' => $synopsisTitle,
        'original_title' => $synopsisTitle,
        'release_date' => '2018-01-01',
        'overview' => 'A mechanic receives an implant and confronts attackers.',
    ];
    $synopsisRunnerUp = [
        'tmdb_id' => 871,
        'title' => $synopsisTitle,
        'original_title' => $synopsisTitle,
        'release_date' => '2026-01-01',
        'overview' => 'A documentary follows an architect restoring rural theatres.',
    ];
    $threeTokenDescription = 'After the attack, a mechanic uses an implant against attackers.';
    $synopsisTmdb = new CandidateTmdbService(
        movieCandidates: [$synopsisWinner, $synopsisRunnerUp],
        movieDetails: [870 => normalizedMovieDetailsFixture(870, $synopsisTitle)],
    );
    assertSameValue(870, validatedSearch($plugin, $searchMethod, $synopsisTmdb, $synopsisTitle, 'movie', null, $threeTokenDescription)['tmdb_id'] ?? null, 'Three unique long synopsis tokens may resolve an exact-title cohort when the runner-up has no overlap.');
    $twoTokenTmdb = new CandidateTmdbService(movieCandidates: [$synopsisWinner, $synopsisRunnerUp]);
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $twoTokenTmdb, $synopsisTitle, 'movie', null, 'A mechanic receives an implant.'), 'Only two synopsis tokens must retain exact-title ambiguity.');
    $equalSynopsisTmdb = new CandidateTmdbService(movieCandidates: [$synopsisWinner, [...$synopsisRunnerUp, 'overview' => 'A mechanic receives an implant and confronts attackers.']]);
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $equalSynopsisTmdb, $synopsisTitle, 'movie', null, $threeTokenDescription), 'Equal synopsis evidence must retain exact-title ambiguity.');

    $competingSynopsisCohortTmdb = new CandidateTmdbService(movieCandidates: [
        $synopsisWinner,
        [...$synopsisRunnerUp, 'overview' => 'An implant helps a mechanic rebuild a theatre.'],
        [...$synopsisRunnerUp, 'tmdb_id' => 872, 'overview' => 'A mechanic studies an implant after an unrelated accident.'],
    ]);
    assertSameValue(
        null,
        validatedSearch($plugin, $searchMethod, $competingSynopsisCohortTmdb, $synopsisTitle, 'movie', null, $threeTokenDescription),
        'Three overlapping long tokens are not sufficient when another exact-title cohort member has nearby synopsis evidence.'
    );

    $nonExactSynopsisCompetitorTmdb = new CandidateTmdbService(movieCandidates: [
        $synopsisWinner,
        [...$synopsisRunnerUp, 'title' => 'Signal Gate Returns', 'original_title' => 'Signal Gate Returns', 'overview' => 'An unrelated sequel follows a mechanic with an implant.'],
    ]);
    assertSameValue(
        null,
        validatedSearch($plugin, $searchMethod, $nonExactSynopsisCompetitorTmdb, $synopsisTitle, 'movie', null, $threeTokenDescription),
        'Synopsis tokens must not bypass the ordinary margin against a non-exact-title competitor.'
    );

    foreach ([
        'Orbit V' => 'A genuinely different installment must abstain.',
        'Orbit I' => 'A single-letter Roman I token must stay ambiguous.',
        'Orbit X' => 'A single-letter Roman X token must stay ambiguous.',
        'Orbit MCMLXXXIV' => 'A year-like Roman value must never be normalized as an installment.',
    ] as $providerTitle => $message) {
        $controlTmdb = new CandidateTmdbService(movieCandidates: [[
            ...$romanMovie,
            'title' => $providerTitle,
            'original_title' => $providerTitle,
        ]]);
        assertSameValue(null, validatedSearch($plugin, $searchMethod, $controlTmdb, 'Orbit 4', 'movie'), $message);
    }

    $localizedCandidate = [
        'tmdb_id' => 860,
        'name' => 'Coastal Lodge',
        'original_name' => 'Coastal Lodge',
        'first_air_date' => '2020-01-01',
        'overview' => 'Synthetic provider object.',
        'cast' => ['Alice Example'],
    ];
    $localizedDetails = normalizedTvDetailsFixture(860, 'Coastal Lodge', posterUrl: 'https://image.tmdb.org/t/p/w500/coastal-lodge-poster.jpg');
    $localizedTmdb = new CandidateTmdbService(
        tvCandidates: [$localizedCandidate],
        tvDetails: [860 => $localizedDetails],
        tvAlternativeTitles: [860 => [['title' => 'Hotel am Meer', 'iso_3166_1' => 'DE']]],
    );
    assertSameValue(860, validatedSearch($plugin, $searchMethod, $localizedTmdb, 'Hotel am Meer', 'tv', 2020, 'Alice Example describes this synthetic provider object.')['tmdb_id'] ?? null, 'An exact provider-verified localized title may identify its candidate with exact year and corroborating description evidence.');
    assertSameValue(1, $localizedTmdb->tvAlternativeRequests, 'Alias fallback must request the selected media/id pair at most once.');
    $missingAliasYearTmdb = new CandidateTmdbService(
        tvCandidates: [$localizedCandidate],
        tvDetails: [860 => $localizedDetails],
        tvAlternativeTitles: [860 => [['title' => 'Hotel am Meer', 'iso_3166_1' => 'DE']]],
    );
    assertSameValue(860, validatedSearch($plugin, $searchMethod, $missingAliasYearTmdb, 'Hotel am Meer', 'tv')['tmdb_id'] ?? null, 'An exact locale-scoped provider alias is direct identity evidence even when the guide has no year.');

    $directTitleTmdb = new CandidateTmdbService(tvCandidates: [$localizedCandidate], tvDetails: [860 => $localizedDetails]);
    assertSameValue(860, validatedSearch($plugin, $searchMethod, $directTitleTmdb, 'Coastal Lodge', 'tv')['tmdb_id'] ?? null, 'A direct safe title remains selectable.');
    assertSameValue(0, $directTitleTmdb->tvAlternativeRequests, 'A direct safe title must not fan out to alternative-title requests.');

    $foreignLanguageTmdb = new CandidateTmdbService(
        tvCandidates: [$localizedCandidate],
        tvAlternativeTitles: [860 => [['title' => 'Hotel am Meer', 'iso_3166_1' => 'US']]],
    );
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $foreignLanguageTmdb, 'Hotel am Meer', 'tv'), 'A foreign-region alias without independent corroboration must not become positive evidence.');

    $corroboratedForeignAliasTmdb = new CandidateTmdbService(
        tvCandidates: [$localizedCandidate],
        tvDetails: [860 => $localizedDetails],
        tvAlternativeTitles: [860 => [['title' => 'Hotel am Meer', 'iso_3166_1' => 'US']]],
    );
    assertSameValue(
        860,
        validatedSearch($plugin, $searchMethod, $corroboratedForeignAliasTmdb, 'Hotel am Meer', 'tv', 2020)['tmdb_id'] ?? null,
        'An exact provider-bound international alias with an exact independent year may identify the same work.'
    );

    $malformedAliasTmdb = new CandidateTmdbService(
        tvCandidates: [$localizedCandidate],
        tvAlternativeTitles: [860 => [['title' => ['malformed'], 'iso_3166_1' => 'DE']]],
    );
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $malformedAliasTmdb, 'Hotel am Meer', 'tv'), 'Malformed provider aliases must fail closed.');

    $failedAliasTmdb = new CandidateTmdbService(tvCandidates: [$localizedCandidate], throwOnTvAlternativeTitles: true);
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $failedAliasTmdb, 'Hotel am Meer', 'tv'), 'Alternative-title network failure must fail closed.');

    $competingLocalizedTmdb = new CandidateTmdbService(
        tvCandidates: [$localizedCandidate, [...$localizedCandidate, 'tmdb_id' => 861]],
        tvAlternativeTitles: [
            860 => [['title' => 'Hotel am Meer', 'iso_3166_1' => 'DE']],
            861 => [['title' => 'Hotel am Meer', 'iso_3166_1' => 'DE']],
        ],
    );
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $competingLocalizedTmdb, 'Hotel am Meer', 'tv', 2020, 'Alice Example describes this synthetic provider object.'), 'Competing candidates with the same verified alias must retain the tie abstention.');
    assertSameValue(2, $competingLocalizedTmdb->tvAlternativeRequests, 'Every bounded competing candidate must be inspected once before alias selection.');

    $wrongIdAliasTmdb = new CandidateTmdbService(
        tvCandidates: [$localizedCandidate, [...$localizedCandidate, 'tmdb_id' => 861, 'name' => 'Hotel am Meer', 'original_name' => 'Hotel am Meer']],
        tvDetails: [861 => normalizedTvDetailsFixture(861, 'Hotel am Meer')],
        tvAlternativeTitles: [860 => [['title' => 'Hotel am Meer', 'iso_3166_1' => 'DE']]],
    );
    assertSameValue(861, validatedSearch($plugin, $searchMethod, $wrongIdAliasTmdb, 'Hotel am Meer', 'tv')['tmdb_id'] ?? null, 'An alias attached to another provider ID must not override a direct identity winner.');
    assertSameValue(0, $wrongIdAliasTmdb->tvAlternativeRequests, 'A direct identity winner must avoid irrelevant alias traffic from a foreign ID.');

    // The alias region belongs to the effective plugin run, not to mutable global
    // settings. Exercise the complete enrichment envelope because that is where the
    // per-run locale and the locale-scoped result cache are joined.
    $GLOBALS['tmdbTestSettings']->tmdb_language = 'de-DE';
    $frOverrideDeAliasTmdb = new CandidateTmdbService(
        tvCandidates: [$localizedCandidate],
        tvDetails: [860 => $localizedDetails],
        tvAlternativeTitles: [860 => [['title' => 'Hotel am Meer', 'iso_3166_1' => 'DE']]],
    );
    $frOverrideDeAliasProgramme = ['title' => 'Hotel am Meer'];
    $frOverrideDeAliasCache = [];
    $frOverrideDeAliasResult = enrich(
        $plugin,
        $method,
        $frOverrideDeAliasProgramme,
        $frOverrideDeAliasTmdb,
        $frOverrideDeAliasCache,
        ['tmdb_language' => 'fr-FR'],
        enrichBackdrops: false,
    );
    assertSameValue(false, $frOverrideDeAliasResult['provider_match'] ?? null, 'A global DE locale must not admit a DE alias into an effective FR run.');

    $GLOBALS['tmdbTestSettings']->tmdb_language = 'fr-FR';
    $deOverrideDeAliasTmdb = new CandidateTmdbService(
        tvCandidates: [$localizedCandidate],
        tvDetails: [860 => $localizedDetails],
        tvAlternativeTitles: [860 => [['title' => 'Hotel am Meer', 'iso_3166_1' => 'DE']]],
    );
    $deOverrideDeAliasProgramme = ['title' => 'Hotel am Meer'];
    $deOverrideDeAliasCache = [];
    $deOverrideDeAliasResult = enrich(
        $plugin,
        $method,
        $deOverrideDeAliasProgramme,
        $deOverrideDeAliasTmdb,
        $deOverrideDeAliasCache,
        ['tmdb_language' => 'de-DE'],
        enrichBackdrops: false,
    );
    assertSameValue(true, $deOverrideDeAliasResult['provider_match'] ?? null, 'An effective DE run must admit its DE alias even when the global locale is FR.');

    $GLOBALS['tmdbTestSettings']->tmdb_language = 'de-DE';
    $frAliasTmdb = new CandidateTmdbService(
        tvCandidates: [$localizedCandidate],
        tvDetails: [860 => $localizedDetails],
        tvAlternativeTitles: [860 => [['title' => 'Hotel am Meer', 'iso_3166_1' => 'FR']]],
    );
    $frAliasProgramme = ['title' => 'Hotel am Meer'];
    $frAliasCache = [];
    $frAliasResult = enrich($plugin, $method, $frAliasProgramme, $frAliasTmdb, $frAliasCache, ['tmdb_language' => 'fr-FR'], enrichBackdrops: false);
    assertSameValue(true, $frAliasResult['provider_match'] ?? null, 'An alias matching the effective override region must remain positive evidence.');

    foreach (['fr', 'fr-FRA'] as $invalidLocale) {
        $invalidLocaleTmdb = new CandidateTmdbService(
            tvCandidates: [$localizedCandidate],
            tvDetails: [860 => $localizedDetails],
            tvAlternativeTitles: [860 => [['title' => 'Hotel am Meer', 'iso_3166_1' => 'FR']]],
        );
        $invalidLocaleProgramme = ['title' => 'Hotel am Meer'];
        $invalidLocaleCache = [];
        $invalidLocaleResult = enrich($plugin, $method, $invalidLocaleProgramme, $invalidLocaleTmdb, $invalidLocaleCache, ['tmdb_language' => $invalidLocale], enrichBackdrops: false);
        assertSameValue(false, $invalidLocaleResult['provider_match'] ?? null, "Locale {$invalidLocale} without an explicit two-letter country must fail closed.");
    }

    $sequentialLocaleTmdb = new CandidateTmdbService(
        tvCandidates: [$localizedCandidate],
        tvDetails: [860 => $localizedDetails],
        tvAlternativeTitles: [860 => [['title' => 'Hotel am Meer', 'iso_3166_1' => 'DE']]],
    );
    $sequentialLocaleCache = [];
    $sequentialDeProgramme = ['title' => 'Hotel am Meer'];
    $sequentialDeResult = enrich($plugin, $method, $sequentialDeProgramme, $sequentialLocaleTmdb, $sequentialLocaleCache, ['tmdb_language' => 'de-DE'], enrichBackdrops: false);
    $sequentialFrProgramme = ['title' => 'Hotel am Meer'];
    $sequentialFrResult = enrich($plugin, $method, $sequentialFrProgramme, $sequentialLocaleTmdb, $sequentialLocaleCache, ['tmdb_language' => 'fr-FR'], enrichBackdrops: false);
    assertSameValue([true, false], [$sequentialDeResult['provider_match'] ?? null, $sequentialFrResult['provider_match'] ?? null], 'Sequential differently scoped runs must not reuse a positive alias decision across locale cache scopes.');
    assertSameValue(2, $sequentialLocaleTmdb->tvAlternativeRequests, 'Each sequential locale scope must independently verify its candidate aliases.');

    assertSameValue(
        [
            'is_series_episode' => true,
            'season' => 23,
            'episode' => 7,
            'confidence' => 'high',
        ],
        $detectSeriesSignalsMethod->invoke($plugin, [
            'subtitle' => 'Episode fixture',
            'episode_num' => '22.6.',
            'episode_nums' => [
                ['system' => 'xmltv_ns', 'value' => '22.6.'],
            ],
        ]),
        'A trailing-dot XMLTV NS value should resolve its zero-based season and episode.'
    );

    $keywordNewsDetails = normalizedTvDetailsFixture(
        700,
        'Harbor News',
        'A synthetic newsroom programme with validated artwork.',
        'https://image.tmdb.org/t/p/w500/harbor-news-poster.jpg',
        'https://image.tmdb.org/t/p/original/harbor-news-backdrop.jpg',
    );
    $keywordNewsTmdb = new CandidateTmdbService(
        tvCandidates: [[
            'tmdb_id' => 700,
            'name' => 'Harbor News',
            'original_name' => 'Harbor News',
            'first_air_date' => '2024-01-01',
            'overview' => 'A synthetic newsroom programme with validated artwork.',
        ]],
        tvDetails: [700 => $keywordNewsDetails],
    );
    $keywordNewsProgramme = [
        'title' => 'Harbor News',
        'desc' => 'A synthetic newsroom programme with validated artwork.',
    ];
    $keywordNewsCache = [];
    $keywordNewsResult = enrich(
        $plugin,
        $method,
        $keywordNewsProgramme,
        $keywordNewsTmdb,
        $keywordNewsCache,
        mapGenresToEpgCategories: true,
        keywordDetection: true,
    );
    assertSameValue('News', $keywordNewsProgramme['category'] ?? null, 'Keyword detection must retain its news category before artwork matching.');
    assertSameValue(
        'https://image.tmdb.org/t/p/original/harbor-news-backdrop.jpg',
        $keywordNewsProgramme['icon'] ?? null,
        'A news keyword must not suppress validated artwork, but a details-only poster URL cannot invent portrait geometry.'
    );
    assertSameValue(true, $keywordNewsResult['lookup'] ?? null, 'Missing news artwork should make one bounded validated lookup.');
    assertSameValue([1, 1], [$keywordNewsTmdb->tvCandidateSearches, $keywordNewsTmdb->movieCandidateSearches], 'News artwork matching must retain one bounded search per eligible media type.');

    $sourcePoster = [
        'url' => 'https://provider.invalid/harbor-news-poster.jpg',
        'type' => 'poster',
        'orient' => 'P',
        'width' => 500,
        'height' => 750,
        'source' => 'provider',
        'scope' => 'programme',
    ];
    $sourceBackdrop = [
        'url' => 'https://provider.invalid/harbor-news-backdrop.jpg',
        'type' => 'backdrop',
        'orient' => 'L',
        'width' => 1920,
        'height' => 1080,
        'source' => 'provider',
        'scope' => 'programme',
    ];
    $sourceUntyped = [
        'url' => 'https://provider.invalid/harbor-news-untyped.jpg',
        'type' => '',
        'orient' => 'L',
        'width' => 1280,
        'height' => 720,
        'size' => 1,
    ];
    $existingCanonicalPoster = [
        'url' => 'https://provider.invalid/existing-poster.jpg',
        'type' => 'poster',
        'width' => 500,
        'height' => 750,
        'orient' => 'P',
        'size' => 1,
    ];
    $newCanonicalFanart = [
        'url' => 'https://provider.invalid/new-fanart.jpg',
        'type' => 'fanart',
        'width' => 1920,
        'height' => 1080,
        'orient' => 'L',
        'size' => 1,
    ];
    assertSameValue(
        false,
        $patchAddsPosterMethod->invoke($plugin, ['images' => [$existingCanonicalPoster]], ['images' => [$existingCanonicalPoster, $newCanonicalFanart]]),
        'Replacing an image list to add only fanart must not count its unchanged poster as newly persisted.'
    );
    assertSameValue(
        true,
        $patchAddsPosterMethod->invoke($plugin, ['images' => []], ['images' => [$existingCanonicalPoster]]),
        'A replacement that actually introduces a poster must count the newly persisted poster role.'
    );

    $untypedMatchProgramme = [
        'title' => 'Harbor News',
        'desc' => 'A synthetic newsroom programme with validated artwork.',
        'images' => [$sourceUntyped],
    ];
    $untypedMatchBefore = $untypedMatchProgramme;
    $untypedMatchCache = [];
    enrich($plugin, $method, $untypedMatchProgramme, clone $keywordNewsTmdb, $untypedMatchCache, mapGenresToEpgCategories: true, keywordDetection: true);
    assertTrueValue(in_array($sourceUntyped, $untypedMatchProgramme['images'] ?? [], true), 'A validated News match must retain untyped source artwork in its local candidate.');
    $untypedChanges = $canonicalHostChangesMethod->invoke($plugin, $untypedMatchBefore, $untypedMatchProgramme);
    assertSameValue(true, in_array($sourceUntyped, $untypedChanges['images'] ?? [], true), 'A PR1605-compatible replacement must preserve the original untyped source image value-for-value.');
    assertSameValue(null, $untypedChanges['images_append'] ?? null, 'A PR1605-compatible patch must never emit the unsupported images_append field.');
    $invalidUntypedBefore = ['images' => [['url' => 'https://provider.invalid/incomplete.jpg']]];
    $invalidUntypedAfter = ['images' => [...$invalidUntypedBefore['images'], $existingCanonicalPoster]];
    assertSameValue([], $canonicalHostChangesMethod->invoke($plugin, $invalidUntypedBefore, $invalidUntypedAfter), 'An old incomplete untyped image must make artwork replacement abstain rather than lose source data or invent a host field.');

    $posterMissingProgramme = [
        'title' => 'Harbor News',
        'desc' => 'A synthetic newsroom programme with validated artwork.',
        'icon' => $sourceBackdrop['url'],
        'images' => [$sourceBackdrop],
    ];
    $posterMissingTmdb = clone $keywordNewsTmdb;
    $posterMissingTmdb->tvCandidateSearches = 0;
    $posterMissingTmdb->movieCandidateSearches = 0;
    $posterMissingCache = [];
    $posterMissingResult = enrich($plugin, $method, $posterMissingProgramme, $posterMissingTmdb, $posterMissingCache, mapGenresToEpgCategories: true, keywordDetection: true);
    assertSameValue('News', $posterMissingProgramme['category'] ?? null, 'Poster-only repair must retain the detected news category.');
    assertSameValue($sourceBackdrop['url'], $posterMissingProgramme['icon'] ?? null, 'Poster-only repair must preserve the source-owned backdrop.');
    assertTrueValue(in_array($sourceBackdrop['url'], array_column($posterMissingProgramme['images'] ?? [], 'url'), true), 'Poster-only repair must preserve the source-owned backdrop image.');
    assertSameValue(false, in_array('https://image.tmdb.org/t/p/w500/harbor-news-poster.jpg', array_column($posterMissingProgramme['images'] ?? [], 'url'), true), 'Preserve must not add a poster competing with the existing source Primary.');
    assertSameValue(true, $posterMissingResult['lookup'] ?? null, 'Poster-only repair should use one bounded lookup.');
    assertSameValue([1, 1], [$posterMissingTmdb->tvCandidateSearches, $posterMissingTmdb->movieCandidateSearches], 'Poster-only repair must add exactly one bounded search per eligible media type.');

    $backdropMissingProgramme = [
        'title' => 'Harbor News',
        'desc' => 'A synthetic newsroom programme with validated artwork.',
        'images' => [$sourcePoster],
    ];
    $backdropMissingTmdb = clone $keywordNewsTmdb;
    $backdropMissingTmdb->tvCandidateSearches = 0;
    $backdropMissingTmdb->movieCandidateSearches = 0;
    $backdropMissingCache = [];
    $backdropMissingResult = enrich($plugin, $method, $backdropMissingProgramme, $backdropMissingTmdb, $backdropMissingCache, mapGenresToEpgCategories: true, keywordDetection: true);
    assertSameValue('News', $backdropMissingProgramme['category'] ?? null, 'Backdrop-only repair must retain the detected news category.');
    assertTrueValue(in_array($sourcePoster['url'], array_column($backdropMissingProgramme['images'] ?? [], 'url'), true), 'Backdrop-only repair must preserve the source-owned poster.');
    assertSameValue($sourcePoster['url'], $backdropMissingProgramme['icon'] ?? null, 'A source-owned qualified poster must be Primary when repairing a missing backdrop.');
    assertTrueValue(in_array('https://image.tmdb.org/t/p/original/harbor-news-backdrop.jpg', array_column($backdropMissingProgramme['images'] ?? [], 'url'), true), 'Backdrop-only repair must add the validated missing backdrop as secondary artwork.');
    assertSameValue(true, $backdropMissingResult['lookup'] ?? null, 'Backdrop-only repair should use one bounded lookup.');
    assertSameValue([1, 1], [$backdropMissingTmdb->tvCandidateSearches, $backdropMissingTmdb->movieCandidateSearches], 'Backdrop-only repair must add exactly one bounded search per eligible media type.');

    $completeNewsProgramme = [
        'title' => 'Harbor News',
        'icon' => $sourceBackdrop['url'],
        'images' => [$sourceBackdrop, $sourcePoster],
    ];
    $completeNewsTmdb = new CandidateTmdbService();
    $completeNewsCache = [];
    $completeNewsBefore = $completeNewsProgramme;
    $completeNewsResult = enrich($plugin, $method, $completeNewsProgramme, $completeNewsTmdb, $completeNewsCache, mapGenresToEpgCategories: true, keywordDetection: true);
    assertSameValue('News', $completeNewsProgramme['category'] ?? null, 'Complete news artwork must retain the detected category.');
    assertSameValue($completeNewsBefore['icon'], $completeNewsProgramme['icon'] ?? null, 'Complete news artwork must preserve the source-owned icon.');
    assertSameValue($completeNewsBefore['images'], $completeNewsProgramme['images'] ?? null, 'Complete news artwork must preserve all source-owned roles.');
    assertSameValue(false, $completeNewsResult['lookup'] ?? null, 'Complete news artwork must not trigger a lookup.');
    assertSameValue([0, 0], [$completeNewsTmdb->tvCandidateSearches, $completeNewsTmdb->movieCandidateSearches], 'Complete news artwork must not perform provider work.');

    $disabledNewsProgramme = ['title' => 'Harbor News'];
    $disabledNewsTmdb = new CandidateTmdbService();
    $disabledNewsCache = [];
    $disabledNewsResult = enrich($plugin, $method, $disabledNewsProgramme, $disabledNewsTmdb, $disabledNewsCache, mapGenresToEpgCategories: true, keywordDetection: true, enrichPosters: false, enrichBackdrops: false);
    assertSameValue('News', $disabledNewsProgramme['category'] ?? null, 'Artwork-disabled news enrichment must retain the detected category.');
    assertSameValue(false, $disabledNewsResult['lookup'] ?? null, 'Artwork-disabled news enrichment must not trigger a lookup.');
    assertSameValue([0, 0], [$disabledNewsTmdb->tvCandidateSearches, $disabledNewsTmdb->movieCandidateSearches], 'Artwork-disabled news enrichment must not perform provider work.');
    assertSameValue(null, $disabledNewsProgramme['images'] ?? null, 'Artwork-disabled news enrichment must not add images.');

    $wrongNewsDetails = normalizedTvDetailsFixture(702, 'Harbor News', 'A fictional family drama set on an island.', 'https://image.tmdb.org/t/p/w500/wrong-news-poster.jpg', 'https://image.tmdb.org/t/p/original/wrong-news-backdrop.jpg');
    $wrongNewsTmdb = new CandidateTmdbService(
        tvCandidates: [[
            'tmdb_id' => 702,
            'name' => 'Harbor News',
            'original_name' => 'Harbor News',
            'first_air_date' => '2024-01-01',
            'overview' => 'A fictional family drama set on an island.',
        ]],
        tvDetails: [702 => $wrongNewsDetails],
    );
    $wrongNewsProgramme = [
        'title' => 'Harbor News',
        'desc' => 'Live regional headlines and weather updates.',
        'images' => [$sourcePoster],
    ];
    $wrongNewsCache = [];
    $wrongNewsResult = enrich($plugin, $method, $wrongNewsProgramme, $wrongNewsTmdb, $wrongNewsCache, mapGenresToEpgCategories: true, keywordDetection: true);
    assertSameValue('News', $wrongNewsProgramme['category'] ?? null, 'A rejected same-title news candidate must retain the detected category.');
    assertSameValue([$sourcePoster], $wrongNewsProgramme['images'] ?? null, 'A rejected same-title news candidate must preserve source artwork without adding TMDB images.');
    assertSameValue(null, $wrongNewsProgramme['icon'] ?? null, 'A semantically wrong same-title news candidate must not add a backdrop.');
    assertSameValue(true, $wrongNewsResult['lookup'] ?? null, 'A missing role may perform one bounded validation attempt before abstaining.');
    assertSameValue([1, 1], [$wrongNewsTmdb->tvCandidateSearches, $wrongNewsTmdb->movieCandidateSearches], 'A rejected news candidate must remain bounded to one search per eligible media type.');
    assertSameValue([], $wrongNewsCache, 'A semantically rejected news candidate must not enter the reusable TMDB cache.');

    $untypedAbstentionProgramme = [
        'title' => 'Harbor News',
        'desc' => 'Live regional headlines and weather updates.',
        'images' => [$sourceUntyped],
    ];
    $untypedAbstentionBefore = $untypedAbstentionProgramme;
    $untypedAbstentionCache = [];
    enrich($plugin, $method, $untypedAbstentionProgramme, clone $wrongNewsTmdb, $untypedAbstentionCache, mapGenresToEpgCategories: true, keywordDetection: true);
    assertSameValue([$sourceUntyped], $untypedAbstentionProgramme['images'] ?? null, 'A fail-closed News abstention must retain untyped source artwork.');
    assertSameValue(
        null,
        $canonicalHostChangesMethod->invoke($plugin, $untypedAbstentionBefore, $untypedAbstentionProgramme)['images'] ?? null,
        'A fail-closed News abstention must not emit an images replacement for untyped source artwork.'
    );

    $wrongSportsDetails = normalizedMovieDetailsFixture(703, 'Arena Sportschau', 'A scripted romance about an old stadium.', 'https://image.tmdb.org/t/p/w500/wrong-sports-poster.jpg', 'https://image.tmdb.org/t/p/original/wrong-sports-backdrop.jpg');
    $wrongSportsTmdb = new CandidateTmdbService(
        movieCandidates: [[
            'tmdb_id' => 703,
            'title' => 'Arena Sportschau',
            'original_title' => 'Arena Sportschau',
            'release_date' => '2023-01-01',
            'overview' => 'A scripted romance about an old stadium.',
        ]],
        movieDetails: [703 => $wrongSportsDetails],
    );
    $wrongSportsProgramme = [
        'title' => 'Arena Sportschau',
        'desc' => 'Live scores and tournament coverage.',
        'icon' => $sourceBackdrop['url'],
        'images' => [$sourceBackdrop],
    ];
    $wrongSportsCache = [];
    enrich($plugin, $method, $wrongSportsProgramme, $wrongSportsTmdb, $wrongSportsCache, mapGenresToEpgCategories: true, keywordDetection: true);
    assertSameValue('Sports', $wrongSportsProgramme['category'] ?? null, 'A rejected same-title sports candidate must retain the detected category.');
    assertSameValue([$sourceBackdrop], $wrongSportsProgramme['images'] ?? null, 'A rejected same-title sports candidate must preserve source artwork without adding or duplicating images.');
    assertSameValue($sourceBackdrop['url'], $wrongSportsProgramme['icon'] ?? null, 'A rejected sports candidate must preserve its source-owned backdrop.');
    assertSameValue([1, 1], [$wrongSportsTmdb->tvCandidateSearches, $wrongSportsTmdb->movieCandidateSearches], 'A rejected sports candidate must remain bounded to one search per eligible media type.');

    $ambiguousNewsTmdb = new CandidateTmdbService(tvCandidates: [
        ['tmdb_id' => 704, 'name' => 'Harbor News', 'original_name' => 'Harbor News', 'first_air_date' => '2020-01-01', 'overview' => 'Live regional headlines from one synthetic station.'],
        ['tmdb_id' => 705, 'name' => 'Harbor News', 'original_name' => 'Harbor News', 'first_air_date' => '2021-01-01', 'overview' => 'Live regional headlines from another synthetic station.'],
    ]);
    $ambiguousNewsProgramme = ['title' => 'Harbor News', 'desc' => 'Live regional headlines.'];
    $ambiguousNewsCache = [];
    enrich($plugin, $method, $ambiguousNewsProgramme, $ambiguousNewsTmdb, $ambiguousNewsCache, mapGenresToEpgCategories: true, keywordDetection: true);
    assertSameValue('News', $ambiguousNewsProgramme['category'] ?? null, 'An ambiguous news candidate set must retain the detected category.');
    assertSameValue(null, $ambiguousNewsProgramme['icon'] ?? null, 'An ambiguous news candidate set must fail closed without artwork.');
    assertSameValue([1, 1], [$ambiguousNewsTmdb->tvCandidateSearches, $ambiguousNewsTmdb->movieCandidateSearches], 'An ambiguous news candidate set must remain bounded to one search per eligible media type.');

    $genericClassicDetails = normalizedTvDetailsFixture(
        701,
        'Beacon Vale',
        'A synthetic series used to verify generic edition-title matching.',
        'https://image.tmdb.org/t/p/w500/beacon-vale-poster.jpg',
        'https://image.tmdb.org/t/p/original/beacon-vale-backdrop.jpg',
    );
    $genericClassicCandidate = [
        'tmdb_id' => 701,
        'name' => 'Beacon Vale',
        'original_name' => 'Beacon Vale',
        'first_air_date' => '1999-01-01',
        'overview' => 'A synthetic series used to verify generic edition-title matching.',
    ];
    $genericClassicTmdb = new CandidateTmdbService(
        tvDetails: [701 => $genericClassicDetails],
        tvCandidatesByQuery: [
            'Beacon Vale Classics (12)' => [],
            'Beacon Vale' => [$genericClassicCandidate],
        ],
        movieCandidatesByQuery: [
            'Beacon Vale Classics (12)' => [],
            'Beacon Vale' => [],
        ],
    );
    $genericClassicProgramme = ['title' => 'Beacon Vale Classics (12)'];
    $genericClassicCache = [];
    enrich($plugin, $method, $genericClassicProgramme, $genericClassicTmdb, $genericClassicCache);
    assertSameValue(
        'https://image.tmdb.org/t/p/original/beacon-vale-backdrop.jpg',
        $genericClassicProgramme['icon'] ?? null,
        'Any episodic Classics title should select the validated work without fabricating details-poster geometry.'
    );
    assertSameValue(['Beacon Vale Classics (12)', 'Beacon Vale'], $genericClassicTmdb->tvQueries, 'Generic edition matching must search the full TV title before the derived base title.');
    assertSameValue(['Beacon Vale Classics (12)', 'Beacon Vale'], $genericClassicTmdb->movieQueries, 'Generic edition matching must search the full movie title before the derived base title.');
    assertSameValue([1, 0], [$genericClassicTmdb->tvDetailsRequests, $genericClassicTmdb->movieDetailsRequests], 'Only the globally validated generic edition winner should load details.');

    $genericSeriesTmdb = new CandidateTmdbService(
        tvCandidatesByQuery: ['Beacon Vale Classics' => []],
        movieCandidatesByQuery: ['Beacon Vale Classics' => []],
    );
    $genericSeriesProgramme = ['title' => 'Beacon Vale Classics'];
    $genericSeriesCache = [];
    enrich($plugin, $method, $genericSeriesProgramme, $genericSeriesTmdb, $genericSeriesCache);
    assertSameValue(null, $genericSeriesProgramme['icon'] ?? null, 'A plain Classics title without episode evidence must abstain when the full title has no validated candidate.');
    assertSameValue(['Beacon Vale Classics'], $genericSeriesTmdb->tvQueries, 'A plain Classics title without episode evidence must not retry a shortened TV title.');
    assertSameValue(['Beacon Vale Classics'], $genericSeriesTmdb->movieQueries, 'A plain Classics title without episode evidence must not retry a shortened movie title.');
    assertSameValue([0, 0], [$genericSeriesTmdb->tvDetailsRequests, $genericSeriesTmdb->movieDetailsRequests], 'An abstaining plain Classics title must not load details.');

    $genericSeriesReplay = ['title' => 'Beacon Vale Classics (12)'];
    enrich($plugin, $method, $genericSeriesReplay, $genericClassicTmdb, $genericClassicCache);
    assertSameValue($genericClassicProgramme, $genericSeriesReplay, 'A repeated globally matched episodic title should replay the same trusted output.');
    assertSameValue(['Beacon Vale Classics (12)', 'Beacon Vale'], $genericClassicTmdb->tvQueries, 'A validated generic cache hit must not repeat TV candidate searches.');
    assertSameValue(['Beacon Vale Classics (12)', 'Beacon Vale'], $genericClassicTmdb->movieQueries, 'A validated generic cache hit must not repeat movie candidate searches.');
    assertSameValue([1, 0], [$genericClassicTmdb->tvDetailsRequests, $genericClassicTmdb->movieDetailsRequests], 'A validated generic cache hit must not repeat details requests.');

    foreach ([
        'Beacon Vale Classics - Folge 1',
        'Beacon Vale Classics S01E01',
        'Beacon Vale Classics (S08/E03)',
        'Beacon Vale Classics Folge 1',
        'Beacon Vale Classics (12)',
    ] as $episodeTitle) {
        $episodeTmdb = new CandidateTmdbService(
            tvDetails: [701 => $genericClassicDetails],
            tvCandidatesByQuery: [
                $episodeTitle => [],
                'Beacon Vale' => [$genericClassicCandidate],
            ],
            movieCandidatesByQuery: [
                $episodeTitle => [],
                'Beacon Vale' => [],
            ],
        );
        $episodeProgramme = ['title' => $episodeTitle];
        $episodeCache = [];
        enrich($plugin, $method, $episodeProgramme, $episodeTmdb, $episodeCache);
        assertSameValue('https://image.tmdb.org/t/p/original/beacon-vale-backdrop.jpg', $episodeProgramme['icon'] ?? null, $episodeTitle.' should resolve through the same generic base-title pipeline without inventing poster geometry.');
        assertSameValue([$episodeTitle, 'Beacon Vale'], $episodeTmdb->tvQueries, $episodeTitle.' should search the full TV title before the derived base title.');
        assertSameValue([$episodeTitle, 'Beacon Vale'], $episodeTmdb->movieQueries, $episodeTitle.' should search the full movie title before the derived base title.');
        assertSameValue([1, 0], [$episodeTmdb->tvDetailsRequests, $episodeTmdb->movieDetailsRequests], $episodeTitle.' should load only the globally validated TV winner.');
    }

    $normalizedEditionTmdb = new CandidateTmdbService(
        tvDetails: [701 => $genericClassicDetails],
        tvCandidatesByQuery: [
            '  BEACON-VALE,   CLASSICS Folge 9  ' => [],
            'BEACON-VALE,' => [$genericClassicCandidate],
        ],
        movieCandidatesByQuery: [
            '  BEACON-VALE,   CLASSICS Folge 9  ' => [],
            'BEACON-VALE,' => [],
        ],
    );
    $normalizedEditionProgramme = ['title' => '  BEACON-VALE,   CLASSICS Folge 9  '];
    $normalizedEditionCache = [];
    enrich($plugin, $method, $normalizedEditionProgramme, $normalizedEditionTmdb, $normalizedEditionCache);
    assertSameValue('https://image.tmdb.org/t/p/original/beacon-vale-backdrop.jpg', $normalizedEditionProgramme['icon'] ?? null, 'Case, whitespace, and punctuation variants should use generic normalized candidate matching without inventing poster geometry.');
    assertSameValue(['  BEACON-VALE,   CLASSICS Folge 9  ', 'BEACON-VALE,'], $normalizedEditionTmdb->tvQueries, 'Normalized title variants must preserve the full-then-base TV query order.');
    assertSameValue(['  BEACON-VALE,   CLASSICS Folge 9  ', 'BEACON-VALE,'], $normalizedEditionTmdb->movieQueries, 'Normalized title variants must preserve the full-then-base movie query order.');

    $globalMovieDetails = normalizedMovieDetailsFixture(
        702,
        'Kestrel Ridge - A Winter Chronicle',
        'A synthetic movie regression exercised through the global candidate pipeline.',
        'https://image.tmdb.org/t/p/w500/kestrel-ridge-poster.jpg',
        'https://image.tmdb.org/t/p/original/kestrel-ridge-backdrop.jpg',
    );
    $globalMovieTmdb = new CandidateTmdbService(
        movieCandidates: [[
            'tmdb_id' => 702,
            'title' => 'Kestrel Ridge: Summit of Ice',
            'original_title' => 'Kestrel Ridge: Summit of Ice',
            'release_date' => '2020-01-01',
            'overview' => 'A synthetic movie regression exercised through the global candidate pipeline.',
        ]],
        movieDetails: [702 => $globalMovieDetails],
    );
    $globalMovieProgramme = ['title' => 'Kestrel Ridge - A Winter Chronicle'];
    $globalMovieCache = [];
    enrich($plugin, $method, $globalMovieProgramme, $globalMovieTmdb, $globalMovieCache);
    assertSameValue('https://image.tmdb.org/t/p/original/kestrel-ridge-backdrop.jpg', $globalMovieProgramme['icon'] ?? null, 'A unique compound-title variant with the same substantial base should resolve globally without inventing poster geometry.');
    assertSameValue([2, 2], [$globalMovieTmdb->tvCandidateSearches, $globalMovieTmdb->movieCandidateSearches], 'A weak compound-title identity must be confirmed by full and base TV/movie searches.');
    assertSameValue(['Kestrel Ridge - A Winter Chronicle', 'Kestrel Ridge'], $globalMovieTmdb->tvQueries, 'Compound confirmation must search the full then base TV title.');
    assertSameValue(['Kestrel Ridge - A Winter Chronicle', 'Kestrel Ridge'], $globalMovieTmdb->movieQueries, 'Compound confirmation must search the full then base movie title.');
    assertSameValue([0, 1], [$globalMovieTmdb->tvDetailsRequests, $globalMovieTmdb->movieDetailsRequests], 'Only the global movie winner should load details.');

    $shortCompoundTmdb = new CandidateTmdbService(movieCandidates: [[
        'tmdb_id' => 704,
        'title' => 'All In - League Show',
        'original_title' => 'All In - League Show',
        'release_date' => '2024-01-01',
        'overview' => 'A different synthetic programme.',
    ]]);
    assertSameValue(
        null,
        validatedSearch($plugin, $searchMethod, $shortCompoundTmdb, 'All In - Documentary'),
        'A short common compound base must not receive the substantial-base identity boost.'
    );

    $ambiguousCompoundTmdb = new CandidateTmdbService(movieCandidates: [
        [
            'tmdb_id' => 705,
            'title' => 'Kestrel Ridge: Summit of Ice',
            'original_title' => 'Kestrel Ridge: Summit of Ice',
            'release_date' => '2020-01-01',
            'overview' => 'First ambiguous synthetic candidate.',
        ],
        [
            'tmdb_id' => 706,
            'title' => 'Kestrel Ridge: Frozen Pass',
            'original_title' => 'Kestrel Ridge: Frozen Pass',
            'release_date' => '2020-01-01',
            'overview' => 'Second ambiguous synthetic candidate.',
        ],
    ]);
    assertSameValue(
        null,
        validatedSearch($plugin, $searchMethod, $ambiguousCompoundTmdb, 'Kestrel Ridge - A Winter Chronicle'),
        'Equal compound-base candidates must remain ambiguous and fail closed.'
    );
    assertSameValue(0, $ambiguousCompoundTmdb->movieDetailsRequests, 'Ambiguous compound-base candidates must not load details.');

    $mismatchedCompoundTmdb = new CandidateTmdbService(
        movieDetails: [707 => normalizedMovieDetailsFixture(707, 'Kestrel Ridge: Summit of Ice', 'First candidate.')],
        movieCandidatesByQuery: [
            'Kestrel Ridge - A Winter Chronicle' => [[
                'tmdb_id' => 707,
                'title' => 'Kestrel Ridge: Summit of Ice',
                'original_title' => 'Kestrel Ridge: Summit of Ice',
                'release_date' => '2020-01-01',
                'overview' => 'First candidate.',
            ]],
            'Kestrel Ridge' => [[
                'tmdb_id' => 707,
                'title' => 'Kestrel Ridge',
                'original_title' => 'Kestrel Ridge',
                'release_date' => '2020-01-01',
                'overview' => 'Same identity but non-compound base response.',
            ]],
        ],
    );
    $mismatchedCompoundProgramme = ['title' => 'Kestrel Ridge - A Winter Chronicle'];
    $mismatchedCompoundCache = [];
    enrich($plugin, $method, $mismatchedCompoundProgramme, $mismatchedCompoundTmdb, $mismatchedCompoundCache);
    assertSameValue(null, $mismatchedCompoundProgramme['icon'] ?? null, 'A base-only same-ID response must not bypass compound-shape confirmation.');
    assertSameValue(0, $mismatchedCompoundTmdb->movieDetailsRequests, 'A non-compound base confirmation must not load details.');

    $literalClassicsDetails = normalizedTvDetailsFixture(
        703,
        'Fictional Archive Classics',
        'An exact synthetic TMDB title whose final word is Classics.',
        backdropUrl: 'https://image.tmdb.org/t/p/original/fictional-archive-classics.jpg',
    );
    $literalClassicsTmdb = new CandidateTmdbService(
        tvCandidates: [[
            'tmdb_id' => 703,
            'name' => 'Fictional Archive Classics',
            'original_name' => 'Fictional Archive Classics',
            'first_air_date' => '2021-01-01',
            'overview' => 'An exact synthetic TMDB title whose final word is Classics.',
        ]],
        tvDetails: [703 => $literalClassicsDetails],
    );
    $literalClassicsProgramme = ['title' => 'Fictional Archive Classics'];
    $literalClassicsCache = [];
    enrich($plugin, $method, $literalClassicsProgramme, $literalClassicsTmdb, $literalClassicsCache);
    assertSameValue('https://image.tmdb.org/t/p/original/fictional-archive-classics.jpg', $literalClassicsProgramme['icon'] ?? null, 'An exact TMDB title ending in Classics must win before the generic base fallback.');
    assertSameValue([1, 1], [$literalClassicsTmdb->tvCandidateSearches, $literalClassicsTmdb->movieCandidateSearches], 'An exact Classics title must stop after the full-title candidate lookup.');
    assertSameValue(['Fictional Archive Classics'], $literalClassicsTmdb->tvQueries, 'An exact Classics title must use only the full TV query.');
    assertSameValue(['Fictional Archive Classics'], $literalClassicsTmdb->movieQueries, 'An exact Classics title must use only the full movie query.');

    $rankedTmdb = new CandidateTmdbService(
        tvCandidates: [
            ['tmdb_id' => 601, 'name' => 'Unrelated Result', 'original_name' => 'Unrelated Result', 'first_air_date' => '2018-01-01', 'overview' => 'No shared evidence.'],
            ['tmdb_id' => 602, 'name' => 'Ranked Target', 'original_name' => 'Ranked Target', 'first_air_date' => '2024-01-01', 'overview' => 'The correct synthetic result.'],
        ],
        movieCandidates: [
            ['tmdb_id' => 603, 'title' => 'Different Film', 'original_title' => 'Different Film', 'release_date' => '2024-01-01', 'overview' => 'No shared evidence.'],
        ],
        tvDetails: [602 => normalizedTvDetailsFixture(
            602,
            'Ranked Target',
            'The correct synthetic result.',
            backdropUrl: 'https://image.tmdb.org/t/p/original/ranked-target.jpg',
        )],
    );
    $rankedWinner = validatedSearch($plugin, $searchMethod, $rankedTmdb, 'Ranked Target', null, 2024);
    assertSameValue(602, $rankedWinner['tmdb_id'] ?? null, 'A correct candidate behind rank one should win global identity validation.');
    assertSameValue([10], $rankedTmdb->tvLimits, 'TV candidate lookup should request at most ten results.');
    assertSameValue([10], $rankedTmdb->movieLimits, 'Movie candidate lookup should request at most ten results.');
    assertSameValue(1, $rankedTmdb->tvDetailsRequests, 'Only the validated TV winner should load details.');
    assertSameValue(0, $rankedTmdb->movieDetailsRequests, 'Losing movie candidates must not load details.');
    assertSameValue(0, $rankedTmdb->tvAlternativeRequests + $rankedTmdb->movieAlternativeRequests, 'Candidate validation must not load alternative titles.');

    $deepRankCandidates = [];
    foreach (range(1, 5) as $index) {
        $deepRankCandidates[] = [
            'tmdb_id' => 620 + $index,
            'name' => 'Unrelated Result '.$index,
            'original_name' => 'Unrelated Result '.$index,
            'first_air_date' => '2024-01-01',
            'overview' => 'No shared evidence.',
        ];
    }
    $deepRankCandidates[] = [
        'tmdb_id' => 630,
        'name' => 'Deep Ranked Target',
        'original_name' => 'Deep Ranked Target',
        'first_air_date' => '2024-01-01',
        'overview' => 'The correct synthetic result beyond the old cutoff.',
    ];
    $deepRankTmdb = new CandidateTmdbService(
        tvCandidates: $deepRankCandidates,
        tvDetails: [630 => normalizedTvDetailsFixture(630, 'Deep Ranked Target')],
    );
    assertSameValue(
        630,
        validatedSearch($plugin, $searchMethod, $deepRankTmdb, 'Deep Ranked Target', 'tv', 2024)['tmdb_id'] ?? null,
        'A correct provider candidate just beyond the old five-result cutoff must remain reachable within the host maximum of ten.'
    );
    assertSameValue([10], $deepRankTmdb->tvLimits, 'Expanded retrieval must remain one bounded provider request.');

    $globalTmdb = new CandidateTmdbService(
        tvCandidates: [[
            'tmdb_id' => 611,
            'name' => 'Global Choice',
            'original_name' => 'Global Choice',
            'first_air_date' => '2010-01-01',
            'overview' => 'An older synthetic series.',
        ]],
        movieCandidates: [[
            'tmdb_id' => 612,
            'title' => 'Global Choice',
            'original_title' => 'Global Choice',
            'release_date' => '2024-01-01',
            'overview' => 'The matching synthetic movie.',
        ]],
        movieDetails: [612 => normalizedMovieDetailsFixture(
            612,
            'Global Choice',
            'The matching synthetic movie.',
            backdropUrl: 'https://image.tmdb.org/t/p/original/global-movie.jpg',
        )],
    );
    $globalWinner = validatedSearch($plugin, $searchMethod, $globalTmdb, 'Global Choice', null, 2024);
    assertSameValue([612, 'movie'], [$globalWinner['tmdb_id'] ?? null, $globalWinner['_media_type'] ?? null], 'TV and movie candidates should compete in one global ranking.');
    assertSameValue([0, 1], [$globalTmdb->tvDetailsRequests, $globalTmdb->movieDetailsRequests], 'Only the global movie winner should load details.');

    $forcedTmdb = new CandidateTmdbService(
        tvCandidates: [[
            'tmdb_id' => 621,
            'name' => 'Forced Series',
            'original_name' => 'Forced Series',
            'first_air_date' => '2022-01-01',
            'overview' => 'A synthetic episodic series.',
        ]],
        movieCandidates: [[
            'tmdb_id' => 622,
            'title' => 'Forced Series',
            'original_title' => 'Forced Series',
            'release_date' => '2022-01-01',
            'overview' => 'A synthetic movie.',
        ]],
        tvDetails: [621 => normalizedTvDetailsFixture(
            621,
            'Forced Series',
            'A synthetic episodic series.',
        )],
    );
    $forcedWinner = validatedSearch($plugin, $searchMethod, $forcedTmdb, 'Forced Series', 'tv', 2022);
    assertSameValue(621, $forcedWinner['tmdb_id'] ?? null, 'Forced TV validation should select from TV candidates.');
    assertSameValue([1, 0], [$forcedTmdb->tvCandidateSearches, $forcedTmdb->movieCandidateSearches], 'Forced TV validation must not request movie candidates.');

    foreach ([
        'mismatched native ID' => normalizedTvDetailsFixture(
            702,
            'Details Identity',
            'The selected bounded candidate.',
            backdropUrl: 'https://image.tmdb.org/t/p/original/wrong-id.jpg',
        ),
        'mismatched media type' => array_merge(
            normalizedTvDetailsFixture(
                701,
                'Details Identity',
                'The selected bounded candidate.',
                backdropUrl: 'https://image.tmdb.org/t/p/original/wrong-type.jpg',
            ),
            ['_media_type' => 'movie']
        ),
    ] as $label => $invalidWinnerDetails) {
        $invalidWinnerTmdb = new CandidateTmdbService(
            tvCandidates: [[
                'tmdb_id' => 701,
                'name' => 'Details Identity',
                'original_name' => 'Details Identity',
                'first_air_date' => '2024-01-01',
                'overview' => 'The selected bounded candidate.',
            ]],
            tvDetails: [701 => $invalidWinnerDetails],
        );
        assertSameValue(
            null,
            validatedSearch($plugin, $searchMethod, $invalidWinnerTmdb, 'Details Identity', 'tv', 2024),
            'Bounded candidate '.$label.' details must fail closed.'
        );
        assertSameValue(1, $invalidWinnerTmdb->tvDetailsRequests, 'Bounded candidate '.$label.' must make exactly one details request.');
    }

    $cacheGuardService = static fn (bool $throwOnCandidates = false): CandidateTmdbService => new CandidateTmdbService(
        tvCandidates: [[
            'tmdb_id' => 711,
            'name' => 'Cache Guard Series',
            'original_name' => 'Cache Guard Series',
            'first_air_date' => '2024-01-01',
            'overview' => 'A bounded cache guard series.',
        ]],
        tvDetails: [711 => normalizedTvDetailsFixture(
            711,
            'Cache Guard Series',
            'A bounded cache guard series.',
            backdropUrl: 'https://image.tmdb.org/t/p/original/cache-guard.jpg',
        )],
        throwOnTvCandidates: $throwOnCandidates,
    );
    $cacheGuardProgramme = ['title' => 'Cache Guard Series', 'episode_num' => '0.0.'];
    $cacheGuardSeed = $cacheGuardProgramme;
    $cacheGuardCache = [];
    enrich($plugin, $method, $cacheGuardSeed, $cacheGuardService(), $cacheGuardCache);
    $cacheGuardKey = array_key_first($cacheGuardCache);
    assertSameValue(true, is_string($cacheGuardKey), 'A valid bounded lookup should persist its full cache key.');

    $maliciousCacheEntry = array_merge(
        normalizedTvDetailsFixture(
            777,
            'Cache Guard Series',
            'A poisoned persisted cache entry.',
            backdropUrl: 'https://attacker.invalid/cache-poison.jpg',
        ),
        ['_media_type' => 'tv']
    );
    $cacheGuardCache[$cacheGuardKey] = $maliciousCacheEntry;
    $cacheGuardReplay = $cacheGuardProgramme;
    $cacheGuardRepairTmdb = $cacheGuardService();
    $cacheGuardRepairResult = enrich($plugin, $method, $cacheGuardReplay, $cacheGuardRepairTmdb, $cacheGuardCache);
    assertSameValue(false, $cacheGuardRepairResult['cache_hit'] ?? null, 'Malformed generic cache data must not count as a cache hit.');
    assertSameValue('https://image.tmdb.org/t/p/original/cache-guard.jpg', $cacheGuardReplay['icon'] ?? null, 'Malformed generic cache data must reload the bounded validated identity.');
    assertSameValue([1, 1], [$cacheGuardRepairTmdb->tvCandidateSearches, $cacheGuardRepairTmdb->movieCandidateSearches], 'Malformed generic cache data must perform at most one bounded lookup per media type.');
    assertSameValue(711, $cacheGuardCache[$cacheGuardKey]['tmdb_id'] ?? null, 'A repaired generic cache entry must persist the validated native identity.');

    $cacheGuardCache[$cacheGuardKey] = $maliciousCacheEntry;
    $cacheGuardFailure = $cacheGuardProgramme;
    $cacheGuardFailureBefore = $cacheGuardFailure;
    enrich($plugin, $method, $cacheGuardFailure, $cacheGuardService(true), $cacheGuardCache);
    assertSameValue($cacheGuardFailureBefore, $cacheGuardFailure, 'Malformed generic cache data must fail closed when bounded reload fails.');
    assertSameValue(false, array_key_exists($cacheGuardKey, $cacheGuardCache), 'Malformed generic cache data must not remain persisted after bounded reload fails.');

    $persistedCache = [
        '__language' => 'de-DE',
        'full' => $maliciousCacheEntry,
        'base' => array_merge($maliciousCacheEntry, ['_runtime_trusted_legacy' => true]),
        'series' => ['_media_type' => 'movie', 'tmdb_id' => 0],
        'valid' => array_merge(
            normalizedTvDetailsFixture(711, 'Cache Guard Series', 'A bounded cache guard series.'),
            ['_media_type' => 'tv']
        ),
    ];
    $sanitizeTmdbCacheMethod->invokeArgs($plugin, [&$persistedCache]);
    assertSameValue(
        ['__language', 'valid'],
        array_keys($persistedCache),
        'Persisted full, base, and series cache entries must all use the exact normalized schema.'
    );

    $thresholdTmdb = new CandidateTmdbService(tvCandidates: [[
        'tmdb_id' => 631,
        'name' => 'Unrelated Name',
        'original_name' => 'Unrelated Name',
        'first_air_date' => '2024-01-01',
        'overview' => 'No useful evidence.',
    ]]);
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $thresholdTmdb, 'Threshold Target', 'tv', 2024), 'A candidate below identity threshold should abstain.');
    assertSameValue(0, $thresholdTmdb->tvDetailsRequests, 'Threshold misses must not load details.');

    $marginTmdb = new CandidateTmdbService(tvCandidates: [
        ['tmdb_id' => 641, 'name' => 'Margin Target', 'original_name' => 'Margin Target', 'first_air_date' => '2024-01-01', 'overview' => 'No overlap.'],
        ['tmdb_id' => 642, 'name' => 'Margin Target', 'original_name' => 'Margin Target', 'first_air_date' => '2023-01-01', 'overview' => 'Shared alpha evidence.'],
    ]);
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $marginTmdb, 'Margin Target', 'tv', 2024, 'Shared alpha description.'), 'An insufficient winner margin should abstain.');
    assertSameValue(0, $marginTmdb->tvDetailsRequests, 'Margin abstention must not load candidate details.');

    // XMLTV <programme><date> is projected by the host as generic production_year.
    // It may be an episode/programme date, not a series debut. Even a syntactically
    // valid value must therefore not select either same-title TV candidate.
    $ambiguousSeriesCandidates = [
        ['tmdb_id' => 681, 'name' => 'Twin Horizon', 'original_name' => 'Twin Horizon', 'first_air_date' => '2007-01-01', 'overview' => 'An earlier synthetic series.'],
        ['tmdb_id' => 682, 'name' => 'Twin Horizon', 'original_name' => 'Twin Horizon', 'first_air_date' => '2018-01-01', 'overview' => 'A later synthetic series.'],
    ];
    $episodicProductionYearTmdb = new CandidateTmdbService(tvCandidates: $ambiguousSeriesCandidates);
    $episodicProductionYearProgramme = [
        'title' => 'Twin Horizon',
        'episode_num' => '0.4.',
        'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.4.']],
        'production_year' => 2018,
    ];
    $episodicProductionYearBefore = $episodicProductionYearProgramme;
    $episodicProductionYearCache = [];
    enrich($plugin, $method, $episodicProductionYearProgramme, $episodicProductionYearTmdb, $episodicProductionYearCache);
    assertSameValue($episodicProductionYearBefore, $episodicProductionYearProgramme, 'An episodic generic production_year must not be treated as a TV series first-air year.');
    assertSameValue([0, 0], [$episodicProductionYearTmdb->tvDetailsRequests, $episodicProductionYearTmdb->movieDetailsRequests], 'An episodic generic production_year tie must abstain without requesting details.');

    foreach ([2018.0, '2018.0', ['2018'], 9999] as $untrustedProductionYear) {
        $maliciousYearTmdb = new CandidateTmdbService(tvCandidates: $ambiguousSeriesCandidates);
        $maliciousYearProgramme = ['title' => 'Twin Horizon', 'episode_num' => '0.0', 'production_year' => $untrustedProductionYear, 'provider_year' => 2018];
        $maliciousYearBefore = $maliciousYearProgramme;
        $maliciousYearCache = [];
        enrich($plugin, $method, $maliciousYearProgramme, $maliciousYearTmdb, $maliciousYearCache);
        assertSameValue($maliciousYearBefore, $maliciousYearProgramme, 'Malformed or unknown source year fields must not break a same-title identity tie.');
        assertSameValue([0, 0], [$maliciousYearTmdb->tvDetailsRequests, $maliciousYearTmdb->movieDetailsRequests], 'Malformed or unknown source year fields must not load a candidate.');
    }

    // A typed XMLTV NS episode number and matching programme subtitle can validate
    // one otherwise tied TV candidate. The number is zero-based in XMLTV NS, so
    // 0.4. must request TMDB season 1, episode 5 rather than S00E04.
    $episodeValidatedTmdb = new CandidateTmdbService(
        tvCandidates: $ambiguousSeriesCandidates,
        tvDetails: [681 => normalizedTvDetailsFixture(
            681,
            'Twin Horizon',
            'The validated synthetic series.',
            'https://image.tmdb.org/t/p/w500/twin-horizon-poster.jpg',
            'https://image.tmdb.org/t/p/original/twin-horizon-backdrop.jpg',
        )],
        seasonDetails: [
            '681:1' => ['episodes' => [[
                'episode_number' => 5,
                'name' => 'Signal Fire',
                'overview' => 'A synthetic episode.',
            ]],],
            '682:1' => ['episodes' => []],
        ],
    );
    $episodeValidatedProgramme = [
        'title' => 'Twin Horizon',
        'subtitle' => 'Signal Fire',
        'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.4.']],
    ];
    $episodeValidatedCache = [];
    enrich($plugin, $method, $episodeValidatedProgramme, $episodeValidatedTmdb, $episodeValidatedCache);
    assertSameValue('https://image.tmdb.org/t/p/original/twin-horizon-backdrop.jpg', $episodeValidatedProgramme['icon'] ?? null, 'A unique matching typed episode resolves TV identity, without inventing poster geometry.');
    assertSameValue(1, $episodeValidatedTmdb->tvDetailsRequests, 'Only the episode-validated TV candidate may load series details.');
    assertSameValue(2, $episodeValidatedTmdb->seasonRequests, 'Episode validation must inspect every tied candidate exactly once.');
    $episodeValidatedReplay = [
        'title' => 'Twin Horizon',
        'subtitle' => 'Signal Fire',
        'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.4.']],
    ];
    $episodeValidatedReplayTmdb = new CandidateTmdbService();
    enrich($plugin, $method, $episodeValidatedReplay, $episodeValidatedReplayTmdb, $episodeValidatedCache);
    assertSameValue('https://image.tmdb.org/t/p/original/twin-horizon-backdrop.jpg', $episodeValidatedReplay['icon'] ?? null, 'An exact episode-validated replay should retain the validated artwork without inventing poster geometry.');
    assertSameValue([0, 0, 0], [$episodeValidatedReplayTmdb->tvCandidateSearches, $episodeValidatedReplayTmdb->tvDetailsRequests, $episodeValidatedReplayTmdb->seasonRequests], 'An exact episode-validated cache hit must not amplify TMDB requests.');

    // A base-title cache entry validated for S01E05 must not leak to S02E05 merely
    // because both rows have the common episode title "Pilot".
    $baseScopedCandidates = [
        ['tmdb_id' => 701, 'name' => 'Cache Scope Series', 'original_name' => 'Cache Scope Series', 'first_air_date' => '2010-01-01', 'overview' => 'First synthetic series.'],
        ['tmdb_id' => 702, 'name' => 'Cache Scope Series', 'original_name' => 'Cache Scope Series', 'first_air_date' => '2020-01-01', 'overview' => 'Second synthetic series.'],
    ];
    $baseScopedCache = [];
    $baseScopedSeedTmdb = new CandidateTmdbService(
        tvCandidates: $baseScopedCandidates,
        tvDetails: [701 => normalizedTvDetailsFixture(701, 'Cache Scope Series', 'First synthetic series.', null, 'https://image.tmdb.org/t/p/original/cache-scope-1.jpg')],
        tvCandidatesByQuery: ['Cache Scope Series - Pilot One' => []],
        seasonDetails: [
            '701:1' => ['episodes' => [['episode_number' => 5, 'name' => 'Pilot']]],
            '702:1' => ['episodes' => []],
        ],
    );
    $baseScopedSeed = [
        'title' => 'Cache Scope Series - Pilot One',
        'subtitle' => 'Pilot',
        'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.4.']],
    ];
    enrich($plugin, $method, $baseScopedSeed, $baseScopedSeedTmdb, $baseScopedCache);
    assertSameValue('https://image.tmdb.org/t/p/original/cache-scope-1.jpg', $baseScopedSeed['icon'] ?? null, 'The seed must use the base-title fallback and validate S01E05.');

    $baseScopedReplayTmdb = new CandidateTmdbService(
        tvCandidates: $baseScopedCandidates,
        tvDetails: [702 => normalizedTvDetailsFixture(702, 'Cache Scope Series', 'Second synthetic series.', null, 'https://image.tmdb.org/t/p/original/cache-scope-2.jpg')],
        tvCandidatesByQuery: ['Cache Scope Series - Pilot Two' => []],
        seasonDetails: [
            '701:2' => ['episodes' => []],
            '702:2' => ['episodes' => [['episode_number' => 5, 'name' => 'Pilot']]],
        ],
    );
    $baseScopedReplay = [
        'title' => 'Cache Scope Series - Pilot Two',
        'subtitle' => 'Pilot',
        'episode_nums' => [['system' => 'xmltv_ns', 'value' => '1.4.']],
    ];
    enrich($plugin, $method, $baseScopedReplay, $baseScopedReplayTmdb, $baseScopedCache);
    assertSameValue('https://image.tmdb.org/t/p/original/cache-scope-2.jpg', $baseScopedReplay['icon'] ?? null, 'A different season/episode must validate independently instead of reusing the S01E05 base entry.');
    assertSameValue(2, $baseScopedReplayTmdb->seasonRequests, 'A different season/episode base fallback must inspect the bounded tied candidates.');

    foreach ([['Array'], (object) ['subtitle' => 'Array']] as $invalidSubtitle) {
        $invalidSubtitleTmdb = new CandidateTmdbService(
            tvCandidates: $ambiguousSeriesCandidates,
            seasonDetails: [
                '681:1' => ['episodes' => [['episode_number' => 5, 'name' => 'Array']]],
                '682:1' => ['episodes' => []],
            ],
        );
        $invalidSubtitleProgramme = [
            'title' => 'Twin Horizon',
            'subtitle' => $invalidSubtitle,
            'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.4.']],
        ];
        $invalidSubtitleBefore = $invalidSubtitleProgramme;
        $invalidSubtitleCache = [];
        enrich($plugin, $method, $invalidSubtitleProgramme, $invalidSubtitleTmdb, $invalidSubtitleCache);
        assertSameValue($invalidSubtitleBefore, $invalidSubtitleProgramme, 'Untyped subtitle evidence must not select a tempting TMDB episode identity.');
        assertSameValue([0, 0, 0], [$invalidSubtitleTmdb->tvDetailsRequests, $invalidSubtitleTmdb->movieDetailsRequests, $invalidSubtitleTmdb->seasonRequests], 'Untyped subtitle evidence must not request candidate details or season data.');
    }

    foreach ([
        'ambiguous episode title' => [
            '681:1' => ['episodes' => [['episode_number' => 5, 'name' => 'Signal Fire']]],
            '682:1' => ['episodes' => [['episode_number' => 5, 'name' => 'Signal Fire']]],
        ],
        'contradictory episode title' => [
            '681:1' => ['episodes' => [['episode_number' => 5, 'name' => 'Different Episode']]],
            '682:1' => ['episodes' => [],],
        ],
    ] as $label => $seasonDetails) {
        $episodeAbstentionTmdb = new CandidateTmdbService(
            tvCandidates: $ambiguousSeriesCandidates,
            seasonDetails: $seasonDetails,
        );
        $episodeAbstentionProgramme = $episodeValidatedProgramme;
        $episodeAbstentionBefore = $episodeAbstentionProgramme;
        $episodeAbstentionCache = [];
        enrich($plugin, $method, $episodeAbstentionProgramme, $episodeAbstentionTmdb, $episodeAbstentionCache);
        assertSameValue($episodeAbstentionBefore, $episodeAbstentionProgramme, "A {$label} must leave the programme unchanged.");
        assertSameValue(0, $episodeAbstentionTmdb->tvDetailsRequests, "A {$label} must not load series details.");
    }
    $episodeNetworkTmdb = new CandidateTmdbService(
        tvCandidates: $ambiguousSeriesCandidates,
        throwOnSeasonDetails: true,
    );
    $episodeNetworkProgramme = $episodeValidatedProgramme;
    $episodeNetworkBefore = $episodeNetworkProgramme;
    $episodeNetworkCache = [];
    enrich($plugin, $method, $episodeNetworkProgramme, $episodeNetworkTmdb, $episodeNetworkCache);
    assertSameValue($episodeNetworkBefore, $episodeNetworkProgramme, 'A season lookup failure must fail closed without a candidate details request.');
    assertSameValue(0, $episodeNetworkTmdb->tvDetailsRequests, 'A season lookup failure must not load series details.');

    // The supported facade returns null for 404s and request failures. A positive
    // episode-title match cannot select a series while any tied competitor remains
    // uninspectable, because null is not proof that the competitor lacks the episode.
    $episodeNullSeasonTmdb = new CandidateTmdbService(
        tvCandidates: $ambiguousSeriesCandidates,
        seasonDetails: [
            '681:1' => ['episodes' => [['episode_number' => 5, 'name' => 'Signal Fire']]],
            // Candidate 682 intentionally has no entry and therefore returns null.
        ],
    );
    $episodeNullSeasonProgramme = $episodeValidatedProgramme;
    $episodeNullSeasonBefore = $episodeNullSeasonProgramme;
    $episodeNullSeasonCache = [];
    enrich($plugin, $method, $episodeNullSeasonProgramme, $episodeNullSeasonTmdb, $episodeNullSeasonCache);
    assertSameValue($episodeNullSeasonBefore, $episodeNullSeasonProgramme, 'A null competing season response must leave an otherwise matching episode unchanged.');
    assertSameValue(0, $episodeNullSeasonTmdb->tvDetailsRequests, 'A null competing season response must not load candidate details.');
    assertSameValue(2, $episodeNullSeasonTmdb->seasonRequests, 'A null competing season response must be observed for every tied candidate before abstaining.');

    $verifiedMissingSeasonTmdb = new CandidateTmdbService(
        tvCandidates: $ambiguousSeriesCandidates,
        tvDetails: [681 => normalizedTvDetailsFixture(
            681,
            'Twin Horizon',
            'The season-compatible synthetic series.',
            'https://image.tmdb.org/t/p/w500/twin-horizon-poster.jpg',
            'https://image.tmdb.org/t/p/original/twin-horizon-backdrop.jpg',
        )],
        seasonResults: [
            '681:1' => ['status' => 'found', 'payload' => [
                'tmdb_id' => 9101,
                'season_number' => 1,
                'episodes' => [['episode_number' => 5, 'name' => 'Provider Numbering Differs']],
            ]],
            '682:1' => ['status' => 'not_found'],
        ],
    );
    $verifiedMissingSeasonProgramme = $episodeValidatedProgramme;
    $verifiedMissingSeasonCache = [];
    enrich($plugin, $method, $verifiedMissingSeasonProgramme, $verifiedMissingSeasonTmdb, $verifiedMissingSeasonCache);
    assertSameValue('https://image.tmdb.org/t/p/original/twin-horizon-backdrop.jpg', $verifiedMissingSeasonProgramme['icon'] ?? null, 'A verified missing competing season may resolve one exact-title season-compatible series despite provider episode-number drift.');
    assertSameValue(false, in_array('poster', array_column($verifiedMissingSeasonProgramme['images'] ?? [], 'type'), true), 'A safely resolved series still cannot invent poster geometry from a details URL.');

    foreach ([
        'provider error' => ['status' => 'error'],
        'malformed status' => ['status' => 'not-found'],
        'not-found with payload' => ['status' => 'not_found', 'payload' => []],
        'wrong numbered found payload' => ['status' => 'found', 'payload' => ['season_number' => 2, 'episodes' => []]],
    ] as $label => $uncertainResult) {
        $uncertainSeasonTmdb = new CandidateTmdbService(
            tvCandidates: $ambiguousSeriesCandidates,
            seasonResults: [
                '681:1' => ['status' => 'found', 'payload' => [
                    'tmdb_id' => 9101,
                    'season_number' => 1,
                    'episodes' => [['episode_number' => 5, 'name' => 'Signal Fire']],
                ]],
                '682:1' => $uncertainResult,
            ],
        );
        $uncertainSeasonProgramme = $episodeValidatedProgramme;
        $uncertainSeasonBefore = $uncertainSeasonProgramme;
        $uncertainSeasonCache = [];
        enrich($plugin, $method, $uncertainSeasonProgramme, $uncertainSeasonTmdb, $uncertainSeasonCache);
        assertSameValue($uncertainSeasonBefore, $uncertainSeasonProgramme, "A {$label} season result must remain fail-closed.");
    }

    // A structurally invalid target episode on a tied competitor is likewise not
    // evidence that the competitor lacks the programme. It must not promote the
    // other positive subtitle match to a trusted series identity.
    $episodeMalformedEntryTmdb = new CandidateTmdbService(
        tvCandidates: $ambiguousSeriesCandidates,
        seasonDetails: [
            '681:1' => ['episodes' => [['episode_number' => 5, 'name' => 'Signal Fire']]],
            '682:1' => ['episodes' => [['episode_number' => 5, 'name' => ['Signal Fire']]]],
        ],
    );
    $episodeMalformedEntryProgramme = $episodeValidatedProgramme;
    $episodeMalformedEntryBefore = $episodeMalformedEntryProgramme;
    $episodeMalformedEntryCache = [];
    enrich($plugin, $method, $episodeMalformedEntryProgramme, $episodeMalformedEntryTmdb, $episodeMalformedEntryCache);
    assertSameValue($episodeMalformedEntryBefore, $episodeMalformedEntryProgramme, 'A malformed tied competitor episode must leave an otherwise matching episode unchanged.');
    assertSameValue(0, $episodeMalformedEntryTmdb->tvDetailsRequests, 'A malformed tied competitor episode must not load candidate details.');
    assertSameValue(2, $episodeMalformedEntryTmdb->seasonRequests, 'A malformed tied competitor episode must be checked before abstaining.');

    // Every entry for the requested episode is identity evidence. A duplicate must
    // therefore be fully inspectable and normalized consistently before a candidate
    // can be selected; a first matching entry cannot decide the result on its own.
    $duplicateEpisodeDetails = normalizedTvDetailsFixture(
        681,
        'Twin Horizon',
        'The validated synthetic series.',
        null,
        'https://image.tmdb.org/t/p/original/twin-horizon-duplicate.jpg',
    );
    $duplicateEpisodeCases = [
        'malformed duplicate after matching target' => [
            'episodes' => [
                ['episode_number' => 5, 'name' => 'Signal Fire'],
                ['episode_number' => 5, 'name' => ['Signal Fire']],
            ],
            'expectedIcon' => null,
        ],
        'malformed duplicate before matching target' => [
            'episodes' => [
                ['episode_number' => 5, 'name' => ['Signal Fire']],
                ['episode_number' => 5, 'name' => 'Signal Fire'],
            ],
            'expectedIcon' => null,
        ],
        'conflicting valid duplicates with matching target first' => [
            'episodes' => [
                ['episode_number' => 5, 'name' => 'Signal Fire'],
                ['episode_number' => 5, 'name' => 'Different Signal'],
            ],
            'expectedIcon' => null,
        ],
        'conflicting valid duplicates with matching target last' => [
            'episodes' => [
                ['episode_number' => 5, 'name' => 'Different Signal'],
                ['episode_number' => 5, 'name' => 'Signal Fire'],
            ],
            'expectedIcon' => null,
        ],
        // Explicit policy: repeated structurally valid entries with one normalized
        // title are consistent evidence and are equivalent to one such entry.
        'consistent valid duplicates' => [
            'episodes' => [
                ['episode_number' => 5, 'name' => 'Signal Fire'],
                ['episode_number' => 5, 'name' => ' signal-fire '],
            ],
            'expectedIcon' => 'https://image.tmdb.org/t/p/original/twin-horizon-duplicate.jpg',
        ],
        'valid unique match control' => [
            'episodes' => [
                ['episode_number' => 5, 'name' => 'Signal Fire'],
            ],
            'expectedIcon' => 'https://image.tmdb.org/t/p/original/twin-horizon-duplicate.jpg',
        ],
    ];
    foreach ($duplicateEpisodeCases as $label => $case) {
        $duplicateEpisodeTmdb = new CandidateTmdbService(
            tvCandidates: $ambiguousSeriesCandidates,
            tvDetails: [681 => $duplicateEpisodeDetails],
            seasonDetails: [
                '681:1' => ['episodes' => $case['episodes']],
                '682:1' => ['episodes' => []],
            ],
        );
        $duplicateEpisodeProgramme = [
            'title' => 'Twin Horizon',
            'subtitle' => 'Signal Fire',
            'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.4.']],
        ];
        $duplicateEpisodeBefore = $duplicateEpisodeProgramme;
        $duplicateEpisodeCache = [];
        enrich($plugin, $method, $duplicateEpisodeProgramme, $duplicateEpisodeTmdb, $duplicateEpisodeCache);
        assertSameValue($case['expectedIcon'], $duplicateEpisodeProgramme['icon'] ?? null, "A {$label} must have the declared identity result.");
        assertTrueValue(
            $duplicateEpisodeTmdb->seasonRequests >= 1 && $duplicateEpisodeTmdb->seasonRequests <= 2,
            "A {$label} must use bounded season reads."
        );
        if ($case['expectedIcon'] === null) {
            assertSameValue($duplicateEpisodeBefore, $duplicateEpisodeProgramme, "A {$label} must leave the programme unchanged.");
            assertSameValue(0, $duplicateEpisodeTmdb->tvDetailsRequests, "A {$label} must not load selected details.");
        } else {
            assertSameValue(1, $duplicateEpisodeTmdb->tvDetailsRequests, "A {$label} must load only the selected details.");
        }
    }

    $malformedTmdb = new CandidateTmdbService(tvCandidates: [
        ['tmdb_id' => 651, 'name' => 'Malformed Target', 'original_name' => 'Malformed Target', 'first_air_date' => '2024-01-01', 'overview' => 'Valid candidate.'],
        ['name' => 'Missing Identity'],
    ]);
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $malformedTmdb, 'Malformed Target', 'tv', 2024), 'A malformed raw candidate should make validation abstain safely.');
    assertSameValue(0, $malformedTmdb->tvDetailsRequests, 'Malformed candidate abstention must not load details.');

    $invalidRawCandidateIds = [
        'positive integral float' => 123.0,
        'fractional float' => 1.5,
        'fractional numeric string' => '1.5',
        'exponent numeric string' => '1e3',
        'integer numeric string' => '123',
        'null' => null,
        'true' => true,
        'false' => false,
        'array' => [],
        'object' => (object) ['id' => 123],
        'zero' => 0,
        'negative integer' => -123,
    ];
    foreach ($invalidRawCandidateIds as $label => $invalidId) {
        $invalidIdTmdb = new CandidateTmdbService(
            tvCandidates: [[
                'tmdb_id' => $invalidId,
                'name' => 'Invalid Identity',
                'original_name' => 'Invalid Identity',
                'first_air_date' => '2024-01-01',
                'overview' => 'A candidate with an invalid raw identity.',
            ]],
            tvDetails: [
                1 => ['backdrop_url' => 'https://fixture.invalid/invalid-1.jpg'],
                123 => ['backdrop_url' => 'https://fixture.invalid/invalid-123.jpg'],
                1000 => ['backdrop_url' => 'https://fixture.invalid/invalid-1000.jpg'],
            ],
        );
        $invalidIdProgramme = ['title' => 'Invalid Identity', 'episode_num' => '0.0'];
        $invalidIdBefore = $invalidIdProgramme;
        $invalidIdCache = [];

        enrich($plugin, $method, $invalidIdProgramme, $invalidIdTmdb, $invalidIdCache);

        assertSameValue(0, $invalidIdTmdb->tvDetailsRequests, ucfirst($label).' raw candidate ID must not trigger a details request.');
        assertSameValue($invalidIdBefore, $invalidIdProgramme, ucfirst($label).' raw candidate ID must not modify programme data.');
        assertSameValue([], $invalidIdCache, ucfirst($label).' raw candidate ID must not write a TMDB cache entry.');
    }

    $errorTmdb = new CandidateTmdbService(throwOnTvCandidates: true);
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $errorTmdb, 'Error Target', 'tv', 2024), 'A candidate-method error should abstain without escaping.');

    $missingDetailsCandidates = [[
        'tmdb_id' => 671,
        'name' => 'Missing Details Identity',
        'original_name' => 'Missing Details Identity',
        'first_air_date' => '2024-01-01',
        'overview' => 'A synthetic identity whose details are unavailable.',
    ]];
    $missingDetailsTmdb = new CandidateTmdbService(tvCandidates: $missingDetailsCandidates);
    assertSameValue(
        null,
        validatedSearch($plugin, $searchMethod, $missingDetailsTmdb, 'Missing Details Identity', 'tv', 2024),
        'A validated bounded-candidate winner with missing details should fail closed.'
    );
    assertSameValue(1, $missingDetailsTmdb->tvDetailsRequests, 'The validated winner should make exactly one details request.');

    $missingDetailsEnrichmentTmdb = new CandidateTmdbService(tvCandidates: $missingDetailsCandidates);
    $missingDetailsProgramme = ['title' => 'Missing Details Identity'];
    $missingDetailsBefore = $missingDetailsProgramme;
    $missingDetailsCache = [];
    enrich($plugin, $method, $missingDetailsProgramme, $missingDetailsEnrichmentTmdb, $missingDetailsCache);
    assertSameValue($missingDetailsBefore, $missingDetailsProgramme, 'Missing winner details should not modify programme data.');
    assertSameValue([], $missingDetailsCache, 'Missing winner details should not write a TMDB cache entry.');
    assertSameValue(1, $missingDetailsEnrichmentTmdb->tvDetailsRequests, 'Normal enrichment should request only the validated winner details.');

    $legacyTmdb = new TmdbService('long-walk');
    $legacyWinner = validatedSearch(
        $plugin,
        $searchMethod,
        $legacyTmdb,
        'The Long Walk',
        null,
        2025,
        'Bei einem Todesmarsch muss eine Gruppe junger Männer immer weitergehen.',
    );
    assertSameValue([200, 'movie'], [$legacyWinner['tmdb_id'] ?? null, $legacyWinner['_media_type'] ?? null], 'An older host without candidate methods should retain one-result fallback selection.');

    $abstentionTmdb = new CandidateTmdbService(
        tvCandidates: [[
            'tmdb_id' => 661,
            'name' => 'Balanced Identity',
            'original_name' => 'Balanced Identity',
            'first_air_date' => '',
            'overview' => 'A synthetic TV identity.',
        ]],
        movieCandidates: [[
            'tmdb_id' => 662,
            'title' => 'Balanced Identity',
            'original_title' => 'Balanced Identity',
            'release_date' => '',
            'overview' => 'A synthetic movie identity.',
        ]],
    );
    $abstentionProgramme = ['title' => 'Balanced Identity'];
    $abstentionBefore = $abstentionProgramme;
    $abstentionCache = [];
    enrich($plugin, $method, $abstentionProgramme, $abstentionTmdb, $abstentionCache);
    assertSameValue($abstentionBefore, $abstentionProgramme, 'Identity abstention should not modify programme data.');
    assertSameValue([], $abstentionCache, 'Identity abstention should not write a TMDB cache entry.');
    assertSameValue(0, $abstentionTmdb->tvDetailsRequests + $abstentionTmdb->movieDetailsRequests, 'A global tie must not load any details.');

    $longWalk = [
        'title' => 'The Long Walk - Der Todesmarsch',
        'desc' => 'USA 2025. Bei einem Todesmarsch darf niemand stehen bleiben.',
        'category' => 'Movie',
        'icon' => 'https://provider.invalid/unknown.jpg',
        'images' => [
            ['url' => 'https://provider.invalid/unknown.jpg'],
            ['url' => 'https://provider.invalid/unknown.jpg'],
            ['url' => 'https://fixture.invalid/movie-backdrop.jpg', 'type' => 'backdrop', 'orient' => 'L', 'width' => 4000, 'height' => 2250],
            ['url' => 'https://provider.invalid/logo.png', 'type' => 'logo', 'orient' => 'L', 'width' => 4000, 'height' => 800],
        ],
    ];
    $longWalkCache = [];
    $longWalkTmdb = new TmdbService('long-walk');
    $longWalkResult = enrich($plugin, $method, $longWalk, $longWalkTmdb, $longWalkCache);

    assertSameValue('https://provider.invalid/unknown.jpg', $longWalk['icon'], 'Without overwrite, movie enrichment must preserve the existing Primary.');
    assertTrueValue(in_array('https://provider.invalid/unknown.jpg', array_column($longWalk['images'], 'url'), true), 'Preserved source Primary must retain its source image evidence.');
    assertTrueValue(in_array('https://provider.invalid/logo.png', array_column($longWalk['images'], 'url'), true), 'Changing Primary policy must not discard unrelated provider logos.');
    $longWalkBackdrops = array_values(array_filter($longWalk['images'], static fn (array $image): bool => ($image['type'] ?? null) === 'backdrop'));
    assertSameValue(null, $longWalkBackdrops[0]['source'] ?? null, 'Preserve must not replace source image metadata with a new TMDB competitor.');
    $longWalkSourceImages = array_values(array_filter($longWalk['images'], static fn (array $image): bool => ($image['url'] ?? null) === 'https://provider.invalid/unknown.jpg'));
    assertSameValue(null, $longWalkSourceImages[0]['type'] ?? null, 'The preserved unknown source must not be relabelled as a backdrop.');
    assertSameValue(false, in_array('https://fixture.invalid/movie-poster.jpg', array_column($longWalk['images'], 'url'), true), 'Preserve must not add a competing poster ahead of the protected unknown Primary.');
    assertTrueValue($longWalkResult['changed'], 'Artwork repair should report a changed programme.');

    $stableLongWalk = json_encode($longWalk, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    enrich($plugin, $method, $longWalk, $longWalkTmdb, $longWalkCache);
    assertSameValue(
        $stableLongWalk,
        json_encode($longWalk, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'A second enrichment pass over plugin-created records should be byte-for-byte stable.'
    );

    foreach ([['portrait', 500, 750], ['square', 750, 750]] as [$geometry, $width, $height]) {
        $conflictingArtwork = [
            'title' => 'The Long Walk - Der Todesmarsch',
            'desc' => 'USA 2025. Bei einem Todesmarsch darf niemand stehen bleiben.',
            'category' => 'Movie',
            'icon' => 'https://provider.invalid/'.$geometry.'-fanart.jpg',
            'images' => [
                [
                    'url' => 'https://provider.invalid/'.$geometry.'-fanart.jpg',
                    'type' => 'fanart',
                    'orient' => 'L',
                    'width' => $width,
                    'height' => $height,
                ],
            ],
        ];
        $conflictingCache = [];
        $conflictingTmdb = new TmdbService('long-walk');
        enrich($plugin, $method, $conflictingArtwork, $conflictingTmdb, $conflictingCache);

        assertSameValue(
            'https://provider.invalid/'.$geometry.'-fanart.jpg',
            $conflictingArtwork['icon'],
            ucfirst($geometry).' source Primary must survive without overwrite, independently of geometry validation.'
        );
        assertTrueValue(
            $conflictingTmdb->tvSearches + $conflictingTmdb->movieSearches > 0,
            ucfirst($geometry).' conflicting geometry should not retain the no-op fast path.'
        );
    }

    $illuminatiCache = [];
    $illuminatiTmdb = new TmdbService('illuminati');
    $illuminati = [
        'title' => 'Illuminati',
        'desc' => 'Thriller 2009 von Ron Howard mit Tom Hanks, Ewan McGregor und Ayelet Zurer.',
        'category' => 'Movie',
        'icon' => 'https://provider.invalid/illuminati-unknown.jpg',
    ];
    $illuminatiResult = enrich($plugin, $method, $illuminati, $illuminatiTmdb, $illuminatiCache);
    assertSameValue('https://provider.invalid/illuminati-unknown.jpg', $illuminati['icon'], 'A validated alternative-title match must preserve the existing Primary without overwrite.');
    assertSameValue(true, $illuminatiResult['provider_match'], 'Strong German alternative-title evidence should still match Angels & Demons in preserve mode.');
    assertSameValue(false, in_array('https://fixture.invalid/illuminati-poster.jpg', array_column($illuminati['images'] ?? [], 'url'), true), 'A matched identity must not bypass protected Primary artwork.');

    $weakIlluminati = [
        'title' => 'Illuminati',
        'desc' => 'Mystery thriller from 2009.',
        'category' => 'Movie',
        'icon' => 'https://provider.invalid/weak-unknown.jpg',
    ];
    $weakBefore = $weakIlluminati;
    enrich($plugin, $method, $weakIlluminati, $illuminatiTmdb, $illuminatiCache);
    assertSameValue($weakBefore, $weakIlluminati, 'Alternative-title matches without description corroboration should fail closed.');
    assertSameValue(1, count($illuminatiCache), 'Identity abstention should not persist a cache entry.');

    $sourceCache = [];
    $sourceA = ['title' => 'Global Identity'];
    enrich($plugin, $method, $sourceA, new TmdbService('identity-movie-a'), $sourceCache, [
        'epg_source_id' => 'source-a',
        'tmdb_language' => 'en-US',
    ]);
    $sourceB = ['title' => 'Global Identity'];
    $sourceBResult = enrich($plugin, $method, $sourceB, new TmdbService('identity-movie-b'), $sourceCache, [
        'epg_source_id' => 'source-b',
        'tmdb_language' => 'en-US',
    ]);
    assertSameValue('https://fixture.invalid/identity-movie-b.jpg', $sourceB['icon'] ?? null, 'Same-title records without year or description should be isolated by EPG source.');
    assertSameValue(true, $sourceBResult['lookup'], 'A different EPG source should perform its own TMDB lookup.');

    $languageCache = [];
    $english = ['title' => 'Language Identity - Episode One', 'episode_num' => '0.0'];
    enrich($plugin, $method, $english, new TmdbService('identity-tv-a'), $languageCache, [
        'epg_source_id' => 'source-a',
        'tmdb_language' => 'en-US',
    ]);
    $german = ['title' => 'Language Identity - Episode Two', 'episode_num' => '0.1'];
    $germanResult = enrich($plugin, $method, $german, new TmdbService('identity-tv-b'), $languageCache, [
        'epg_source_id' => 'source-a',
        'tmdb_language' => 'de-DE',
    ]);
    assertSameValue('https://fixture.invalid/identity-tv-b.jpg', $german['icon'] ?? null, 'Base-series records should be isolated by effective TMDB language.');
    assertSameValue(true, $germanResult['lookup'], 'A different TMDB language should perform its own lookup.');

    $tmdbIdentityCache = [];
    $tmdbIdentityA = ['title' => 'Assigned Identity - Episode One', 'episode_num' => '0.0', 'tmdb_id' => 109];
    enrich($plugin, $method, $tmdbIdentityA, new TmdbService('identity-tv-a'), $tmdbIdentityCache, [
        'epg_source_id' => 'source-a',
        'tmdb_language' => 'en-US',
    ]);
    $tmdbIdentityB = ['title' => 'Assigned Identity - Episode Two', 'episode_num' => '0.1', 'tmdb_id' => 110];
    $tmdbIdentityBResult = enrich($plugin, $method, $tmdbIdentityB, new TmdbService('identity-tv-b'), $tmdbIdentityCache, [
        'epg_source_id' => 'source-a',
        'tmdb_language' => 'en-US',
    ]);
    assertSameValue('https://fixture.invalid/identity-tv-b.jpg', $tmdbIdentityB['icon'] ?? null, 'Existing TMDB identities should keep base-series cache entries distinct.');
    assertSameValue(true, $tmdbIdentityBResult['lookup'], 'A different existing TMDB identity should perform its own lookup.');

    $episodeIdentityCache = [];
    $episodeA = ['title' => 'Episode Identity', 'episode_num' => '0.0'];
    enrich($plugin, $method, $episodeA, new TmdbService('identity-tv-a'), $episodeIdentityCache, [
        'epg_source_id' => 'source-a',
        'tmdb_language' => 'en-US',
    ]);
    $episodeB = ['title' => 'Episode Identity', 'episode_num' => '1.1'];
    $episodeBResult = enrich($plugin, $method, $episodeB, new TmdbService('identity-tv-b'), $episodeIdentityCache, [
        'epg_source_id' => 'source-a',
        'tmdb_language' => 'en-US',
    ]);
    assertSameValue('https://fixture.invalid/identity-tv-b.jpg', $episodeB['icon'] ?? null, 'Unrelated season and episode identities should not share a full-title cache entry.');
    assertSameValue(true, $episodeBResult['lookup'], 'A different season and episode identity should perform its own lookup.');

    $mediaTypeCache = [];
    $movieIdentity = ['title' => 'Media Identity'];
    enrich($plugin, $method, $movieIdentity, new TmdbService('identity-movie-a'), $mediaTypeCache, [
        'epg_source_id' => 'source-a',
        'tmdb_language' => 'en-US',
    ]);
    $tvIdentity = ['title' => 'Media Identity', 'episode_num' => '0.0'];
    $tvIdentityResult = enrich($plugin, $method, $tvIdentity, new TmdbService('identity-tv-b'), $mediaTypeCache, [
        'epg_source_id' => 'source-a',
        'tmdb_language' => 'en-US',
    ]);
    assertSameValue('https://fixture.invalid/identity-tv-b.jpg', $tvIdentity['icon'] ?? null, 'Movie and TV preferences should not share a cache entry.');
    assertSameValue(true, $tvIdentityResult['lookup'], 'A different media preference should perform its own lookup.');

    $bares = [
        'title' => 'Bares für Rares',
        'subtitle' => 'Ein außergewöhnliches Fundstück',
        'episode_num' => '0.0',
        'desc' => 'Horst Lichter begrüßt Menschen, die seltene Fundstücke und Antiquitäten von Experten schätzen lassen.',
        'category' => 'Series',
        'icon' => 'https://provider.invalid/bares-unknown.jpg',
    ];
    $baresCache = [];
    $baresTmdb = new TmdbService('bares');
    enrich($plugin, $method, $bares, $baresTmdb, $baresCache);
    assertSameValue('https://provider.invalid/bares-unknown.jpg', $bares['icon'], 'Episode evidence must not authorize replacing an existing Primary without overwrite.');
    assertSameValue(false, in_array('https://fixture.invalid/bares-poster.jpg', array_column($bares['images'] ?? [], 'url'), true), 'Preserve must not introduce a competing TV poster.');
    assertSameValue(false, in_array('https://fixture.invalid/bares-backdrop.jpg', array_column($bares['images'] ?? [], 'url'), true), 'Preserve must not introduce a competing TV backdrop ahead of the protected fallback.');
    assertSameValue(1, $baresTmdb->tvSearches, 'The exact Unicode title should resolve through the TV artwork path.');
    assertSameValue(0, $baresTmdb->movieSearches, 'Strong episodic evidence should not search movies.');

    $logoProgramme = [
        'title' => 'Bares für Rares',
        'subtitle' => 'Ein außergewöhnliches Fundstück',
        'episode_num' => '0.0',
        'desc' => 'Horst Lichter begrüßt Menschen, die seltene Fundstücke und Antiquitäten von Experten schätzen lassen.',
        'category' => 'Series',
    ];
    $logoCache = [];
    $logoImagesCache = [];
    $logoTmdb = new TmdbService('bares');
    $priorApiKey = $GLOBALS['tmdbTestSettings']->tmdb_api_key;
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = 'fixture-key';
    Http::$responses[] = new FakeHttpResponse(true, [
        'posters' => [],
        'backdrops' => [],
        'logos' => [[
            'file_path' => '/bares-logo.png',
            'aspect_ratio' => 2.5,
            'iso_639_1' => 'de',
            'vote_average' => 6.0,
        ]],
    ]);
    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });
    try {
        enrich($plugin, $method, $logoProgramme, $logoTmdb, $logoCache, imagesCache: $logoImagesCache);
    } finally {
        restore_error_handler();
        $GLOBALS['tmdbTestSettings']->tmdb_api_key = $priorApiKey;
    }
    assertTrueValue(
        in_array('https://image.tmdb.org/t/p/w500/bares-logo.png', array_column($logoProgramme['images'], 'url'), true),
        'A fresh TMDB logo must survive enrichment without being treated as reusable poster/backdrop artwork.'
    );

    $ghostsCache = [];
    $ghostsTmdb = new TmdbService('ghosts');
    foreach ([
        ['Weihnachtsgeister', 'Die Bewohner bereiten Weihnachten vor.', '1.5'],
        ['Der Fahrgeist', 'Ein Ausflug bringt die Geister durcheinander.', '1.6'],
        ['Es bleibt in der Familie', 'Ein unerwarteter Besuch sorgt für Unruhe.', '1.7'],
    ] as $index => [$episodeTitle, $description, $episodeNum]) {
        $ghosts = [
            'title' => 'Ghosts - '.$episodeTitle,
            'desc' => $description,
            'episode_num' => $episodeNum,
            'category' => 'Series',
        ];
        $ghostsResult = enrich($plugin, $method, $ghosts, $ghostsTmdb, $ghostsCache);

        assertSameValue('https://fixture.invalid/ghosts-backdrop.jpg', $ghosts['icon'] ?? null, $episodeTitle.' should reuse the validated series artwork without inventing poster geometry.');
        assertSameValue($index === 0, $ghostsResult['lookup'], $episodeTitle.' should only search TMDB when validating the shared base series.');
        assertSameValue($index > 0, $ghostsResult['cache_hit'], $episodeTitle.' should report reuse of the validated base-series cache.');
    }
    assertSameValue(2, $ghostsTmdb->tvSearches, 'Ghosts should search the full first episode title and then the base series once.');
    assertSameValue(0, $ghostsTmdb->movieSearches, 'Ghosts episode evidence should keep matching on TV.');

    $episodeStill = [
        'title' => 'Ghosts - Der Fahrgeist',
        'desc' => 'Ein Ausflug bringt die Geister durcheinander.',
        'episode_num' => '0.5.',
        'episode_nums' => [
            ['system' => 'xmltv_ns', 'value' => '0.5.'],
        ],
        'category' => 'Series',
        'icon' => 'https://fixture.invalid/ghosts-backdrop.jpg',
        'images' => [
            [
                'url' => 'https://fixture.invalid/ghosts-backdrop.jpg',
                'type' => 'backdrop',
                'orient' => 'L',
                'width' => 1920,
                'height' => 1080,
                'scope' => 'series',
            ],
            [
                'url' => 'https://image.tmdb.org/t/p/original/ghosts-s01e06.jpg',
                'type' => 'screenshot',
                'orient' => 'L',
                'width' => 1920,
                'height' => 1080,
            ],
        ],
    ];
    $episodeStillCache = [];
    $episodeSeasonCache = [];
    $episodeImagesCache = [];
    $episodeTmdb = new TmdbService('ghosts');
    enrich(
        $plugin,
        $method,
        $episodeStill,
        $episodeTmdb,
        $episodeStillCache,
        [],
        $episodeSeasonCache,
        $episodeImagesCache,
        true,
    );
    assertSameValue(
        'https://fixture.invalid/ghosts-backdrop.jpg',
        $episodeStill['icon'] ?? null,
        'A correctly matched series backdrop should remain the programme icon when an exact episode still exists.'
    );
    assertSameValue(
        ['backdrop', 'screenshot', 'backdrop'],
        array_column($episodeStill['images'] ?? [], 'type'),
        'The protected series backdrop should bracket the typed episode still without a competing poster.'
    );
    assertSameValue(null, $episodeStill['images'][1]['source'] ?? null, 'Preserve must retain the existing screenshot provenance unchanged.');
    assertSameValue(null, $episodeStill['images'][1]['scope'] ?? null, 'Preserve must not rewrite existing screenshot scope.');
    assertSameValue($episodeStill['icon'], $episodeStill['images'][array_key_last($episodeStill['images'])]['url'], 'The terminal image should duplicate the series-backdrop primary.');
    assertSameValue('backdrop', $episodeStill['images'][array_key_last($episodeStill['images'])]['type'], 'The terminal primary duplicate should retain its backdrop type.');

    $nextEpisodeStill = [
        'title' => 'Ghosts - Es bleibt in der Familie',
        'desc' => 'Ein unerwarteter Besuch sorgt für Unruhe.',
        'episode_num' => '0.6',
        'category' => 'Series',
    ];
    enrich(
        $plugin,
        $method,
        $nextEpisodeStill,
        $episodeTmdb,
        $episodeStillCache,
        [],
        $episodeSeasonCache,
        $episodeImagesCache,
        true,
    );
    assertSameValue('https://fixture.invalid/ghosts-backdrop.jpg', $nextEpisodeStill['icon'] ?? null, 'A second episode reuses matched artwork but cannot invent poster geometry.');
    assertTrueValue(
        in_array('https://image.tmdb.org/t/p/original/ghosts-s01e07.jpg', array_column($nextEpisodeStill['images'] ?? [], 'url'), true),
        'A second episode should retain its exact still as secondary artwork.'
    );
    assertSameValue(1, $episodeTmdb->seasonRequests, 'Episodes in one validated series season should safely reuse the season payload.');

    $persistedEpisodePrimary = [
        'title' => 'Ghosts - Der Fahrgeist',
        'desc' => 'Ein Ausflug bringt die Geister durcheinander.',
        'episode_num' => '0.5.',
        'category' => 'Series',
        'icon' => 'https://image.tmdb.org/t/p/original/ghosts-s01e06.jpg',
        'images' => [
            [
                'url' => 'https://image.tmdb.org/t/p/original/ghosts-s01e06.jpg',
                'type' => 'screenshot',
                'orient' => 'L',
                'width' => 1280,
                'height' => 720,
                'size' => 2,
                'source' => 'tmdb',
                'scope' => 'episode',
            ],
            [
                'url' => 'https://fixture.invalid/ghosts-backdrop.jpg',
                'type' => 'backdrop',
                'orient' => 'L',
                'width' => 1920,
                'height' => 1080,
                'size' => 1,
                'source' => 'tmdb',
                'scope' => 'series',
                'artwork_quality' => 'tmdb_vote_evidence',
            ],
        ],
    ];
    enrich(
        $plugin,
        $method,
        $persistedEpisodePrimary,
        $episodeTmdb,
        $episodeStillCache,
        [],
        $episodeSeasonCache,
        $episodeImagesCache,
        true,
    );
    assertSameValue(
        'https://image.tmdb.org/t/p/original/ghosts-s01e06.jpg',
        $persistedEpisodePrimary['icon'] ?? null,
        'Without overwrite a rerun must preserve an existing episode-still Primary.'
    );
    assertSameValue(
        $persistedEpisodePrimary['icon'],
        $persistedEpisodePrimary['images'][0]['url'] ?? null,
        'The preserved episode Primary should be the first XMLTV image.'
    );
    assertSameValue(
        $persistedEpisodePrimary['icon'],
        $persistedEpisodePrimary['images'][array_key_last($persistedEpisodePrimary['images'])]['url'] ?? null,
        'The preserved episode Primary should be the final XMLTV image.'
    );
    assertTrueValue(
        in_array('https://image.tmdb.org/t/p/original/ghosts-s01e06.jpg', array_column($persistedEpisodePrimary['images'] ?? [], 'url'), true),
        'Repairing a persisted primary should preserve the exact episode still as secondary artwork.'
    );

    $episodeWithoutStill = [
        'title' => 'Ghosts - Ohne Szenenbild',
        'desc' => 'Für diese Folge ist kein Szenenbild verfügbar.',
        'episode_num' => '0.7',
        'category' => 'Series',
    ];
    enrich(
        $plugin,
        $method,
        $episodeWithoutStill,
        $episodeTmdb,
        $episodeStillCache,
        [],
        $episodeSeasonCache,
        $episodeImagesCache,
        true,
    );
    assertSameValue('https://fixture.invalid/ghosts-backdrop.jpg', $episodeWithoutStill['icon'] ?? null, 'An episode without a still uses available series artwork, not an unqualified details poster.');
    assertSameValue(1, $episodeTmdb->seasonRequests, 'A missing episode still should reuse the cached season payload.');

    $sameNameGhostsCache = [];
    $sameNameGhostsTmdb = new TmdbService('same-name-ghosts');
    foreach ([[2019, 107], [2021, 108], [2019, 107]] as $index => [$year, $tmdbId]) {
        $sameNameGhosts = [
            'title' => 'Ghosts ('.$year.')',
            'category' => 'Series',
        ];
        $sameNameGhostsResult = enrich($plugin, $method, $sameNameGhosts, $sameNameGhostsTmdb, $sameNameGhostsCache);

        assertSameValue(
            'https://fixture.invalid/ghosts-'.$tmdbId.'-backdrop.jpg',
            $sameNameGhosts['icon'] ?? null,
            'Ghosts '.$year.' should use artwork from the series with the matching year.'
        );
        assertSameValue($index === 2, $sameNameGhostsResult['cache_hit'], 'Explicit work-year repeat must reuse only its own identity.');
        assertSameValue($index !== 2, $sameNameGhostsResult['lookup'], 'Only the first lookup for each explicit work year needs validation.');
    }

    $germanSeries = [
        'title' => 'Die Landarztpraxis',
        'subtitle' => 'Familienbande',
        'episode_num' => '1.42',
        'desc' => 'Isa kämpft in Wiesenkirchen um ihre Familie.',
        'category' => 'Series',
    ];
    $germanSeriesCache = [];
    enrich($plugin, $method, $germanSeries, new TmdbService('german-series'), $germanSeriesCache);
    assertSameValue('https://fixture.invalid/landarztpraxis-backdrop.jpg', $germanSeries['icon'] ?? null, 'An exact series title may use its artwork but cannot invent poster geometry.');

    $provider = [
        'title' => 'The Long Walk - Der Todesmarsch',
        'desc' => 'USA 2025. Bei einem Todesmarsch darf niemand stehen bleiben.',
        'category' => 'Movie',
        'icon' => 'https://provider.invalid/trusted-landscape.jpg',
        'images' => [
            [
                'url' => 'https://provider.invalid/trusted-landscape.jpg',
                'type' => 'fanart',
                'orient' => 'L',
                'width' => 1920,
                'height' => 1080,
            ],
        ],
    ];
    $providerCache = [];
    $providerTmdb = new TmdbService('long-walk');
    $providerResult = enrich($plugin, $method, $provider, $providerTmdb, $providerCache);
    assertSameValue('https://provider.invalid/trusted-landscape.jpg', $provider['icon'], 'Without overwrite, unscoped source branding must remain Primary.');
    assertTrueValue($providerTmdb->tvSearches + $providerTmdb->movieSearches > 0, 'Unscoped complete metadata should not retain the no-op fast path.');
    assertSameValue(false, $providerResult['changed'], 'Protected unscoped artwork must not gain competing artwork.');

    $scopedProvider = [
        'title' => 'Provider Programme',
        'desc' => 'Complete provider description.',
        'category' => 'Series',
        'icon' => 'https://provider.invalid/programme-landscape.jpg',
        'images' => [[
            'url' => 'https://provider.invalid/programme-landscape.jpg',
            'type' => 'fanart',
            'orient' => 'L',
            'width' => 1920,
            'height' => 1080,
            'scope' => 'programme',
        ]],
    ];
    $scopedProviderBefore = $scopedProvider;
    $scopedProviderCache = [];
    $scopedProviderTmdb = new TmdbService('none');
    $scopedProviderResult = enrich($plugin, $method, $scopedProvider, $scopedProviderTmdb, $scopedProviderCache);
    assertSameValue($scopedProviderBefore['icon'], $scopedProvider['icon'], 'Explicitly programme-scoped source artwork should remain the primary icon.');
    assertSameValue($scopedProvider['icon'], $scopedProvider['images'][0]['url'], 'Explicitly programme-scoped artwork should remain the first image.');
    assertSameValue($scopedProvider['icon'], $scopedProvider['images'][array_key_last($scopedProvider['images'])]['url'], 'Explicitly programme-scoped artwork should also be the final image.');
    assertSameValue('fanart', $scopedProvider['images'][array_key_last($scopedProvider['images'])]['type'], 'The source primary duplicate should retain its image type.');
    assertTrueValue($scopedProviderTmdb->tvSearches + $scopedProviderTmdb->movieSearches > 0, 'Explicit programme provenance should still evaluate TMDB identity.');
    assertSameValue(false, $scopedProviderResult['changed'], 'An already sole source Primary needs no redundant terminal duplicate or serialization repair.');

    $ambiguous = [
        'title' => 'Crossroads',
        'desc' => 'A 2020 drama about several lives meeting at a crossroads.',
        'category' => 'Drama',
        'icon' => 'https://provider.invalid/crossroads-unknown.jpg',
    ];
    $ambiguousBefore = $ambiguous;
    $ambiguousCache = [];
    enrich($plugin, $method, $ambiguous, new TmdbService('ambiguous'), $ambiguousCache);
    assertSameValue($ambiguousBefore, $ambiguous, 'Ambiguous TV and movie candidates should leave the programme unchanged.');

    $courtShow = [
        'title' => 'Ulrich Wetzel - Das Strafgericht',
        'subtitle' => 'Der verschwundene Ring',
        'desc' => 'Vor Gericht stehen sich widersprüchliche Aussagen gegenüber.',
        'category' => 'Series',
    ];
    $courtShowBefore = $courtShow;
    $courtShowCache = [];
    enrich($plugin, $method, $courtShow, new TmdbService('ulrich-wetzel'), $courtShowCache);
    assertSameValue($courtShowBefore, $courtShow, 'An unresolved court-show media-type tie should fail closed after full and base-title validation.');

    $boston = [
        'title' => 'Boston',
        'desc' => 'Dokumentation aus dem Jahr 2017 über den Anschlag auf den Boston-Marathon.',
        'category' => 'Documentary',
        'icon' => 'https://provider.invalid/boston-portrait.jpg',
        'images' => [[
            'url' => 'https://provider.invalid/boston-portrait.jpg',
            'type' => 'poster',
            'orient' => 'P',
            'width' => 800,
            'height' => 1200,
        ]],
    ];
    $bostonCache = [];
    enrich($plugin, $method, $boston, new TmdbService('boston'), $bostonCache);
    assertSameValue('https://provider.invalid/boston-portrait.jpg', $boston['icon'], 'An existing portrait Primary must not be replaced by landscape artwork without overwrite.');
    assertSameValue($boston['icon'], $boston['images'][0]['url'] ?? null, 'Preserved portrait Primary should remain the first images entry.');
    assertTrueValue(in_array('https://provider.invalid/boston-portrait.jpg', array_column($boston['images'], 'url'), true), 'Boston source portrait artwork should remain available after the backdrop.');

    // Regression: a source image labelled poster/orient=P but actually square
    // (or landscape) must not be trusted as a usable portrait and must not
    // suppress a confident TMDB poster lookup.
    $squarePoster = [
        'title' => 'Boston',
        'desc' => 'Dokumentation aus dem Jahr 2017 über den Anschlag auf den Boston-Marathon.',
        'category' => 'Documentary',
        'icon' => 'https://provider.invalid/boston-square-poster.jpg',
        'images' => [[
            'url' => 'https://provider.invalid/boston-square-poster.jpg',
            'type' => 'poster',
            'orient' => 'P',
            'width' => 1400,
            'height' => 1400,
            'scope' => 'programme',
        ]],
    ];
    $squarePosterCache = [];
    unset($squarePoster['icon']);
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = 'synthetic-image-key';
    Http::$responses[] = new FakeHttpResponse(true, ['posters' => [['file_path' => '/qualified-recovery.jpg', 'width' => 800, 'height' => 1200]], 'backdrops' => [], 'logos' => []]);
    enrich($plugin, $method, $squarePoster, new TmdbService('boston'), $squarePosterCache);
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = '';
    assertSameValue('https://image.tmdb.org/t/p/w500/qualified-recovery.jpg', $squarePoster['icon'], 'An empty Primary may receive a qualified portrait after rejecting square evidence.');
    $recoveredSquarePoster = array_values(array_filter($squarePoster['images'], static fn (array $image): bool => ($image['url'] ?? null) === 'https://image.tmdb.org/t/p/w500/qualified-recovery.jpg'))[0] ?? [];
    assertSameValue('poster', $recoveredSquarePoster['type'] ?? null, 'A recovered TMDB portrait must use the canonical poster role.');
    assertSameValue('P', $recoveredSquarePoster['orient'] ?? null, 'A recovered TMDB portrait must use portrait orientation.');
    assertTrueValue(($recoveredSquarePoster['width'] ?? 0) < ($recoveredSquarePoster['height'] ?? 0), 'A recovered TMDB poster must have strictly portrait geometry.');
    assertTrueValue(in_array('https://provider.invalid/boston-square-poster.jpg', array_column($squarePoster['images'], 'url'), true), 'A rejected square source poster should remain as secondary artwork.');

    // Regression: a source image labelled poster/orient=P but actually
    // landscape must also be rejected from trusted portrait use.
    $landscapePoster = [
        'title' => 'Boston',
        'desc' => 'Dokumentation aus dem Jahr 2017 über den Anschlag auf den Boston-Marathon.',
        'category' => 'Documentary',
        'icon' => 'https://provider.invalid/boston-landscape-poster.jpg',
        'images' => [[
            'url' => 'https://provider.invalid/boston-landscape-poster.jpg',
            'type' => 'poster',
            'orient' => 'P',
            'width' => 1920,
            'height' => 1080,
            'scope' => 'programme',
        ]],
    ];
    $landscapePosterCache = [];
    unset($landscapePoster['icon']);
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = 'synthetic-image-key';
    Http::$responses[] = new FakeHttpResponse(true, ['posters' => [['file_path' => '/qualified-recovery.jpg', 'width' => 800, 'height' => 1200]], 'backdrops' => [], 'logos' => []]);
    enrich($plugin, $method, $landscapePoster, new TmdbService('boston'), $landscapePosterCache);
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = '';
    assertSameValue('https://image.tmdb.org/t/p/w500/qualified-recovery.jpg', $landscapePoster['icon'], 'An empty Primary may receive a qualified portrait after rejecting landscape evidence.');
    $recoveredLandscapePoster = array_values(array_filter($landscapePoster['images'], static fn (array $image): bool => ($image['url'] ?? null) === 'https://image.tmdb.org/t/p/w500/qualified-recovery.jpg'))[0] ?? [];
    assertSameValue('poster', $recoveredLandscapePoster['type'] ?? null, 'A recovered TMDB portrait must use the canonical poster role after landscape rejection.');
    assertSameValue('P', $recoveredLandscapePoster['orient'] ?? null, 'A recovered TMDB portrait must use portrait orientation after landscape rejection.');
    assertTrueValue(($recoveredLandscapePoster['width'] ?? 0) < ($recoveredLandscapePoster['height'] ?? 0), 'A recovered TMDB poster must retain strictly portrait geometry after landscape rejection.');
    assertTrueValue(in_array('https://provider.invalid/boston-landscape-poster.jpg', array_column($landscapePoster['images'], 'url'), true), 'A rejected landscape source poster should remain as secondary artwork.');

    // Host-roundtrip regression: source/scope are not retained by the canonical
    // host image contract. A persisted 500x750 poster therefore remains trusted
    // on the next pass using only url/type/orient/width/height and must not cause
    // a TMDB lookup or any mutation.
    $hostRoundTrippedPortrait = [
        'title' => 'Boston',
        'desc' => 'Dokumentation aus dem Jahr 2017 über den Anschlag auf den Boston-Marathon.',
        'category' => 'Documentary',
        'icon' => 'https://provider.invalid/boston-host-roundtrip-poster.jpg',
        'images' => [[
            'url' => 'https://provider.invalid/boston-host-roundtrip-poster.jpg',
            'type' => 'poster',
            'orient' => 'P',
            'width' => 500,
            'height' => 750,
        ]],
    ];
    $hostRoundTrippedPortraitCache = [];
    $tmpSeason = [];
    $tmpImages = [];
    $hostRoundTrippedPortraitTmdb = new TmdbService('none');
    $hostRoundTrippedPortraitBefore = $hostRoundTrippedPortrait;
    $hostRoundTrippedPortraitResult = $method->invokeArgs($plugin, [
        &$hostRoundTrippedPortrait,
        $hostRoundTrippedPortraitTmdb,
        &$hostRoundTrippedPortraitCache,
        false,
        true,
        true,
        false,
        false,
        false,
        false,
        false,
        false,
        &$tmpSeason,
        &$tmpImages,
        [],
    ]);
    assertSameValue($hostRoundTrippedPortraitBefore, $hostRoundTrippedPortrait, 'A host-round-tripped canonical portrait poster should be left unchanged.');
    assertSameValue(false, $hostRoundTrippedPortraitResult['lookup'] ?? null, 'A host-round-tripped canonical portrait poster should not trigger a TMDB lookup.');
    assertSameValue(0, $hostRoundTrippedPortraitTmdb->tvSearches + $hostRoundTrippedPortraitTmdb->movieSearches, 'A host-round-tripped canonical portrait poster must not query TMDB again.');

    // Boundary: an invalid square source poster with poster enrichment enabled
    // must attempt TMDB recovery, but a no-match result must not invent a portrait.
    // The rejected source image remains the safe fallback.
    $noMatchPortrait = [
        'title' => 'Boston',
        'desc' => 'Dokumentation aus dem Jahr 2017 über den Anschlag auf den Boston-Marathon.',
        'category' => 'Documentary',
        'icon' => 'https://provider.invalid/boston-no-match.jpg',
        'images' => [[
            'url' => 'https://provider.invalid/boston-no-match.jpg',
            'type' => 'poster',
            'orient' => 'P',
            'width' => 1400,
            'height' => 1400,
            'scope' => 'programme',
        ]],
    ];
    $noMatchPortraitCache = [];
    $noMatchPortraitSeason = [];
    $noMatchPortraitImages = [];
    $noMatchPortraitTmdb = new TmdbService('none');
    $noMatchPortraitBefore = $noMatchPortrait;
    $method->invokeArgs($plugin, [
        &$noMatchPortrait,
        $noMatchPortraitTmdb,
        &$noMatchPortraitCache,
        false,
        true,
        true,
        true,
        false,
        false,
        false,
        false,
        false,
        &$noMatchPortraitSeason,
        &$noMatchPortraitImages,
        [],
    ]);
    assertSameValue($noMatchPortraitBefore, $noMatchPortrait, 'An invalid source poster without a TMDB match should be left unchanged.');
    assertTrueValue($noMatchPortraitTmdb->tvSearches + $noMatchPortraitTmdb->movieSearches > 0, 'An invalid source poster with enrichment enabled must attempt TMDB recovery.');
    assertTrueValue(in_array('https://provider.invalid/boston-no-match.jpg', array_column($noMatchPortrait['images'], 'url'), true), 'An invalid source poster without a TMDB match must remain as the safe fallback.');
    assertSameValue(1, count($noMatchPortrait['images']), 'An invalid source poster without a TMDB match must not fabricate a poster.');

    $posterOnly = [
        'title' => 'Poster Only',
        'desc' => 'A 2026 programme without landscape artwork.',
        'category' => 'Movie',
        'images' => [[
            'url' => 'https://provider.invalid/channel-logo.png',
            'type' => 'logo',
            'orient' => 'L',
            'width' => 2000,
            'height' => 400,
        ]],
    ];
    $posterOnlyCache = [];
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = 'fixture-key';
    Http::$responses[] = new FakeHttpResponse(true, [
        'posters' => [['file_path' => '/poster-only-qualified.jpg', 'iso_639_1' => 'de', 'width' => 1000, 'height' => 1500]],
        'backdrops' => [],
        'logos' => [],
    ]);
    enrich($plugin, $method, $posterOnly, new TmdbService('poster-only'), $posterOnlyCache);
    assertSameValue('https://image.tmdb.org/t/p/w500/poster-only-qualified.jpg', $posterOnly['icon'] ?? null, 'A qualified portrait must become Primary even without landscape artwork.');
    assertTrueValue(in_array('logo', array_column($posterOnly['images'] ?? [], 'type'), true), 'Unrelated source logos must remain available beside portrait Primary.');

    $GLOBALS['tmdbTestSettings']->tmdb_api_key = 'fixture-key';
    $GLOBALS['tmdbTestSettings']->tmdb_language = 'de-DE';
    $titleCard = [
        'title' => 'Backdrop Quality',
        'desc' => 'A 2026 programme used to verify backdrop quality selection.',
        'category' => 'Movie',
    ];
    $titleCardCache = [];
    $titleCardImagesCache = [];
    Http::$responses[] = new FakeHttpResponse(true, [
        'posters' => [],
        'backdrops' => [[
            'file_path' => '/german-16x9-zero-vote-title-card.jpg',
            'iso_639_1' => 'de',
            'vote_count' => 0,
            'vote_average' => 0.0,
            'aspect_ratio' => 1.778,
        ]],
        'logos' => [],
    ]);
    enrich(
        $plugin,
        $method,
        $titleCard,
        new TmdbService('backdrop-quality'),
        $titleCardCache,
        [],
        $titleCardSeasonCache,
        $titleCardImagesCache,
    );
    assertSameValue('https://image.tmdb.org/t/p/w1280/german-16x9-zero-vote-title-card.jpg', $titleCard['icon'] ?? null, 'A geometrically valid unvoted backdrop must remain eligible; TMDB metadata cannot prove it is a title card.');
    assertSameValue(null, $titleCard['artwork_rejection'] ?? null, 'An unvoted but geometrically valid backdrop is not a rejection condition.');
    assertSameValue('tmdb_metadata_unrated', $titleCard['images'][0]['artwork_quality'] ?? null, 'Unvoted artwork must retain explicit quality provenance instead of fabricated vote evidence.');

    $roteRosenImages = [
        'posters' => [[
            'file_path' => '/rote-rosen-poster.jpg',
            'iso_639_1' => 'de',
            'vote_count' => 1,
            'vote_average' => 5.0,
            'aspect_ratio' => 0.667,
            'width' => 1000,
            'height' => 1500,
        ]],
        'backdrops' => [[
            'file_path' => '/qZ1odCAlNZhUIeLXZXU06JxRqjo.jpg',
            'iso_639_1' => null,
            'vote_count' => 0,
            'vote_average' => 0.0,
            'aspect_ratio' => 1.778,
            'width' => 1920,
            'height' => 1080,
        ]],
        'logos' => [],
    ];
    $roteRosenNoOverwrite = [
        'title' => 'Rote Rosen',
        'desc' => 'Eine Telenovela aus Lueneburg.',
        'category' => 'Series',
    ];
    $roteRosenNoOverwriteCache = [];
    $roteRosenNoOverwriteImagesCache = [];
    Http::$responses[] = new FakeHttpResponse(true, $roteRosenImages);
    enrich(
        $plugin,
        $method,
        $roteRosenNoOverwrite,
        new TmdbService('rote-rosen'),
        $roteRosenNoOverwriteCache,
        [],
        $roteRosenNoOverwriteSeasonCache,
        $roteRosenNoOverwriteImagesCache,
        false,
        false,
    );
    assertSameValue('https://image.tmdb.org/t/p/w500/rote-rosen-poster.jpg', $roteRosenNoOverwrite['icon'] ?? null, 'A programme without Primary must prefer the qualified portrait poster over an unvoted backdrop.');

    $roteRosenOverwrite = [
        'title' => 'Rote Rosen',
        'desc' => 'Eine Telenovela aus Lueneburg.',
        'category' => 'Series',
    ];
    $roteRosenOverwriteCache = [];
    $roteRosenOverwriteImagesCache = [];
    Http::$responses[] = new FakeHttpResponse(true, $roteRosenImages);
    enrich(
        $plugin,
        $method,
        $roteRosenOverwrite,
        new TmdbService('rote-rosen'),
        $roteRosenOverwriteCache,
        [],
        $roteRosenOverwriteSeasonCache,
        $roteRosenOverwriteImagesCache,
        false,
        true,
    );
    $roteRosenBackdrop = 'https://image.tmdb.org/t/p/w1280/qZ1odCAlNZhUIeLXZXU06JxRqjo.jpg';
    assertSameValue('https://image.tmdb.org/t/p/w500/rote-rosen-poster.jpg', $roteRosenOverwrite['icon'] ?? null, 'Overwrite must prefer a qualified portrait poster over the details backdrop.');
    assertSameValue($roteRosenOverwrite['icon'], $roteRosenOverwrite['images'][0]['url'] ?? null, 'The portrait Primary must be the first image.');
    assertSameValue($roteRosenOverwrite['icon'], $roteRosenOverwrite['images'][array_key_last($roteRosenOverwrite['images'])]['url'] ?? null, 'The portrait Primary must also be the last image.');
    assertSameValue('tmdb', $roteRosenOverwrite['images'][0]['source'] ?? null, 'The unrated fallback must retain TMDB provenance.');
    assertSameValue('programme', $roteRosenOverwrite['images'][0]['scope'] ?? null, 'The unrated fallback must retain programme scope.');
    $roteRosenSelectedBackdrop = array_values(array_filter($roteRosenOverwrite['images'], static fn (array $image): bool => ($image['type'] ?? null) === 'backdrop'))[0] ?? [];
    assertSameValue('tmdb_metadata_unrated', $roteRosenSelectedBackdrop['artwork_quality'] ?? null, 'An unvoted secondary backdrop must retain explicit non-vote provenance.');
    assertTrueValue(in_array('backdrop', array_column($roteRosenOverwrite['images'], 'type'), true), 'The backdrop must remain secondary to the qualified poster Primary.');

    $roteRosenCategory = [
        'title' => 'Rote Rosen',
        'desc' => 'Eine Telenovela aus Lueneburg.',
        'category' => ['Soap', 'Drama'],
    ];
    $roteRosenCategoryCache = [];
    $roteRosenCategoryImagesCache = [];
    $categoryWarnings = [];
    Http::$responses[] = new FakeHttpResponse(true, $roteRosenImages);
    set_error_handler(function (int $severity, string $message) use (&$categoryWarnings): bool {
        if (str_contains($message, 'Array to string conversion')) {
            $categoryWarnings[] = $message;

            return true;
        }

        return false;
    });
    try {
        enrich(
            $plugin,
            $method,
            $roteRosenCategory,
            new TmdbService('rote-rosen'),
            $roteRosenCategoryCache,
            [],
            $roteRosenCategorySeasonCache,
            $roteRosenCategoryImagesCache,
            false,
            true,
            true,
        );
    } finally {
        restore_error_handler();
    }
    assertSameValue([], $categoryWarnings, 'Provider category arrays must not trigger array-to-string warnings.');
    assertSameValue('Series', $roteRosenCategory['category'] ?? null, 'Validated TV data with Emby mapping must compact provider category arrays to Series.');

    $sceneControl = [
        'title' => 'Backdrop Quality',
        'desc' => 'A 2026 programme used to verify backdrop quality selection.',
        'category' => 'Movie',
    ];
    $sceneControlCache = [];
    $sceneControlImagesCache = [];
    Http::$responses[] = new FakeHttpResponse(true, [
        'posters' => [],
        'backdrops' => [
            [
                'file_path' => '/german-16x9-zero-vote-title-card.jpg',
                'iso_639_1' => 'de',
                'vote_count' => 0,
                'vote_average' => 0.0,
                'aspect_ratio' => 1.778,
            ],
            [
                'file_path' => '/scene-key-art-control.jpg',
                'iso_639_1' => null,
                'vote_count' => 4,
                'vote_average' => 7.0,
                'aspect_ratio' => 1.778,
            ],
        ],
        'logos' => [],
    ]);
    enrich(
        $plugin,
        $method,
        $sceneControl,
        new TmdbService('backdrop-quality'),
        $sceneControlCache,
        [],
        $sceneControlSeasonCache,
        $sceneControlImagesCache,
    );
    assertSameValue('https://image.tmdb.org/t/p/w1280/german-16x9-zero-vote-title-card.jpg', $sceneControl['icon'] ?? null, 'A selected-language horizontal show image must beat a generic scene backdrop.');
    assertSameValue('tmdb_metadata_unrated', $sceneControl['images'][0]['artwork_quality'] ?? null, 'Selected show artwork must retain its honest TMDB metadata provenance.');
    assertSameValue(false, isset($sceneControl['artwork_rejection']), 'A suitable scene candidate must clear the rejection state.');
    $artworkQualityEvidence = [
        'accepted_unrated_landscape_backdrops' => 1,
        'selected_scene_controls' => 1,
    ];

    Http::$responses[] = new FakeHttpResponse(true, [
        'posters' => [
            ['file_path' => '/default-poster.jpg', 'iso_639_1' => 'en', 'vote_average' => 9.0, 'aspect_ratio' => 0.667],
            ['file_path' => '/german-poster.jpg', 'iso_639_1' => 'de', 'vote_average' => 7.0, 'aspect_ratio' => 0.667],
        ],
        'backdrops' => [],
        'logos' => [],
    ]);
    $localizedPoster = [
        'title' => 'Localized Poster',
        'desc' => 'A 2026 localized poster fixture.',
        'category' => 'Movie',
    ];
    $localizedPosterCache = [];
    $localizedSeasonCache = [];
    $localizedImagesCache = [];
    enrich(
        $plugin,
        $method,
        $localizedPoster,
        new TmdbService('localized-poster'),
        $localizedPosterCache,
        ['tmdb_language' => 'de-DE'],
        $localizedSeasonCache,
        $localizedImagesCache,
    );
    $localizedPosters = array_values(array_filter(
        $localizedPoster['images'] ?? [],
        fn (array $image): bool => ($image['type'] ?? null) === 'poster'
    ));
    $localizedHostChanges = $canonicalHostChangesMethod->invoke($plugin, [], $localizedPoster);
    $localizedHostPosters = array_values(array_filter(
        $localizedHostChanges['images'] ?? [],
        fn (array $image): bool => ($image['type'] ?? null) === 'poster'
    ));
    assertSameValue(1, count($localizedHostPosters), 'Exactly one deterministic typed poster may cross the canonical host boundary, including after legacy terminal finalization.');
    assertSameValue($localizedPoster['icon'], $localizedPoster['images'][array_key_last($localizedPoster['images'])]['url'], 'The legacy last-wins boundary must repeat the selected poster, not a different artwork candidate.');
    assertSameValue('https://image.tmdb.org/t/p/w500/german-poster.jpg', $localizedPosters[0]['url'] ?? null, 'Configured base language should outrank an unverified default poster.');
    assertSameValue('de', $localizedPosters[0]['language'] ?? null, 'The poster winner should retain its TMDB language metadata.');
    assertSameValue(
        false,
        in_array('https://image.tmdb.org/t/p/w500/default-poster.jpg', array_column($localizedPosters, 'url'), true),
        'A lower-ranked poster alternative must not invalidate Primary selection in the exact consumer.',
    );

    $existingProviderPoster = [
        'url' => 'https://provider.invalid/existing-poster.jpg',
        'type' => 'poster',
        'width' => 1000,
        'height' => 1500,
        'orient' => 'P',
        'size' => 10,
        'source' => 'provider',
        'scope' => 'programme',
    ];
    $preservedPosterProgramme = [
        'title' => 'Preserved Provider Poster',
        'category' => 'Movie',
        'images' => [$existingProviderPoster],
    ];
    $preservedPosterTmdb = new CandidateTmdbService(
        movieCandidates: [[
            'tmdb_id' => 880,
            'title' => 'Preserved Provider Poster',
            'original_title' => 'Preserved Provider Poster',
            'release_date' => '2025-01-01',
            'overview' => 'Synthetic no-overwrite artwork fixture.',
        ]],
        movieDetails: [880 => normalizedMovieDetailsFixture(
            880,
            'Preserved Provider Poster',
            'Synthetic no-overwrite artwork fixture.',
            'https://image.tmdb.org/t/p/w500/new-tmdb-poster.jpg',
        )],
    );
    Http::$responses[] = new FakeHttpResponse(true, [
        'posters' => [[
            'file_path' => '/new-tmdb-poster.jpg',
            'iso_639_1' => 'de',
            'vote_average' => 8.0,
            'vote_count' => 5,
            'width' => 1000,
            'height' => 1500,
            'aspect_ratio' => 0.667,
        ]],
        'backdrops' => [],
        'logos' => [],
    ]);
    $preservedPosterCache = [];
    $preservedPosterResult = enrich(
        $plugin,
        $method,
        $preservedPosterProgramme,
        $preservedPosterTmdb,
        $preservedPosterCache,
        enrichBackdrops: false,
        overwriteArtwork: false,
    );
    assertSameValue(true, $preservedPosterResult['provider_match'] ?? null, 'A trusted existing poster must not suppress safe provider identity matching.');
    assertSameValue(
        [$existingProviderPoster],
        array_values(array_filter($preservedPosterProgramme['images'] ?? [], static fn (array $image): bool => ($image['type'] ?? null) === 'poster')),
        'Without artwork overwrite, enrichment must retain one trusted foreign poster and must not append a competing TMDB poster.',
    );

    $overwrittenPosterProgramme = [
        'title' => 'Preserved Provider Poster',
        'category' => 'Movie',
        'images' => [$existingProviderPoster],
    ];
    $overwrittenPosterTmdb = new CandidateTmdbService(
        movieCandidates: [[
            'tmdb_id' => 880,
            'title' => 'Preserved Provider Poster',
            'original_title' => 'Preserved Provider Poster',
            'release_date' => '2025-01-01',
            'overview' => 'Synthetic no-overwrite artwork fixture.',
        ]],
        movieDetails: [880 => normalizedMovieDetailsFixture(
            880,
            'Preserved Provider Poster',
            'Synthetic no-overwrite artwork fixture.',
            'https://image.tmdb.org/t/p/w500/new-tmdb-poster.jpg',
        )],
    );
    Http::$responses[] = new FakeHttpResponse(true, [
        'posters' => [[
            'file_path' => '/new-tmdb-poster.jpg',
            'iso_639_1' => 'de',
            'vote_average' => 8.0,
            'vote_count' => 5,
            'width' => 1000,
            'height' => 1500,
            'aspect_ratio' => 0.667,
        ]],
        'backdrops' => [],
        'logos' => [],
    ]);
    $overwrittenPosterCache = [];
    enrich(
        $plugin,
        $method,
        $overwrittenPosterProgramme,
        $overwrittenPosterTmdb,
        $overwrittenPosterCache,
        enrichBackdrops: false,
        overwriteArtwork: true,
    );
    $overwrittenPosters = array_values(array_filter($overwrittenPosterProgramme['images'] ?? [], static fn (array $image): bool => ($image['type'] ?? null) === 'poster'));
    assertSameValue(1, count($overwrittenPosters), 'Artwork overwrite must still emit exactly one deterministic poster winner.');
    assertSameValue('https://image.tmdb.org/t/p/w500/new-tmdb-poster.jpg', $overwrittenPosters[0]['url'] ?? null, 'Artwork overwrite must replace the foreign poster with the selected TMDB winner.');

    $selectImages = $reflection->getMethod('selectImageSet');
    $selectImages->setAccessible(true);
    $canonicalBackdrop = 'https://image.tmdb.org/t/p/original/canonical-details-backdrop.jpg';
    $canonicalCompetition = $selectImages->invoke($plugin, [
        'posters' => [],
        'backdrops' => [
            [
                'file_path' => '/canonical-details-backdrop.jpg',
                'iso_639_1' => 'en',
                'vote_count' => 1,
                'vote_average' => 2.0,
                'width' => 1920,
                'height' => 1080,
            ],
            [
                'file_path' => '/german-higher-vote-backdrop.jpg',
                'iso_639_1' => 'de',
                'vote_count' => 50,
                'vote_average' => 9.0,
                'width' => 1920,
                'height' => 1080,
            ],
        ],
        'logos' => [],
    ], 'de-DE', $canonicalBackdrop);
    assertSameValue(
        'https://image.tmdb.org/t/p/w1280/german-higher-vote-backdrop.jpg',
        $canonicalCompetition[0]['url'] ?? null,
        'A selected-language horizontal show candidate must outrank a generic details backdrop.'
    );

    $sourcePrimary = 'https://provider.invalid/programme-primary.jpg';
    $sourceLandscape = [
        'title' => 'Backdrop Quality',
        'desc' => 'A 2026 programme used to verify backdrop quality selection.',
        'category' => 'Movie',
        'icon' => $sourcePrimary,
        'images' => [[
            'url' => $sourcePrimary,
            'type' => 'fanart',
            'orient' => 'L',
            'width' => 1920,
            'height' => 1080,
            'scope' => 'programme',
        ]],
    ];
    $sourceLandscapeInput = $sourceLandscape;
    $sourceLandscapeCache = [];
    $sourceLandscapeImagesCache = [];
    Http::$responses[] = new FakeHttpResponse(true, [
        'posters' => [],
        'backdrops' => [
            [
                'file_path' => '/details-backdrop.jpg',
                'iso_639_1' => 'en',
                'vote_count' => 1,
                'vote_average' => 2.0,
                'width' => 1920,
                'height' => 1080,
            ],
            [
                'file_path' => '/german-higher-vote-backdrop.jpg',
                'iso_639_1' => 'de',
                'vote_count' => 50,
                'vote_average' => 9.0,
                'width' => 1920,
                'height' => 1080,
            ],
        ],
        'logos' => [],
    ]);
    $sourceLandscapeResult = enrich(
        $plugin,
        $method,
        $sourceLandscape,
        new TmdbService('backdrop-quality'),
        $sourceLandscapeCache,
        [],
        $sourceLandscapeSeasonCache,
        $sourceLandscapeImagesCache,
        overwriteArtwork: true,
    );
    assertSameValue('https://image.tmdb.org/t/p/w1280/german-higher-vote-backdrop.jpg', $sourceLandscape['icon'], 'Explicit overwrite may select the ranked TMDB backdrop.');
    assertSameValue(true, $sourceLandscapeResult['lookup'], 'A trusted non-TMDB source landscape must not bypass TMDB identity evaluation.');
    assertSameValue('tmdb_ranked_backdrop_selected', $sourceLandscape['artwork_decision']['reason'] ?? null, 'Artwork provenance must record the best-effort language-ranked decision.');
    assertSameValue(210, $sourceLandscape['artwork_decision']['tmdb_id'] ?? null, 'Artwork provenance must record the selected TMDB identity.');
    assertSameValue('movie', $sourceLandscape['artwork_decision']['media_type'] ?? null, 'Artwork provenance must record the selected media type.');
    assertSameValue(false, $sourceLandscape['artwork_decision']['details_path_equality'] ?? null, 'Artwork provenance must distinguish a language-ranked winner from the details path.');
    assertTrueValue(isset($sourceLandscape['artwork_decision']['winner_path_hash']), 'Artwork provenance must fingerprint the winner without persisting its path.');
    assertTrueValue(
        preg_match('/^[a-f0-9]{64}$/', $sourceLandscape['artwork_decision']['input_fingerprint'] ?? '') === 1,
        'Artwork provenance must contain a non-empty SHA-256 fingerprint of normalized input.'
    );
    assertSameValue(
        hash('sha256', json_encode([
            'title' => 'backdrop quality',
            'description' => 'a 2026 programme used to verify backdrop quality selection',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
        $sourceLandscape['artwork_decision']['input_fingerprint'],
        'Artwork provenance input fingerprint must be stable for normalized title and description.'
    );
    $serializedSourceDecision = json_encode($sourceLandscape['artwork_decision'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    assertTrueValue(
        ! str_contains($serializedSourceDecision, 'provider.invalid')
            && ! str_contains($serializedSourceDecision, $sourceLandscape['desc']),
        'Artwork provenance must not serialize the provider host or raw programme description.'
    );
    $sourceLandscapeReplay = $sourceLandscapeInput;
    $sourceLandscapeReplayResult = enrich(
        $plugin,
        $method,
        $sourceLandscapeReplay,
        new TmdbService('backdrop-quality'),
        $sourceLandscapeCache,
        [],
        $sourceLandscapeSeasonCache,
        $sourceLandscapeImagesCache,
        overwriteArtwork: true,
    );
    assertSameValue(true, $sourceLandscapeReplayResult['cache_hit'], 'The repeated programme should reuse its validated identity cache entry.');
    assertSameValue(false, array_key_exists('cache_hit', $sourceLandscape['artwork_decision'] ?? []), 'Persisted artwork decisions must not contain volatile cache provenance.');
    assertSameValue($sourceLandscape, $sourceLandscapeReplay, 'Artwork output must remain deterministic on a cache replay.');
    $branchBEvidence = [
        'canonical_details_preferred' => 1,
        'source_primary_lookup_evaluated' => 1,
        'reason_codes' => ['tmdb_details_backdrop_preferred'],
    ];

    $replacementImages = [
        'posters' => [],
        'backdrops' => [[
            'file_path' => '/details-backdrop.jpg',
            'iso_639_1' => null,
            'vote_count' => 2,
            'vote_average' => 7.0,
            'width' => 1920,
            'height' => 1080,
            'aspect_ratio' => 1.778,
        ], [
            'file_path' => '/secondary-backdrop.jpg',
            'iso_639_1' => 'de',
            'vote_count' => 20,
            'vote_average' => 9.0,
            'width' => 1920,
            'height' => 1080,
            'aspect_ratio' => 1.778,
        ]],
        'logos' => [],
    ];
    $replacementInput = [
        'title' => 'Backdrop Quality',
        'desc' => 'A 2026 programme used to verify backdrop quality selection. Provider note.',
        'category' => 'Provider category',
        'icon' => $sourcePrimary,
        'images' => [[
            'url' => $sourcePrimary,
            'type' => 'fanart',
            'orient' => 'L',
            'width' => 1920,
            'height' => 1080,
            'scope' => 'programme',
        ], [
            'url' => 'https://provider.invalid/keep-logo.png',
            'type' => 'logo',
            'orient' => 'L',
            'width' => 500,
            'height' => 200,
            'scope' => 'programme',
        ]],
    ];
    $replacementBackdrop = 'https://image.tmdb.org/t/p/w1280/secondary-backdrop.jpg';

    Http::$responses[] = new FakeHttpResponse(true, $replacementImages);
    $defaultArtwork = $replacementInput;
    $defaultArtworkCache = [];
    $defaultArtworkImagesCache = [];
    enrich(
        $plugin,
        $method,
        $defaultArtwork,
        new TmdbService('backdrop-quality'),
        $defaultArtworkCache,
        imagesCache: $defaultArtworkImagesCache,
        enrichPosters: false,
    );
    assertSameValue($sourcePrimary, $defaultArtwork['icon'] ?? null, 'The default mode must preserve an existing trusted backdrop.');

    Http::$responses[] = new FakeHttpResponse(true, $replacementImages);
    $artworkOnly = $replacementInput;
    $artworkOnlyCache = [];
    $artworkOnlyImagesCache = [];
    enrich(
        $plugin,
        $method,
        $artworkOnly,
        new TmdbService('backdrop-quality'),
        $artworkOnlyCache,
        imagesCache: $artworkOnlyImagesCache,
        enrichPosters: false,
        overwriteArtwork: true,
    );
    assertSameValue($replacementBackdrop, $artworkOnly['icon'] ?? null, 'Artwork-only overwrite must replace an existing trusted backdrop after validated TMDB identity and image selection.');
    assertSameValue($replacementInput['desc'], $artworkOnly['desc'] ?? null, 'Artwork-only overwrite must preserve an existing description.');
    assertSameValue($replacementInput['category'], $artworkOnly['category'] ?? null, 'Artwork-only overwrite must preserve an existing category.');
    assertSameValue(false, in_array($sourcePrimary, array_column($artworkOnly['images'] ?? [], 'url'), true), 'Artwork-only overwrite must remove the safely typed previous fanart role.');
    assertSameValue(true, in_array('https://provider.invalid/keep-logo.png', array_column($artworkOnly['images'] ?? [], 'url'), true), 'Artwork-only overwrite must preserve unrelated logo roles.');
    assertSameValue(
        [
            [$replacementBackdrop, 'backdrop'],
            ['https://image.tmdb.org/t/p/w1280/details-backdrop.jpg', 'backdrop'],
            ['https://provider.invalid/keep-logo.png', 'logo'],
        ],
        array_map(
            static fn (array $image): array => [$image['url'] ?? null, $image['type'] ?? null],
            array_values($artworkOnly['images'] ?? []),
        ),
        'Artwork-only serialization must contain exactly two canonical-first backdrops followed by the preserved unrelated logo.'
    );

    $artworkOnlyReplay = $artworkOnly;
    enrich(
        $plugin,
        $method,
        $artworkOnlyReplay,
        new TmdbService('backdrop-quality'),
        $artworkOnlyCache,
        imagesCache: $artworkOnlyImagesCache,
        enrichPosters: false,
        overwriteArtwork: true,
    );
    assertSameValue($artworkOnly, $artworkOnlyReplay, 'Artwork-only replacement must be idempotent on an identical replay.');

    Http::$responses[] = new FakeHttpResponse(true, $replacementImages);
    $globalOverwrite = $replacementInput;
    $globalOverwriteCache = [];
    $globalOverwriteImagesCache = [];
    enrich(
        $plugin,
        $method,
        $globalOverwrite,
        new TmdbService('backdrop-quality'),
        $globalOverwriteCache,
        imagesCache: $globalOverwriteImagesCache,
        overwrite: true,
        enrichPosters: false,
    );
    assertSameValue($replacementBackdrop, $globalOverwrite['icon'] ?? null, 'Legacy global overwrite must continue to replace artwork.');
    assertSameValue('A programme used to verify backdrop quality selection.', $globalOverwrite['desc'] ?? null, 'Legacy global overwrite must continue to replace existing metadata.');

    Http::$responses[] = new FakeHttpResponse(true, $replacementImages);
    $bothOverwrite = $replacementInput;
    $bothOverwriteCache = [];
    $bothOverwriteImagesCache = [];
    enrich(
        $plugin,
        $method,
        $bothOverwrite,
        new TmdbService('backdrop-quality'),
        $bothOverwriteCache,
        imagesCache: $bothOverwriteImagesCache,
        overwrite: true,
        enrichPosters: false,
        overwriteArtwork: true,
    );
    assertSameValue($globalOverwrite, $bothOverwrite, 'Enabling both overwrite switches must not process artwork twice or change legacy global output.');

    $disabledArtwork = $replacementInput;
    $disabledArtworkCache = [];
    $disabledArtworkImagesCache = [];
    enrich(
        $plugin,
        $method,
        $disabledArtwork,
        new TmdbService('backdrop-quality'),
        $disabledArtworkCache,
        imagesCache: $disabledArtworkImagesCache,
        enrichPosters: false,
        enrichBackdrops: false,
        overwriteArtwork: true,
    );
    assertSameValue($sourcePrimary, $disabledArtwork['icon'] ?? null, 'Artwork-only overwrite must not replace a disabled backdrop role.');
    assertSameValue(false, in_array($replacementBackdrop, array_column($disabledArtwork['images'] ?? [], 'url'), true), 'Artwork-only overwrite must not add artwork for a disabled backdrop role.');
    assertSameValue($replacementInput['desc'], $disabledArtwork['desc'] ?? null, 'Disabled image roles must not alter existing text metadata.');

    $missingReplacement = $replacementInput;
    $missingReplacementCache = [];
    $missingReplacementImagesCache = [];
    enrich(
        $plugin,
        $method,
        $missingReplacement,
        new TmdbService('none'),
        $missingReplacementCache,
        imagesCache: $missingReplacementImagesCache,
        enrichPosters: false,
        overwriteArtwork: true,
    );
    assertSameValue($replacementInput, $missingReplacement, 'A missing or ambiguous identity must retain all existing artwork.');

    $failedArtworkInput = [
        'title' => 'Localized Poster',
        'desc' => 'A 2026 localized poster fixture.',
        'category' => 'Provider category',
        'icon' => $sourcePrimary,
        'images' => [[
            'url' => $sourcePrimary,
            'type' => 'fanart',
            'orient' => 'L',
            'width' => 1920,
            'height' => 1080,
            'scope' => 'programme',
        ], [
            'url' => 'https://provider.invalid/existing-poster.jpg',
            'type' => 'poster',
            'orient' => 'P',
            'width' => 800,
            'height' => 1200,
            'scope' => 'programme',
        ]],
    ];
    $failedArtwork = $failedArtworkInput;
    $failedArtworkCache = [];
    $failedArtworkImagesCache = [];
    Http::$responses[] = new FakeHttpResponse(false);
    enrich(
        $plugin,
        $method,
        $failedArtwork,
        new TmdbService('localized-poster'),
        $failedArtworkCache,
        imagesCache: $failedArtworkImagesCache,
        overwriteArtwork: true,
    );
    assertSameValue($sourcePrimary, $failedArtwork['icon'] ?? null, 'A failed image response must retain the existing backdrop in artwork-only mode.');
    assertSameValue(true, in_array('https://provider.invalid/existing-poster.jpg', array_column($failedArtwork['images'] ?? [], 'url'), true), 'A failed image response must retain the existing poster in artwork-only mode.');
    assertSameValue(false, in_array('https://image.tmdb.org/t/p/w500/default-poster.jpg', array_column($failedArtwork['images'] ?? [], 'url'), true), 'Artwork-only replacement must not use a geometry-unverified details poster after the image response fails.');
    assertSameValue($failedArtworkInput['desc'], $failedArtwork['desc'] ?? null, 'A failed artwork response must not overwrite text metadata.');

    $seriesDetails = normalizedTvDetailsFixture(
        930,
        'Synthetic Series',
        'Validated synthetic series overview.',
        null,
        'https://image.tmdb.org/t/p/original/canonical-series-backdrop.jpg',
    );
    $seriesTmdb = new CandidateTmdbService(
        tvCandidates: [[
            'tmdb_id' => 930,
            'name' => 'Synthetic Series',
            'original_name' => 'Synthetic Series',
            'first_air_date' => '2025-01-01',
            'overview' => 'Validated synthetic series overview.',
        ]],
        tvDetails: [930 => $seriesDetails],
        seasonDetails: ['930:1' => ['episodes' => [[
            'episode_number' => 2,
            'name' => 'Second Chapter',
            'overview' => 'Localized episode overview.',
            'still_path' => '/synthetic-series-s01e02.jpg',
        ]]]],
    );
    $seriesProgramme = [
        'title' => 'Synthetic Series',
        'subtitle' => 'Second Chapter',
        'desc' => 'Provider series description.',
        'category' => 'Provider series category',
        'episode_num' => '0.1.',
        'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.1.']],
        'icon' => 'https://provider.invalid/old-series-backdrop.jpg',
        'images' => [[
            'url' => 'https://provider.invalid/old-series-backdrop.jpg',
            'type' => 'backdrop',
            'orient' => 'L',
            'width' => 1920,
            'height' => 1080,
            'scope' => 'series',
        ], [
            'url' => 'https://provider.invalid/existing-episode-still.jpg',
            'type' => 'still',
            'orient' => 'L',
            'width' => 1280,
            'height' => 720,
            'scope' => 'episode',
        ], [
            'url' => 'https://provider.invalid/existing-series-poster.jpg',
            'type' => 'poster',
            'orient' => 'P',
            'width' => 500,
            'height' => 750,
            'scope' => 'series',
        ]],
    ];
    $seriesProgrammeBefore = $seriesProgramme;
    $seriesCache = [];
    $seriesSeasonCache = [];
    $seriesImagesCache = [];
    Http::$responses[] = new FakeHttpResponse(true, [
        'posters' => [],
        'backdrops' => [[
            'file_path' => '/canonical-series-backdrop.jpg',
            'iso_639_1' => null,
            'vote_count' => 1,
            'vote_average' => 6.0,
            'width' => 1920,
            'height' => 1080,
        ], [
            'file_path' => '/alternate-series-backdrop.jpg',
            'iso_639_1' => 'de',
            'vote_count' => 50,
            'vote_average' => 9.0,
            'width' => 1920,
            'height' => 1080,
        ]],
        'logos' => [],
    ]);
    enrich(
        $plugin,
        $method,
        $seriesProgramme,
        $seriesTmdb,
        $seriesCache,
        seasonCache: $seriesSeasonCache,
        imagesCache: $seriesImagesCache,
        enrichEpisodeDetails: true,
        enrichPosters: false,
        overwriteArtwork: true,
    );
    assertSameValue('https://provider.invalid/existing-series-poster.jpg', $seriesProgramme['icon'] ?? null, 'A retained qualified series poster must outrank newly replaced backdrops.');
    assertSameValue('Provider series description.', $seriesProgramme['desc'] ?? null, 'Artwork-only series replacement must preserve the provider description.');
    assertSameValue(true, in_array('https://provider.invalid/existing-episode-still.jpg', array_column($seriesProgramme['images'] ?? [], 'url'), true), 'Artwork-only series replacement must preserve an existing episode still role.');
    assertSameValue(true, in_array('https://image.tmdb.org/t/p/original/synthetic-series-s01e02.jpg', array_column($seriesProgramme['images'] ?? [], 'url'), true), 'Artwork-only series replacement must retain the validated TMDB episode still as secondary artwork.');
    assertSameValue(
        ['https://image.tmdb.org/t/p/w1280/alternate-series-backdrop.jpg', 'https://image.tmdb.org/t/p/w1280/canonical-series-backdrop.jpg'],
        array_slice(array_column(array_values(array_filter($seriesProgramme['images'] ?? [], fn (array $image): bool => ($image['type'] ?? null) === 'backdrop')), 'url'), 0, 2),
        'Series backdrop serialization must preserve show-main-first ordering ahead of the generic alternative and episode stills.'
    );
    assertSameValue(true, in_array('https://provider.invalid/existing-series-poster.jpg', array_column($seriesProgramme['images'] ?? [], 'url'), true), 'Artwork-only series replacement must retain the source poster when poster fetching is disabled.');

    $crossRepoOutputPath = getenv('CROSS_REPO_ENRICHER_OUTPUT');
    if (is_string($crossRepoOutputPath) && $crossRepoOutputPath !== '') {
        $crossRepoHostChanges = $canonicalHostChangesMethod->invoke($plugin, $seriesProgrammeBefore, $seriesProgramme, true);
        $crossRepoImages = $crossRepoHostChanges['images'] ?? $crossRepoHostChanges['images_append'] ?? [];
        assertSameValue(
            ['poster', 'backdrop', 'backdrop'],
            array_slice(array_column($crossRepoImages, 'type'), 0, 3),
            'The real cross-repository producer artifact must begin with the retained qualified poster, followed by the horizontal show-main and secondary backdrop.'
        );
        assertSameValue(true, in_array('still', array_column($crossRepoImages, 'type'), true), 'The real cross-repository producer artifact must include a qualified episode still.');
        assertSameValue($seriesProgramme['icon'], $crossRepoImages[0]['url'], 'The real cross-repository producer artifact must publish the programme poster as Primary ahead of episode thumbnails.');

        $serializedOutput = json_encode([
            'schema_version' => 1,
            'programme_before' => $seriesProgrammeBefore,
            'host_changes' => $crossRepoHostChanges,
            'programme_after' => $seriesProgramme,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        assertSameValue(
            strlen($serializedOutput),
            file_put_contents($crossRepoOutputPath, $serializedOutput),
            'The cross-repository contract must export the exact serialized host changes produced by the real horizontal series enrichment path.'
        );
    }

    $crossRepoStillOutputPath = getenv('CROSS_REPO_STILL_OUTPUT');
    if (is_string($crossRepoStillOutputPath) && $crossRepoStillOutputPath !== '') {
        $stillOnlyDetails = $seriesDetails;
        $stillOnlyDetails['backdrop_url'] = null;
        $stillOnlyTmdb = new CandidateTmdbService(
            tvCandidates: [[
                'tmdb_id' => 930,
                'name' => 'Synthetic Series',
                'original_name' => 'Synthetic Series',
                'first_air_date' => '2025-01-01',
                'overview' => 'Validated synthetic series overview.',
            ]],
            tvDetails: [930 => $stillOnlyDetails],
            seasonDetails: ['930:1' => ['episodes' => [[
                'episode_number' => 2,
                'name' => 'Second Chapter',
                'overview' => 'Localized episode overview.',
                'still_path' => '/synthetic-series-s01e02.jpg',
            ]]]],
        );
        $stillOnlyBefore = $seriesProgrammeBefore;
        unset($stillOnlyBefore['icon']);
        $stillOnlyBefore['images'] = [[
            'url' => 'https://provider.invalid/existing-series-poster.jpg',
            'type' => 'poster',
            'orient' => 'P',
            'width' => 500,
            'height' => 750,
            'scope' => 'series',
        ]];
        $stillOnlyProgramme = $stillOnlyBefore;
        $stillOnlyCache = [];
        $stillOnlySeasonCache = [];
        $stillOnlyImagesCache = [];
        Http::$responses[] = new FakeHttpResponse(true, ['posters' => [], 'backdrops' => [], 'logos' => []]);
        Http::$responses[] = new FakeHttpResponse(true, ['posters' => [], 'backdrops' => [], 'logos' => []]);
        enrich(
            $plugin,
            $method,
            $stillOnlyProgramme,
            $stillOnlyTmdb,
            $stillOnlyCache,
            seasonCache: $stillOnlySeasonCache,
            imagesCache: $stillOnlyImagesCache,
            enrichEpisodeDetails: true,
            enrichPosters: false,
            overwriteArtwork: true,
        );
        $stillOnlyHostChanges = $canonicalHostChangesMethod->invoke($plugin, $stillOnlyBefore, $stillOnlyProgramme, true);
        $stillOnlyImages = $stillOnlyHostChanges['images'] ?? $stillOnlyHostChanges['images_append'] ?? [];
        assertSameValue(['poster', 'still'], array_column($stillOnlyImages, 'type'), 'The real still-fallback producer artifact must retain a qualified programme poster ahead of the separate episode still.');

        $serializedStillOutput = json_encode([
            'schema_version' => 1,
            'programme_before' => $stillOnlyBefore,
            'host_changes' => $stillOnlyHostChanges,
            'programme_after' => $stillOnlyProgramme,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        assertSameValue(
            strlen($serializedStillOutput),
            file_put_contents($crossRepoStillOutputPath, $serializedStillOutput),
            'The cross-repository still fallback must export exact host changes from the real episode enrichment path.'
        );
    }

    Http::$responses[] = new FakeHttpResponse(true, $replacementImages);
    $fillMissingMetadata = $replacementInput;
    unset($fillMissingMetadata['desc']);
    $fillMissingMetadataCache = [];
    $fillMissingMetadataImagesCache = [];
    enrich(
        $plugin,
        $method,
        $fillMissingMetadata,
        new TmdbService('backdrop-quality'),
        $fillMissingMetadataCache,
        imagesCache: $fillMissingMetadataImagesCache,
        enrichPosters: false,
        overwriteArtwork: true,
    );
    assertSameValue('A programme used to verify backdrop quality selection.', $fillMissingMetadata['desc'] ?? null, 'Artwork-only overwrite must still fill metadata gaps allowed by existing enrichment settings.');

    assertTrueValue(
        $settingsHasher->invoke($plugin, []) !== $settingsHasher->invoke($plugin, ['replace_existing_artwork' => true]),
        'The settings hash must distinguish artwork-only replacement so an unchanged source is reprocessed after the switch changes.'
    );
    $manifest = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, flags: JSON_THROW_ON_ERROR);
    $manifestFields = [];
    foreach ($manifest['settings'] as $section) {
        foreach ($section['fields'] ?? [] as $field) {
            $manifestFields[$field['id']] = $field;
        }
    }
    assertSameValue('boolean', $manifestFields['replace_existing_artwork']['type'] ?? null, 'Replace existing artwork must be a boolean manifest setting.');
    assertSameValue('Replace existing artwork', $manifestFields['replace_existing_artwork']['label'] ?? null, 'Replace existing artwork must expose the stable English label.');
    assertSameValue(false, $manifestFields['replace_existing_artwork']['default'] ?? null, 'Replace existing artwork must remain opt-in by default.');

    $replacementOutputPath = getenv('CROSS_REPO_REPLACEMENT_OUTPUT');
    if (is_string($replacementOutputPath) && $replacementOutputPath !== '') {
        $serializedReplacement = json_encode([
            'schema_version' => 1,
            'programme_before' => $replacementInput,
            'host_changes' => $canonicalHostChangesMethod->invoke($plugin, $replacementInput, $artworkOnly, true),
            'programme_after' => $artworkOnly,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        assertSameValue(
            strlen($serializedReplacement),
            file_put_contents($replacementOutputPath, $serializedReplacement),
            'The cross-repository replacement contract must export the exact serialized host changes from the artwork-only path.'
        );
    }

    $languagePriority = $selectImages->invoke($plugin, [
        'posters' => [
            ['file_path' => '/english.jpg', 'iso_639_1' => 'en', 'vote_average' => 10.0, 'width' => 800, 'height' => 1200],
            ['file_path' => '/neutral.jpg', 'iso_639_1' => null, 'vote_average' => 1.0, 'width' => 800, 'height' => 1200],
            ['file_path' => '/german.jpg', 'iso_639_1' => 'de', 'vote_average' => 1.0, 'width' => 800, 'height' => 1200],
        ],
        'backdrops' => [],
        'logos' => [],
    ], 'de-DE');
    assertSameValue(
        ['https://image.tmdb.org/t/p/w500/german.jpg'],
        array_column($languagePriority, 'url'),
        'Poster selection should emit only the deterministic configured-language winner for the exact consumer.'
    );

    $horizontalPriority = $selectImages->invoke($plugin, [
        'posters' => [],
        'backdrops' => [
            ['file_path' => '/generic.jpg', 'iso_639_1' => null, 'width' => 1920, 'height' => 1080, 'aspect_ratio' => 1.778],
            ['file_path' => '/localized.jpg', 'iso_639_1' => 'ja', 'width' => 1920, 'height' => 1080, 'aspect_ratio' => 1.778],
            ['file_path' => '/english.jpg', 'iso_639_1' => 'en', 'width' => 1920, 'height' => 1080, 'aspect_ratio' => 1.778],
            ['file_path' => '/localized.jpg', 'iso_639_1' => 'ja', 'width' => 1920, 'height' => 1080, 'aspect_ratio' => 1.778],
        ],
        'logos' => [],
    ], 'ja-JP', 'https://image.tmdb.org/t/p/original/generic.jpg');
    assertSameValue(
        ['https://image.tmdb.org/t/p/w1280/localized.jpg', 'https://image.tmdb.org/t/p/w1280/english.jpg'],
        array_column(array_filter($horizontalPriority, fn (array $image): bool => $image['type'] === 'backdrop'), 'url'),
        'Horizontal selection must prefer the configured script, then English, and remove duplicate URLs before the neutral fallback.'
    );

    $fetchImages = $reflection->getMethod('fetchTmdbImages');
    $fetchImages->setAccessible(true);
    $imageCache = [];
    Http::$calls = [];
    Http::$responses = [];
    Http::$responses[] = new FakeHttpResponse(false);
    $failedFetch = $fetchImages->invokeArgs($plugin, [99, 'movie', &$imageCache]);
    assertSameValue(null, $failedFetch, 'Transient image failures should return null.');
    assertSameValue([], $imageCache, 'Transient null image responses should not be cached.');

    Http::$responses[] = new FakeHttpResponse(true, ['posters' => [['file_path' => '/cache-qualified-poster.jpg', 'width' => 500, 'height' => 750]], 'backdrops' => [], 'logos' => []]);
    $fetchImages->invokeArgs($plugin, [99, 'movie', &$imageCache]);
    $fetchImages->invokeArgs($plugin, [99, 'movie', &$imageCache]);
    assertSameValue(2, count(Http::$calls), 'A successful images payload should be reused for the same media identity and language.');

    Http::$responses[] = new FakeHttpResponse(true, ['posters' => [['file_path' => '/cache-qualified-poster.jpg', 'width' => 500, 'height' => 750]], 'backdrops' => [], 'logos' => []]);
    $fetchImages->invokeArgs($plugin, [99, 'tv', &$imageCache]);
    $GLOBALS['tmdbTestSettings']->tmdb_language = 'en-US';
    Http::$responses[] = new FakeHttpResponse(true, ['posters' => [['file_path' => '/cache-qualified-poster.jpg', 'width' => 500, 'height' => 750]], 'backdrops' => [], 'logos' => []]);
    $fetchImages->invokeArgs($plugin, [99, 'movie', &$imageCache]);
    Http::$responses[] = new FakeHttpResponse(true, ['posters' => [['file_path' => '/cache-qualified-poster.jpg', 'width' => 500, 'height' => 750]], 'backdrops' => [], 'logos' => []]);
    $fetchImages->invokeArgs($plugin, [100, 'movie', &$imageCache]);
    assertSameValue(
        array_map(static fn (string $key): string => $key.':'.$currentLogicVersion, ['movie:99:de-de', 'tv:99:de-de', 'movie:99:en-us', 'movie:100:en-us']),
        array_keys($imageCache),
        'Image cache identity should isolate media type, TMDB ID, and selected language.'
    );
    assertSameValue(5, count(Http::$calls), 'Each distinct image cache identity should fetch exactly once after the transient failure.');

    $finalizeImageSerialization = $reflection->getMethod('finalizeImageSerialization');
    $finalizeImageSerialization->setAccessible(true);
    $benchmarkParity = ['denominator' => 0, 'numerator' => 0];
    foreach (range(1, 101) as $index) {
        $primaryType = ['backdrop', 'fanart', 'screenshot'][($index - 1) % 3];
        $primaryUrl = "https://fixture.invalid/issue47-primary-{$index}.jpg";
        $primary = [
            'url' => $primaryUrl,
            'type' => $primaryType,
            'orient' => 'L',
            'width' => 1920,
            'height' => 1080,
            'source' => 'tmdb',
            'scope' => $primaryType === 'screenshot' ? 'episode' : 'programme',
        ];
        if ($primaryType === 'backdrop') {
            $primary['artwork_quality'] = 'tmdb_vote_evidence';
        }
        $benchmarkProgramme = [
            'icon' => $primaryUrl,
            'images' => [
                $primary,
                ['url' => "https://fixture.invalid/issue47-poster-{$index}.jpg", 'type' => 'poster', 'orient' => 'P', 'width' => 500, 'height' => 750],
                ['url' => "https://fixture.invalid/issue47-logo-{$index}.png", 'type' => 'logo', 'orient' => 'L', 'width' => 500, 'height' => 200],
            ],
        ];
        $finalizeImageSerialization->invokeArgs($plugin, [&$benchmarkProgramme, true, false]);
        assertSameValue($primaryUrl, $benchmarkProgramme['images'][0]['url'], 'Every Issue 47 synthetic primary should remain first.');
        assertSameValue($primaryUrl, $benchmarkProgramme['images'][array_key_last($benchmarkProgramme['images'])]['url'], 'Every Issue 47 synthetic primary should be duplicated last.');
        assertSameValue($primaryType, $benchmarkProgramme['images'][array_key_last($benchmarkProgramme['images'])]['type'], 'Every terminal Issue 47 primary duplicate should retain its type.');
        $benchmarkParity['denominator']++;
        if ($benchmarkProgramme['images'][0]['url'] === $benchmarkProgramme['images'][array_key_last($benchmarkProgramme['images'])]['url']) {
            $benchmarkParity['numerator']++;
        }

        $serializedBenchmarkProgramme = json_encode($benchmarkProgramme, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $finalizeImageSerialization->invokeArgs($plugin, [&$benchmarkProgramme, true, false]);
        assertSameValue($serializedBenchmarkProgramme, json_encode($benchmarkProgramme, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'Issue 47 serialization should be deterministic on repeat runs.');
    }

    // Regression: current host details add logo_url and cast_list. They must not turn
    // a validated candidate into a false miss, while invalid known additions remain rejected.
    $projectionMethod = $reflection->getMethod('projectKnownHostTmdbDetailsExtras');
    $projectionMethod->setAccessible(true);
    $hostMovieDetails = normalizedMovieDetailsFixture(801, 'Host Contract Movie', 'Host contract fixture.');
    $hostMovieDetails['logo_url'] = 'https://image.tmdb.org/t/p/w500/host-logo.png';
    $hostMovieDetails['cast_list'] = [['id' => 1, 'name' => 'Fixture Actor', 'character' => 'Lead', 'photo' => null]];
    $hostMovieDetails['_media_type'] = 'movie';
    assertSameValue(true, is_array($projectionMethod->invoke($plugin, $hostMovieDetails, 'movie')), 'Additive movie details from the current host must remain valid.');
    $hostMovieCandidate = [
        'tmdb_id' => 801,
        'title' => 'Host Contract Movie',
        'original_title' => 'Host Contract Movie',
        'release_date' => '2024-01-01',
        'overview' => 'Host contract fixture.',
    ];
    $hostMovieTmdb = new CandidateTmdbService(movieCandidates: [$hostMovieCandidate], movieDetails: [801 => $hostMovieDetails]);
    $provisional = null;
    $hostMovieResult = $searchMethod->invokeArgs($plugin, [$hostMovieTmdb, 'Host Contract Movie', null, null, '', &$provisional]);
    assertSameValue(801, $hostMovieResult['tmdb_id'] ?? null, 'The candidate path must resolve additive movie details rather than returning a false miss.');
    assertSameValue(false, array_key_exists('future_host_field', $hostMovieResult), 'Unknown host additions must not leak into the persisted plugin contract.');
    assertSameValue(false, array_key_exists('logo_url', $hostMovieResult), 'Known but unused host additions must be controlledly ignored after validation.');

    $hostTvDetails = normalizedTvDetailsFixture(802, 'Host Contract TV', 'Host TV contract fixture.');
    $hostTvDetails['logo_url'] = 'https://image.tmdb.org/t/p/w500/host-tv-logo.png';
    $hostTvDetails['cast_list'] = [['id' => 2, 'name' => 'Fixture Actor', 'character' => 'Lead', 'photo' => null]];
    $hostTvDetails['_media_type'] = 'tv';
    assertSameValue(true, is_array($projectionMethod->invoke($plugin, $hostTvDetails, 'tv')), 'Additive TV details from the current host must remain valid.');
    $invalidKnownAddition = $hostTvDetails;
    $invalidKnownAddition['logo_url'] = 'https://untrusted.invalid/logo.png';
    assertSameValue(null, $projectionMethod->invoke($plugin, $invalidKnownAddition, 'tv'), 'An invalid known image field must still be rejected.');
    $wrongType = $hostMovieDetails;
    $wrongType['_media_type'] = 'tv';
    assertSameValue(null, $projectionMethod->invoke($plugin, $wrongType, 'movie'), 'A contradictory media type must still be rejected.');

    // Regression: bounded candidate search responses do not contain cast/director.
    // A same-title remake therefore used to remain an artificial tie even when the
    // programme description carried two strong people identifiers. Hydrate only
    // tied candidates and use that identity evidence before abstaining.
    $identityDetailsA = normalizedMovieDetailsFixture(811, 'Synthetic Remake', 'First synthetic story.', 'https://image.tmdb.org/t/p/w500/synthetic-remake-poster.jpg');
    $identityDetailsA['cast'] = ['Alpha Person', 'Beta Person'];
    $identityDetailsB = normalizedMovieDetailsFixture(812, 'Synthetic Remake', 'Second synthetic story.');
    $identityDetailsB['cast'] = ['Gamma Person', 'Delta Person'];
    $identityMovieCandidates = [
        ['tmdb_id' => 811, 'title' => 'Synthetic Remake', 'original_title' => 'Synthetic Remake', 'release_date' => '2024-01-01', 'overview' => 'First synthetic story.'],
        ['tmdb_id' => 812, 'title' => 'Synthetic Remake', 'original_title' => 'Synthetic Remake', 'release_date' => '1989-01-01', 'overview' => 'Second synthetic story.'],
    ];
    $identityTmdb = new CandidateTmdbService(
        movieCandidates: $identityMovieCandidates,
        movieDetails: [811 => $identityDetailsA, 812 => $identityDetailsB],
    );
    $provisional = null;
    $identityResult = $searchMethod->invokeArgs($plugin, [$identityTmdb, 'Synthetic Remake', 'movie', null, 'Alpha Person and Beta Person lead the story.', &$provisional]);
    assertSameValue(811, $identityResult['tmdb_id'] ?? null, 'Details-backed people evidence must resolve a bounded same-title candidate tie.');
    assertSameValue(2, $identityTmdb->movieDetailsRequests, 'Only the two tied movie candidates should be hydrated, and the winner details must be reused.');

    $identityEnrichmentTmdb = new CandidateTmdbService(
        movieCandidates: $identityMovieCandidates,
        movieDetails: [811 => $identityDetailsA, 812 => $identityDetailsB],
    );
    $identityProgramme = [
        'title' => 'Synthetic Remake',
        'desc' => 'Alpha Person and Beta Person lead the story.',
        'category' => 'Movie',
    ];
    $identityProgrammeBefore = $identityProgramme;
    $identityCache = [];
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = 'synthetic-image-key';
    Http::$responses[] = new FakeHttpResponse(true, ['posters' => [['file_path' => '/synthetic-remake-poster.jpg', 'width' => 800, 'height' => 1200]], 'backdrops' => [], 'logos' => []]);
    $identityImagesCache = [];
    $identityEnrichmentResult = enrich($plugin, $method, $identityProgramme, $identityEnrichmentTmdb, $identityCache, imagesCache: $identityImagesCache);
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = '';
    assertSameValue(true, $identityEnrichmentResult['lookup'] ?? null, 'The details-backed identity repair must run through the real programme enrichment path.');
    assertSameValue('poster', $identityProgramme['images'][0]['type'] ?? null, 'The repaired identity must emit a typed poster through the real enrichment path.');
    assertSameValue('https://image.tmdb.org/t/p/w500/synthetic-remake-poster.jpg', $identityProgramme['images'][0]['url'] ?? null, 'The repaired identity must emit the validated winner poster.');
    assertSameValue(2, $identityEnrichmentTmdb->movieDetailsRequests, 'The enrichment path must reuse winner details after the two-candidate hydration pass.');

    // A strong synopsis match can distinguish an exact movie title from an exact
    // cross-media namesake even when the ordinary eight-point margin is missed.
    // This exercises the full envelope rather than calling only the search helper.
    $synopsisTitle = 'Silent Visitor';
    $synopsisMovie = [
        'tmdb_id' => 831,
        'title' => $synopsisTitle,
        'original_title' => $synopsisTitle,
        'release_date' => '1999-01-01',
        'overview' => 'Child psychologist Rowan helps young Milo confront the hidden visitors he sees.',
    ];
    $synopsisTmdb = new CandidateTmdbService(
        tvCandidates: [[
            'tmdb_id' => 832,
            'name' => $synopsisTitle,
            'original_name' => $synopsisTitle,
            'first_air_date' => '1972-01-01',
            'overview' => '',
        ]],
        movieCandidates: [$synopsisMovie],
        movieDetails: [831 => normalizedMovieDetailsFixture(
            831,
            $synopsisTitle,
            $synopsisMovie['overview'],
            'https://image.tmdb.org/t/p/w500/silent-visitor.jpg',
        )],
    );
    $synopsisProgramme = [
        'title' => $synopsisTitle,
        'desc' => 'Child psychologist Rowan helps the young Milo after he sees hidden visitors.',
    ];
    $synopsisCache = [];
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = 'synthetic-image-key';
    Http::$responses[] = new FakeHttpResponse(true, ['posters' => [['file_path' => '/silent-visitor.jpg', 'width' => 800, 'height' => 1200]], 'backdrops' => [], 'logos' => []]);
    $synopsisResult = enrich($plugin, $method, $synopsisProgramme, $synopsisTmdb, $synopsisCache, enrichBackdrops: false);
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = '';
    assertSameValue(true, $synopsisResult['provider_match'] ?? null, 'Strong synopsis evidence must resolve an exact cross-media namesake through the full envelope.');
    assertSameValue('https://image.tmdb.org/t/p/w500/silent-visitor.jpg', $synopsisProgramme['images'][0]['url'] ?? null, 'The synopsis-backed movie identity must emit its typed poster.');
    assertSameValue([0, 1], [$synopsisTmdb->tvDetailsRequests, $synopsisTmdb->movieDetailsRequests], 'Synopsis disambiguation must load only the selected identity details.');

    // More than three exact same-title candidates previously skipped detail
    // hydration entirely. Rank the bounded cohort by already-present synopsis
    // evidence, inspect only two, and let two matching people identify the winner.
    $creditTitle = 'Forest Guardian';
    $creditDescription = 'Harbor justice returns when Alpha Person and Beta Person defend the village from the ruthless magistrate.';
    $creditCandidates = [
        ['tmdb_id' => 841, 'title' => $creditTitle, 'original_title' => $creditTitle, 'release_date' => '2018-01-01', 'overview' => 'Harbor justice returns to defend the village from a ruthless magistrate.'],
        ['tmdb_id' => 842, 'title' => $creditTitle, 'original_title' => $creditTitle, 'release_date' => '2010-01-01', 'overview' => 'Harbor justice returns when guardians defend the village from the ruthless magistrate.'],
        ['tmdb_id' => 843, 'title' => $creditTitle, 'original_title' => $creditTitle, 'release_date' => '1991-01-01', 'overview' => 'Justice and village legends shape another adventure.'],
        ['tmdb_id' => 844, 'title' => $creditTitle, 'original_title' => $creditTitle, 'release_date' => '1973-01-01', 'overview' => 'A village guardian begins another justice adventure.'],
    ];
    $creditDetailsA = normalizedMovieDetailsFixture(841, $creditTitle, $creditCandidates[0]['overview']);
    $creditDetailsA['cast'] = ['Gamma Person', 'Delta Person'];
    $creditDetailsB = normalizedMovieDetailsFixture(842, $creditTitle, $creditCandidates[1]['overview'], 'https://image.tmdb.org/t/p/w500/forest-guardian.jpg');
    $creditDetailsB['cast'] = ['Alpha Person', 'Beta Person'];
    $creditTmdb = new CandidateTmdbService(
        movieCandidates: $creditCandidates,
        movieDetails: [841 => $creditDetailsA, 842 => $creditDetailsB],
    );
    $creditProgramme = ['title' => $creditTitle, 'desc' => $creditDescription, 'category' => 'Movie'];
    $creditCache = [];
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = 'synthetic-image-key';
    Http::$responses[] = new FakeHttpResponse(true, ['posters' => [['file_path' => '/forest-guardian.jpg', 'width' => 800, 'height' => 1200]], 'backdrops' => [], 'logos' => []]);
    $creditResult = enrich($plugin, $method, $creditProgramme, $creditTmdb, $creditCache, enrichBackdrops: false);
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = '';
    assertSameValue(true, $creditResult['provider_match'] ?? null, 'Strong credit evidence must resolve a bounded cohort larger than three through the full envelope.');
    assertSameValue('https://image.tmdb.org/t/p/w500/forest-guardian.jpg', $creditProgramme['images'][0]['url'] ?? null, 'The credit-backed identity must emit the selected poster.');
    assertSameValue([841, 842], $creditTmdb->movieDetailIds, 'Large exact-title cohorts must hydrate only the two strongest synopsis candidates and reuse winner details.');
    $creditReplayTmdb = new CandidateTmdbService(throwOnMovieCandidates: true, throwOnMovieDetails: true);
    $creditReplayProgramme = ['title' => $creditTitle, 'desc' => $creditDescription, 'category' => 'Movie'];
    $creditReplayResult = enrich($plugin, $method, $creditReplayProgramme, $creditReplayTmdb, $creditCache, enrichBackdrops: false);
    assertSameValue(true, $creditReplayResult['cache_hit'] ?? null, 'A credit-disambiguated identity must remain reusable from the evidence-specific cache.');
    assertSameValue([0, 0], [$creditReplayTmdb->movieCandidateSearches, $creditReplayTmdb->movieDetailsRequests], 'A credit-disambiguated cache hit must not amplify provider requests.');

    $creditFailureTmdb = new CandidateTmdbService(
        movieCandidates: $creditCandidates,
        throwOnMovieDetails: true,
    );
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $creditFailureTmdb, $creditTitle, 'movie', null, $creditDescription), 'Collapsed or thrown detail failures must preserve abstention for a large ambiguous cohort.');
    assertSameValue(1, $creditFailureTmdb->movieDetailsRequests, 'A failed leading detail request must stop within the two-request ceiling.');

    $creditAmbiguousDetailsA = $creditDetailsA;
    $creditAmbiguousDetailsA['cast'] = ['Alpha Person', 'Beta Person'];
    $creditAmbiguousTmdb = new CandidateTmdbService(
        movieCandidates: $creditCandidates,
        movieDetails: [841 => $creditAmbiguousDetailsA, 842 => $creditDetailsB],
    );
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $creditAmbiguousTmdb, $creditTitle, 'movie', null, $creditDescription), 'Equal strong credit evidence must remain a safe abstention.');
    assertSameValue(2, $creditAmbiguousTmdb->movieDetailsRequests, 'A large ambiguous cohort must retain its bounded detail-request ceiling.');


    $cachedReplayTmdb = new CandidateTmdbService(throwOnMovieCandidates: true);
    $cachedReplayProgramme = $identityProgrammeBefore;
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = 'synthetic-image-key';
    $cachedReplayResult = enrich(
        $plugin,
        $method,
        $cachedReplayProgramme,
        $cachedReplayTmdb,
        $identityCache,
        imagesCache: $identityImagesCache,
        allowProviderLookup: false,
    );
    $GLOBALS['tmdbTestSettings']->tmdb_api_key = '';
    assertSameValue(true, $cachedReplayResult['cache_hit'] ?? null, 'A later exact cache entry must repair an earlier occurrence during the no-provider replay pass.');
    assertSameValue('poster', $cachedReplayProgramme['images'][0]['type'] ?? null, 'The no-provider replay must emit the cached poster.');
    assertSameValue([0, 0], [$cachedReplayTmdb->tvCandidateSearches, $cachedReplayTmdb->movieCandidateSearches], 'The cache replay pass must never amplify provider candidate requests.');

    $cacheMissReplayTmdb = new CandidateTmdbService(throwOnTvCandidates: true, throwOnMovieCandidates: true);
    $cacheMissReplayProgramme = ['title' => 'Uncached Synthetic Programme'];
    $cacheMissReplayCache = [];
    $cacheMissReplayResult = enrich(
        $plugin,
        $method,
        $cacheMissReplayProgramme,
        $cacheMissReplayTmdb,
        $cacheMissReplayCache,
        allowProviderLookup: false,
    );
    assertSameValue(false, $cacheMissReplayResult['lookup'] ?? null, 'A replay cache miss must stop before provider lookup.');
    assertSameValue(['title' => 'Uncached Synthetic Programme'], $cacheMissReplayProgramme, 'A replay cache miss must remain a no-op.');
    assertSameValue([0, 0], [$cacheMissReplayTmdb->tvCandidateSearches, $cacheMissReplayTmdb->movieCandidateSearches], 'A replay cache miss must make zero provider requests.');

    $identityCandidates = [
        ['tmdb_id' => 821, 'title' => 'Synthetic Tie', 'original_title' => 'Synthetic Tie', 'release_date' => '2024-01-01', 'overview' => 'Narrative one.'],
        ['tmdb_id' => 822, 'title' => 'Synthetic Tie', 'original_title' => 'Synthetic Tie', 'release_date' => '1989-01-01', 'overview' => 'Narrative two.'],
    ];
    $missingDetailsTmdb = new CandidateTmdbService(movieCandidates: $identityCandidates);
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $missingDetailsTmdb, 'Synthetic Tie', 'movie', null, 'Alpha Person and Beta Person lead the story.'), 'Missing tied-candidate details must preserve abstention.');
    assertSameValue(1, $missingDetailsTmdb->movieDetailsRequests, 'A missing first detail response must stop the bounded hydration pass.');

    $ambiguousDetailsA = normalizedMovieDetailsFixture(821, 'Synthetic Tie', 'Narrative one.');
    $ambiguousDetailsA['cast'] = ['Shared Person', 'Second Person'];
    $ambiguousDetailsB = normalizedMovieDetailsFixture(822, 'Synthetic Tie', 'Narrative two.');
    $ambiguousDetailsB['cast'] = ['Shared Person', 'Second Person'];
    $ambiguousDetailsTmdb = new CandidateTmdbService(
        movieCandidates: $identityCandidates,
        movieDetails: [821 => $ambiguousDetailsA, 822 => $ambiguousDetailsB],
    );
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $ambiguousDetailsTmdb, 'Synthetic Tie', 'movie', null, 'Shared Person and Second Person lead the story.'), 'Equal details-backed evidence must preserve abstention.');
    assertSameValue(2, $ambiguousDetailsTmdb->movieDetailsRequests, 'Ambiguous evidence may hydrate only the two exact-score tied candidates.');

    $contradictoryDetails = normalizedMovieDetailsFixture(899, 'Synthetic Tie', 'Contradictory synthetic story.');
    $contradictoryDetailsTmdb = new CandidateTmdbService(
        movieCandidates: $identityCandidates,
        movieDetails: [821 => $contradictoryDetails],
    );
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $contradictoryDetailsTmdb, 'Synthetic Tie', 'movie', null, 'Alpha Person and Beta Person lead the story.'), 'A contradictory detail identity must preserve abstention.');
    assertSameValue(1, $contradictoryDetailsTmdb->movieDetailsRequests, 'A contradictory first detail response must stop the bounded hydration pass.');

    $failingDetailsTmdb = new CandidateTmdbService(
        movieCandidates: $identityCandidates,
        throwOnMovieDetails: true,
    );
    assertSameValue(null, validatedSearch($plugin, $searchMethod, $failingDetailsTmdb, 'Synthetic Tie', 'movie', null, 'Alpha Person and Beta Person lead the story.'), 'A detail request failure must preserve abstention.');
    assertSameValue(1, $failingDetailsTmdb->movieDetailsRequests, 'A failed first detail request must stop the bounded hydration pass.');

    $seriesBindingKeyMethod = $reflection->getMethod('providerSeriesBindingKey');
    $seriesBindingKeyMethod->setAccessible(true);
    $seriesBindingMethod = $reflection->getMethod('buildFreshSeriesBindings');
    $seriesBindingMethod->setAccessible(true);
    $seriesArtworkMethod = $reflection->getMethod('applyFreshSeriesArtworkBinding');
    $seriesArtworkMethod->setAccessible(true);
    $seriesId = ['system' => 'm3u-editor:series-id', 'value' => 'gracenote:SH123456780000'];
    $bindingSeed = ['title' => 'Synthetic Series', 'subtitle' => 'Seed episode', 'episode_nums' => [['system' => 'xmltv_ns', 'value' => '0.1.'], $seriesId]];
    $bindingTarget = ['title' => 'Synthetic Series', 'subtitle' => 'Missing episode', 'desc' => 'Target description', 'episode_num' => '4.1.', 'episode_nums' => [['system' => 'xmltv_ns', 'value' => '4.1.'], ['system' => 'm3u-editor:content-id', 'value' => 'gracenote:EP123456780001'], $seriesId], 'images' => [['url' => 'https://fixture.invalid/trusted-backdrop.jpg', 'type' => 'backdrop', 'width' => 1920, 'height' => 1080, 'orient' => 'L', 'source' => 'trusted']]];
    $bindingKey = $seriesBindingKeyMethod->invoke($plugin, $bindingSeed, 'source-a', 'de-DE');
    assertSameValue('source-a|de-de|gracenote:SH123456780000', $bindingKey, 'A single typed Gracenote series ID must be scoped by source and normalized language.');
    $duplicateSeriesId = $bindingSeed;
    $duplicateSeriesId['episode_nums'][] = $seriesId;
    assertSameValue(null, $seriesBindingKeyMethod->invoke($plugin, $duplicateSeriesId, 'source-a', 'de-DE'), 'Duplicate provider series IDs must not bind.');
    $untrustedSeriesId = $bindingSeed;
    $untrustedSeriesId['episode_nums'][1]['value'] = 'other:SH123456780000';
    assertSameValue(null, $seriesBindingKeyMethod->invoke($plugin, $untrustedSeriesId, 'source-a', 'de-DE'), 'Unknown provider series namespaces must not bind.');
    $freshSeed = ['series_key' => $bindingKey, 'logic' => $currentLogicVersion, 'decision' => 'fresh_episode_validated', 'validation_path' => ['path' => 'unique_episode_title', 'season' => 1, 'episode' => 2, 'subtitle' => 'Seed episode'], 'cache_key' => 'fresh-input-evidence', 'season' => 1, 'episode' => 2, 'subtitle' => 'Seed episode', 'tmdb_id' => 901, 'media_type' => 'tv', 'poster' => ['url' => 'https://image.tmdb.org/t/p/original/series-poster.jpg', 'type' => 'poster', 'width' => 640, 'height' => 1000, 'orient' => 'P', 'size' => 2, 'source' => 'tmdb', 'scope' => 'programme', 'geometry_source' => 'tmdb_dimensions'], 'backdrop' => ['url' => 'https://image.tmdb.org/t/p/original/series-backdrop.jpg', 'type' => 'backdrop', 'width' => 1600, 'height' => 900, 'orient' => 'L', 'size' => 1, 'source' => 'tmdb', 'scope' => 'programme', 'geometry_source' => 'tmdb_dimensions', 'artwork_quality' => 'tmdb_metadata_unrated']];
    $bindings = $seriesBindingMethod->invoke($plugin, [$freshSeed]);
    assertSameValue(901, $bindings[$bindingKey]['tmdb_id'] ?? null, 'Only a fresh episode-validated TV decision may produce a series binding.');
    $staleLogicSeed = $freshSeed;
    $staleLogicSeed['logic'] = '2026.10.04-news-sports-artwork';
    assertSameValue([], $seriesBindingMethod->invoke($plugin, [$staleLogicSeed]), 'Pre-change logic decisions must not seed reusable series artwork bindings.');
    $conflictSeed = $freshSeed;
    $conflictSeed['tmdb_id'] = 902;
    assertSameValue([], $seriesBindingMethod->invoke($plugin, [$freshSeed, $conflictSeed]), 'Late conflicting fresh identities must poison the binding key.');
    $legacySeed = $freshSeed;
    $legacySeed['decision'] = 'cache_hit';
    assertSameValue([], $seriesBindingMethod->invoke($plugin, [$legacySeed]), 'Legacy, cache-hit, or reused results must not seed bindings.');
    $targetBeforeBinding = $bindingTarget;
    $bound = $seriesArtworkMethod->invokeArgs($plugin, [&$bindingTarget, $bindings[$bindingKey], true, true]);
    assertSameValue(true, $bound, 'A finalized fresh binding must add missing series artwork.');
    assertSameValue($targetBeforeBinding['subtitle'], $bindingTarget['subtitle'], 'Series artwork binding must not copy the seed subtitle.');
    assertSameValue($targetBeforeBinding['desc'], $bindingTarget['desc'], 'Series artwork binding must not copy the seed description.');
    assertSameValue($targetBeforeBinding['episode_num'], $bindingTarget['episode_num'], 'Series artwork binding must not copy episode numbering.');
    assertSameValue($targetBeforeBinding['episode_nums'], $bindingTarget['episode_nums'], 'Series artwork binding must preserve content and series identifiers.');
    assertTrueValue(in_array($targetBeforeBinding['images'][0], $bindingTarget['images'], true), 'Series artwork binding must retain trusted target backdrops value-for-value as secondary artwork.');
    assertSameValue('poster', $bindingTarget['images'][0]['type'] ?? null, 'Series artwork binding must promote a typed portrait poster atomically when no Primary existed.');
    assertSameValue([640, 1000], [$bindingTarget['images'][0]['width'] ?? null, $bindingTarget['images'][0]['height'] ?? null], 'Series poster must preserve its verified source geometry atomically.');
    $squareBinding = $bindings[$bindingKey];
    $squareBinding['poster']['width'] = 1000;
    $squareBinding['poster']['height'] = 1000;
    $squareTarget = $targetBeforeBinding;
    assertSameValue(false, $seriesArtworkMethod->invokeArgs($plugin, [&$squareTarget, $squareBinding, true, false]), 'Square, unverified poster geometry must not be propagated.');

    echo "TMDB artwork repair tests passed.\n";
    echo json_encode([
        'first_last_boundary_parity' => $benchmarkParity,
        'artwork_quality_evidence' => $artworkQualityEvidence,
        'branch_b_artwork_evidence' => $branchBEvidence,
        'matcher_repair_evidence' => [
            'numeral_selected_id' => 810,
            'localized_alias_selected_id' => 860,
            'localized_alias_requests' => $localizedTmdb->tvAlternativeRequests,
            'competing_alias_requests' => $competingLocalizedTmdb->tvAlternativeRequests,
            'direct_alias_requests' => $directTitleTmdb->tvAlternativeRequests,
            'peak_memory_bytes' => memory_get_peak_usage(true),
        ],
        'fixture_egress' => count(Http::$calls),
    ], JSON_THROW_ON_ERROR)."\n";
}
