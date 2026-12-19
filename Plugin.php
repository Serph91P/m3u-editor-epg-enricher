<?php

namespace AppLocalPlugins\EpgEnricher;

use AppLocalPlugins\EpgEnricher\Services\PreservedPrimaryRepository;

use AppLocalPlugins\EpgEnricher\Services\IdentityTmdbService;

use App\Models\Channel;
use App\Models\Epg;
use App\Models\EpgChannel;
use App\Models\Playlist;
use App\Plugins\Contracts\ApiEndpointPluginInterface;
use App\Plugins\Contracts\EpgProcessorPluginInterface;
use App\Plugins\Contracts\HookablePluginInterface;
use App\Plugins\Contracts\PluginSelectOptionsProviderInterface;
use App\Plugins\Support\PluginActionResult;
use App\Plugins\Support\PluginApiRequestContext;
use App\Plugins\Support\PluginExecutionContext;
use App\Plugins\Support\PluginSelectOptionsContext;
use App\Services\EpgCacheEnrichmentService;
use App\Services\TmdbService;
use App\Settings\GeneralSettings;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use ReflectionProperty;

class Plugin implements ApiEndpointPluginInterface, EpgProcessorPluginInterface, HookablePluginInterface, PluginSelectOptionsProviderInterface
{
    public function __construct()
    {
        // Reviewed hosts forbid executable imports at entrypoint top level.
        require_once __DIR__.'/Services/IdentityTmdbService.php';
        require_once __DIR__.'/Services/PreservedPrimaryRepository.php';
        require_once __DIR__.'/Services/PreservedPrimaryProjection.php';
        require_once __DIR__.'/Services/PreservedPrimaryQuery.php';
    }

    public function handleApiRequest(string $endpoint, array $payload, PluginApiRequestContext $context): array
    {
        if ($endpoint !== 'preserved_primary_v1') {
            throw new \InvalidArgumentException('Unknown API endpoint.');
        }
        if (! (new PreservedPrimaryRepository)->supported()) {
            throw new \RuntimeException('Primary protection schema is unavailable.');
        }
        // The host only accepts lists of strings. Anything that is not a plain ID stays a string and is rejected.
        $payload['stream_ids'] = array_map(
            fn (mixed $id): mixed => is_string($id) && preg_match('/^[1-9][0-9]{0,17}$/D', $id) === 1 ? (int) $id : $id,
            $payload['stream_ids'] ?? []
        );

        return (new \AppLocalPlugins\EpgEnricher\Services\PreservedPrimaryQuery)->execute($payload, $context);
    }

    private const DATE_FILE_HEARTBEAT_INTERVAL_SECONDS = 60;

    /**
     * Bumped whenever the enrichment output for the SAME inputs changes.
     *
     * Mixed into computeSettingsHash() so that updating the plugin code automatically
     * invalidates plugin-owned TMDB lookup decisions. Users get the new behaviour on
     * the next run without modifying host-owned EPG cache state.
     *
     * Bump this when you change:
     *   - which fields are written to $programme[] (icon, images[], category, desc, etc.)
     *   - the structure/ordering/values of $programme['images'][] entries
     *   - TMDB matching/scoring logic or category mapping
     *   - episode resolution / still selection
     *
     * Do NOT bump for: pure refactors, logging changes, comment edits, perf-only
     * changes that don't affect output.
     *
     * Format: 'YYYY.MM.DD-shortlabel'. Date is informational; the comparison is exact-string.
     */
    private const ENRICHMENT_LOGIC_VERSION = '2026.10.24-global-identity';

    /**
     * Canonical EPG category vocabulary used by major IPTV-style clients.
     *
     * The 8 names below are the union of what Emby, Jellyfin, Kodi (PVR), Plex,
     * and TVHeadend recognize for color-coding / filtering in their guide UIs:
     *
     *   Color-coded in most clients: Movie, News, Sports, Kids
     *   Plain (no color, but filterable): Series, Documentary, Music, Education
     *
     * Adding new category strings here is a breaking change for downstream guide
     * UIs (unrecognized values render as "Other" or get dropped by some clients).
     * If a TMDB genre does not fit the 8 categories above, map it to the closest
     * existing one. Do NOT introduce new ones without verifying client support.
     *
     * For ambiguous genres (e.g. "Action" can be a movie or TV series) the TMDB
     * media_type overrides the static mapping; see {@see mapToEpgCategory()}.
     *
     * @var array<string, string>
     */
    private const array EPG_CATEGORY_MAP = [
        // ── News (color-coded) ──────────────────────────────────────
        'news' => 'News',
        'nachrichten' => 'News',
        'journalism' => 'News',
        'journalismus' => 'News',
        'current affairs' => 'News',
        'tagesschau' => 'News',
        'heute' => 'News',
        'wetter' => 'News',
        'politik' => 'News',
        'politics' => 'News',
        'magazin' => 'News',
        'business' => 'News',
        'wirtschaft' => 'News',
        'finance' => 'News',

        // ── Sports (color-coded) ────────────────────────────────────
        'sport' => 'Sports',
        'sports' => 'Sports',
        'basketball' => 'Sports',
        'baseball' => 'Sports',
        'football' => 'Sports',
        'tennis' => 'Sports',
        'golf' => 'Sports',
        'cycling' => 'Sports',
        'radsport' => 'Sports',
        'boxing' => 'Sports',
        'boxen' => 'Sports',
        'mma' => 'Sports',
        'ufc' => 'Sports',
        'darts' => 'Sports',
        'snooker' => 'Sports',
        'billard' => 'Sports',
        'eishockey' => 'Sports',
        'hockey' => 'Sports',
        'handball' => 'Sports',
        'volleyball' => 'Sports',
        'ski' => 'Sports',
        'biathlon' => 'Sports',
        'wintersport' => 'Sports',
        'leichtathletik' => 'Sports',
        'athletics' => 'Sports',
        'olympia' => 'Sports',
        'olympics' => 'Sports',
        'esports' => 'Sports',
        'e-sport' => 'Sports',

        // ── Kids / Children (color-coded) ───────────────────────────
        'kids' => 'Kids',
        'kinder' => 'Kids',
        'children' => 'Kids',
        'childrens' => 'Kids',
        'disney' => 'Kids',
        'cartoon' => 'Kids',
        'animated kids' => 'Kids',
        'preschool' => 'Kids',
        'vorschule' => 'Kids',
        'jugend' => 'Kids',
        'youth' => 'Kids',
        'nickelodeon' => 'Kids',
        'kika' => 'Kids',

        // ── Movie (color-coded) ─────────────────────────────────────
        // TMDB Movie-only genres
        'action' => 'Movie',
        'adventure' => 'Movie',
        'abenteuer' => 'Movie',
        'horror' => 'Movie',
        'thriller' => 'Movie',
        'science fiction' => 'Movie',
        'fantasy' => 'Movie',
        'romance' => 'Movie',
        'liebesfilm' => 'Movie',
        'war' => 'Movie',
        'kriegsfilm' => 'Movie',
        'tv movie' => 'Movie',
        'tv-film' => 'Movie',
        'spielfilm' => 'Movie',
        'film' => 'Movie',
        'movie' => 'Movie',
        'romantik' => 'Movie',
        'romanze' => 'Movie',
        'erotik' => 'Movie',
        'erotic' => 'Movie',
        'martial arts' => 'Movie',
        'kampfsport-film' => 'Movie',
        'historical drama' => 'Movie',
        'historiendrama' => 'Movie',
        'biopic' => 'Movie',
        'biografie' => 'Movie',
        'biography' => 'Movie',
        'musical' => 'Movie',

        // Shared genres: mapped to Movie, overridden to Series by media type
        'comedy' => 'Movie',
        'komödie' => 'Movie',
        'crime' => 'Movie',
        'krimi' => 'Movie',
        'mystery' => 'Movie',
        'drama' => 'Movie',
        'western' => 'Movie',
        'animation' => 'Movie',
        'family' => 'Movie',
        'familie' => 'Movie',

        // ── Series (no color; TV-exclusive TMDB genres) ────────────
        'action & adventure' => 'Series',
        'action & abenteuer' => 'Series',
        'sci-fi & fantasy' => 'Series',
        'war & politics' => 'Series',
        'krieg & politik' => 'Series',
        'soap' => 'Series',
        'reality' => 'Series',
        'talk' => 'Series',
        'serie' => 'Series',
        'series' => 'Series',
        'tv-serie' => 'Series',
        'tv serie' => 'Series',
        'sitcom' => 'Series',
        'sketch' => 'Series',
        'telenovela' => 'Series',
        'soap opera' => 'Series',
        'mini-series' => 'Series',
        'miniserie' => 'Series',
        'limited series' => 'Series',
        'anime' => 'Series',
        'game show' => 'Series',
        'gameshow' => 'Series',
        'spielshow' => 'Series',
        'quiz' => 'Series',
        'quizshow' => 'Series',
        'cooking show' => 'Series',
        'kochshow' => 'Series',
        'lifestyle' => 'Series',
        'reality-tv' => 'Series',
        'doku-soap' => 'Series',

        // ── Documentary (no color) ──────────────────────────────────
        'documentary' => 'Documentary',
        'dokumentarfilm' => 'Documentary',
        'dokumentation' => 'Documentary',
        'history' => 'Documentary',
        'historie' => 'Documentary',
        'doku' => 'Documentary',
        'docu' => 'Documentary',
        'reportage' => 'Documentary',
        'report' => 'Documentary',
        'natur' => 'Documentary',
        'nature' => 'Documentary',
        'tier' => 'Documentary',
        'tiere' => 'Documentary',
        'animals' => 'Documentary',
        'wildlife' => 'Documentary',
        'wissenschaft' => 'Documentary',
        'science' => 'Documentary',
        'technik' => 'Documentary',
        'technology' => 'Documentary',
        'reise' => 'Documentary',
        'travel' => 'Documentary',
        'true crime' => 'Documentary',
        'crime documentary' => 'Documentary',
        'history channel' => 'Documentary',
        'geschichte' => 'Documentary',

        // ── Music (no color) ────────────────────────────────────────
        'music' => 'Music',
        'musik' => 'Music',
        'konzert' => 'Music',
        'concert' => 'Music',
        'musikvideo' => 'Music',
        'music video' => 'Music',
        'oper' => 'Music',
        'opera' => 'Music',
        'klassik' => 'Music',
        'classical' => 'Music',

        // ── Education (no color) ────────────────────────────────────
        'education' => 'Education',
        'bildung' => 'Education',
        'lehrfilm' => 'Education',
        'tutorial' => 'Education',
        'sprachkurs' => 'Education',
        'language' => 'Education',
        'wissensmagazin' => 'Education',
    ];

    /**
     * Detailed Kodi guide genre labels from m3u-editor issue 347.
     *
     * These are intentionally separate from the compact Emby compatible
     * category map above. Kodi skins can color many more genre labels, while
     * Emby style guide coloring works best with the compact category set.
     *
     * @var array<string, string>
     */
    private const array KODI_GUIDE_GENRE_MAP = [
        'sport' => 'Sport',
        'sports' => 'Sport',
        'sports event' => 'Sports Event',
        'sports talk' => 'Sports Talk',
        'archery' => 'Archery',
        'rodeo' => 'Rodeo',
        'card games' => 'Card Games',
        'martial arts' => 'Martial Arts',
        'basketball' => 'Basketball',
        'baseball' => 'Baseball',
        'hockey' => 'Hockey',
        'football' => 'Football',
        'boxing' => 'Boxing',
        'golf' => 'Golf',
        'auto racing' => 'Auto Racing',
        'motorsport' => 'Auto Racing',
        'playoff sports' => 'Playoff Sports',
        'hunting' => 'Hunting',
        'gymnastics' => 'Gymnastics',
        'shooting' => 'Shooting',
        'sports non-event' => 'Sports non-event',
        'news' => 'News',
        'public affairs' => 'Public Affairs',
        'newsmagazine' => 'Newsmagazine',
        'politics' => 'Public Affairs',
        'entertainment' => 'Entertainment',
        'community' => 'Community',
        'talk' => 'Talk',
        'interview' => 'Interview',
        'weather' => 'Weather',
        'comedy' => 'Comedy',
        'comedy-drama' => 'Comedy-Drama',
        'comedy drama' => 'Comedy-Drama',
        'romance-comedy' => 'Romance-Comedy',
        'romance comedy' => 'Romance-Comedy',
        'sitcom' => 'Sitcom',
        'comedy-romance' => 'Comedy-Romance',
        'comedy romance' => 'Comedy-Romance',
        'musical' => 'Musical',
        'music' => 'Music',
        'musical comedy' => 'Musical Comedy',
        'documentary' => 'Documentary',
        'history' => 'History',
        'biography' => 'Biography',
        'educational' => 'Educational',
        'education' => 'Educational',
        'animals' => 'Animals',
        'nature' => 'Nature',
        'health' => 'Health',
        'animation' => 'Animation',
        'animated' => 'Animated',
        'anime' => 'Anime',
        'children' => 'Children',
        'kids' => 'Children',
        'cartoon' => 'Cartoon',
        'family' => 'Family',
        'movie' => 'Movie',
        'film' => 'Movie',
        'drama' => 'Drama',
        'romance' => 'Romance',
        'historical drama' => 'Historical Drama',
        'outdoors' => 'Outdoors',
        'special' => 'Special',
        'reality' => 'Reality',
        'suspense' => 'Suspense',
        'horror' => 'Horror',
        'horror suspense' => 'Horror Suspense',
        'paranormal' => 'Paranormal',
        'thriller' => 'Thriller',
        'fantasy' => 'Fantasy',
        'action' => 'Action',
        'adventure' => 'Adventure',
        'action and adventure' => 'Action and Adventure',
        'action adventure' => 'Action and Adventure',
        'action & adventure' => 'Action and Adventure',
        'crime' => 'Crime',
        'crime drama' => 'Crime Drama',
        'mystery' => 'Mystery',
        'science fiction' => 'Science Fiction',
        'sci-fi' => 'Science Fiction',
        'sci fi' => 'Science Fiction',
        'series' => 'Series',
        'western' => 'Western',
        'soap' => 'Soap',
        'variety' => 'Variety',
        'war' => 'War',
        'law' => 'Law',
        'adults only' => 'Adults Only',
        'auto' => 'Auto',
        'collectibles' => 'Collectibles',
        'travel' => 'Travel',
        'shopping' => 'Shopping',
        'house garden' => 'House Garden',
        'home and garden' => 'Home and Garden',
        'gardening' => 'Gardening',
        'fitness health' => 'Fitness Health',
        'fitness' => 'Fitness',
        'home improvement' => 'Home Improvement',
        'how-to' => 'How-To',
        'how to' => 'How-To',
        'cooking' => 'Cooking',
        'fashion' => 'Fashion',
        'aviation' => 'Aviation',
        'dance' => 'Dance',
        'auction' => 'Auction',
        'art' => 'Art',
        'exercise' => 'Exercise',
        'parenting' => 'Parenting',
        'consumer' => 'Consumer',
        'game show' => 'Game Show',
        'gameshow' => 'Game Show',
        'other' => 'Other',
        'unknown' => 'Unknown',
        'religious' => 'Religious',
        'anthology' => 'Anthology',
    ];

    /**
     * Keyword patterns for title-based category detection.
     *
     * Used as a fallback when TMDB cannot find a match (live sports, news
     * broadcasts, kids channels, etc.). Keywords are matched with word
     * boundaries to prevent false positives.
     *
     * @var array<string, list<string>>
     */
    private const array TITLE_KEYWORD_CATEGORIES = [
        'Sports' => [
            // Motorsport
            'formel 1', 'formula 1', 'f1', 'motogp', 'nascar', 'dtm',
            'formel e', 'formula e', 'indycar', 'rallye', 'rally',
            // Football / Soccer
            'bundesliga', 'champions league', 'europa league', 'conference league',
            'premier league', 'la liga', 'serie a', 'ligue 1', 'eredivisie',
            'dfb-pokal', 'dfb pokal', 'copa america', 'euro 2024', 'em 2024',
            'world cup', 'weltmeisterschaft', 'copa del rey',
            'fifa', 'uefa', 'fußball', 'fussball', 'soccer',
            // US Sports
            'nfl', 'nba', 'nhl', 'mlb', 'mls', 'super bowl',
            // Tennis
            'wimbledon', 'roland garros', 'us open tennis', 'australian open',
            'atp', 'wta',
            // Winter Sports
            'biathlon', 'ski alpin', 'skispringen', 'ski jumping',
            'langlauf', 'cross-country skiing', 'bob', 'rodeln', 'luge',
            // Cycling
            'tour de france', 'giro d\'italia', 'vuelta',
            // Boxing / MMA
            'boxen', 'boxing', 'ufc', 'mma',
            // Other Sports
            'olympia', 'olympics', 'olympische spiele',
            'leichtathletik', 'athletics', 'handball', 'volleyball',
            'eishockey', 'ice hockey', 'golf', 'rugby', 'cricket',
            'darts', 'snooker', 'sportschau', 'sport1',
            'ringen', 'wrestling', 'schwimmen', 'swimming',
            // Additional broadcasters / disciplines
            'sport-clips', 'sky sport', 'dazn', 'eurosport',
            'reitsport', 'pferderennen', 'pferdesport',
            'segeln', 'rudern', 'kanu', 'turnen', 'gymnastik',
            'fechten', 'judo', 'karate', 'taekwondo',
        ],
        'News' => [
            'tagesschau', 'tagesthemen', 'heute', 'heute journal',
            'rtl aktuell', 'sat.1 nachrichten', 'newstime',
            'cnn', 'bbc news', 'sky news', 'euronews', 'al jazeera',
            'ntv', 'n-tv', 'welt news', 'ard extra', 'zdf spezial',
            'nachrichten', 'news', 'breaking news',
            'morgenmagazin', 'moma', 'frühstücksfernsehen',
            'presseclub', 'anne will', 'hart aber fair',
            'markus lanz', 'maischberger', 'sandra maischberger',
            'wetter', 'weather',
            // Additional EPG title patterns
            'zib', 'punkt 12', 'mittagsmagazin', 'logo!',
            'maybrit illner',
        ],
        'Kids' => [
            'kika', 'kinder', 'kids', 'junior',
            'nick', 'nickelodeon', 'nicktoons',
            'cartoon network', 'disney channel', 'disney junior',
            'super rtl', 'toggo',
            'sesamstraße', 'sesame street',
            'peppa pig', 'peppa wutz', 'paw patrol',
            'spongebob', 'bluey', 'bob der baumeister',
            'bob the builder', 'feuerwehrmann sam', 'fireman sam',
            'bibi blocksberg', 'bibi und tina', 'benjamin blümchen',
            'die sendung mit der maus', 'löwenzahn', 'wickie',
            // Additional kids EPG patterns
            'sandmann', 'sendung mit der maus', 'maus', 'pixi', 'heidi',
        ],
        'Documentary' => [
            'terra x', 'planet erde', 'planet earth',
            'national geographic', 'nat geo', 'discovery',
            'arte doku', 'zdf doku', 'ard doku',
            'dokumentation', 'documentary', 'doku',
            'history channel', 'history',
            'galileo', 'abenteuer leben', 'wissen',
            'quarks', 'nano', 'scobel', 'leschs kosmos',
            'woher wissen wir das', '37 grad', 'reportage',
            // Additional documentary title patterns
            'planet wissen', 'welt der wunder', 'auf entdeckungsreise',
            'expeditionen', 'mission erde', 'zdfinfo doku',
        ],
    ];

    /**
     * Additional title keywords that strongly indicate episodic TV content.
     *
     * These are used as a tiebreaker to force TV-only TMDB lookup for
     * commonly misclassified programme titles.
     *
     * @var list<string>
     */
    private const array EPISODIC_TITLE_KEYWORDS = [
        'soko ',
        'tatort',
        'polizeiruf',
        'watzmann ermittelt',
        'in aller freundschaft',
        'sturm der liebe',
        'großstadtrevier',
        'grossstadtrevier',
        'rote rosen',
        'gute zeiten schlechte zeiten',
        'gzsz',
    ];

    /**
     * Provide owned playlists that contain channels eligible for enrichment.
     *
     * @return array<string, string>
     */
    public function selectOptions(string $provider, PluginSelectOptionsContext $context): array
    {
        if ($provider !== 'enrichable_playlists' || ! $context->user) {
            return [];
        }

        return $this->enrichablePlaylistQuery($context->user)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Handle manual actions triggered from the plugin UI.
     */
    public function runAction(string $action, array $payload, PluginExecutionContext $context): PluginActionResult
    {
        $result = match ($action) {
            'enrich_epg' => $this->enrichEpg($payload, $context),
            'health_check' => $this->healthCheck($context),
            'clear_state' => $this->clearEnrichmentState($context),
            default => PluginActionResult::failure("Unsupported action [{$action}]."),
        };

        return $this->logRunResult($context, $result);
    }

    /**
     * Handle hooks dispatched by the host application.
     */
    public function runHook(string $hook, array $payload, PluginExecutionContext $context): PluginActionResult
    {
        if ($hook !== 'epg.cache.generated') {
            return $this->logRunResult($context, PluginActionResult::success("Hook [{$hook}] ignored - not relevant."));
        }

        $autoRun = $context->settings['auto_run_on_cache'] ?? true;
        if (! $autoRun) {
            return $this->logRunResult($context, PluginActionResult::success('Auto-run disabled - skipping.'));
        }

        $epgId = $payload['epg_id'] ?? null;
        $userId = $payload['user_id'] ?? null;

        if (! $epgId || ! $userId) {
            return $this->logRunResult($context, PluginActionResult::failure('Missing epg_id or user_id in hook payload.'));
        }

        if (! $context->user || (int) $userId !== (int) $context->user->getKey()) {
            return $this->logRunResult($context, PluginActionResult::failure('Hook user does not match the execution user.'));
        }

        $playlistIds = $this->ownedEnrichablePlaylistIds(
            $context->user,
            $this->normalizePlaylistIds($payload['playlist_ids'] ?? []),
        );

        if (empty($playlistIds)) {
            return $this->logRunResult($context, PluginActionResult::success('No owned, enrichable playlists in hook payload - skipping.'));
        }

        // Filter playlists if the user restricted auto-run to specific ones
        $configuredPlaylistIds = $context->settings['auto_run_playlists'] ?? [];
        if ($configuredPlaylistIds !== []) {
            $allowedPlaylistIds = $this->normalizePlaylistIds($configuredPlaylistIds);
            $allowedPlaylistIds = $this->ownedEnrichablePlaylistIds($context->user, $allowedPlaylistIds);
            $playlistIds = array_values(array_intersect($playlistIds, $allowedPlaylistIds));
            if (empty($playlistIds)) {
                return $this->logRunResult($context, PluginActionResult::success('No matching playlists for auto-run - skipping.'));
            }
        }

        $playlists = $this->enrichablePlaylistQuery($context->user)
            ->whereKey($playlistIds)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();

        $cacheMessage = "EPG cache generated (ID: {$epgId}). Running playlist-scoped enrichment.";
        $context->checkpoint(1, $cacheMessage, ['summary' => $cacheMessage], log: true);

        return $this->logRunResult($context, $this->enrichPlaylists($playlists, $context));
    }

    /**
     * Manual enrich action from UI.
     */
    private function enrichEpg(array $payload, PluginExecutionContext $context): PluginActionResult
    {
        $playlistId = $payload['playlist_id'] ?? null;

        if (! is_numeric($playlistId) || (int) $playlistId < 1) {
            return PluginActionResult::failure('Playlist is required.');
        }

        if (! $context->user) {
            return PluginActionResult::failure('An execution user is required to enrich a playlist.');
        }

        $playlistId = (int) $playlistId;
        $playlist = $this->enrichablePlaylistQuery($context->user)
            ->whereKey($playlistId)
            ->first();
        if (! $playlist) {
            return PluginActionResult::failure("Playlist [{$playlistId}] is not owned or is not enrichable.");
        }

        return $this->enrichPlaylists([$playlist->id => $playlist->name], $context);
    }

    /**
     * Enrich every distinct EPG source referenced by the selected playlists.
     *
     * @param  array<int, string>  $playlists  Playlist names keyed by ID
     */
    private function enrichPlaylists(array $playlists, PluginExecutionContext $context): PluginActionResult
    {
        $playlistIds = array_map('intval', array_keys($playlists));
        $epgIds = Channel::query()
            ->whereIn('playlist_id', $playlistIds)
            ->where('enabled', true)
            ->whereNotNull('epg_channel_id')
            ->whereHas('epgChannel')
            ->join('epg_channels', 'channels.epg_channel_id', '=', 'epg_channels.id')
            ->distinct()
            ->pluck('epg_channels.epg_id')
            ->all();

        if (empty($epgIds)) {
            return PluginActionResult::success('No active channels with EPG mappings in '.$this->playlistLabel($playlists).' - nothing to enrich.');
        }

        $totalChannels = $this->countTargetChannels($epgIds, $playlistIds);
        $playlistLabel = $this->playlistLabel($playlists);
        $startMessage = "Starting EPG enrichment for {$playlistLabel} ({$totalChannels} active channels across ".count($epgIds).' EPG source(s)).';
        $context->checkpoint(1, $startMessage, ['summary' => $startMessage], log: true);

        $progress = ['total' => 0, 'completed' => 0];
        $busyEpgIds = [];
        if ($context->settings['enrich_from_tmdb'] ?? true) {
            foreach ($epgIds as $epgId) {
                if ($this->resolveTargetChannelIds((int) $epgId, $playlistIds) === []) {
                    continue;
                }
                if (! $this->epgLockIsAvailable((int) $epgId)) {
                    $busyEpgIds[(int) $epgId] = true;

                    continue;
                }
                $epg = Epg::find((int) $epgId);
                if (! $epg) {
                    return PluginActionResult::failure("EPG [{$epgId}] not found.");
                }
                $census = $this->censusHostSnapshotProgrammes($epg, $context);
                if (! $census->success) {
                    return $census;
                }
                $progress['total'] += (int) ($census->data['programmes_counted'] ?? 0);
            }
        }

        $combinedStats = [];
        $notices = [];
        $modifiedEpgIds = [];

        foreach ($epgIds as $epgId) {
            $result = $this->doEnrich($epgId, $playlistIds, $context, $progress);

            if (! $result->success) {
                return $result;
            }

            unset($busyEpgIds[(int) $epgId]);

            if (empty($result->data)) {
                $notices[] = $result->summary;

                continue;
            }

            if (($result->data['skipped_busy'] ?? 0) > 0) {
                $busyEpgIds[(int) $epgId] = true;
                $notices[] = $result->summary;

                continue;
            }

            if (($result->data['programmes_updated'] ?? 0) > 0) {
                $modifiedEpgIds[] = (int) $epgId;
            }

            foreach ($result->data as $key => $value) {
                if (is_int($value)) {
                    $combinedStats[$key] = ($combinedStats[$key] ?? 0) + $value;
                } else {
                    $combinedStats[$key] = $value;
                }
            }
        }

        $notice = implode(' ', array_unique($notices));
        if ($busyEpgIds !== []) {
            $context->heartbeat('EPG enrichment is already in progress for one or more sources.', state: ['summary' => 'EPG enrichment is already in progress for one or more sources.']);
            $context->warning('EPG enrichment is already in progress for one or more sources.');

            return PluginActionResult::success("Enrichment is already in progress for {$playlistLabel}. {$notice}");
        }

        if (empty($combinedStats)) {
            $context->checkpoint(100, 'EPG enrichment finished.', ['summary' => 'EPG enrichment finished.'], log: true);
            return PluginActionResult::success("Enrichment finished for {$playlistLabel}: {$notice}");
        }

        $summary = "Enrichment complete for {$playlistLabel}: "
            .($combinedStats['programmes_updated'] ?? 0).'/'
            .($combinedStats['programmes_processed'] ?? 0).' programmes updated '
            ."across {$totalChannels} active channels.";
        if ($notice !== '') {
            $summary .= " {$notice}";
        }

        $finishMessage = 'EPG enrichment finished: '.$progress['completed'].' programmes checked.';
        $context->checkpoint(100, $finishMessage, ['summary' => $finishMessage], log: true);

        return PluginActionResult::success($summary, $combinedStats);
    }

    /**
     * @param  array<int, string>  $playlists
     */
    private function playlistLabel(array $playlists): string
    {
        $names = array_map(fn (string $name): string => "'{$name}'", array_values($playlists));

        return (count($names) === 1 ? 'playlist ' : 'playlists ').implode(', ', $names);
    }

    private function logRunResult(PluginExecutionContext $context, PluginActionResult $result): PluginActionResult
    {
        if ($result->success) {
            $context->info($result->summary);
        } elseif ($result->status === 'cancelled') {
            $context->warning($result->summary);
        } else {
            $context->error($result->summary);
        }

        return $result;
    }

    private function enrichablePlaylistQuery(object $user)
    {
        return Playlist::query()
            ->where('user_id', $user->getKey())
            ->whereHas('channels', function ($query): void {
                $query->where('enabled', true)
                    ->whereNotNull('epg_channel_id')
                    ->whereHas('epgChannel');
            });
    }

    /**
     * @param  array<int>  $playlistIds
     * @return array<int>
     */
    private function ownedEnrichablePlaylistIds(object $user, array $playlistIds): array
    {
        if (empty($playlistIds)) {
            return [];
        }

        return $this->enrichablePlaylistQuery($user)
            ->whereKey($playlistIds)
            ->pluck('id')
            ->all();
    }

    /**
     * @return array<int>
     */
    private function normalizePlaylistIds(mixed $playlistIds): array
    {
        if (! is_array($playlistIds)) {
            return [];
        }

        return array_values(array_unique(array_map(
            'intval',
            array_filter($playlistIds, fn ($id): bool => is_numeric($id) && (int) $id > 0),
        )));
    }


    /**
     * Core enrichment logic. Reads host-owned canonical snapshots and conditionally
     * applies TMDB patches only for channels mapped in the given playlists.
     *
     * @param  array<int>  $playlistIds  Playlist IDs to scope enrichment to
     */
    private function doEnrich(int $epgId, array $playlistIds, PluginExecutionContext $context, ?array &$progress = null): PluginActionResult
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory('plugin-data/epg-enricher');
        $lock = fopen($disk->path("plugin-data/epg-enricher/epg-{$epgId}.lock"), 'c');

        if ($lock === false) {
            return PluginActionResult::failure("Could not create enrichment lock for EPG [{$epgId}].");
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return PluginActionResult::success("Enrichment for EPG [{$epgId}] is already in progress - skipping.", ['skipped_busy' => 1]);
        }

        try {
            return $this->doEnrichLocked($epgId, $playlistIds, $context, $progress);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Check the existing per-source lock before an otherwise read-only census. The
     * lock is released immediately; the subsequent apply pass retains its own lock.
     */
    private function epgLockIsAvailable(int $epgId): bool
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory('plugin-data/epg-enricher');
        $lock = fopen($disk->path("plugin-data/epg-enricher/epg-{$epgId}.lock"), 'c');
        if ($lock === false) {
            return false;
        }
        $available = flock($lock, LOCK_EX | LOCK_NB);
        if ($available) {
            flock($lock, LOCK_UN);
        }
        fclose($lock);

        return $available;
    }

    /**
     * Run enrichment while the caller holds the EPG-specific lock.
     *
     * @param  array<int>  $playlistIds
     */
    private function doEnrichLocked(int $epgId, array $playlistIds, PluginExecutionContext $context, ?array &$progress = null): PluginActionResult
    {
        $epg = Epg::find($epgId);
        if (! $epg) {
            return PluginActionResult::failure("EPG [{$epgId}] not found.");
        }

        return $this->enrichHostSnapshotPages($epg, $epgId, $playlistIds, $context, $progress);
    }

    /**
     * Count a source using only bounded host snapshots. The count is intentionally a
     * separate read pass: snapshot() has no total field and the rows are not retained.
     */
    private function censusHostSnapshotProgrammes(Epg $epg, PluginExecutionContext $context): PluginActionResult
    {
        try {
            $service = app(EpgCacheEnrichmentService::class);
        } catch (\Throwable) {
            return PluginActionResult::failure('Host EPG enrichment API is unavailable; no cache files were accessed.');
        }
        if (! method_exists($service, 'snapshot')) {
            return PluginActionResult::failure('Host EPG enrichment API is unavailable; no cache files were accessed.');
        }

        $afterId = 0;
        $counted = 0;
        do {
            if ($context->cancellationRequested()) {
                return PluginActionResult::cancelled('Enrichment cancelled while finding programmes.', ['programmes_counted' => $counted]);
            }
            $snapshot = $service->snapshot($context, $epg, $afterId, 100);
            if (($snapshot['status'] ?? null) !== 'ok') {
                return PluginActionResult::failure('Could not read programme information.', ['programmes_counted' => $counted]);
            }
            foreach (($snapshot['programmes'] ?? []) as $_row) {
                if ($context->cancellationRequested()) {
                    return PluginActionResult::cancelled('Enrichment cancelled while finding programmes.', ['programmes_counted' => $counted]);
                }
                $counted++;
            }
            $context->heartbeat("Finding programmes: {$counted} found.");
            $afterId = $snapshot['next'] ?? null;
        } while ($afterId !== null);

        return PluginActionResult::success('Programme count finished.', ['programmes_counted' => $counted]);
    }

    /**
     * Enrich host-owned canonical programme snapshots and submit only conditional patches.
     */
    private function enrichHostSnapshotPages(Epg $epg, int $epgId, array $playlistIds, PluginExecutionContext $context, ?array &$progress = null): PluginActionResult
    {
        try {
            $service = app(EpgCacheEnrichmentService::class);
        } catch (\Throwable) {
            return PluginActionResult::failure('Host EPG enrichment API is unavailable; no cache files were accessed.');
        }
        if (! method_exists($service, 'snapshot') || ! method_exists($service, 'apply')) {
            return PluginActionResult::failure('Host EPG enrichment API is unavailable; no cache files were accessed.');
        }
        $targetChannels = $this->resolveTargetChannelIds($epgId, $playlistIds);
        if ($targetChannels === []) {
            return PluginActionResult::success('No playlist channels are mapped to this EPG - nothing to enrich.');
        }
        $settings = $context->settings;
        try {
            (new PreservedPrimaryRepository)->cleanup();
        } catch (\Throwable) {
            return PluginActionResult::failure('Could not clean primary protection storage.');
        }
        if (! ($settings['enrich_from_tmdb'] ?? true)) {
            return PluginActionResult::success('TMDB enrichment is disabled - nothing to do.');
        }
        $tmdb = app(IdentityTmdbService::class);
        if (! $tmdb->isConfigured()) {
            return PluginActionResult::failure('TMDB API key not configured; no enrichment was applied.');
        }
        $tmdbLanguage = $this->effectiveTmdbLanguage($settings);
        $overwriteArtwork = (bool) (($settings['overwrite_existing'] ?? false) || ($settings['replace_existing_artwork'] ?? false));
        try {
            $this->setTmdbLanguage($tmdb, $tmdbLanguage);
        } catch (\Throwable) {
            return PluginActionResult::failure('TMDB language configuration could not be applied; no enrichment was applied.');
        }
        $tmdbCache = $this->loadTmdbCache();
        $tmdbSeasonCache = $this->loadTmdbSeasonCache();
        $imagesCache = $this->loadTmdbImagesCache();
        $settings['_identity_channel_names'] = $this->resolveIdentityChannelNames($epgId, $targetChannels);
        $seriesEvidence = $this->collectFreshSeriesBindings($service, $epg, $epgId, $targetChannels, $context, $settings, $tmdb, $tmdbCache, $tmdbSeasonCache, $imagesCache, $tmdbLanguage, $progress);
        if ($seriesEvidence instanceof PluginActionResult) {
            return $seriesEvidence;
        }
        $seriesBindings = $seriesEvidence['bindings'];
        $seriesEvidenceToken = $seriesEvidence['evidence'];
        $bindingStats = ['programmes_updated' => 0, 'posters_added' => 0];
        if ($seriesBindings !== []) {
            $bindingResult = $this->applyFreshSeriesArtworkBindings(
                $service,
                $epg,
                (string) $epgId,
                $tmdbLanguage,
                $targetChannels,
                $context,
                $seriesBindings,
                $seriesEvidenceToken,
                (bool) ($settings['enrich_posters'] ?? true),
                (bool) ($settings['enrich_backdrops'] ?? true),
                (bool) (($settings['overwrite_existing'] ?? false) || ($settings['replace_existing_artwork'] ?? false)),
                $progress,
            );
            if ($bindingResult instanceof PluginActionResult) {
                return $bindingResult;
            }
            $bindingStats = $bindingResult;
        }
        // Binding artwork is applied in a complete evidence-neutral guarded pass.
        // Ordinary metadata writes below intentionally use the legacy conditional API:
        // Core consumes evidence for those writes and must never receive a reused token.
        $seriesBindings = [];
        $seriesEvidenceToken = null;
        $stats = ['programmes_processed' => 0, 'programmes_updated' => $bindingStats['programmes_updated'], 'programmes_already_enriched' => 0, 'programmes_unmatched' => 0, 'programmes_missing_artwork' => 0, 'posters_added' => $bindingStats['posters_added'], 'categories_added' => 0, 'descriptions_added' => 0, 'channels_targeted' => count($targetChannels), 'tmdb_lookups' => 0, 'tmdb_cache_hits' => 0];
        $cacheReplayIds = [];
        $afterId = 0;
        $loggedCheckingProgrammeDetails = false;
        $loggedSavingUpdates = false;
        do {
            $snapshot = $service->snapshot($context, $epg, $afterId, 100);
            if (($snapshot['status'] ?? null) !== 'ok') {
                return PluginActionResult::failure('Could not read programme information.', $stats);
            }
            if (! $loggedCheckingProgrammeDetails) {
                $checkingMessage = $this->endUserProgressMessage('Checking programme details and artwork', $progress);
                $context->checkpoint($this->progressCheckpoint($progress), $checkingMessage, ['summary' => $checkingMessage], log: true);
                $loggedCheckingProgrammeDetails = true;
            } else {
                $context->heartbeat($this->endUserProgressMessage('Checking programme details and artwork', $progress));
            }
            $patches = [];
            $posterAdds = [];
            $pageStats = $stats;
            foreach (($snapshot['programmes'] ?? []) as $row) {
                if ($context->cancellationRequested()) {
                    return PluginActionResult::cancelled('Enrichment cancelled before saving updates.', $stats);
                }
                $programme = $row['programme'] ?? null;
                if (! is_array($programme) || ! in_array($programme['channel'] ?? null, $targetChannels, true)) {
                    continue;
                }
                $pageStats['programmes_processed']++;
                $result = $this->enrichProgrammeWithSettings($programme, $tmdb, $tmdbCache, $tmdbSeasonCache, $imagesCache, $settings, $epgId, $tmdbLanguage);
                $pageStats['tmdb_lookups'] += $result['lookup'] ? 1 : 0;
                $pageStats['tmdb_cache_hits'] += $result['cache_hit'] ? 1 : 0;
                if ($result['lookup'] && ! $result['cache_hit'] && ! $result['provider_match']) {
                    $cacheReplayIds[(int) ($row['id'] ?? 0)] = true;
                }
                $changes = $this->canonicalHostChanges($row['programme'], $programme, $overwriteArtwork);
                $published = array_replace($row['programme'], $changes);
                $missingArtwork = (($settings['enrich_posters'] ?? true) && ! $this->hasTrustedPoster($published))
                    || (($settings['enrich_backdrops'] ?? true) && ! $this->hasTrustedLandscapeIcon($published));
                $pageStats['programmes_missing_artwork'] += (int) $missingArtwork;
                $unmatched = $result['lookup'] && ! $result['provider_match'];
                $pageStats['programmes_unmatched'] += (int) $unmatched;
                if (isset($cacheReplayIds[(int) ($row['id'] ?? 0)])) {
                    $cacheReplayIds[(int) $row['id']] = ['missing_artwork' => $missingArtwork, 'unmatched' => $unmatched];
                }
                if ($changes === []) {
                    if (! $missingArtwork && ! $unmatched) {
                        $pageStats['programmes_already_enriched']++;
                    }
                    continue;
                }
                $patches[] = ['id' => $row['id'] ?? 0, 'hash' => $row['hash'] ?? '', 'changes' => $changes];
                $posterAdds[] = $this->patchAddsPoster($row['programme'], $changes);
            }
            $appliedPatches = [];
            if ($patches !== []) {
                if ($context->cancellationRequested()) {
                    return PluginActionResult::cancelled('Enrichment cancelled before saving updates.', $stats);
                }
                $savingMessage = $this->endUserProgressMessage('Saving updates', $progress);
                if (! $loggedSavingUpdates) {
                    $context->checkpoint($this->progressCheckpoint($progress), $savingMessage, ['summary' => $savingMessage], log: true);
                    $loggedSavingUpdates = true;
                } else {
                    $context->heartbeat($savingMessage, $this->progressCheckpoint($progress), ['summary' => $savingMessage]);
                }
                $appliedPatches = $patches;
                $appliedPosterAdds = $posterAdds;
                $apply = $service->apply($context, $epg, $patches);
                $status = $apply['status'] ?? 'unknown';
                if ($status === 'stale') {
                    if ($context->cancellationRequested()) {
                        return PluginActionResult::cancelled('Enrichment cancelled before checking programme details.', $stats);
                    }
                    // Without a run-wide generation token a stale later page may
                    // mean the entire store was rebuilt, including accepted pages.
                    // Do not claim completion after a page-local retry in that case.
                    if ($afterId !== 0) {
                        return PluginActionResult::failure('Programme store changed after earlier pages were processed; retry enrichment from the beginning.', $stats);
                    }
                    $retry = $service->snapshot($context, $epg, $afterId, 100);
                    if (($retry['status'] ?? null) !== 'ok') {
                        return PluginActionResult::failure('Could not read programme information.', $stats);
                    }
                    $retryPatches = [];
                    $retryPosterAdds = [];
                    $pageStats = $stats;
                    $cacheReplayIds = [];
                    foreach (($retry['programmes'] ?? []) as $retryRow) {
                        $retryProgramme = $retryRow['programme'] ?? [];
                        if (! is_array($retryProgramme) || ! in_array($retryProgramme['channel'] ?? null, $targetChannels, true)) {
                            continue;
                        }
                        $retryBefore = $retryProgramme;
                        $retryResult = $this->enrichProgrammeWithSettings($retryProgramme, $tmdb, $tmdbCache, $tmdbSeasonCache, $imagesCache, $settings, $epgId, $tmdbLanguage);
                        $retryChanges = $this->canonicalHostChanges($retryBefore, $retryProgramme, $overwriteArtwork);
                        $retryPublished = array_replace($retryBefore, $retryChanges);
                        $missingArtwork = (($settings['enrich_posters'] ?? true) && ! $this->hasTrustedPoster($retryPublished))
                            || (($settings['enrich_backdrops'] ?? true) && ! $this->hasTrustedLandscapeIcon($retryPublished));
                        $unmatched = $retryResult['lookup'] && ! $retryResult['provider_match'];
                        $pageStats['programmes_processed']++;
                        $pageStats['tmdb_lookups'] += (int) $retryResult['lookup'];
                        $pageStats['tmdb_cache_hits'] += (int) $retryResult['cache_hit'];
                        $pageStats['programmes_missing_artwork'] += (int) $missingArtwork;
                        $pageStats['programmes_unmatched'] += (int) $unmatched;
                        if ($unmatched) {
                            $cacheReplayIds[(int) $retryRow['id']] = ['missing_artwork' => $missingArtwork, 'unmatched' => true];
                        }
                        if ($retryChanges === []) {
                            if (! $missingArtwork && ! $unmatched) {
                                $pageStats['programmes_already_enriched']++;
                            }
                            continue;
                        }
                        $retryPatches[] = ['id' => $retryRow['id'] ?? 0, 'hash' => $retryRow['hash'] ?? '', 'changes' => $retryChanges];
                        $retryPosterAdds[] = $this->patchAddsPoster($retryBefore, $retryChanges);
                    }
                    $appliedPatches = $retryPatches;
                    $appliedPosterAdds = $retryPosterAdds;
                    if ($retryPatches !== [] && $context->cancellationRequested()) {
                        return PluginActionResult::cancelled('Enrichment cancelled before saving updates.', $stats);
                    }
                    $apply = $retryPatches === [] ? ['status' => 'noop'] : $service->apply($context, $epg, $retryPatches);
                    $status = $apply['status'] ?? 'unknown';
                    $snapshot = $retry;
                }
                if ($status === 'applied') {
                    $pageStats['programmes_updated'] += count($appliedPatches);
                    foreach ($appliedPatches as $index => $appliedPatch) {
                        $appliedChanges = $appliedPatch['changes'] ?? [];
                        $pageStats['posters_added'] += (int) ($appliedPosterAdds[$index] ?? false);
                        $pageStats['categories_added'] += (int) array_key_exists('category', $appliedChanges);
                        $pageStats['descriptions_added'] += (int) array_key_exists('desc', $appliedChanges);
                    }
                } elseif ($status !== 'noop') {
                    return PluginActionResult::failure('Could not save programme updates.', $stats);
                }
            }
            if (! $this->reconcilePrimaryPage($service, $epg, $context, $snapshot, $appliedPatches, $targetChannels, $afterId)) {
                return PluginActionResult::failure('Could not save primary protection.', $stats);
            }
            $stats = $pageStats;
            if ($progress !== null) {
                $progress['completed'] = (int) ($progress['completed'] ?? 0) + count($snapshot['programmes'] ?? []);
                $progress['total'] = max((int) ($progress['total'] ?? 0), $progress['completed']);
                $percentage = $progress['total'] > 0
                    ? min(99, (int) floor(($progress['completed'] * 100) / $progress['total']))
                    : 99;
                $context->heartbeat($this->endUserProgressMessage('Checking programme details and artwork', $progress), $percentage, ['summary' => $this->endUserProgressMessage('Checking programme details and artwork', $progress)]);
            }
            $afterId = $snapshot['next'] ?? null;
        } while ($afterId !== null);

        // A later occurrence can establish a cache entry that an earlier occurrence
        // with the same evidence missed during the forward-only pass. Replay the now
        // complete cache once without permitting any additional provider request, so
        // persistence is independent of programme row order and request budgets stay
        // unchanged.
        $afterId = 0;
        while ($cacheReplayIds !== []) {
            $snapshot = $service->snapshot($context, $epg, $afterId, 100);
            if (($snapshot['status'] ?? null) !== 'ok') {
                return PluginActionResult::failure('Could not read programme information for cache replay.', $stats);
            }
            $patches = [];
            $posterAdds = [];
            foreach (($snapshot['programmes'] ?? []) as $row) {
                if ($context->cancellationRequested()) {
                    return PluginActionResult::cancelled('Enrichment cancelled before saving cached updates.', $stats);
                }
                $programme = $row['programme'] ?? null;
                if (! isset($cacheReplayIds[(int) ($row['id'] ?? 0)])
                    || ! is_array($programme)
                    || ! in_array($programme['channel'] ?? null, $targetChannels, true)) {
                    continue;
                }
                $result = $this->enrichProgrammeWithSettings(
                    $programme,
                    $tmdb,
                    $tmdbCache,
                    $tmdbSeasonCache,
                    $imagesCache,
                    $settings,
                    $epgId,
                    $tmdbLanguage,
                    false,
                );
                if (! $result['cache_hit']) {
                    continue;
                }
                $replayId = (int) $row['id'];
                if ($cacheReplayIds[$replayId]['unmatched'] ?? false) {
                    $stats['programmes_unmatched']--;
                    $cacheReplayIds[$replayId]['unmatched'] = false;
                }
                $changes = $this->canonicalHostChanges($row['programme'], $programme, $overwriteArtwork);
                $replayPublished = array_replace($row['programme'], $changes);
                $cacheReplayIds[$replayId]['replay_complete'] = (! ($settings['enrich_posters'] ?? true) || $this->hasTrustedPoster($replayPublished))
                    && (! ($settings['enrich_backdrops'] ?? true) || $this->hasTrustedLandscapeIcon($replayPublished));
                if ($changes === []) {
                    continue;
                }
                $patches[] = ['id' => $row['id'] ?? 0, 'hash' => $row['hash'] ?? '', 'changes' => $changes];
                $posterAdds[] = $this->patchAddsPoster($row['programme'], $changes);
            }
            if ($patches !== []) {
                $context->heartbeat($this->endUserProgressMessage('Saving cached updates', $progress));
                $apply = $service->apply($context, $epg, $patches);
                $status = $apply['status'] ?? 'unknown';
                if ($status === 'applied') {
                    $stats['programmes_updated'] += count($patches);
                    foreach ($patches as $index => $patch) {
                        $changes = $patch['changes'] ?? [];
                        // Missing-artwork counters describe the accepted output, not
                        // the earlier failed lookup repaired by this replay.
                        if (($cacheReplayIds[(int) $patch['id']]['missing_artwork'] ?? false)
                            && ($cacheReplayIds[(int) $patch['id']]['replay_complete'] ?? false)) {
                            $stats['programmes_missing_artwork']--;
                            $cacheReplayIds[(int) $patch['id']]['missing_artwork'] = false;
                        }
                        $stats['posters_added'] += (int) ($posterAdds[$index] ?? false);
                        $stats['categories_added'] += (int) array_key_exists('category', $changes);
                        $stats['descriptions_added'] += (int) array_key_exists('desc', $changes);
                    }
                } elseif ($status !== 'noop') {
                    return PluginActionResult::failure('Could not save cached programme updates.', $stats);
                }
            }
            if (! $this->reconcilePrimaryPage($service, $epg, $context, $snapshot, $patches, $targetChannels, $afterId)) {
                return PluginActionResult::failure('Could not save primary protection.', $stats);
            }
            $afterId = $snapshot['next'] ?? null;
            if ($afterId === null) {
                break;
            }
        }

        $this->saveTmdbCache($tmdbCache);
        $this->saveTmdbSeasonCache($tmdbSeasonCache);
        $this->saveTmdbImagesCache($imagesCache);
        return PluginActionResult::success("Enrichment complete for '{$epg->name}': {$stats['programmes_updated']}/{$stats['programmes_processed']} programmes updated.", $stats);
    }

    /**
     * Keep execution status understandable without exposing host implementation details.
     */
    private function endUserProgressMessage(string $phase, ?array $progress): string
    {
        if ($progress === null) {
            return $phase.'.';
        }

        return $phase.': '.(int) ($progress['completed'] ?? 0).'/'.(int) ($progress['total'] ?? 0).' checked.';
    }

    private function progressCheckpoint(?array $progress): int
    {
        if ($progress === null || (int) ($progress['total'] ?? 0) < 1) {
            return 5;
        }

        return max(5, min(99, (int) floor(((int) ($progress['completed'] ?? 0) * 100) / (int) $progress['total'])));
    }

    private function reconcilePrimaryPage(object $service, Epg $epg, PluginExecutionContext $context, array $snapshot, array $patches, array $targetChannels, int $afterId): bool
    {
        $repository = new PreservedPrimaryRepository;
        try {
            if (! $repository->supported()) { return true; }
            $readback = $service->snapshot($context, $epg, $afterId, 100);
            if (($readback['status'] ?? null) !== 'ok') { return false; }
            $current = [];
            foreach ($readback['programmes'] ?? [] as $row) {
                $programme = $row['programme'] ?? [];
                $slot = PreservedPrimaryRepository::slot((int) $epg->id, $programme);
                if ($slot !== null) {
                    $current[$slot['key']][] = $programme;
                }
            }
            $changes = array_column($patches, 'changes', 'id');
            foreach ($snapshot['programmes'] ?? [] as $row) {
                $before = $row['programme'] ?? [];
                if (! in_array($before['channel'] ?? null, $targetChannels, true)) { continue; }
                $slot = PreservedPrimaryRepository::slot((int) $epg->id, $before);
                if ($slot === null) { continue; }
                $expected = array_replace($before, $changes[$row['id']] ?? []);
                $matches = $current[$slot['key']] ?? [];
                if (count($matches) !== 1
                    || \AppLocalPlugins\EpgEnricher\Services\PreservedPrimaryKey::identity($matches[0]) !== \AppLocalPlugins\EpgEnricher\Services\PreservedPrimaryKey::identity($expected)
                    || ($matches[0]['icon'] ?? null) !== ($expected['icon'] ?? null)) {
                    $repository->remove((int) $epg->id, $slot['key']);
                    continue;
                }
                $repository->reconcile((int) $epg->id, $before, $matches[0], $context->settings);
            }
            return true;
        } catch (\Throwable) {
            Log::warning('EPG Enricher could not persist canonical primary protection.');
            return false;
        }
    }

    private function enrichCopy(array $programme, TmdbService $tmdb, array &$tmdbCache, array &$tmdbSeasonCache, array &$imagesCache, array $settings, int $epgId, string $tmdbLanguage): array
    {
        $this->enrichProgrammeWithSettings($programme, $tmdb, $tmdbCache, $tmdbSeasonCache, $imagesCache, $settings, $epgId, $tmdbLanguage);
        return $programme;
    }

    /** @return array<string, list<string>> */
    private function resolveIdentityChannelNames(int $epgId, array $targetChannels): array
    {
        $names = [];
        try {
            $channels = EpgChannel::query()->where('epg_id', $epgId)->whereIn('channel_id', $targetChannels)
                ->get(['channel_id', 'display_name', 'additional_display_names']);
            foreach ($channels as $channel) {
                if (! is_string($channel->channel_id)) {
                    continue;
                }
                $values = is_array($channel->additional_display_names) ? $channel->additional_display_names : [];
                $values[] = $channel->display_name;
                foreach ($values as $name) {
                    if (is_string($name) && trim($name) !== '') {
                        $names[$channel->channel_id][] = trim($name);
                    }
                }
            }
        } catch (\Throwable) {
            // Older hosts may not expose additional names. Missing sender evidence
            // is never an identity rejection and must not disable ordinary matching.
            return [];
        }

        return $names;
    }

    private function enrichProgrammeWithSettings(array &$programme, TmdbService $tmdb, array &$tmdbCache, array &$tmdbSeasonCache, array &$imagesCache, array $settings, int $epgId, string $tmdbLanguage, bool $allowProviderLookup = true): array
    {
        $overwriteMetadata = (bool) ($settings['overwrite_existing'] ?? false);
        $overwriteArtwork = $overwriteMetadata || (bool) ($settings['replace_existing_artwork'] ?? false);

        return $this->enrichProgrammeFromTmdb($programme, $tmdb, $tmdbCache, $overwriteMetadata, (bool) ($settings['enrich_categories'] ?? true), (bool) ($settings['enrich_descriptions'] ?? true), (bool) ($settings['enrich_posters'] ?? true), (bool) ($settings['enrich_backdrops'] ?? true), (bool) ($settings['map_genres_to_epg_categories'] ?? $settings['map_emby_genres'] ?? false), (bool) ($settings['map_genres_to_kodi_guide_genres'] ?? false), (bool) ($settings['keyword_category_detection'] ?? true), (bool) ($settings['enrich_episode_details'] ?? true), $tmdbSeasonCache, $imagesCache, ['epg_source_id' => (string) $epgId, 'tmdb_language' => $tmdbLanguage, 'channel_names' => $settings['_identity_channel_names'][$programme['channel'] ?? ''] ?? []], $allowProviderLookup, $overwriteArtwork);
    }

    /** @return array{bindings: array<string, array>, evidence: ?string}|PluginActionResult */
    private function collectFreshSeriesBindings(object $service, Epg $epg, int $epgId, array $targetChannels, PluginExecutionContext $context, array $settings, TmdbService $tmdb, array &$tmdbCache, array &$tmdbSeasonCache, array &$imagesCache, string $tmdbLanguage, ?array $progress = null): array|PluginActionResult
    {
        // Cross-row reuse requires the additive host evidence capability. Older hosts
        // retain ordinary per-row enrichment but cannot establish a safe binding.
        if (! method_exists($service, 'guardedSnapshot') || ! method_exists($service, 'guardedApply')) {
            return ['bindings' => [], 'evidence' => null];
        }

        $fresh = [];
        // Persisted DTO caches are useful for ordinary per-row enrichment but can never
        // prove a current binding. These invocation-local caches force one fresh
        // candidate/episode/image validation and only deduplicate work within this pass.
        $freshTmdbCache = [];
        $freshTmdbSeasonCache = [];
        $freshImagesCache = [];
        $checked = 0;
        $afterId = 0;
        $evidence = null;
        $loggedCheckingProgrammeDetails = false;
        do {
            if ($context->cancellationRequested()) {
                return PluginActionResult::cancelled('Enrichment cancelled while checking programme details.', ['channels_targeted' => count($targetChannels)]);
            }
            $snapshot = $service->guardedSnapshot($context, $epg, $afterId, 100, $evidence);
            if (($snapshot['status'] ?? null) === 'unsupported' && $afterId === 0 && $evidence === null) {
                return ['bindings' => [], 'evidence' => null];
            }
            if (($snapshot['status'] ?? null) !== 'ok' || ! is_string($snapshot['evidence'] ?? null)) {
                return PluginActionResult::failure('Could not read programme information.', []);
            }
            $evidence = $snapshot['evidence'];
            if (! $loggedCheckingProgrammeDetails) {
                $context->checkpoint($this->progressCheckpoint($progress), 'Checking programme details and artwork.', ['summary' => 'Checking programme details and artwork.'], log: true);
                $loggedCheckingProgrammeDetails = true;
            } else {
                $context->heartbeat('Checking programme details and artwork.');
            }
            foreach (($snapshot['programmes'] ?? []) as $row) {
                if ($context->cancellationRequested()) {
                    return PluginActionResult::cancelled('Enrichment cancelled while checking programme details.', ['channels_targeted' => count($targetChannels)]);
                }
                $programme = $row['programme'] ?? null;
                if (! is_array($programme) || ! in_array($programme['channel'] ?? null, $targetChannels, true)) {
                    continue;
                }
                if ((++$checked % 25) === 0) {
                    $context->heartbeat('Checking programme details and artwork.');
                }
                $result = $this->enrichProgrammeWithSettings($programme, $tmdb, $freshTmdbCache, $freshTmdbSeasonCache, $freshImagesCache, $settings, $epgId, $tmdbLanguage);
                if (isset($result['fresh_series_binding']) && is_array($result['fresh_series_binding'])) {
                    $fresh[] = $result['fresh_series_binding'];
                }
            }
            $afterId = $snapshot['next'] ?? null;
        } while ($afterId !== null);

        $bindings = $this->buildFreshSeriesBindings($fresh);
        return ['bindings' => $bindings, 'evidence' => $bindings === [] ? null : $evidence];
    }

    /** @return array{programmes_updated:int,posters_added:int}|PluginActionResult */
    private function applyFreshSeriesArtworkBindings(object $service, Epg $epg, string $epgSourceId, string $tmdbLanguage, array $targetChannels, PluginExecutionContext $context, array $bindings, string $evidence, bool $enrichPosters, bool $enrichBackdrops, bool $overwriteArtwork, ?array $progress = null): array|PluginActionResult
    {
        $afterId = 0;
        $updated = 0;
        $postersAdded = 0;
        $context->checkpoint($this->progressCheckpoint($progress), 'Applying validated series artwork.', ['summary' => 'Applying validated series artwork.'], log: true);
        $loggedSavingSeriesArtwork = false;
        do {
            if ($context->cancellationRequested()) {
                return PluginActionResult::cancelled('Enrichment cancelled before saving series artwork.', ['programmes_updated' => $updated]);
            }
            $snapshot = $service->guardedSnapshot($context, $epg, $afterId, 100, $evidence);
            if (($snapshot['status'] ?? null) !== 'ok') {
                return PluginActionResult::failure('Could not read programme information.', ['programmes_updated' => $updated]);
            }
            $context->heartbeat('Applying validated series artwork.');
            $patches = [];
            $posterAdds = [];
            foreach (($snapshot['programmes'] ?? []) as $row) {
                if ($context->cancellationRequested()) {
                    return PluginActionResult::cancelled('Enrichment cancelled before saving series artwork.', ['programmes_updated' => $updated]);
                }
                $programme = $row['programme'] ?? null;
                if (! is_array($programme) || ! in_array($programme['channel'] ?? null, $targetChannels, true)) {
                    continue;
                }
                $seriesKey = $this->providerSeriesBindingKey($programme, $epgSourceId, $tmdbLanguage);
                if ($seriesKey === null || ! isset($bindings[$seriesKey])
                    || ! $this->applyFreshSeriesArtworkBinding($programme, $bindings[$seriesKey], $enrichPosters, $enrichBackdrops, $overwriteArtwork)) {
                    continue;
                }
                $changes = $this->canonicalHostChanges($row['programme'], $programme, $overwriteArtwork);
                if ($changes === [] || array_diff(array_keys($changes), ['icon', 'images']) !== []) {
                    continue;
                }
                $patches[] = ['id' => $row['id'] ?? 0, 'hash' => $row['hash'] ?? '', 'changes' => $changes];
                $posterAdds[] = $this->patchAddsPoster($row['programme'], $changes);
            }
            if ($patches !== []) {
                if (! $loggedSavingSeriesArtwork) {
                    $context->checkpoint($this->progressCheckpoint($progress), 'Saving validated series artwork.', ['summary' => 'Saving validated series artwork.'], log: true);
                    $loggedSavingSeriesArtwork = true;
                } else {
                    $context->heartbeat('Saving validated series artwork.', $this->progressCheckpoint($progress), ['summary' => 'Saving validated series artwork.']);
                }
                $apply = $service->guardedApply($context, $epg, $patches, $evidence);
                $status = $apply['status'] ?? 'unknown';
                if (! in_array($status, ['applied', 'noop'], true)) {
                    return PluginActionResult::failure('Could not save programme updates.', ['programmes_updated' => $updated]);
                }
                if ($status === 'applied') {
                    $updated += count($patches);
                    foreach ($posterAdds as $posterAdded) {
                        $postersAdded += (int) $posterAdded;
                    }
                }
                if (! $this->reconcilePrimaryPage($service, $epg, $context, $snapshot, $patches, $targetChannels, $afterId)) {
                    return PluginActionResult::failure('Could not save primary protection.', ['programmes_updated' => $updated]);
                }
                if (! is_string($apply['evidence'] ?? null) || trim($apply['evidence']) === '') {
                    // The accepted batch consumed the proof. Do not reuse it on another page.
                    break;
                }
                $evidence = $apply['evidence'];
            }
            $afterId = $snapshot['next'] ?? null;
        } while ($afterId !== null);

        return ['programmes_updated' => $updated, 'posters_added' => $postersAdded];
    }

    private function providerSeriesBindingKey(array $programme, string $epgSourceId, string $tmdbLanguage): ?string
    {
        $values = [];
        foreach ((array) ($programme['episode_nums'] ?? []) as $entry) {
            if (! is_array($entry) || mb_strtolower(trim((string) ($entry['system'] ?? ''))) !== 'm3u-editor:series-id') {
                continue;
            }
            if (! is_string($entry['value'] ?? null)) {
                return null;
            }
            $value = trim($entry['value']);
            if (preg_match('/\Agracenote:SH\d{8,}0000\z/D', $value) !== 1) {
                return null;
            }
            $values[] = $value;
        }
        if (count($values) !== 1 || trim($epgSourceId) === '' || trim($tmdbLanguage) === '') {
            return null;
        }

        return trim($epgSourceId).'|'.mb_strtolower(trim($tmdbLanguage)).'|'.$values[0];
    }

    /** @return array<string, array{tmdb_id:int,media_type:string,poster:?array,backdrop:?array}> */
    private function buildFreshSeriesBindings(array $fresh): array
    {
        $byKey = [];
        foreach ($fresh as $candidate) {
            if (! is_array($candidate)
                || ($candidate['logic'] ?? null) !== self::ENRICHMENT_LOGIC_VERSION
                || ($candidate['decision'] ?? null) !== 'fresh_episode_validated'
                || ! is_array($candidate['validation_path'] ?? null)
                || ($candidate['validation_path']['path'] ?? null) !== 'unique_episode_title'
                || ! is_int($candidate['validation_path']['season'] ?? null)
                || ! is_int($candidate['validation_path']['episode'] ?? null)
                || ! is_string($candidate['validation_path']['subtitle'] ?? null)
                || ! is_string($candidate['series_key'] ?? null)
                || ! is_string($candidate['cache_key'] ?? null)
                || ! is_int($candidate['season'] ?? null)
                || ! is_int($candidate['episode'] ?? null)
                || ! is_string($candidate['subtitle'] ?? null)
                || trim($candidate['subtitle']) === ''
                || ! is_int($candidate['tmdb_id'] ?? null)
                || ($candidate['media_type'] ?? null) !== 'tv') {
                continue;
            }
            $byKey[$candidate['series_key']][(string) $candidate['tmdb_id']] = $candidate;
        }
        $bindings = [];
        foreach ($byKey as $key => $candidates) {
            if (count($candidates) !== 1) {
                continue;
            }
            $binding = array_values($candidates)[0];
            $bindings[$key] = ['tmdb_id' => $binding['tmdb_id'], 'media_type' => 'tv', 'poster' => $binding['poster'] ?? null, 'backdrop' => $binding['backdrop'] ?? null];
        }
        return $bindings;
    }

    private function applyFreshSeriesArtworkBinding(array &$programme, array $binding, bool $enrichPosters, bool $enrichBackdrops, bool $overwriteArtwork = false): bool
    {
        if (($binding['media_type'] ?? null) !== 'tv') {
            return false;
        }
        $changed = false;
        if (! $overwriteArtwork && trim((string) ($programme['icon'] ?? '')) !== '') {
            $enrichPosters = false;
            $enrichBackdrops = $enrichBackdrops && $this->hasTrustedPoster($programme);
        }
        if ($enrichPosters && ($overwriteArtwork || ! $this->hasTrustedPoster($programme)) && $this->isReusableSeriesArtwork($binding['poster'] ?? null, 'poster')) {
            $programme['images'] = is_array($programme['images'] ?? null) ? $programme['images'] : [];
            if ($overwriteArtwork) {
                $programme['images'] = $this->withoutArtworkRoles($programme['images'], ['poster']);
            }
            $programme['images'][] = $binding['poster'];
            $changed = true;
        }
        if ($enrichBackdrops && ($overwriteArtwork || ! $this->hasTrustedLandscapeIcon($programme)) && $this->isReusableSeriesArtwork($binding['backdrop'] ?? null, 'backdrop')) {
            $programme['images'] = is_array($programme['images'] ?? null) ? $programme['images'] : [];
            if ($overwriteArtwork) {
                $programme['images'] = $this->withoutArtworkRoles($programme['images'], ['backdrop', 'fanart']);
            }
            $programme['images'][] = $binding['backdrop'];
            $changed = true;
        }
        if ($changed) {
            $this->finalizeImageSerialization($programme, false, $overwriteArtwork);
        }
        return $changed;
    }

    /** @param array<int, mixed> $images */
    private function withoutArtworkRoles(array $images, array $roles): array
    {
        return array_values(array_filter(
            $images,
            fn (mixed $image): bool => ! is_array($image)
                || ! in_array(strtolower(trim((string) ($image['type'] ?? ''))), $roles, true),
        ));
    }

    private function isReusableSeriesArtwork(mixed $image, string $role): bool
    {
        if (! is_array($image) || ($image['type'] ?? null) !== $role || ($image['source'] ?? null) !== 'tmdb' || ($image['scope'] ?? null) !== 'programme'
            || ($image['geometry_source'] ?? null) !== 'tmdb_dimensions'
            || ! is_string($image['url'] ?? null) || ! is_numeric($image['width'] ?? null) || ! is_numeric($image['height'] ?? null)
            || (float) $image['width'] <= 0 || (float) $image['height'] <= 0) {
            return false;
        }
        return $role === 'poster' ? $this->isTrustedPortraitImage($image) : $this->isTrustedLandscapeImage($image);
    }

    private function canonicalHostChanges(array $before, array $after, bool $overwriteArtwork = false): array
    {
        $changes = [];
        if (array_key_exists('icon', $before) && ! array_key_exists('icon', $after)) {
            $changes['icon'] = '';
        }
        foreach (['title', 'subtitle', 'desc', 'category', 'episode_num', 'episode_nums', 'rating', 'icon', 'new', 'previously_shown', 'premiere', 'production_year'] as $field) {
            if (array_key_exists($field, $after) && ($after[$field] ?? null) !== ($before[$field] ?? null)) {
                $changes[$field] = $after[$field];
            }
        }
        if (($after['images'] ?? []) !== ($before['images'] ?? [])) {
            $beforeImages = [];
            $canReplaceImages = true;
            foreach ((array) ($before['images'] ?? []) as $image) {
                $canonicalImage = $this->canonicalHostImage($image);
                if ($canonicalImage !== null) {
                    $beforeImages[] = $canonicalImage;
                } elseif ($this->isHostValidUntypedImage($image)) {
                    $beforeImages[] = $image;
                } elseif (! $overwriteArtwork) {
                    $canReplaceImages = false;
                    break;
                }
            }
            $images = [];
            if ($canReplaceImages) {
                foreach ((array) ($after['images'] ?? []) as $image) {
                    $canonicalImage = $this->canonicalHostImage($image);
                    if ($canonicalImage !== null) {
                        // Legacy first/last serialization can repeat Primary. The
                        // canonical host must publish that typed poster only once.
                        if ($canonicalImage['type'] === 'poster' && in_array($canonicalImage, $images, true)) {
                            continue;
                        }
                        $images[] = $canonicalImage;
                    } elseif ($this->isHostValidUntypedImage($image)) {
                        $images[] = $image;
                    } else {
                        continue;
                    }
                }
            }
            if ($canReplaceImages && $images !== $beforeImages && ($images !== [] || ! $overwriteArtwork)) {
                $changes['images'] = $images;
            }
        }
        return $changes;
    }

    private function isHostValidUntypedImage(mixed $image): bool
    {
        if (! is_array($image)) {
            return false;
        }
        $keys = array_keys($image);
        sort($keys);
        if ($keys !== ['height', 'orient', 'size', 'type', 'url', 'width']) {
            return false;
        }

        return $image['type'] === ''
            && is_string($image['orient'])
            && is_int($image['width'])
            && is_int($image['height'])
            && is_int($image['size'])
            && is_string($image['url'])
            && $this->isCanonicalHostArtworkUrl($image['url']);
    }

    /** @return array{url: string, type: string, width: int, height: int, orient: string, size: int}|null */
    private function canonicalHostImage(mixed $image): ?array
    {
        if (! is_array($image)
            || ! is_string($image['url'] ?? null)
            || ! is_numeric($image['width'] ?? null)
            || ! is_numeric($image['height'] ?? null)
            || (float) $image['width'] <= 0
            || (float) $image['height'] <= 0
            || ! $this->isCanonicalHostArtworkUrl($image['url'])) {
            return null;
        }
        $type = match ($image['type'] ?? '') { 'screenshot' => 'still', default => $image['type'] ?? '' };
        if (! in_array($type, ['poster', 'backdrop', 'still', 'person', 'character'], true)
            || ($type === 'poster' && ! $this->isGenuinePortraitArtwork(['file_path' => $image['url']] + $image))) {
            return null;
        }

        return [
            'url' => $image['url'],
            'type' => $type,
            'width' => (int) $image['width'],
            'height' => (int) $image['height'],
            'orient' => is_string($image['orient'] ?? null)
                ? $image['orient']
                : ((int) $image['width'] >= (int) $image['height'] ? 'L' : 'P'),
            'size' => (int) ($image['size'] ?? 1),
        ];
    }

    private function isCanonicalHostArtworkUrl(string $url): bool
    {
        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private function patchAddsPoster(array $before, array $changes): bool
    {
        $existingPosterUrls = [];
        foreach ((array) ($before['images'] ?? []) as $image) {
            $canonicalImage = $this->canonicalHostImage($image);
            if (($canonicalImage['type'] ?? null) === 'poster') {
                $existingPosterUrls[(string) $canonicalImage['url']] = true;
            }
        }

        foreach (['images'] as $field) {
            foreach ((array) ($changes[$field] ?? []) as $image) {
                if (is_array($image)
                    && ($image['type'] ?? null) === 'poster'
                    && is_string($image['url'] ?? null)
                    && ! isset($existingPosterUrls[$image['url']])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Resolve EPG channel_id strings that are mapped in the given playlists.
     *
     * @param  array<int>  $playlistIds
     * @return array<string> canonical EPG channel IDs eligible for enrichment
     */
    private function resolveTargetChannelIds(int $epgId, array $playlistIds): array
    {
        if (empty($playlistIds)) {
            return [];
        }

        // Get EpgChannel IDs referenced by enabled channels in these playlists
        $epgChannelDbIds = Channel::query()
            ->whereIn('playlist_id', $playlistIds)
            ->where('enabled', true)
            ->whereNotNull('epg_channel_id')
            ->distinct()
            ->pluck('epg_channel_id');

        // Map enabled playlist channels to canonical EPG channel IDs for this source.
        return EpgChannel::query()
            ->where('epg_id', $epgId)
            ->whereIn('id', $epgChannelDbIds)
            ->pluck('channel_id')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Count how many enabled playlist channels target the given EPG(s).
     *
     * @param  array<int>|int  $epgIds
     * @param  array<int>  $playlistIds
     */
    private function countTargetChannels(array|int $epgIds, array $playlistIds): int
    {
        if (empty($playlistIds)) {
            return 0;
        }

        $epgIds = (array) $epgIds;

        return Channel::query()
            ->whereIn('playlist_id', $playlistIds)
            ->where('enabled', true)
            ->whereNotNull('epg_channel_id')
            ->whereHas('epgChannel', fn ($q) => $q->whereIn('epg_id', $epgIds))
            ->count();
    }

    /**
     * Enrich a single programme with TMDB data.
     * Skips programmes that already have artwork/descriptions (e.g. from Schedules Direct / Gracenote).
     *
     * @return array{changed: bool, poster: bool, category: bool, description: bool, lookup: bool, cache_hit: bool, provider_match: bool}
     */
    private function enrichProgrammeFromTmdb(
        array &$programme,
        TmdbService $tmdb,
        array &$cache,
        bool $overwrite,
        bool $enrichCategories,
        bool $enrichDescriptions,
        bool $enrichPosters,
        bool $enrichBackdrops,
        bool $mapGenresToEpgCategories,
        bool $mapGenresToKodiGuideGenres,
        bool $keywordDetection,
        bool $enrichEpisodeDetails,
        array &$tmdbSeasonCache,
        array &$imagesCache,
        array $lookupContext = [],
        bool $allowProviderLookup = true,
        bool $overwriteArtwork = false,
    ): array {
        $artworkOnlyOverwrite = ! $overwrite && $overwriteArtwork;
        $overwriteArtwork = $overwrite || $overwriteArtwork;
        $tmdbLanguage = $this->effectiveTmdbLanguage($lookupContext);
        $result = [
            'changed' => false,
            'poster' => false,
            'category' => false,
            'description' => false,
            'lookup' => false,
            'cache_hit' => false,
            'provider_match' => false,
        ];

        $title = $programme['title'] ?? '';
        if ($title === '') {
            return $result;
        }

        // Check if programme already has all data we'd enrich
        // (e.g. from Schedules Direct / Gracenote during EPG cache generation)
        $categoryValue = $programme['category'] ?? '';
        if (is_array($categoryValue)) {
            $existingCategory = implode(', ', array_values(array_filter(array_map(
                fn ($category): string => is_scalar($category) ? trim((string) $category) : '',
                $categoryValue,
            ), fn (string $category): bool => $category !== '')));
        } else {
            $existingCategory = is_scalar($categoryValue) ? trim((string) $categoryValue) : '';
        }
        $hasCategory = $existingCategory !== '';
        $hasDesc = ! empty($programme['desc']);
        $trustedLandscapeIcon = $this->hasTrustedLandscapeIcon($programme);
        $trustedNonTmdbLandscapeIcon = $this->hasTrustedNonTmdbLandscapeIcon($programme);
        $trustedPoster = $this->hasTrustedPoster($programme);

        $wantsArtwork = $enrichPosters || $enrichBackdrops;
        // Role requirements are independent: a usable backdrop is not evidence that
        // poster artwork exists, and a poster must not suppress a requested backdrop.
        $needsPoster = $enrichPosters && ($overwriteArtwork || ! $trustedPoster);
        $needsBackdrop = $enrichBackdrops && ($overwriteArtwork || ! $trustedLandscapeIcon);

        $seriesSignals = $this->detectSeriesSignals($programme);
        $hasEpisodicTitleKeyword = $this->hasEpisodicTitleKeyword($title);
        $isSeriesEpisode = $seriesSignals['is_series_episode'] || $hasEpisodicTitleKeyword;
        $hasEpisodicProviderId = (bool) preg_match('/^(EP|SH)\d+/i', trim((string) ($programme['episode_num'] ?? '')));
        $hasStrongSeriesSignals = $hasEpisodicTitleKeyword
            || $hasEpisodicProviderId
            || $seriesSignals['season'] !== null
            || $seriesSignals['episode'] !== null
            || $seriesSignals['confidence'] === 'high';
        $trustedEpisodeStillIcon = $this->hasTrustedEpisodeStillIcon($programme);
        $categoryMappingEnabled = $mapGenresToEpgCategories || $mapGenresToKodiGuideGenres;

        if (! $overwrite
            && (! $overwriteArtwork || ! $wantsArtwork)
            && (! $wantsArtwork || (! $needsPoster && ! $needsBackdrop && ! $trustedEpisodeStillIcon))
            && (! $wantsArtwork || ! $trustedNonTmdbLandscapeIcon)
            && ($hasCategory || ! $enrichCategories)
            && ($hasDesc || ! $enrichDescriptions)
            && (! $enrichEpisodeDetails || ! $hasStrongSeriesSignals || $trustedEpisodeStillIcon)) {
            if ($trustedLandscapeIcon && (! $overwriteArtwork || $wantsArtwork)
                && $this->finalizeImageSerialization($programme, true, $overwrite)) {
                $result['changed'] = true;
            }

            return $result;
        }

        // ── Keyword detection BEFORE TMDB ──────────────────────────────
        // Detect category from title keywords first (Sports, News, Kids, Documentary).
        // This prevents unnecessary TMDB lookups for live sports, news, etc. and avoids
        // wrong matches like "ALL IN - Die Bundesliga Highlight Show" → film "All In".
        $keywordCategory = null;
        if ($keywordDetection && $categoryMappingEnabled && $enrichCategories && ($overwrite || ! $hasCategory)) {
            $keywordCategory = $this->detectCategoryFromTitle($title);
            if ($keywordCategory !== null) {
                $programme['category'] = $mapGenresToKodiGuideGenres
                    ? $this->mapToKodiGuideGenre($keywordCategory, null)
                    : $keywordCategory;
                $result['category'] = true;
                $result['changed'] = true;
            }
        }

        // Keyword-only Sports/News entries normally skip TMDB, but missing requested
        // artwork roles still use the same bounded, validated matcher as other titles.
        if ($keywordCategory !== null
            && in_array($keywordCategory, ['Sports', 'News'], true)
            && ! $needsPoster
            && ! $needsBackdrop) {
            return $result;
        }

        // ── Extract base title ─────────────────────────────────────────
        // EPG titles are often "Series Name - Episode Title" or "Show: Subtitle".
        // Extract the base show name for fallback TMDB search.
        $baseExtracted = $this->extractBaseTitle($title);
        $baseTitle = $baseExtracted['title'];
        $year = $baseExtracted['year'];
        if (! $hasStrongSeriesSignals) {
            // A host production year describes the work, not an arbitrary date in
            // its plot. Episode production dates are not series premiere dates.
            $productionYear = $programme['production_year'] ?? null;
            if ((is_int($productionYear) || is_string($productionYear))
                && preg_match('/^(19\d{2}|20\d{2})$/D', (string) $productionYear)
                && (int) $productionYear <= (int) date('Y') + 2) {
                $year = (int) $productionYear;
            }
        }
        if ($year === null && ! $hasStrongSeriesSignals) {
            $desc = trim((string) ($programme['desc'] ?? ''));
            // Only explicit production labels or a conventional country/year
            // header provide year evidence. Story dates must never filter search.
            if (preg_match('/(?:\b(?:Produced in|Production year|Produktionsjahr|Herstellungsjahr)\s*:?\s*|^(?:USA|UK|US|GB|DE|FR|IT|ES|CA|AU|Deutschland|Frankreich|Großbritannien)(?:\s*\/\s*[A-Z]{2,3})*\s+|^(?:Spielfilm|Film|Thriller|Drama|Komödie|Dokumentation)\s+)(19\d{2}|20\d{2})\b/iu', $desc, $ym)) {
                $year = (int) $ym[1];
            }
        }
        $filmProviderWithSubtitle = preg_match('/^(MV|SP)\d+/i', trim((string) ($programme['episode_num'] ?? ''))) === 1
            && is_string($programme['subtitle'] ?? null) && trim($programme['subtitle']) !== '';
        if ($hasStrongSeriesSignals || $filmProviderWithSubtitle || ($year !== null && ($year < 1900 || $year > (int) date('Y') + 2))) {
            $year = null;
        }
        // Film/special markers are not strong series evidence. Probe TV first
        // without interpreting an episode/film production year as a TV premiere;
        // only native confirmed absence can authorize the separate full-film path.
        $forcedMediaType = ($hasStrongSeriesSignals || $filmProviderWithSubtitle) ? 'tv' : null;
        $description = trim((string) ($programme['desc'] ?? ''));
        $episodeSubtitle = $programme['subtitle'] ?? null;
        $episodeIdentity = [
            'season' => $seriesSignals['season'],
            'episode' => $seriesSignals['episode'],
            // Episode-title identity must come from a typed host string. Casting an
            // arbitrary DTO value would let arrays become the literal title "Array".
            'subtitle' => is_string($episodeSubtitle) ? trim($episodeSubtitle) : '',
        ];
        $channelNames = [];
        foreach (is_array($lookupContext['channel_names'] ?? null) ? $lookupContext['channel_names'] : [] as $name) {
            if (is_string($name) && $this->normalizeIdentityText($name) !== '') {
                $normalized = $this->normalizeIdentityText($name);
                $channelNames[$normalized] = true;
                // Feed quality is not a different network; retain the literal name too.
                $channelNames[preg_replace('/(?: (?:hd|fhd|uhd|4k|8k))+$/u', '', $normalized)] = true;
            }
        }
        $channelNames = array_keys($channelNames);
        sort($channelNames);
        $existingTmdbId = $programme['tmdb_id'] ?? null;
        $existingTmdbId = is_scalar($existingTmdbId) ? trim((string) $existingTmdbId) : null;
        $cacheScope = [
            'epg_source_id' => trim((string) ($lookupContext['epg_source_id'] ?? '')),
            'tmdb_language' => mb_strtolower(trim((string) ($lookupContext['tmdb_language'] ?? ''))),
            'media_type' => $forcedMediaType,
            'tmdb_id' => $existingTmdbId !== '' ? $existingTmdbId : null,
            'channel' => is_string($programme['channel'] ?? null) ? $programme['channel'] : '',
            'channel_names' => $channelNames,
        ];
        $lookupEvidence = [
            'logic' => self::ENRICHMENT_LOGIC_VERSION,
            'scope' => $cacheScope,
            'title' => $this->normalizeCacheKey($title),
            'base_title' => $this->normalizeCacheKey($baseTitle),
            'year' => $year,
            'forced_media_type' => $forcedMediaType,
            'description' => $this->normalizeIdentityText($description),
            'episodic' => $isSeriesEpisode,
            'strong_series_signals' => $hasStrongSeriesSignals,
            'episodic_keyword' => $hasEpisodicTitleKeyword,
            'episodic_provider_id' => $hasEpisodicProviderId,
            'series_confidence' => $seriesSignals['confidence'],
            'season' => $seriesSignals['season'],
            'episode' => $seriesSignals['episode'],
            'film_subtitle' => $this->normalizeIdentityText($episodeIdentity['subtitle']),
            'film_work_year' => $programme['production_year'] ?? null,
            'film_provider_type' => preg_match('/^(MV|SP)\d+/i', trim((string) ($programme['episode_num'] ?? ''))) === 1,
        ];
        $episodeTitleEvidence = $this->normalizeIdentityText($episodeIdentity['subtitle']);
        $hasEpisodeTitleEvidence = $seriesSignals['season'] !== null
            && $seriesSignals['episode'] !== null
            && $episodeTitleEvidence !== '';
        if ($hasEpisodeTitleEvidence) {
            // Keep the cache change scoped to the new episode-validated matcher.
            $lookupEvidence['episode_title'] = $episodeTitleEvidence;
        }
        $evidenceHash = hash('sha256', json_encode($lookupEvidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $fullCacheKey = $this->normalizeCacheKey($title).'|'.$evidenceHash;
        $baseCacheKey = ($baseTitle !== $title) ? $this->normalizeCacheKey($baseTitle).'|'.$evidenceHash : null;
        $seriesBaseEvidence = [
            'logic' => self::ENRICHMENT_LOGIC_VERSION,
            'scope' => $cacheScope,
            'base_title' => $this->normalizeCacheKey($baseTitle),
            'year' => $year,
        ];
        if ($hasEpisodeTitleEvidence) {
            // A base-series result is reusable only for this exact episode identity.
            // Repeated episode titles (for example "Pilot") occur across seasons.
            $seriesBaseEvidence['episode_title'] = $episodeTitleEvidence;
            $seriesBaseEvidence['season'] = $seriesSignals['season'];
            $seriesBaseEvidence['episode'] = $seriesSignals['episode'];
        }
        $seriesBaseCacheKey = ($baseTitle !== $title && $hasStrongSeriesSignals)
            ? '__series_base|'.hash('sha256', json_encode($seriesBaseEvidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
            : null;

        // Keep description-sensitive entries isolated. Only strongly episodic records may
        // reuse a separately validated, exact primary TV-series match across episode titles.
        $this->removeInvalidTmdbCacheEntries($cache, [
            $fullCacheKey,
            $baseCacheKey,
            $seriesBaseCacheKey,
        ]);
        $episodeValidationPath = null;
        $requiresKeywordArtworkEvidence = $keywordCategory !== null
            && in_array($keywordCategory, ['Sports', 'News'], true);
        if (isset($cache[$fullCacheKey])) {
            $result['cache_hit'] = true;
            $tmdbData = $cache[$fullCacheKey];
        } elseif ($baseCacheKey !== null && isset($cache[$baseCacheKey])) {
            $result['cache_hit'] = true;
            $tmdbData = $cache[$baseCacheKey];
            $cache[$fullCacheKey] = $tmdbData; // Promote to full key for faster hits
        } elseif ($seriesBaseCacheKey !== null
            && isset($cache[$seriesBaseCacheKey])
            && $this->isReusableBaseSeriesMatch($cache[$seriesBaseCacheKey], $baseTitle)) {
            $result['cache_hit'] = true;
            $tmdbData = $cache[$seriesBaseCacheKey];
            $cache[$fullCacheKey] = $tmdbData;
        } else {
            if (! $allowProviderLookup) {
                return $result;
            }
            $result['lookup'] = true;

            // Strategy: try full title first (handles compound names like "CSI: Miami",
            // "NCIS: Los Angeles"), then fall back to base title if validation fails.
            $compoundIdentity = null;
            $episodeValidationPath = null;
            $tmdbData = $this->searchTmdbWithValidation(
                $tmdb,
                $title,
                $forcedMediaType,
                $year,
                $description,
                $compoundIdentity,
                null,
                $episodeIdentity,
                $episodeValidationPath,
                (string) ($lookupContext['tmdb_language'] ?? ''),
                $channelNames,
                $tvAbsence,
            );
            $matchedViaBase = false;

            if (! $tmdbData && $baseTitle !== $title) {
                $unusedCompoundIdentity = null;
                $tmdbData = $this->searchTmdbWithValidation(
                    $tmdb,
                    $baseTitle,
                    $forcedMediaType,
                    $year,
                    $description,
                    $unusedCompoundIdentity,
                    $compoundIdentity,
                    $episodeIdentity,
                    $episodeValidationPath,
                    (string) ($lookupContext['tmdb_language'] ?? ''),
                    $channelNames,
                    $baseTvAbsence,
                );
                $tvAbsence = $tvAbsence && $baseTvAbsence;
                $matchedViaBase = $tmdbData !== null;
            }

            if ($tmdbData === null && $forcedMediaType === 'tv' && $tvAbsence
                && $episodeIdentity['subtitle'] !== ''
                && ! $hasEpisodicTitleKeyword && ! $hasEpisodicProviderId) {
                $filmTitle = $title.' - '.$episodeIdentity['subtitle'];
                $filmYear = $programme['production_year'] ?? null;
                $filmYear = (is_int($filmYear) || is_string($filmYear))
                    && preg_match('/^(19\d{2}|20\d{2})$/D', (string) $filmYear)
                    && (int) $filmYear <= (int) date('Y') + 2 ? (int) $filmYear : null;
                $unusedCompoundIdentity = null;
                $film = $this->searchTmdbWithValidation($tmdb, $filmTitle, 'movie', $filmYear, $description, $unusedCompoundIdentity);
                if ($film !== null) {
                    $titleScore = max(
                        $this->titleMatchScore($filmTitle, (string) ($film['title'] ?? '')),
                        $this->titleMatchScore($filmTitle, (string) ($film['original_title'] ?? '')),
                    );
                    $date = $film['release_date'] ?? '';
                    $exactYear = $filmYear !== null && is_string($date) && str_starts_with($date, $filmYear.'-');
                    if ($titleScore === 1.0 && ($exactYear || $this->descriptionEvidenceScore($description, $film) >= 4)) {
                        $tmdbData = $film;
                    }
                }
            }

            // Title equality alone is sufficient for ordinary programme matching, but
            // not for live News/Sports labels: those commonly collide with unrelated
            // films and series. Keep the global matcher thresholds unchanged and demand
            // independent programme evidence before releasing artwork from this path.
            if ($tmdbData !== null
                && $requiresKeywordArtworkEvidence
                && ! $this->hasStrongKeywordArtworkIdentityEvidence($tmdbData, $description, $existingTmdbId)) {
                return $result;
            }

            if ($tmdbData !== null) {
                // Preserve successful evidence-specific identities. Abstentions are retried
                // because a transient candidate error must not become a durable cache miss.
                $cache[$fullCacheKey] = $tmdbData;
                if ($matchedViaBase && $baseCacheKey !== null) {
                    $cache[$baseCacheKey] = $tmdbData;
                }
                if ($matchedViaBase
                    && $seriesBaseCacheKey !== null
                    && $this->isReusableBaseSeriesMatch($tmdbData, $baseTitle)) {
                    $cache[$seriesBaseCacheKey] = $tmdbData;
                }
            }
        }

        // Revalidate cache hits as well. The cache key carries the current programme
        // evidence, but older entries may have been produced by a non-keyword path.
        if ($tmdbData !== null
            && $requiresKeywordArtworkEvidence
            && ! $this->hasStrongKeywordArtworkIdentityEvidence($tmdbData, $description, $existingTmdbId)) {
            return $result;
        }

        if (! $tmdbData) {
            if ($categoryMappingEnabled && $enrichCategories && ($overwrite || ! $hasCategory) && $isSeriesEpisode) {
                $programme['category'] = $mapGenresToKodiGuideGenres
                    ? $this->mapToKodiGuideGenre('Series', 'tv')
                    : 'Series';
                $result['category'] = true;
                $result['changed'] = true;
            }

            if ($trustedLandscapeIcon && ! $overwriteArtwork
                && $this->finalizeImageSerialization($programme, true, $overwrite)) {
                $result['changed'] = true;
            }

            return $result;
        }

        $result['provider_match'] = true;

        if (! $overwriteArtwork && trim((string) ($programme['icon'] ?? '')) !== '') {
            $enrichPosters = false;
            $enrichBackdrops = $enrichBackdrops && $trustedPoster;
        }

        // Cross-row artwork may only use records selected from this identity's current
        // TMDB images response; details URL fallbacks and prior programme images lack
        // the required identity and geometry provenance.
        $freshSeriesArtwork = ['poster' => null, 'backdrop' => null];

        // Enrich poster/icon
        $backdropUrl = null;
        $mediaType = $tmdbData['_media_type'] ?? null;

        // A details URL carries no geometry. Only the images response can qualify
        // a new poster; inventing 500x750 here bypassed explicit square rejection.
        // Existing provider/legacy artwork remains subject to Preserve above.

        $hasBackdropMetadata = false;
        $backdropRejected = false;

        // Erweiterte images-pipeline: hole zusätzliche varianten + logo
        if (($enrichPosters || $enrichBackdrops) && ! empty($tmdbData['tmdb_id']) && ! empty($mediaType)) {
            $creds = $this->getTmdbCredentials($tmdbLanguage);
            if ($creds !== null) {
                $imageSet = $this->fetchTmdbImages((int) $tmdbData['tmdb_id'], $mediaType, $imagesCache, $tmdbLanguage);
                if ($imageSet !== null) {
                    $hasBackdropMetadata = ! empty(array_filter(
                        $imageSet['backdrops'] ?? [],
                        fn (array $image): bool => ! empty($image['file_path'])
                    ));
                    $candidates = $this->selectImageSet(
                        $imageSet,
                        $creds['language'],
                        $tmdbData['backdrop_url'] ?? null,
                        $overwriteArtwork,
                    );
                    $selectedBackdrop = null;
                    $selectedPoster = null;
                    foreach ($candidates as $candidate) {
                        if (($candidate['type'] ?? null) === 'backdrop') {
                            $selectedBackdrop ??= $candidate;
                        }
                        if (($candidate['type'] ?? null) === 'poster') {
                            $selectedPoster ??= $candidate;
                        }
                    }

                    if ($enrichBackdrops && $hasBackdropMetadata) {
                        // The images response is the only bounded quality evidence. Do not
                        // promote a details backdrop when every returned candidate is weak.
                        $selectedBackdropUrls = array_column(array_filter(
                            $candidates,
                            fn (array $candidate): bool => ($candidate['type'] ?? null) === 'backdrop'
                        ), 'url');
                        $staleBackdropUrls = [];
                        if ($selectedBackdrop !== null) {
                            $programme['images'] = array_values(array_filter(
                                $programme['images'] ?? [],
                                function (array $image) use ($selectedBackdropUrls, &$staleBackdropUrls): bool {
                                    $isStaleTmdbBackdrop = ($image['type'] ?? null) === 'backdrop'
                                        && ($image['source'] ?? null) === 'tmdb'
                                        && ! in_array($image['url'] ?? null, $selectedBackdropUrls, true);
                                    if ($isStaleTmdbBackdrop && isset($image['url'])) {
                                        $staleBackdropUrls[] = $image['url'];
                                    }

                                    return ! $isStaleTmdbBackdrop;
                                }
                            ));
                        }
                        if ($staleBackdropUrls !== []) {
                            $result['changed'] = true;
                        }

                        if ($selectedBackdrop === null) {
                            $backdropRejected = true;
                            if (in_array($programme['icon'] ?? null, $staleBackdropUrls, true)) {
                                unset($programme['icon']);
                                $result['changed'] = true;
                            }
                            $rejection = [
                                'source' => 'tmdb',
                                'asset_type' => 'backdrop',
                                'reason' => 'no_backdrop_with_vote_evidence',
                            ];
                            if (($programme['artwork_rejection'] ?? null) !== $rejection) {
                                $programme['artwork_rejection'] = $rejection;
                                $result['changed'] = true;
                            }
                        } else {
                            $backdropUrl = $selectedBackdrop['url'];
                            if (isset($programme['artwork_rejection'])) {
                                unset($programme['artwork_rejection']);
                                $result['changed'] = true;
                            }
                        }
                        if ($this->recordArtworkDecision(
                            $programme,
                            $imageSet,
                            $selectedBackdrop,
                            $tmdbData,
                            $creds['language'],
                            $backdropRejected,
                        )) {
                            $result['changed'] = true;
                        }
                    }
                    if ($enrichPosters && $selectedPoster !== null && ($overwriteArtwork || ! $trustedPoster)) {
                        $programme['images'] = $overwriteArtwork
                            ? $this->withoutArtworkRoles($programme['images'] ?? [], ['poster'])
                            : array_values(array_filter(
                                $programme['images'] ?? [],
                                static fn (array $image): bool => ($image['type'] ?? null) !== 'poster'
                                    || ($image['source'] ?? null) !== 'tmdb',
                            ));
                    }
                    if ($overwriteArtwork && $enrichBackdrops && $selectedBackdrop !== null) {
                        $programme['images'] = $this->withoutArtworkRoles($programme['images'] ?? [], ['backdrop', 'fanart']);
                    }
                    foreach ($candidates as $img) {
                        if ($img['type'] === 'poster' && (! $enrichPosters || (! $overwriteArtwork && $trustedPoster))) {
                            continue;
                        }
                        if ($img['type'] === 'backdrop' && ! $enrichBackdrops) {
                            continue;
                        }
                        // logos sind opt-in via enrichBackdrops (L-orient assets)
                        if ($img['type'] === 'logo' && ! $enrichBackdrops) {
                            continue;
                        }

                        if (in_array($img['type'], ['poster', 'backdrop'], true)
                            && $freshSeriesArtwork[$img['type']] === null
                            && $this->isReusableSeriesArtwork($img, $img['type'])) {
                            $freshSeriesArtwork[$img['type']] = $img;
                        }
                        $programme['images'][] = $img;
                        $result['changed'] = true;
                    }
                }
            }
        }

        // Preserve the established details fallback only when the images response has no
        // backdrop candidates. A nonempty response without vote evidence is an abstention.
        if ($enrichBackdrops && ! $hasBackdropMetadata && ! $backdropRejected
            && ! ($artworkOnlyOverwrite && $trustedLandscapeIcon)) {
            $backdropUrl = $tmdbData['backdrop_url'] ?? null;
        }

        // Add a details fallback backdrop only when no images metadata was available.
        if ($enrichBackdrops && $backdropUrl) {
            $hasTmdbBackdrop = false;
            foreach (($programme['images'] ?? []) as $image) {
                if (($image['url'] ?? null) === $backdropUrl
                    && ($image['type'] ?? null) === 'backdrop'
                    && ($image['source'] ?? null) === 'tmdb') {
                    $hasTmdbBackdrop = true;
                    break;
                }
            }
            if (! $hasTmdbBackdrop) {
                $programme['images'][] = [
                    'url' => $backdropUrl,
                    'type' => 'backdrop',
                    'width' => 1920,
                    'height' => 1080,
                    'orient' => 'L',
                    'size' => 1,
                    'source' => 'tmdb',
                    'scope' => 'programme',
                    'artwork_quality' => 'details_fallback',
                ];
                $result['changed'] = true;
            }
        }

        // Enrich category/genre
        $genres = $tmdbData['genres'] ?? '';
        if ($enrichCategories && $genres !== '' && ($overwrite || ! $hasCategory)) {
            if ($mapGenresToKodiGuideGenres) {
                $category = $this->mapToKodiGuideGenre($genres, $mediaType);
            } elseif ($mapGenresToEpgCategories) {
                $category = $this->mapToEpgCategory($genres, $mediaType);
            } else {
                // Take the first genre if comma-separated
                $category = trim(explode(',', $genres)[0]);
            }
            if ($category !== '') {
                $programme['category'] = $category;
                $result['category'] = true;
                $result['changed'] = true;
            }
        } elseif (($mapGenresToKodiGuideGenres || $mapGenresToEpgCategories) && $hasCategory && $overwrite) {
            // Existing categories are remapped only when metadata overwrite is explicit.
            $mapped = $mapGenresToKodiGuideGenres
                ? $this->mapToKodiGuideGenre($existingCategory, $mediaType)
                : $this->mapToEpgCategory($existingCategory, $mediaType);
            if ($mapped !== $existingCategory || ! is_string($categoryValue)) {
                $programme['category'] = $mapped;
                $result['category'] = true;
                $result['changed'] = true;
            }
        }

        // Enrich description
        $overview = $tmdbData['overview'] ?? '';

        if ($enrichEpisodeDetails && ($tmdbData['_media_type'] ?? null) === 'tv') {
            $episodeDetails = $this->resolveEpisodeDetails(
                $tmdb,
                $tmdbSeasonCache,
                (int) ($tmdbData['tmdb_id'] ?? 0),
                $seriesSignals['season'],
                $seriesSignals['episode'],
                $tmdbLanguage,
            );

            // Work identity and episode identity are separate. Provider numbering
            // can differ; a conflicting typed subtitle cannot authorize episode
            // text/stills even when the series poster is independently safe.
            $expectedEpisodeTitle = $this->normalizeIdentityText($episodeIdentity['subtitle']);
            if ($episodeDetails && $expectedEpisodeTitle !== ''
                && (! is_string($episodeDetails['name'] ?? null)
                    || $this->normalizeIdentityText($episodeDetails['name']) !== $expectedEpisodeTitle)) {
                $episodeDetails = null;
            }
            if ($episodeDetails) {
                $episodeOverview = trim((string) ($episodeDetails['overview'] ?? ''));
                if ($episodeOverview !== '') {
                    // Reject when TMDB returned the original-language fallback instead of
                    // the user-configured locale. Plugin still uses the series overview
                    // (already set above as $overview from $tmdbData) as the de-facto desc.
                    $userIso = strtolower(substr($tmdbLanguage, 0, 2));
                    if ($this->looksLikeLanguage($episodeOverview, $userIso)) {
                        $overview = $episodeOverview;
                    } else {
                        Log::info('[EpgEnricher] Rejected TMDB episode overview: language mismatch', [
                            'expected' => $userIso,
                            'sample' => mb_substr($episodeOverview, 0, 80),
                        ]);
                    }
                }

                $stillUrl = trim((string) ($episodeDetails['still_url'] ?? ''));
                if ($enrichBackdrops && $stillUrl !== '') {
                    // Exact episode art remains a separate thumbnail, not the series poster.
                    $hasTmdbEpisodeStill = false;
                    foreach (($programme['images'] ?? []) as $image) {
                        if (($image['url'] ?? null) === $stillUrl
                            && ($image['type'] ?? null) === 'screenshot'
                            && ($image['source'] ?? null) === 'tmdb'
                            && ($image['scope'] ?? null) === 'episode') {
                            $hasTmdbEpisodeStill = true;
                            break;
                        }
                    }
                    if (! $hasTmdbEpisodeStill) {
                        if (! isset($programme['images']) || ! is_array($programme['images'])) {
                            $programme['images'] = [];
                        }
                        $programme['images'][] = [
                            'url' => $stillUrl,
                            'type' => 'screenshot',
                            'width' => 1280,
                            'height' => 720,
                            'orient' => 'L',
                            'size' => 2,
                            'source' => 'tmdb',
                            'scope' => 'episode',
                        ];
                        $result['changed'] = true;
                    }
                }
            }
        }

        if ($enrichDescriptions && $overview !== '' && ($overwrite || ! $hasDesc)) {
            $programme['desc'] = $overview;
            $result['description'] = true;
            $result['changed'] = true;
        }

        $iconBeforeFinalization = $programme['icon'] ?? null;
        if ($this->finalizeImageSerialization(
            $programme,
            $trustedLandscapeIcon,
            $overwriteArtwork && (! $artworkOnlyOverwrite || array_filter($freshSeriesArtwork) !== []),
            ! $overwriteArtwork || $overwrite,
        )) {
            $result['poster'] = ($programme['icon'] ?? null) !== $iconBeforeFinalization;
            $result['changed'] = true;
        }

        $providerSeriesKey = $this->providerSeriesBindingKey($programme, (string) ($lookupContext['epg_source_id'] ?? ''), (string) ($lookupContext['tmdb_language'] ?? ''));
        if ($result['lookup'] && ! $result['cache_hit'] && $providerSeriesKey !== null
            && ($tmdbData['_media_type'] ?? null) === 'tv' && is_int($tmdbData['tmdb_id'] ?? null)
            && is_array($episodeValidationPath)) {
            $result['fresh_series_binding'] = [
                'logic' => self::ENRICHMENT_LOGIC_VERSION,
                'decision' => 'fresh_episode_validated',
                'validation_path' => $episodeValidationPath,
                'series_key' => $providerSeriesKey,
                'cache_key' => $fullCacheKey,
                'season' => $seriesSignals['season'],
                'episode' => $seriesSignals['episode'],
                'subtitle' => $episodeIdentity['subtitle'],
                'tmdb_id' => $tmdbData['tmdb_id'],
                'media_type' => 'tv',
                'poster' => $freshSeriesArtwork['poster'],
                'backdrop' => $freshSeriesArtwork['backdrop'],
            ];
        }

        return $result;
    }

    /**
     * Report plugin health and cache statistics.
     */
    private function healthCheck(PluginExecutionContext $context): PluginActionResult
    {
        $tmdb = app(IdentityTmdbService::class);
        $tmdbConfigured = $tmdb->isConfigured();

        $cacheFile = 'plugin-data/epg-enricher/tmdb-cache.json';
        $cacheEntries = 0;
        if (Storage::disk('local')->exists($cacheFile)) {
            $data = json_decode(Storage::disk('local')->get($cacheFile), true);
            $cacheEntries = is_array($data) ? count($data) : 0;
        }

        return PluginActionResult::success('EPG Enricher plugin is healthy.', [
            'plugin_id' => 'epg-enricher',
            'tmdb_configured' => $tmdbConfigured,
            'tmdb_cache_entries' => $cacheEntries,
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    /**
     * Load TMDB title lookup cache from disk.
     *
     * @return array<string, array|null>
     */
    private function loadTmdbCache(): array
    {
        $path = 'plugin-data/epg-enricher/tmdb-cache.json';
        if (! Storage::disk('local')->exists($path)) {
            return [];
        }

        $data = json_decode(Storage::disk('local')->get($path), true);
        if (! is_array($data)) {
            return [];
        }

        $this->sanitizeTmdbCache($data);

        return $data;
    }

    /**
     * Load TMDB season lookup cache from disk.
     *
     * @return array<string, array|null>
     */
    private function loadTmdbSeasonCache(): array
    {
        $path = 'plugin-data/epg-enricher/tmdb-season-cache.json';
        if (! Storage::disk('local')->exists($path)) {
            return [];
        }

        $data = json_decode(Storage::disk('local')->get($path), true);

        return is_array($data) ? $data : [];
    }

    /**
     * Save TMDB title lookup cache to disk.
     *
     * @param  array<string, array|null>  $cache
     */
    private function saveTmdbCache(array $cache): void
    {
        $this->sanitizeTmdbCache($cache);
        Storage::disk('local')->makeDirectory('plugin-data/epg-enricher');
        Storage::disk('local')->put(
            'plugin-data/epg-enricher/tmdb-cache.json',
            json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        );
    }

    /**
     * Save TMDB season lookup cache to disk.
     *
     * @param  array<string, array|null>  $cache
     */
    private function saveTmdbSeasonCache(array $cache): void
    {
        Storage::disk('local')->makeDirectory('plugin-data/epg-enricher');
        Storage::disk('local')->put(
            'plugin-data/epg-enricher/tmdb-season-cache.json',
            json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        );
    }

    /**
     * Load TMDB images endpoint cache from disk.
     * Key = "{media_type}:{tmdb_id}:{language}".
     *
     * @return array<string, array|null>
     */
    private function loadTmdbImagesCache(): array
    {
        $path = 'plugin-data/epg-enricher/tmdb-images-cache.json';
        if (! Storage::disk('local')->exists($path)) {
            return [];
        }
        $decoded = json_decode(Storage::disk('local')->get($path), true);

        return is_array($decoded) ? array_filter($decoded, 'is_array') : [];
    }

    /**
     * Save TMDB images endpoint cache to disk.
     *
     * @param  array<string, array|null>  $cache
     */
    private function saveTmdbImagesCache(array $cache): void
    {
        $successfulResponses = array_filter($cache, static fn ($entry): bool => is_array($entry) && empty($entry['_retry_images']));
        Storage::disk('local')->makeDirectory('plugin-data/epg-enricher');
        Storage::disk('local')->put(
            'plugin-data/epg-enricher/tmdb-images-cache.json',
            json_encode($successfulResponses, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
    }


    /**
     * Fetch /movie/{id}/images or /tv/{id}/images from TMDB.
     *
     * @return array{posters: array, backdrops: array, logos: array}|null
     */
    private function fetchTmdbImages(int $tmdbId, string $mediaType, array &$cache, string $language = ''): ?array
    {
        $creds = $this->getTmdbCredentials($language);
        if ($creds === null) {
            return null;
        }

        $cacheKey = "{$mediaType}:{$tmdbId}:".strtolower($creds['language']).':'.self::ENRICHMENT_LOGIC_VERSION;
        if (isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $endpoint = $mediaType === 'movie' ? "movie/{$tmdbId}/images" : "tv/{$tmdbId}/images";
        $shortLang = explode('-', $creds['language'])[0] ?? 'en';

        try {
            $response = Http::timeout(15)->get(
                "https://api.themoviedb.org/3/{$endpoint}",
                [
                    'api_key' => $creds['key'],
                    // null = sprach-neutrale assets (wichtig für logos)
                    'include_image_language' => "{$shortLang},en,null",
                ]
            );

            if (! $response->successful()) {
                return null;
            }

            $data = $response->json();
            $result = [
                'posters' => is_array($data['posters'] ?? null) ? $data['posters'] : [],
                'backdrops' => is_array($data['backdrops'] ?? null) ? $data['backdrops'] : [],
                'logos' => is_array($data['logos'] ?? null) ? $data['logos'] : [],
            ];
            $hasPoster = fn (array $images): bool => (bool) array_filter(
                $images,
                fn ($image): bool => is_array($image) && $this->isGenuinePortraitArtwork($image),
            );
            if (! $hasPoster($result['posters'])) {
                // Language is a preference, not a reason to lose an available poster.
                // One unfiltered fallback also covers original languages other than English.
                try {
                    $fallback = Http::timeout(15)->get(
                        "https://api.themoviedb.org/3/{$endpoint}",
                        ['api_key' => $creds['key']],
                    );
                    if ($fallback->successful()) {
                        $fallbackData = $fallback->json();
                        foreach (['posters', 'backdrops', 'logos'] as $role) {
                            if (is_array($fallbackData[$role] ?? null)) {
                                $result[$role] = array_merge($result[$role], $fallbackData[$role]);
                            }
                        }
                    }
                } catch (\Throwable) {
                    // Keep useful localized artwork when the optional fallback fails.
                }
                if (! $hasPoster($result['posters'])) {
                    // Deduplicate within this invocation, but retry missing posters next run.
                    $result['_retry_images'] = true;
                }
            }
            $cache[$cacheKey] = $result;

            return $result;
        } catch (\Throwable $e) {
            Log::warning('[EpgEnricher] TMDB images fetch failed', [
                'tmdb_id' => $tmdbId,
                'media_type' => $mediaType,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Select the best image variants per type from a TMDB images response.
     * Returns programme-ready image entries (url + type + width + height + orient + size).
     *
     * @param  array{posters: array, backdrops: array, logos: array}  $images
     * @return array<int, array{url: string, type: string, width: int, height: int, orient: string, size: int}>
     */
    private function selectImageSet(
        array $images,
        string $userLang,
        ?string $detailsBackdropUrl = null,
        bool $allowUnratedDetailsFallback = false,
    ): array
    {
        $shortLang = strtolower(explode('-', $userLang)[0] ?? 'en');
        $out = [];

        $rank = function (array $img, array $langPriority): int {
            $iso = isset($img['iso_639_1']) ? strtolower((string) $img['iso_639_1']) : null;
            foreach ($langPriority as $idx => $code) {
                if ($iso === $code || ($code === null && $iso === null)) {
                    return $idx;
                }
            }

            return count($langPriority);
        };

        $sortBy = function (array $a, array $b, array $langPriority) use ($rank): int {
            $ra = $rank($a, $langPriority);
            $rb = $rank($b, $langPriority);
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }

            // Höhere vote_average zuerst
            $voteOrder = ($b['vote_average'] ?? 0) <=> ($a['vote_average'] ?? 0);
            if ($voteOrder !== 0) {
                return $voteOrder;
            }

            return strcmp((string) ($a['file_path'] ?? ''), (string) ($b['file_path'] ?? ''));
        };

        // A non-null TMDB image language is the only provider signal available for a
        // likely title/brand-bearing horizontal show image. It is best-effort (not OCR):
        // selected language, English and language-neutral remain the fallback ladder.
        $detailsBackdropPath = $detailsBackdropUrl !== null
            ? $this->tmdbImageFilePath($detailsBackdropUrl)
            : null;
        // Vote metadata is a ranking signal, not evidence of media identity or
        // image quality. TMDB does not expose enough semantics to identify a title
        // card from metadata, so a geometrically valid unvoted backdrop remains a
        // usable role candidate.
        $backdrops = array_values(array_filter(
            $images['backdrops'] ?? [],
            fn (array $backdrop): bool => $this->isGenuineLandscapeBackdrop($backdrop)
        ));
        if ($backdrops === [] && $allowUnratedDetailsFallback && $detailsBackdropPath !== null) {
            foreach ($images['backdrops'] ?? [] as $backdrop) {
                if (($backdrop['file_path'] ?? null) === $detailsBackdropPath
                    && $this->isGenuineLandscapeBackdrop($backdrop)) {
                    $backdrop['_details_fallback'] = true;
                    $backdrops[] = $backdrop;
                    break;
                }
            }
        }
        $langPrioBack = array_values(array_unique([$shortLang, 'en', null], SORT_REGULAR));
        usort($backdrops, function (array $a, array $b) use ($detailsBackdropPath, $rank, $langPrioBack): int {
            $languageOrder = $rank($a, $langPrioBack) <=> $rank($b, $langPrioBack);
            if ($languageOrder !== 0) {
                return $languageOrder;
            }

            $geometry = function (array $image): float {
                $width = is_numeric($image['width'] ?? null) ? (float) $image['width'] : 0.0;
                $height = is_numeric($image['height'] ?? null) ? (float) $image['height'] : 0.0;
                $aspect = $width > 0 && $height > 0
                    ? $width / $height
                    : (float) ($image['aspect_ratio'] ?? 0.0);

                return $aspect > 1.0 ? -abs($aspect - (16 / 9)) : -INF;
            };
            $geometryOrder = $geometry($b) <=> $geometry($a);
            if ($geometryOrder !== 0) {
                return $geometryOrder;
            }

            // Within the same language tier retain TMDB's details artwork as the stable
            // series-wide tie-break before votes and deterministic path ordering.
            $detailsOrder = (($b['file_path'] ?? null) === $detailsBackdropPath)
                <=> (($a['file_path'] ?? null) === $detailsBackdropPath);
            if ($detailsOrder !== 0) {
                return $detailsOrder;
            }

            $voteOrder = ($b['vote_average'] ?? 0) <=> ($a['vote_average'] ?? 0);
            if ($voteOrder !== 0) {
                return $voteOrder;
            }
            $voteCountOrder = ($b['vote_count'] ?? 0) <=> ($a['vote_count'] ?? 0);
            if ($voteCountOrder !== 0) {
                return $voteCountOrder;
            }

            $sceneQualityOrder = ((int) ($b['width'] ?? 0) * (int) ($b['height'] ?? 0))
                <=> ((int) ($a['width'] ?? 0) * (int) ($a['height'] ?? 0));
            if ($sceneQualityOrder !== 0) {
                return $sceneQualityOrder;
            }

            return strcmp((string) ($a['file_path'] ?? ''), (string) ($b['file_path'] ?? ''));
        });
        $selectedBackdropPaths = [];
        foreach ($backdrops as $b) {
            if (count($selectedBackdropPaths) >= 2) {
                break;
            }
            if (empty($b['file_path']) || isset($selectedBackdropPaths[$b['file_path']])) {
                continue;
            }
            $selectedBackdropPaths[$b['file_path']] = true;
            $isDetailsFallback = ($b['_details_fallback'] ?? false) === true;
            $out[] = [
                'url' => $isDetailsFallback ? $detailsBackdropUrl : 'https://image.tmdb.org/t/p/w1280'.$b['file_path'],
                'type' => 'backdrop',
                'width' => $isDetailsFallback ? (int) $b['width'] : 1280,
                'height' => $isDetailsFallback
                    ? (int) $b['height']
                    : (int) round(1280 / max($b['aspect_ratio'] ?? 1.778, 0.1)),
                'orient' => 'L',
                'size' => 1,
                'source' => 'tmdb',
                'scope' => 'programme',
                'language' => $b['iso_639_1'] ?? null,
                'language_rank' => $rank($b, $langPrioBack),
                'artwork_quality' => $isDetailsFallback
                    ? 'tmdb_details_unrated_fallback'
                    : ($this->hasBackdropVoteEvidence($b) ? 'tmdb_vote_evidence' : 'tmdb_metadata_unrated'),
                'geometry_source' => is_numeric($b['width'] ?? null) && is_numeric($b['height'] ?? null)
                    ? 'tmdb_dimensions'
                    : 'tmdb_aspect_ratio',
            ];
        }

        // Posters: user-lang bevorzugt (portrait, size=2)
        $posters = array_values(array_filter(
            $images['posters'] ?? [],
            fn (array $poster): bool => $this->isGenuinePortraitArtwork($poster)
        ));
        $langPrioPoster = [$shortLang, null, 'en'];
        usort($posters, fn ($a, $b) => $sortBy($a, $b, $langPrioPoster));
        foreach (array_slice($posters, 0, 1) as $p) {
            if (empty($p['file_path'])) {
                continue;
            }
            $out[] = [
                'url' => 'https://image.tmdb.org/t/p/w500'.$p['file_path'],
                'type' => 'poster',
                'width' => 500,
                'height' => (int) round(500 / $this->tmdbImageAspect($p)),
                'orient' => 'P',
                'size' => 2,
                'source' => 'tmdb',
                'scope' => 'programme',
                'language' => $p['iso_639_1'] ?? null,
                'language_rank' => $rank($p, $langPrioPoster),
                'geometry_source' => is_numeric($p['width'] ?? null) && is_numeric($p['height'] ?? null)
                    ? 'tmdb_dimensions'
                    : 'tmdb_aspect_ratio',
            ];
        }

        // Logos: user-lang→en→null (landscape transparent, size=3)
        $logos = $images['logos'] ?? [];
        $langPrioLogo = [$shortLang, 'en', null];
        usort($logos, fn ($a, $b) => $sortBy($a, $b, $langPrioLogo));
        foreach (array_slice($logos, 0, 1) as $l) {
            if (empty($l['file_path'])) {
                continue;
            }
            $out[] = [
                'url' => 'https://image.tmdb.org/t/p/w500'.$l['file_path'],
                'type' => 'logo',
                'width' => 500,
                'height' => (int) round(500 / max($l['aspect_ratio'] ?? 2.5, 0.1)),
                'orient' => 'L',
                'size' => 3,
                'source' => 'tmdb',
                'scope' => 'programme',
                'language' => $l['iso_639_1'] ?? null,
                'language_rank' => $rank($l, $langPrioLogo),
            ];
        }

        $seenUrls = [];

        return array_values(array_filter($out, static function (array $image) use (&$seenUrls): bool {
            if (isset($seenUrls[$image['url']])) {
                return false;
            }
            $seenUrls[$image['url']] = true;

            return true;
        }));
    }

    /**
     * TMDB does not expose image-content semantics. Positive public vote metadata is the
     * minimum bounded evidence required before a backdrop can become programme primary.
     */
    private function hasBackdropVoteEvidence(array $backdrop): bool
    {
        return is_numeric($backdrop['vote_count'] ?? null)
            && (int) $backdrop['vote_count'] > 0
            && is_numeric($backdrop['vote_average'] ?? null)
            && (float) $backdrop['vote_average'] > 0;
    }

    private function tmdbImageFilePath(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts)
            || strtolower((string) ($parts['host'] ?? '')) !== 'image.tmdb.org'
            || ! preg_match('#^/t/p/[^/]+(/.+)$#', (string) ($parts['path'] ?? ''), $matches)) {
            return null;
        }

        return $matches[1];
    }

    private function isGenuineLandscapeBackdrop(array $backdrop): bool
    {
        if (is_numeric($backdrop['width'] ?? null)
            && is_numeric($backdrop['height'] ?? null)
            && (float) $backdrop['width'] > 0
            && (float) $backdrop['height'] > 0) {
            $actualAspect = (float) $backdrop['width'] / (float) $backdrop['height'];
            if ($actualAspect <= 1.0) {
                return false;
            }
            return ! is_numeric($backdrop['aspect_ratio'] ?? null)
                || abs((float) $backdrop['aspect_ratio'] - $actualAspect) <= 0.02;
        }

        return is_numeric($backdrop['aspect_ratio'] ?? null)
            && (float) $backdrop['aspect_ratio'] > 1.0;
    }

    private function isGenuinePortraitArtwork(array $poster): bool
    {
        if (! is_string($poster['file_path'] ?? null) || trim($poster['file_path']) === '') {
            return false;
        }
        if (is_numeric($poster['width'] ?? null) && is_numeric($poster['height'] ?? null)
            && (float) $poster['width'] > 0 && (float) $poster['height'] > 0) {
            $actualAspect = (float) $poster['width'] / (float) $poster['height'];
            if ($actualAspect >= 1.0) {
                return false;
            }
            return ! is_numeric($poster['aspect_ratio'] ?? null)
                || abs((float) $poster['aspect_ratio'] - $actualAspect) <= 0.02;
        }

        // Unknown fresh geometry cannot qualify a new poster. Existing legacy
        // images are preserved separately by isTrustedPortraitImage/Preserve.
        return is_numeric($poster['aspect_ratio'] ?? null)
            && (float) $poster['aspect_ratio'] > 0
            && (float) $poster['aspect_ratio'] < 1.0;
    }

    private function tmdbImageAspect(array $image): float
    {
        if (is_numeric($image['width'] ?? null) && is_numeric($image['height'] ?? null)
            && (float) $image['width'] > 0 && (float) $image['height'] > 0) {
            return (float) $image['width'] / (float) $image['height'];
        }

        return max((float) ($image['aspect_ratio'] ?? 0.667), 0.1);
    }

    private function hasTrustedLandscapeIcon(array $programme): bool
    {
        $icon = trim((string) ($programme['icon'] ?? ''));
        if ($icon === '' || ! is_array($programme['images'] ?? null)) {
            return false;
        }

        foreach ($programme['images'] as $image) {
            if (($image['url'] ?? null) === $icon && $this->isTrustedLandscapeImage($image)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A portrait role is complete only when an actual poster entry exists. The
     * generic programme icon is deliberately not used here: it can be a channel
     * logo or a backdrop and must not suppress poster enrichment.
     *
     * Source images may carry type='poster' with orient='P' while actually being
     * square or landscape (e.g. square EPG channel branding or incorrectly
     * labelled fanart). Those are not genuine portrait artwork and must not
     * suppress a confident TMDB poster lookup.
     */
    private function hasTrustedPoster(array $programme): bool
    {
        if (! is_array($programme['images'] ?? null)) {
            return false;
        }

        foreach ($programme['images'] as $image) {
            if (strtolower(trim((string) ($image['type'] ?? ''))) !== 'poster') {
                continue;
            }
            if (! is_string($image['url'] ?? null) || trim($image['url']) === '') {
                continue;
            }
            if ($this->isTrustedPortraitImage($image)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A portrait image is trusted only when it has a non-empty URL, carries an
     * explicit portrait orientation, and is not square or landscape. This uses
     * only canonical image fields retained by the host snapshot/apply contract:
     * provenance metadata is not durable across enrichment runs.
     */
    private function isTrustedPortraitImage(array $image): bool
    {
        $type = strtolower(trim((string) ($image['type'] ?? '')));
        $orient = strtoupper(trim((string) ($image['orient'] ?? '')));
        if ($type !== 'poster' || $orient !== 'P' || empty($image['url'])) {
            return false;
        }

        $width = $image['width'] ?? null;
        $height = $image['height'] ?? null;
        if (is_numeric($width) && is_numeric($height)
            && (float) $width > 0 && (float) $height > 0) {
            $aspect = (float) $width / (float) $height;
            // Strictly portrait: height must exceed width. Square-ish poster
            // roles (aspect >= 1.0) are treated as geometry-unverified.
            if ($aspect >= 1.0
                || (is_numeric($image['aspect_ratio'] ?? null)
                    && abs((float) $image['aspect_ratio'] - $aspect) > 0.02)) {
                return false;
            }
        }

        return true;
    }

    private function hasTrustedNonTmdbLandscapeIcon(array $programme): bool
    {
        $icon = trim((string) ($programme['icon'] ?? ''));
        if ($icon === '' || ! is_array($programme['images'] ?? null)) {
            return false;
        }

        foreach ($programme['images'] as $image) {
            if (($image['url'] ?? null) === $icon
                && strtolower(trim((string) ($image['source'] ?? ''))) !== 'tmdb'
                && $this->isTrustedLandscapeImage($image)) {
                return true;
            }
        }

        return false;
    }

    private function recordArtworkDecision(
        array &$programme,
        array $imageSet,
        ?array $selectedBackdrop,
        array $tmdbData,
        string $userLang,
        bool $backdropRejected,
    ): bool {
        $detailsPath = $this->tmdbImageFilePath((string) ($tmdbData['backdrop_url'] ?? ''));
        $shortLang = strtolower(explode('-', $userLang)[0] ?? 'en');
        $langPriority = [null, $shortLang, 'en'];
        $backdrops = array_values(array_filter(
            $imageSet['backdrops'] ?? [],
            fn (array $backdrop): bool => ! empty($backdrop['file_path'])
        ));
        usort($backdrops, fn (array $a, array $b): int => strcmp(
            (string) ($a['file_path'] ?? ''),
            (string) ($b['file_path'] ?? '')
        ));
        $candidateMetadata = [];
        foreach (array_slice($backdrops, 0, 4) as $backdrop) {
            $iso = isset($backdrop['iso_639_1']) ? strtolower((string) $backdrop['iso_639_1']) : null;
            $languageRank = count($langPriority);
            foreach ($langPriority as $index => $language) {
                if ($iso === $language || ($iso === null && $language === null)) {
                    $languageRank = $index;
                    break;
                }
            }
            $candidateMetadata[] = [
                'path_hash' => hash('sha256', (string) $backdrop['file_path']),
                'role' => 'backdrop',
                'landscape' => $this->isGenuineLandscapeBackdrop($backdrop),
                'language_rank' => $languageRank,
                'vote_evidence' => $this->hasBackdropVoteEvidence($backdrop),
                'scene_quality_evidence' => $this->hasBackdropVoteEvidence($backdrop)
                    && $this->isGenuineLandscapeBackdrop($backdrop),
                'details_path_equality' => ($backdrop['file_path'] ?? null) === $detailsPath,
            ];
        }

        $winnerPath = $selectedBackdrop !== null
            ? $this->tmdbImageFilePath((string) ($selectedBackdrop['url'] ?? ''))
            : null;
        $detailsPathEquality = $winnerPath !== null && $winnerPath === $detailsPath;
        $inputFingerprint = hash('sha256', json_encode([
            'title' => $this->normalizeCacheKey((string) ($programme['title'] ?? '')),
            'description' => $this->normalizeIdentityText((string) ($programme['desc'] ?? '')),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $decision = [
            'input_fingerprint' => $inputFingerprint,
            'tmdb_id' => (int) ($tmdbData['tmdb_id'] ?? 0),
            'media_type' => (string) ($tmdbData['_media_type'] ?? ''),
            'candidates' => $candidateMetadata,
            'details_path_equality' => $detailsPathEquality,
            'reason' => $selectedBackdrop === null
                ? ($backdropRejected ? 'no_qualified_backdrop' : 'no_backdrop_candidate')
                : ($detailsPathEquality ? 'tmdb_details_backdrop_preferred' : 'tmdb_ranked_backdrop_selected'),
        ];
        if ($winnerPath !== null) {
            $decision['winner_path_hash'] = hash('sha256', $winnerPath);
        } elseif ($candidateMetadata !== []) {
            $decision['rejection_path_hash'] = $candidateMetadata[0]['path_hash'];
        }

        if (($programme['artwork_decision'] ?? null) === $decision) {
            return false;
        }

        $programme['artwork_decision'] = $decision;

        return true;
    }

    private function hasTrustedEpisodeStillIcon(array $programme): bool
    {
        $icon = trim((string) ($programme['icon'] ?? ''));
        if ($icon === '' || ! is_array($programme['images'] ?? null)) {
            return false;
        }

        foreach ($programme['images'] as $image) {
            if (($image['url'] ?? null) === $icon
                && in_array(strtolower(trim((string) ($image['type'] ?? ''))), ['screenshot', 'still'], true)
                && strtolower(trim((string) ($image['scope'] ?? ''))) === 'episode'
                && $this->isTrustedLandscapeImage($image)) {
                return true;
            }
        }

        return false;
    }

    private function isTrustedLandscapeImage(array $image): bool
    {
        $type = strtolower(trim((string) ($image['type'] ?? '')));
        $orient = strtoupper(trim((string) ($image['orient'] ?? '')));
        $source = strtolower(trim((string) ($image['source'] ?? '')));
        $scope = strtolower(trim((string) ($image['scope'] ?? '')));
        $canonicalTmdbRole = $source === ''
            && in_array($type, ['backdrop', 'still'], true)
            && $this->tmdbImageFilePath((string) ($image['url'] ?? '')) !== null;

        if (empty($image['url'])
            || $orient !== 'L'
            || (! in_array($type, ['backdrop', 'fanart', 'screenshot', 'still'], true) && ! $canonicalTmdbRole)
            || ($source !== 'tmdb' && ! $canonicalTmdbRole && ! in_array($scope, ['programme', 'movie', 'series', 'episode'], true))) {
            return false;
        }

        // Legacy TMDB backdrops predate the bounded quality decision and must be
        // re-evaluated instead of preventing the new logic from running.
        if ($source === 'tmdb' && $type === 'backdrop'
            && ! in_array($image['artwork_quality'] ?? null, ['tmdb_vote_evidence', 'tmdb_metadata_unrated', 'tmdb_details_unrated_fallback', 'details_fallback'], true)) {
            return false;
        }

        $width = $image['width'] ?? null;
        $height = $image['height'] ?? null;
        if (is_numeric($width) && is_numeric($height) && (float) $width > 0 && (float) $height > 0) {
            return (float) $width > (float) $height;
        }

        return true;
    }

    /**
     * Sort $programme['images'][] by role, orientation, and width so the
     * correctly matched series or movie poster outranks secondary backdrops,
     * episode stills, and logos. Finalization then brackets those secondary
     * images with the selected primary for both first-only and last-wins XMLTV
     * consumers, while attribute-aware clients retain every typed variant.
     *
     * Type and orientation rank before width, so a large episode still cannot
     * outrank a qualified programme poster.
     *
     * @param  array<int, array<string, mixed>>  $images
     * @return array<int, array<string, mixed>>
     */
    private function prioritizeImages(array $images): array
    {
        if (empty($images)) {
            return $images;
        }

        $score = function (array $img): int {
            $type = strtolower((string) ($img['type'] ?? 'poster'));
            $orient = strtoupper((string) ($img['orient'] ?? 'P'));
            $width = (int) ($img['width'] ?? 0);
            $base = match ($type) {
                'screenshot' => $orient === 'L' ? 300 : 130,
                'backdrop' => $orient === 'L' ? 500 : 150,
                'fanart' => $orient === 'L' ? 400 : 140,
                'poster' => $orient === 'P' ? 600 : 100,
                'logo' => 0,
                default => $orient === 'L' ? 200 : 50,
            };
            $scope = strtolower((string) ($img['scope'] ?? ''));
            $provenanceScore = ($img['source'] ?? null) === 'tmdb'
                ? 2
                : (in_array($scope, ['programme', 'movie', 'series', 'episode'], true) ? 1 : 0);
            $languageRank = is_numeric($img['language_rank'] ?? null) ? (int) $img['language_rank'] : 100;
            $languageScore = max(0, 100 - $languageRank);

            return ($base * 1000000000000)
                + ($provenanceScore * 1000000000)
                + ($languageScore * 1000000)
                + min($width, 999999);
        };

        // Stable sort by score desc.
        $indexed = [];
        foreach ($images as $i => $img) {
            $indexed[] = [$i, $score($img), $img];
        }
        usort($indexed, function ($a, $b) {
            if ($a[1] === $b[1]) {
                return $a[0] <=> $b[0];
            }
            return $b[1] <=> $a[1];
        });

        return array_map(fn ($row) => $row[2], $indexed);
    }

    /**
     * Remove duplicate entries from $programme['images'][] by URL.
     * Keeps the first occurrence (which after prioritizeImages is the highest-scored).
     *
     * @param  array<int, array<string, mixed>>  $images
     * @return array<int, array<string, mixed>>
     */
    private function dedupeImagesByUrl(array $images): array
    {
        $seen = [];
        $out = [];
        foreach ($images as $img) {
            $url = $img['url'] ?? null;
            if (! is_string($url) || $url === '') {
                continue;
            }
            if (isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            $out[] = $img;
        }
        return array_values($out);
    }

    /**
     * Normalize prioritized images and optionally preserve a trusted primary at
     * the legacy terminal XMLTV image boundary.
     */
    private function finalizeImageSerialization(array &$programme, bool $trustedLandscapeIcon, bool $overwrite, bool $appendPrimaryBoundary = true): bool
    {
        if (empty($programme['images']) || ! is_array($programme['images'])) {
            return false;
        }

        $imagesBeforeFinalization = $programme['images'];
        $iconBeforeFinalization = $programme['icon'] ?? null;
        $programme['images'] = $this->prioritizeImages($programme['images']);
        $programme['images'] = $this->dedupeImagesByUrl($programme['images']);

        if (! $overwrite && trim((string) ($programme['icon'] ?? '')) !== '') {
            $trustedUrl = (string) ($programme['icon'] ?? '');
            foreach ($programme['images'] as $index => $image) {
                if (($image['url'] ?? null) !== $trustedUrl) {
                    continue;
                }
                if ($index > 0) {
                    array_unshift($programme['images'], array_splice($programme['images'], $index, 1)[0]);
                }
                break;
            }
        } else {
            foreach ($programme['images'] as $image) {
                if ($this->isTrustedPortraitImage($image) || $this->isTrustedLandscapeImage($image)) {
                    $programme['icon'] = $image['url'];
                    break;
                }
            }
        }

        $primaryUrl = trim((string) ($programme['icon'] ?? ''));
        if ($appendPrimaryBoundary && $primaryUrl !== ''
            && ($programme['images'][array_key_last($programme['images'])]['url'] ?? null) !== $primaryUrl) {
            foreach ($programme['images'] as $image) {
                if (($image['url'] ?? null) === $primaryUrl
                    && ($this->isTrustedPortraitImage($image) || $this->isTrustedLandscapeImage($image))) {
                    $programme['images'][] = $image;
                    break;
                }
            }
        }

        return $programme['images'] !== $imagesBeforeFinalization
            || ($programme['icon'] ?? null) !== $iconBeforeFinalization;
    }

    /**
     * Normalize a programme title into a stable cache key.
     */
    private function normalizeCacheKey(string $title): string
    {
        $key = $this->foldUnicodeText($title);
        // Strip common suffixes like "(2024)", year patterns
        $key = preg_replace('/\s*\(\d{4}\)\s*$/', '', $key);
        // Strip episode numbers like "S01E03", "(12)", "Folge 5"
        $key = preg_replace('/\s*s\d{1,2}e\d{1,2}\s*/i', '', $key);
        $key = preg_replace('/\s*\(\d{1,4}\)\s*/', '', $key);
        $key = preg_replace('/\s*(?:folge|episode|ep\.?)\s*\d+\s*/i', '', $key);
        // Collapse whitespace
        $key = preg_replace('/\s+/', ' ', $key);

        return trim($key);
    }

    /**
     * Map genre string(s) + TMDB media type to a canonical EPG category that
     * triggers guide color coding in clients like Emby, Jellyfin, Kodi, Plex.
     *
     * Priority: scan ALL genres for specific categories (News, Sports, Kids)
     * first, then fall back to Movie/Series based on the TMDB media type.
     * This prevents e.g. M*A*S*H (Comedy, War & Politics, Drama) from being
     * labelled "News" just because "War & Politics" appears in its genres.
     *
     * @param  string  $genres  Comma-separated genre string
     * @param  string|null  $mediaType  'tv' or 'movie' from TMDB lookup
     */
    private function mapToEpgCategory(string $genres, ?string $mediaType): string
    {
        $genreList = array_map('trim', explode(',', $genres));
        $genreKeys = array_map('mb_strtolower', $genreList);

        // Collect all mapped categories across every genre
        $mapped = [];
        foreach ($genreKeys as $key) {
            if (isset(self::EPG_CATEGORY_MAP[$key])) {
                $mapped[self::EPG_CATEGORY_MAP[$key]] = true;
            }
        }

        // Priority 1: Sports, always unambiguous
        if (isset($mapped['Sports'])) {
            return 'Sports';
        }

        // Priority 2: Kids, check explicit "Kids" mapping OR the kids-adjacent
        // genres (animation, family) which are mapped to Movie in the generic map
        // but should become Kids when the TMDB content is a TV show for children.
        if (isset($mapped['Kids'])) {
            return 'Kids';
        }
        // Animation + Family on TV are almost always kids content
        $kidsAdjacentGenres = ['animation', 'family', 'familie'];
        if ($mediaType === 'tv' && ! empty(array_intersect($genreKeys, $kidsAdjacentGenres))) {
            return 'Kids';
        }

        // Priority 3: News, but only when it's actually news/journalism content.
        // TV series that merely touch political themes (e.g. M*A*S*H with
        // "War & Politics") should NOT be tagged as News.
        if (isset($mapped['News']) && $mediaType !== 'tv') {
            return 'News';
        }

        // Priority 4: Documentary, before the generic media type fallback
        if (isset($mapped['Documentary'])) {
            return 'Documentary';
        }

        // Priority 5: trust the TMDB media type over genre labels.
        // A TV series with genre "Action" should become Series, not Movie.
        if ($mediaType === 'movie') {
            return 'Movie';
        }
        if ($mediaType === 'tv') {
            return 'Series';
        }

        // Priority 6: no media type available; use the first mapped category
        foreach (['Movie', 'Series', 'Music', 'Education', 'News'] as $cat) {
            if (isset($mapped[$cat])) {
                return $cat;
            }
        }

        // Last resort: return the first genre as-is
        return $genreList[0] ?? $genres;
    }

    /**
     * Map TMDB or provider genres to detailed Kodi guide color labels.
     *
     * @param  string  $genres  Comma-separated genre string
     * @param  string|null  $mediaType  Reserved for future client-specific tuning
     */
    private function mapToKodiGuideGenre(string $genres, ?string $mediaType): string
    {
        $genreList = array_values(array_filter(array_map('trim', explode(',', $genres)), fn ($genre) => $genre !== ''));
        $genreKeys = array_map('mb_strtolower', $genreList);
        $genreSet = array_fill_keys($genreKeys, true);

        $comboMatches = [
            [['comedy', 'drama'], 'Comedy-Drama'],
            [['romance', 'comedy'], 'Romance-Comedy'],
            [['comedy', 'romance'], 'Comedy-Romance'],
            [['horror', 'suspense'], 'Horror Suspense'],
            [['action', 'adventure'], 'Action and Adventure'],
            [['crime', 'drama'], 'Crime Drama'],
            [['fitness', 'health'], 'Fitness Health'],
            [['home', 'garden'], 'Home and Garden'],
        ];
        foreach ($comboMatches as [$keys, $label]) {
            if (count(array_intersect_key($genreSet, array_flip($keys))) === count($keys)) {
                return $label;
            }
        }

        foreach ($genreKeys as $key) {
            if (isset(self::KODI_GUIDE_GENRE_MAP[$key])) {
                return self::KODI_GUIDE_GENRE_MAP[$key];
            }
        }

        return $genreList[0] ?? $genres;
    }


    /**
     * Extract the base series/show name from an EPG title.
     *
     * EPG titles commonly include episode information after a separator:
     *   "Sturm der Liebe - Mysteriöse Botschaft"  → "Sturm der Liebe"
     *   "Grand Hotel - Aufgeflogen"                → "Grand Hotel"
     *   "Tatort: Schwarze Stunden"                 → "Tatort"
     *   "Familie Dr. Kleist - Folge 42"            → "Familie Dr. Kleist"
     *
     * Compound show names like "CSI: Miami" or "NCIS: Los Angeles" are handled
     * by the caller: the full title is searched at TMDB first and only if
     * validation fails does the base title get tried.
     */
    private function extractBaseTitle(string $title): array
    {
        $title = trim($title);

        // A bare year can be the work title. Only an explicit trailing marker
        // supplies release evidence; programme production_year takes priority.
        $year = null;
        if (preg_match('/(?:\((19\d{2}|20\d{2})\)|\s+[-\x{2013}\x{2014}]\s+(19\d{2}|20\d{2}))\s*$/u', $title, $yearMatches)) {
            $year = (int) ($yearMatches[1] !== '' ? $yearMatches[1] : $yearMatches[2]);
        }

        // Strip a generic rerun-edition label only when the title also has a
        // recognized episode suffix. This keeps the fallback global for episodic
        // guide rows without shortening unrelated plain titles ending in Classics.
        $trimmedTitle = trim($title);
        $cleaned = $this->stripRecognizedEpisodeTitleSuffix($trimmedTitle);
        $hasEpisodeSuffix = $cleaned !== $trimmedTitle
            && ! preg_match('/\((?:19|20)\d{2}\)\s*$/', $trimmedTitle);
        if ($hasEpisodeSuffix) {
            $cleaned = preg_replace('/\s+Classics?\s*$/iu', '', $cleaned);
        }

        // Strip trailing year markers like "(2010)" or " - 2009"
        $cleaned = preg_replace('/\s*\((?:19\d{2}|20\d{2})\)\s*$/', '', $cleaned);
        $cleaned = preg_replace('/\s*[-\x{2013}\x{2014}]\s*(?:19\d{2}|20\d{2})\s*$/u', '', $cleaned);
        $cleaned = rtrim(trim($cleaned), "-\u{2013}\u{2014} ");

        // Split at spaced hyphen, en dash, or em dash (common EPG episode separators)
        if (preg_match('/^(.{2,}?)\s+[-\x{2013}\x{2014}]\s+(.+)$/u', $cleaned, $m)) {
            return ['title' => trim($m[1]), 'year' => $year];
        }

        // Split at ": " when right part is long (episode subtitle, not abbreviation like "LA")
        if (preg_match('/^(.{2,}?):\s+(.{8,})$/u', $cleaned, $m)) {
            return ['title' => trim($m[1]), 'year' => $year];
        }

        return ['title' => $cleaned, 'year' => $year];
    }


    private function stripRecognizedEpisodeTitleSuffix(string $title): string
    {
        $cleaned = preg_replace('/\s*\(\d{1,4}\)\s*$/', '', trim($title));
        $cleaned = preg_replace('/\s*(?:\(\s*S\d{1,2}\s*\/\s*E\d{1,2}\s*\)|S\d{1,2}(?:\s*\/\s*|\s*)E\d{1,2})\s*$/i', '', $cleaned);
        $cleaned = preg_replace('/\s*[-\x{2013}\x{2014}]\s*(?:Folge|Episode|Ep\.?|Teil|Part)\s*\d+\s*$/iu', '', $cleaned);
        $cleaned = preg_replace('/\s*(?:Folge|Episode|Ep\.?|Teil|Part)\s*\d+\s*$/iu', '', $cleaned);

        return rtrim(trim($cleaned), "-\u{2013}\u{2014} ");
    }

    /**
     * Search TMDB for a title with result validation.
     *
     * Scores TV and movie candidates globally unless explicit episode evidence
     * forces TV. Identity confidence is independent from available artwork.
     *
     * @return array|null TMDB data with '_media_type' set, or null if no good match
     */
    private function searchTmdbWithValidation(
        TmdbService $tmdb,
        string $searchTitle,
        ?string $forceMediaType = null,
        ?int $year = null,
        string $description = '',
        ?array &$provisionalCompoundIdentity = null,
        ?array $requiredCompoundIdentity = null,
        ?array $episodeIdentity = null,
        ?array &$episodeValidationPath = null,
        ?string $tmdbLocale = null,
        array $channelNames = [],
        ?bool &$confirmedAbsence = null,
    ): ?array
    {
        $confirmedAbsence = false;
        $provisionalCompoundIdentity = null;
        $episodeValidationPath = null;
        $searchTitle = preg_replace('/(?:\s*\((?:19|20)\d{2}\)|\s+[-\x{2013}\x{2014}]\s+(?:19|20)\d{2})\s*$/u', '', $searchTitle);
        $searchNorm = $this->foldUnicodeText($searchTitle);
        $candidates = [];
        $hydratedDetails = [];
        $hasTypedEpisodeIdentity = $forceMediaType === 'tv'
            && is_int($episodeIdentity['season'] ?? null)
            && $episodeIdentity['season'] > 0
            && is_int($episodeIdentity['episode'] ?? null)
            && $episodeIdentity['episode'] > 0;

        if (method_exists($tmdb, 'searchTvSeriesCandidates')
            && method_exists($tmdb, 'searchMovieCandidates')) {
            $collectCandidates = function (?int $providerYear, bool $yearFallback = false) use (
                $tmdb,
                $searchTitle,
                $forceMediaType,
                $searchNorm,
                $year,
                $description,
                $hasTypedEpisodeIdentity,
            ): ?array {
                $collected = [];
                $seenCandidates = [];
                try {
                    if ($forceMediaType !== 'movie') {
                        // The host maps its TV year argument to first_air_date_year. An
                        // episode broadcast/production year is not a series start year,
                        // so typed episodes deliberately search TV without that filter.
                        $tvProviderYear = $hasTypedEpisodeIdentity ? null : $providerYear;
                        $tvIdentityYear = $hasTypedEpisodeIdentity ? null : $year;
                        $tvCandidates = $this->identitySearchCandidates($tmdb, 'tv', $searchTitle, $tvProviderYear);
                        if ($tvCandidates === null) {
                            return null;
                        }
                        foreach ($tvCandidates as $providerRank => $candidate) {
                            if (! $this->isValidRawTmdbCandidate($candidate, 'tv')) {
                                return null;
                            }
                            if ($yearFallback && ! $hasTypedEpisodeIdentity
                                && ! $this->isCandidateWithinFallbackYear($candidate, 'tv', $year)) {
                                continue;
                            }
                            $key = 'tv:'.$candidate['tmdb_id'];
                            if (! isset($seenCandidates[$key])) {
                                $seenCandidates[$key] = true;
                                $collected[] = $this->scoreTmdbCandidate(
                                    array_merge($candidate, ['_provider_rank' => $providerRank + 1]),
                                    'tv',
                                    $searchNorm,
                                    $tvIdentityYear,
                                    $description,
                                    [],
                                );
                            }
                        }
                    }

                    if ($forceMediaType !== 'tv') {
                        $movieCandidates = $this->identitySearchCandidates($tmdb, 'movie', $searchTitle, $providerYear);
                        if ($movieCandidates === null) {
                            return null;
                        }
                        foreach ($movieCandidates as $providerRank => $candidate) {
                            if (! $this->isValidRawTmdbCandidate($candidate, 'movie')) {
                                return null;
                            }
                            if ($yearFallback && ! $this->isCandidateWithinFallbackYear($candidate, 'movie', $year)) {
                                continue;
                            }
                            $key = 'movie:'.$candidate['tmdb_id'];
                            if (! isset($seenCandidates[$key])) {
                                $seenCandidates[$key] = true;
                                $collected[] = $this->scoreTmdbCandidate(
                                    array_merge($candidate, ['_provider_rank' => $providerRank + 1]),
                                    'movie',
                                    $searchNorm,
                                    $year,
                                    $description,
                                    [],
                                );
                            }
                        }
                    }
                } catch (\Throwable) {
                    return null;
                }

                return $collected;
            };

            $candidates = $collectCandidates($year);
            if ($candidates === null) {
                return null;
            }
            // Some guide years are copyright/production years while TMDB filters on
            // release/first-air year. Retry once without the provider-side filter when
            // the bounded response contains no viable identity, while retaining the
            // original year for movie/non-episode scoring.
            if ($year !== null && ! $hasTypedEpisodeIdentity
                && ! $this->hasPotentialTmdbIdentityCandidate($candidates)) {
                $fallbackCandidates = $collectCandidates(null, true);
                if ($fallbackCandidates === null) {
                    return null;
                }
                $candidates = $this->mergeTmdbIdentityCandidates($candidates, $fallbackCandidates);
            }

            $nativeAliasesChecked = method_exists($tmdb, 'getIdentityTranslations') && $candidates !== [];
            if ($nativeAliasesChecked) {
                $candidates = $this->rescoreCandidatesWithAlternativeTitles($tmdb, $candidates, $searchNorm, $year, $description, $tmdbLocale);
                if ($candidates === null) {
                    return null;
                }
            }
            $best = $this->selectTmdbIdentityWinner($candidates);
            if ($best === null
                && (trim($description) !== '' || $channelNames !== [])
                && $requiredCompoundIdentity === null
                && ! ($forceMediaType === 'tv'
                    && is_int($episodeIdentity['season'] ?? null)
                    && $episodeIdentity['season'] > 0
                    && is_int($episodeIdentity['episode'] ?? null)
                    && $episodeIdentity['episode'] > 0
                    && is_string($episodeIdentity['subtitle'] ?? null)
                    && $this->normalizeIdentityText($episodeIdentity['subtitle']) !== '')) {
                $rescored = $this->rescoreTiedCandidatesWithDetails(
                    $tmdb,
                    $candidates,
                    $searchNorm,
                    $year,
                    $description,
                    $hydratedDetails,
                    $channelNames,
                );
                if ($rescored !== null) {
                    $candidates = $rescored;
                    $best = $this->selectTmdbIdentityWinner($candidates);
                }
            }
            $episodeValidated = false;
            $episodeValidationKind = null;
            if ($best === null) {
                $best = $this->selectEpisodeValidatedTvWinner(
                    $tmdb,
                    $candidates,
                    $forceMediaType,
                    $episodeIdentity,
                    $episodeValidationKind,
                );
                $episodeValidated = $best !== null;
            }
            if ($best === null && $candidates !== [] && ! $nativeAliasesChecked) {
                $candidatesWithAliases = $this->rescoreCandidatesWithAlternativeTitles(
                    $tmdb,
                    $candidates,
                    $searchNorm,
                    $year,
                    $description,
                    $tmdbLocale,
                );
                if ($candidatesWithAliases === null) {
                    return null;
                }
                $candidates = $candidatesWithAliases;
                $best = $this->selectTmdbIdentityWinner($candidates);
            }
            if ($requiredCompoundIdentity !== null) {
                $best = $this->confirmedCompoundIdentityCandidate(
                    $candidates,
                    $searchTitle,
                    $requiredCompoundIdentity,
                );
                $episodeValidated = false;
            }
            if ($best === null) {
                // Only a fully validated native cohort with no viable identity
                // proves absence. Legacy [] collapses transport failures; a TV
                // ambiguity or failed details/episode lookup is not absence.
                $confirmedAbsence = ! $this->hasPotentialTmdbIdentityCandidate($candidates)
                    && method_exists($tmdb, 'searchIdentityCandidates');
                $provisionalCompoundIdentity = $this->provisionalCompoundIdentity($candidates, $searchTitle);

                return null;
            }

            $selectedTmdbId = $best['tmdb_id'];
            $selectedMediaType = $best['_media_type'];
            $detailsKey = $selectedMediaType.':'.$selectedTmdbId;
            $details = $hydratedDetails[$detailsKey] ?? null;
            if ($details === null) {
                try {
                    $details = $selectedMediaType === 'tv'
                        ? $tmdb->getTvSeriesDetails((int) $selectedTmdbId)
                        : $tmdb->getMovieDetails((int) $selectedTmdbId);
                } catch (\Throwable) {
                    return null;
                }
            }
            if (! is_array($details)
                || ! is_int($details['tmdb_id'] ?? null)
                || $details['tmdb_id'] !== $selectedTmdbId
                || (array_key_exists('_media_type', $details)
                    && $details['_media_type'] !== $selectedMediaType)) {
                return null;
            }
            $details = $this->projectKnownHostTmdbDetailsExtras($details + ['_media_type' => $selectedMediaType], $selectedMediaType);
            if ($details === null) {
                return null;
            }
            $best = array_merge($best, $details, [
                'tmdb_id' => $selectedTmdbId,
                '_media_type' => $selectedMediaType,
            ]);

            unset(
                $best['_identity_valid'],
                $best['_identity_score'],
                $best['_identity_primary_title_score'],
                $best['_identity_description_score'],
                $best['_identity_person_score'],
                $best['_identity_overview_overlap'],
                $best['_provider_rank'],
            );

            if (! $this->hasValidTmdbDetailsShape($best, $selectedMediaType)) {
                return null;
            }
            if ($episodeValidated) {
                $episodeValidationPath = [
                    'path' => $episodeValidationKind === 'series_season'
                        ? 'unique_series_season'
                        : 'unique_episode_title',
                    'season' => $episodeIdentity['season'] ?? null,
                    'episode' => $episodeIdentity['episode'] ?? null,
                    'subtitle' => $episodeIdentity['subtitle'] ?? null,
                ];
            }

            return $best;
        }

        if ($forceMediaType !== 'movie') {
            $tvResult = $tmdb->searchTvSeries($searchTitle, $year);
            if ($tvResult && ($tvResult['tmdb_id'] ?? null)) {
                $details = $tmdb->getTvSeriesDetails((int) $tvResult['tmdb_id']);
                if ($details) {
                    $tvResult = array_merge($tvResult, $details);
                }
                $alternatives = $tmdb->getTvAlternativeTitles((int) $tvResult['tmdb_id']);
                $candidates[] = $this->scoreTmdbCandidate($tvResult, 'tv', $searchNorm, $year, $description, $alternatives);
            }
        }

        if ($forceMediaType !== 'tv') {
            $movieResult = $tmdb->searchMovie($searchTitle, $year, tryFallback: true);
            if ($movieResult && ($movieResult['tmdb_id'] ?? null)) {
                $details = $tmdb->getMovieDetails((int) $movieResult['tmdb_id']);
                if ($details) {
                    $movieResult = array_merge($movieResult, $details);
                }
                $alternatives = $tmdb->getMovieAlternativeTitles((int) $movieResult['tmdb_id']);
                $candidates[] = $this->scoreTmdbCandidate($movieResult, 'movie', $searchNorm, $year, $description, $alternatives);
            }
        }

        $best = $this->selectTmdbIdentityWinner($candidates);
        if ($requiredCompoundIdentity !== null) {
            $best = $this->confirmedCompoundIdentityCandidate(
                $candidates,
                $searchTitle,
                $requiredCompoundIdentity,
            );
        }
        if ($best === null) {
            $provisionalCompoundIdentity = $this->provisionalCompoundIdentity($candidates, $searchTitle);

            return null;
        }

        unset($best['_identity_valid'], $best['_identity_score']);

        if (! is_int($best['tmdb_id'] ?? null)
            || $best['tmdb_id'] <= 0
            || ! in_array($best['_media_type'] ?? null, ['tv', 'movie'], true)) {
            return null;
        }
        $best['_runtime_trusted_legacy'] = true;

        return $best;
    }

    private function identitySearchCandidates(TmdbService $tmdb, string $mediaType, string $title, ?int $year): ?array
    {
        if (! method_exists($tmdb, 'searchIdentityCandidates')) {
            return array_slice($mediaType === 'tv'
                ? $tmdb->searchTvSeriesCandidates($title, $year, 10)
                : $tmdb->searchMovieCandidates($title, $year, 10), 0, 10);
        }
        $response = $tmdb->searchIdentityCandidates($mediaType, $title, $year, 1);
        if (is_array($response) && ($response['status'] ?? null) === 'incomplete') {
            // The first page is cached by the native host. Never choose a winner
            // while later competitors remain outside the validated collection.
            $response = $tmdb->searchIdentityCandidates($mediaType, $title, $year, 4);
        }
        if (! is_array($response) || ! $this->hasExactKeys($response, ['status', 'candidates'])
            || $response['status'] !== 'complete' || ! is_array($response['candidates'])
            || ! array_is_list($response['candidates']) || count($response['candidates']) > 80) {
            return null;
        }

        return $response['candidates'];
    }

    private function provisionalCompoundIdentity(array $candidates, string $searchTitle): ?array
    {
        if (count($candidates) !== 1) {
            return null;
        }

        $candidate = $candidates[0];
        $searchBase = $this->compoundIdentityBase($searchTitle);
        if ($searchBase === null || ! $this->candidateHasCompoundBase($candidate, $searchBase)) {
            return null;
        }

        return [
            'tmdb_id' => $candidate['tmdb_id'],
            'media_type' => $candidate['_media_type'],
        ];
    }

    private function confirmedCompoundIdentityCandidate(
        array $candidates,
        string $searchTitle,
        array $requiredIdentity,
    ): ?array {
        if (count($candidates) !== 1) {
            return null;
        }

        $candidate = $candidates[0];
        $searchBase = $this->normalizeIdentityText($searchTitle);
        if (! $this->isSubstantialIdentityBase($searchBase)
            || ($candidate['tmdb_id'] ?? null) !== ($requiredIdentity['tmdb_id'] ?? null)
            || ($candidate['_media_type'] ?? null) !== ($requiredIdentity['media_type'] ?? null)
            || ! $this->candidateHasCompoundBase($candidate, $searchBase)) {
            return null;
        }

        $candidate['_identity_valid'] = true;
        $candidate['_identity_score'] = 76.0;

        return $candidate;
    }

    private function candidateHasCompoundBase(array $candidate, string $expectedBase): bool
    {
        $fields = ($candidate['_media_type'] ?? null) === 'tv'
            ? ['name', 'original_name']
            : ['title', 'original_title'];
        foreach ($fields as $field) {
            $title = $candidate[$field] ?? null;
            if (is_string($title) && $this->compoundIdentityBase($title) === $expectedBase) {
                return true;
            }
        }

        return false;
    }

    private function compoundIdentityBase(string $title): ?string
    {
        $identity = $this->normalizeIdentityText($title);
        $base = $this->normalizeIdentityText((string) ($this->extractBaseTitle($title)['title'] ?? ''));

        return $base !== $identity && $this->isSubstantialIdentityBase($base)
            ? $base
            : null;
    }

    private function isSubstantialIdentityBase(string $base): bool
    {
        $tokens = preg_split('/\s+/', $base, -1, PREG_SPLIT_NO_EMPTY);

        return is_array($tokens)
            && count($tokens) >= 2
            && mb_strlen(str_replace(' ', '', $base)) >= 10;
    }

    private function isValidRawTmdbCandidate(mixed $candidate, string $mediaType): bool
    {
        if (! is_array($candidate)
            || ! is_int($candidate['tmdb_id'] ?? null)
            || $candidate['tmdb_id'] <= 0) {
            return false;
        }

        $requiredFields = $mediaType === 'tv'
            ? ['name', 'original_name', 'first_air_date', 'overview']
            : ['title', 'original_title', 'release_date', 'overview'];
        foreach ($requiredFields as $field) {
            if (! array_key_exists($field, $candidate)
                || ($candidate[$field] !== null && ! is_scalar($candidate[$field]))) {
                return false;
            }
        }

        $titleFields = $mediaType === 'tv' ? ['name', 'original_name'] : ['title', 'original_title'];

        return trim((string) $candidate[$titleFields[0]]) !== ''
            || trim((string) $candidate[$titleFields[1]]) !== '';
    }

    private function isCandidateWithinFallbackYear(array $candidate, string $mediaType, ?int $expectedYear): bool
    {
        if ($expectedYear === null) {
            return false;
        }
        $dateField = $mediaType === 'tv' ? 'first_air_date' : 'release_date';
        $date = $candidate[$dateField] ?? null;
        if (! is_scalar($date) || preg_match('/^(19\d{2}|20\d{2})/', (string) $date, $matches) !== 1) {
            return false;
        }

        return abs($expectedYear - (int) $matches[1]) <= 1;
    }

    private function hasPotentialTmdbIdentityCandidate(array $candidates): bool
    {
        foreach ($candidates as $candidate) {
            if (($candidate['_identity_valid'] ?? false) === true
                && is_numeric($candidate['_identity_score'] ?? null)
                && (float) $candidate['_identity_score'] >= 76.0) {
                return true;
            }
        }

        return false;
    }

    private function mergeTmdbIdentityCandidates(array $primary, array $fallback): array
    {
        $merged = [];
        foreach ([...$primary, ...$fallback] as $candidate) {
            $mediaType = $candidate['_media_type'] ?? null;
            $tmdbId = $candidate['tmdb_id'] ?? null;
            if (! in_array($mediaType, ['tv', 'movie'], true) || ! is_int($tmdbId)) {
                continue;
            }
            $key = $mediaType.':'.$tmdbId;
            if (! isset($merged[$key])
                || (float) ($candidate['_identity_score'] ?? -INF) > (float) ($merged[$key]['_identity_score'] ?? -INF)) {
                $merged[$key] = $candidate;
            }
        }

        return array_values($merged);
    }

    /** @return array<int, array>|null */
    private function rescoreCandidatesWithAlternativeTitles(
        TmdbService $tmdb,
        array $candidates,
        string $searchNorm,
        ?int $year,
        string $description,
        ?string $tmdbLocale,
    ): ?array {
        $region = $this->tmdbRegionFromLocale($tmdbLocale);
        if ($region === null && ! method_exists($tmdb, 'getIdentityTranslations')) {
            return null;
        }

        foreach ($candidates as $index => $candidate) {
            $mediaType = $candidate['_media_type'] ?? null;
            $tmdbId = $candidate['tmdb_id'] ?? null;
            if (! in_array($mediaType, ['tv', 'movie'], true) || ! is_int($tmdbId) || $tmdbId <= 0) {
                return null;
            }
            try {
                if (method_exists($tmdb, 'getIdentityAlternativeTitles')) {
                    $response = $tmdb->getIdentityAlternativeTitles($mediaType, $tmdbId);
                    if (! is_array($response) || ! $this->hasExactKeys($response, ['status', 'titles'])
                        || $response['status'] !== 'complete' || ! is_array($response['titles'])
                        || ! array_is_list($response['titles']) || count($response['titles']) > 200) {
                        return null;
                    }
                    $rawAlternatives = $response['titles'];
                } else {
                    $rawAlternatives = $mediaType === 'tv'
                        ? $tmdb->getTvAlternativeTitles($tmdbId)
                        : $tmdb->getMovieAlternativeTitles($tmdbId);
                }
            } catch (\Throwable) {
                return null;
            }
            if (! is_array($rawAlternatives)) {
                return null;
            }

            $alternativesByTitle = [];
            foreach (array_slice($rawAlternatives, 0, method_exists($tmdb, 'getIdentityAlternativeTitles') ? 200 : 20) as $alternative) {
                if (! is_array($alternative)
                    || ! is_string($alternative['title'] ?? $alternative['name'] ?? null)
                    || ! is_string($alternative['iso_3166_1'] ?? null)) {
                    return null;
                }
                $title = trim($alternative['title'] ?? $alternative['name']);
                $country = strtoupper(trim($alternative['iso_3166_1']));
                if ($title === '' || preg_match('/^[A-Z]{2}$/', $country) !== 1) {
                    return null;
                }
                $titleKey = $this->normalizeIdentityText($title);
                if ($titleKey !== '' && ! isset($alternativesByTitle[$titleKey])) {
                    $alternativesByTitle[$titleKey] = [
                        'title' => $title,
                        'iso_3166_1' => $country,
                        '_matches_run_region' => $country === $region,
                    ];
                } elseif ($titleKey !== '' && $country === $region) {
                    // The same verified title may be listed for several countries.
                    // Preserve positive effective-run provenance regardless of order.
                    $alternativesByTitle[$titleKey]['_matches_run_region'] = true;
                }
            }
            if (method_exists($tmdb, 'getIdentityTranslations')) {
                try {
                    $translations = $tmdb->getIdentityTranslations($mediaType, $tmdbId);
                } catch (\Throwable) {
                    return null;
                }
                if (! is_array($translations) || ! $this->hasExactKeys($translations, ['status', 'titles'])
                    || $translations['status'] !== 'complete' || ! is_array($translations['titles'])
                    || ! array_is_list($translations['titles']) || count($translations['titles']) > 200) {
                    return null;
                }
                foreach ($translations['titles'] as $title) {
                    if (! is_string($title) || trim($title) === '') {
                        return null;
                    }
                    $alternativesByTitle[$this->normalizeIdentityText($title)] = ['title' => $title, '_matches_run_region' => true];
                }
            }
            $alternatives = array_values($alternativesByTitle);
            $candidates[$index] = $this->scoreTmdbCandidate(
                $candidate,
                $mediaType,
                $searchNorm,
                $year,
                $description,
                $alternatives,
                true,
            );
        }

        return $candidates;
    }

    private function tmdbRegionFromLocale(?string $locale): ?string
    {
        $locale = trim((string) $locale);
        if (preg_match('/^[A-Za-z]{2}[-_]([A-Za-z]{2})$/', $locale, $matches) !== 1) {
            return null;
        }

        return strtoupper($matches[1]);
    }

    /**
     * Hydrate at most two exact-title candidates that would otherwise abstain,
     * or up to two per media type when TV network evidence is available.
     * Search responses omit credits, so the cohort is ranked using only synopsis
     * evidence already present in the bounded response and provider rank. This
     * keeps large remake/name cohorts bounded while allowing strong cast/director
     * evidence to resolve them. A failed or malformed detail response preserves
     * the original abstention.
     *
     * @param  array<int, array>  $candidates
     * @param  array<string, array>  $hydratedDetails
     * @return array<int, array>|null
     */
    private function rescoreTiedCandidatesWithDetails(
        TmdbService $tmdb,
        array $candidates,
        string $searchNorm,
        ?int $year,
        string $description,
        array &$hydratedDetails,
        array $channelNames = [],
    ): ?array {
        // A supplied work year is already identity evidence. Do not replace an
        // unresolved year conflict with extra credit lookups.
        if ($candidates === [] || $year !== null) {
            return null;
        }
        $eligibleIndexes = [];
        foreach ($candidates as $index => $candidate) {
            if (($candidate['_identity_valid'] ?? false) === true
                && (float) ($candidate['_identity_score'] ?? -INF) >= 76.0
                && (float) ($candidate['_identity_primary_title_score'] ?? 0.0) === 1.0) {
                $eligibleIndexes[] = $index;
            }
        }
        if (count($eligibleIndexes) < 2) {
            return null;
        }
        $tvIndexes = array_values(array_filter($eligibleIndexes, fn (int $index): bool => ($candidates[$index]['_media_type'] ?? null) === 'tv'));
        if ($channelNames !== [] && count($tvIndexes) > 2) {
            // Do not hide a third equally network-bound TV rival. Movies do not
            // consume the separate TV network budget, but remain in comparison.
            return null;
        }

        usort($eligibleIndexes, function (int $left, int $right) use ($candidates): int {
            $overview = ((int) ($candidates[$right]['_identity_overview_overlap'] ?? 0))
                <=> ((int) ($candidates[$left]['_identity_overview_overlap'] ?? 0));
            if ($overview !== 0) {
                return $overview;
            }
            $rank = ((int) ($candidates[$left]['_provider_rank'] ?? PHP_INT_MAX))
                <=> ((int) ($candidates[$right]['_provider_rank'] ?? PHP_INT_MAX));
            if ($rank !== 0) {
                return $rank;
            }

            return ((int) ($candidates[$left]['tmdb_id'] ?? PHP_INT_MAX))
                <=> ((int) ($candidates[$right]['tmdb_id'] ?? PHP_INT_MAX));
        });
        $hydrateIndexes = array_slice($eligibleIndexes, 0, 2);
        if ($channelNames !== []) {
            $movieIndexes = array_values(array_filter($eligibleIndexes, fn (int $index): bool => ($candidates[$index]['_media_type'] ?? null) === 'movie'));
            $hydrateIndexes = array_merge($tvIndexes, array_slice($movieIndexes, 0, 2));
        }

        foreach ($hydrateIndexes as $index) {
            $candidate = $candidates[$index];
            $mediaType = $candidate['_media_type'] ?? null;
            $tmdbId = $candidate['tmdb_id'] ?? null;
            if (! in_array($mediaType, ['tv', 'movie'], true) || ! is_int($tmdbId) || $tmdbId <= 0) {
                return null;
            }
            try {
                $details = $mediaType === 'tv'
                    ? $tmdb->getTvSeriesDetails($tmdbId)
                    : $tmdb->getMovieDetails($tmdbId);
            } catch (\Throwable) {
                return null;
            }
            if (! is_array($details)
                || ($details['tmdb_id'] ?? null) !== $tmdbId
                || (array_key_exists('_media_type', $details) && $details['_media_type'] !== $mediaType)) {
                return null;
            }
            $projected = $this->projectKnownHostTmdbDetailsExtras($details + ['_media_type' => $mediaType], $mediaType);
            if ($projected === null) {
                return null;
            }
            $hydratedDetails[$mediaType.':'.$tmdbId] = $projected;
            $candidates[$index] = $this->scoreTmdbCandidate(
                array_merge($candidate, [
                    'cast' => $projected['cast'] ?? [],
                    'director' => $projected['director'] ?? [],
                ]),
                $mediaType,
                $searchNorm,
                $year,
                $description,
                [],
            );
            if ($mediaType === 'tv' && $channelNames !== []) {
                foreach ($details['networks'] ?? [] as $network) {
                    if (in_array($this->normalizeIdentityText($network['name']), $channelNames, true)) {
                        $candidates[$index]['_identity_score'] += 8.0;
                        break;
                    }
                }
            }
        }

        return $candidates;
    }

    private function selectTmdbIdentityWinner(array $candidates): ?array
    {
        // Raw synopsis overlap only orders capped score ties; it does not add score.
        usort($candidates, fn (array $a, array $b): int => ($b['_identity_score'] <=> $a['_identity_score'])
            ?: (($b['_identity_overview_overlap'] ?? 0) <=> ($a['_identity_overview_overlap'] ?? 0)));
        $best = $candidates[0] ?? null;
        if ($best === null || $best['_identity_score'] < 76.0 || ! $best['_identity_valid']) {
            return null;
        }
        foreach (array_slice($candidates, 1) as $runnerUp) {
            $scoreLead = (float) $best['_identity_score'] - (float) $runnerUp['_identity_score'];
            if ($scoreLead >= 8.0) {
                break;
            }
            if (! $this->hasStrongDescriptionIdentityLead($best, $runnerUp, $scoreLead)) {
                return null;
            }
        }

        return $best;
    }

    /**
     * Preserve the ordinary eight-point winner margin except for an exact primary
     * title with uniquely strong evidence already present in the programme text.
     * Three extra synopsis tokens distinguish a descriptive match; alternatively,
     * two matched people plus a six-point description lead distinguish a credited
     * remake. Capped score ties may use synopsis evidence, never credits alone.
     * Equal evidence and non-exact titles still abstain against every close rival.
     */
    private function hasStrongDescriptionIdentityLead(array $best, array $runnerUp, float $scoreLead): bool
    {
        if ($scoreLead < 0.0
            || (float) ($best['_identity_primary_title_score'] ?? 0.0) !== 1.0
            || (float) ($runnerUp['_identity_primary_title_score'] ?? 0.0) !== 1.0) {
            return false;
        }

        $bestDescription = (int) ($best['_identity_description_score'] ?? 0);
        $runnerDescription = (int) ($runnerUp['_identity_description_score'] ?? 0);
        $overviewLead = (int) ($best['_identity_overview_overlap'] ?? 0)
            - (int) ($runnerUp['_identity_overview_overlap'] ?? 0);
        $strongSynopsis = $bestDescription >= 6
            && (int) ($best['_identity_overview_overlap'] ?? 0) >= 3
            && $overviewLead >= 3;
        $strongCredits = $scoreLead > 0.0
            && (int) ($best['_identity_person_score'] ?? 0) >= 8
            && ($bestDescription - $runnerDescription) >= 6;

        return $strongSynopsis || $strongCredits;
    }

    /**
     * Resolve an otherwise ambiguous TV-title match only when typed episode data
     * identifies exactly one candidate through a matching TMDB episode title.
     * XMLTV NS numbering is normalized by detectSeriesSignals before this call.
     */
    private function selectEpisodeValidatedTvWinner(
        TmdbService $tmdb,
        array $candidates,
        ?string $forceMediaType,
        ?array $episodeIdentity,
        ?string &$validationKind = null,
    ): ?array {
        $validationKind = null;
        $season = $episodeIdentity['season'] ?? null;
        $episode = $episodeIdentity['episode'] ?? null;
        $rawSubtitle = $episodeIdentity['subtitle'] ?? null;
        $subtitle = is_string($rawSubtitle)
            ? $this->normalizeIdentityText($rawSubtitle)
            : '';
        if ($forceMediaType !== 'tv'
            || ! is_int($season) || $season <= 0
            || ! is_int($episode) || $episode <= 0
            || $subtitle === ''
            || ! method_exists($tmdb, 'getSeasonDetailsResult')) {
            return null;
        }

        usort($candidates, fn (array $a, array $b): int => $b['_identity_score'] <=> $a['_identity_score']);
        $topScore = $candidates[0]['_identity_score'] ?? null;
        if (! is_numeric($topScore)) {
            return null;
        }

        $eligible = array_filter($candidates, fn (array $candidate): bool => ($candidate['_media_type'] ?? null) === 'tv'
            && ($candidate['_identity_valid'] ?? false) === true
            && ($candidate['_identity_score'] ?? 0) >= 76.0
            && ((float) $topScore - (float) $candidate['_identity_score']) < 8.0);
        if (count($eligible) > 10) {
            // Never infer uniqueness from only the first part of a season cohort.
            return null;
        }
        $matches = [];
        $seasonCompatible = [];
        foreach ($candidates as $candidate) {
            if (($candidate['_media_type'] ?? null) !== 'tv'
                || ($candidate['_identity_valid'] ?? false) !== true
                || ! is_int($candidate['tmdb_id'] ?? null)
                || $candidate['_identity_score'] < 76.0
                || ((float) $topScore - (float) $candidate['_identity_score']) >= 8.0) {
                continue;
            }

            try {
                $seasonResult = $tmdb->getSeasonDetailsResult($candidate['tmdb_id'], $season);
            } catch (\Throwable) {
                return null;
            }
            if (! is_array($seasonResult) || ! is_string($seasonResult['status'] ?? null)) {
                return null;
            }
            if ($seasonResult['status'] === 'not_found') {
                if (array_keys($seasonResult) !== ['status']) {
                    return null;
                }
                continue;
            }
            if ($seasonResult['status'] !== 'found'
                || array_diff(array_keys($seasonResult), ['status', 'payload']) !== []
                || ! is_array($seasonResult['payload'] ?? null)) {
                // Error, legacy-null and malformed results are unresolved evidence.
                // Only the Core contract's verified not_found state proves absence.
                return null;
            }
            $seasonData = $seasonResult['payload'];
            if (($seasonData['season_number'] ?? null) !== $season
                || ! is_array($seasonData['episodes'] ?? null)
                || ! array_is_list($seasonData['episodes'])) {
                return null;
            }
            $seasonCompatible[] = $candidate;
            $targetTitles = [];
            foreach ($seasonData['episodes'] as $episodeData) {
                if (! is_array($episodeData) || ! is_int($episodeData['episode_number'] ?? null)) {
                    return null;
                }
                if ($episodeData['episode_number'] !== $episode) {
                    continue;
                }
                if (! is_string($episodeData['name'] ?? null)) {
                    return null;
                }
                $targetTitle = $this->normalizeIdentityText($episodeData['name']);
                if ($targetTitle === '') {
                    return null;
                }
                $targetTitles[$targetTitle] = true;
            }
            // A season can contain duplicate requested-episode entries. They are
            // trustworthy only when all normalize to one title; otherwise neither
            // a first hit nor an arbitrary ordering may prove this candidate.
            if (count($targetTitles) > 1) {
                return null;
            }
            if (isset($targetTitles[$subtitle])) {
                $matches[] = $candidate;
            }
        }

        if (count($matches) === 1) {
            $validationKind = 'episode_title';

            return $matches[0];
        }
        if ($matches === [] && count($seasonCompatible) === 1
            && (float) ($seasonCompatible[0]['_identity_primary_title_score'] ?? 0.0) === 1.0) {
            $validationKind = 'series_season';

            return $seasonCompatible[0];
        }

        return null;
    }

    private function scoreTmdbCandidate(
        array $candidate,
        string $mediaType,
        string $searchNorm,
        ?int $year,
        string $description,
        array $alternativeTitles,
        bool $verifiedScopedAlternativeTitles = false,
    ): array {
        $titleFields = $mediaType === 'tv'
            ? [$candidate['name'] ?? '', $candidate['original_name'] ?? '']
            : [$candidate['title'] ?? '', $candidate['original_title'] ?? ''];
        $bestTitleScore = 0.0;
        $bestPrimaryTitleScore = 0.0;
        $bestTitleSource = 'primary';
        $exactAlternative = false;
        $exactAlternativeMatchesRunRegion = false;
        foreach ($titleFields as $title) {
            $bestPrimaryTitleScore = max($bestPrimaryTitleScore, $this->titleMatchScore($searchNorm, (string) $title));
        }
        $bestTitleScore = $bestPrimaryTitleScore;
        foreach ($alternativeTitles as $alternative) {
            $alternativeTitle = (string) ($alternative['title'] ?? $alternative['name'] ?? '');
            $alternativeScore = $this->titleMatchScore($searchNorm, $alternativeTitle);
            if ($alternativeScore > $bestTitleScore) {
                $bestTitleScore = $alternativeScore;
                $bestTitleSource = 'alternative';
            }
            if ($this->normalizeIdentityText($searchNorm) === $this->normalizeIdentityText($alternativeTitle)) {
                $exactAlternative = true;
                $exactAlternativeMatchesRunRegion = $exactAlternativeMatchesRunRegion
                    || ($alternative['_matches_run_region'] ?? true) === true;
            }
        }

        $candidateDate = (string) ($candidate[$mediaType === 'tv' ? 'first_air_date' : 'release_date'] ?? '');
        $candidateYear = preg_match('/^(19\d{2}|20\d{2})/', $candidateDate, $matches) ? (int) $matches[1] : null;
        $yearScore = 0;
        $yearExact = false;
        if ($year !== null && $candidateYear !== null) {
            $difference = abs($year - $candidateYear);
            $yearExact = $difference === 0;
            $yearScore = match (true) {
                $difference === 0 => 12,
                $difference === 1 => 4,
                $difference >= 3 => -12,
                default => 0,
            };
        }

        $descriptionEvidence = $this->descriptionEvidence($description, $candidate);
        $descriptionScore = $descriptionEvidence['score'];
        $identityScore = ($bestTitleScore * 80) + $yearScore + $descriptionScore;
        $alternativeIsStrong = $bestTitleSource !== 'alternative'
            || ($verifiedScopedAlternativeTitles && $exactAlternative
                && ($exactAlternativeMatchesRunRegion || $yearExact || $descriptionScore >= 4))
            || ($bestTitleScore >= 0.9 && $yearExact && $descriptionScore >= 8);

        $candidate['_media_type'] = $mediaType;
        $candidate['_identity_score'] = round($identityScore, 3);
        $candidate['_identity_valid'] = $alternativeIsStrong;
        $candidate['_identity_primary_title_score'] = $bestPrimaryTitleScore;
        $candidate['_identity_description_score'] = $descriptionScore;
        $candidate['_identity_person_score'] = $descriptionEvidence['person_score'];
        $candidate['_identity_overview_overlap'] = $descriptionEvidence['overview_overlap'];

        return $candidate;
    }

    private function descriptionEvidenceScore(string $description, array $candidate): int
    {
        return $this->descriptionEvidence($description, $candidate)['score'];
    }

    /** @return array{score: int, person_score: int, overview_overlap: int} */
    private function descriptionEvidence(string $description, array $candidate): array
    {
        $descriptionNorm = $this->normalizeIdentityText($description);
        if ($descriptionNorm === '') {
            return ['score' => 0, 'person_score' => 0, 'overview_overlap' => 0];
        }

        $people = [];
        foreach (['cast', 'director'] as $field) {
            $value = $candidate[$field] ?? [];
            $entries = is_array($value) ? $value : explode(',', (string) $value);
            foreach ($entries as $entry) {
                $name = $this->normalizeIdentityText((string) $entry);
                if ($name !== '') {
                    $people[$name] = true;
                }
            }
        }

        $personScore = 0;
        foreach (array_keys($people) as $person) {
            if (str_contains(' '.$descriptionNorm.' ', ' '.$person.' ')) {
                $personScore += 4;
            }
        }

        $overviewTokens = array_unique(array_filter(
            preg_split('/\s+/', $this->normalizeIdentityText((string) ($candidate['overview'] ?? '')), -1, PREG_SPLIT_NO_EMPTY),
            fn (string $token): bool => mb_strlen($token) >= 5
        ));
        $descriptionTokens = array_flip(preg_split('/\s+/', $descriptionNorm, -1, PREG_SPLIT_NO_EMPTY));
        $overlap = 0;
        foreach ($overviewTokens as $token) {
            if (isset($descriptionTokens[$token])) {
                $overlap++;
            }
        }
        $overviewScore = $overlap >= 2 ? min(6, $overlap * 2) : 0;

        return [
            'score' => min(12, $personScore + $overviewScore),
            'person_score' => min(12, $personScore),
            'overview_overlap' => $overlap,
        ];
    }

    /**
     * Live News/Sports titles need identity evidence independent from title equality.
     * An existing TMDB binding or meaningful description/person overlap is sufficient;
     * absent or contradictory semantic evidence fails closed.
     */
    private function hasStrongKeywordArtworkIdentityEvidence(
        array $tmdbData,
        string $description,
        ?string $existingTmdbId,
    ): bool {
        $selectedTmdbId = $tmdbData['tmdb_id'] ?? null;
        if ($existingTmdbId !== null
            && ctype_digit($existingTmdbId)
            && (int) $existingTmdbId > 0
            && is_int($selectedTmdbId)
            && (int) $existingTmdbId === $selectedTmdbId) {
            return true;
        }

        return $this->descriptionEvidenceScore($description, $tmdbData) >= 4;
    }

    private function foldUnicodeText(string $value): string
    {
        return \Normalizer::normalize(mb_convert_case(trim($value), MB_CASE_FOLD, 'UTF-8'), \Normalizer::FORM_C);
    }

    private function normalizeIdentityText(string $value): string
    {
        $normalized = $this->foldUnicodeText($value);
        $normalized = preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $normalized);

        return trim(preg_replace('/\s+/', ' ', $normalized));
    }

    private function hasValidTmdbDetailsShape(array $tmdbData, string $mediaType): bool
    {
        $schemas = [
            'tv' => [
                'tmdb_id' => 'positive-int',
                '_media_type' => 'media-type',
                'tvdb_id' => 'int-null',
                'imdb_id' => 'string-null',
                'name' => 'string-null',
                'original_name' => 'string-null',
                'overview' => 'string-null',
                'poster_url' => 'string-null',
                'backdrop_url' => 'string-null',
                'first_air_date' => 'string-null',
                'genres' => 'string',
                'vote_average' => 'number-null',
                'vote_count' => 'int-null',
                'status' => 'string-null',
                'number_of_seasons' => 'int-null',
                'number_of_episodes' => 'int-null',
                'cast' => 'string-null',
                'director' => 'string-null',
                'youtube_trailer' => 'string-null',
            ],
            'movie' => [
                'tmdb_id' => 'positive-int',
                '_media_type' => 'media-type',
                'imdb_id' => 'string-null',
                'title' => 'string-null',
                'original_title' => 'string-null',
                'overview' => 'string-null',
                'poster_url' => 'string-null',
                'backdrop_url' => 'string-null',
                'release_date' => 'string-null',
                'genres' => 'string',
                'vote_average' => 'number-null',
                'vote_count' => 'int-null',
                'runtime' => 'int-null',
                'status' => 'string-null',
                'cast' => 'string-list',
                'director' => 'string-list',
                'youtube_trailer' => 'string-null',
            ],
        ];
        $schema = $schemas[$mediaType] ?? null;
        if ($schema === null || ! $this->hasExactKeys($tmdbData, array_keys($schema))) {
            return false;
        }

        foreach ($schema as $field => $type) {
            $value = $tmdbData[$field];
            $valid = $this->isValidTmdbDetailValue($value, $type, $mediaType);
            if (! $valid) {
                return false;
            }
        }

        foreach (['poster_url', 'backdrop_url'] as $field) {
            if ($tmdbData[$field] !== null
                && ! $this->isTrustedTmdbImageUrl($tmdbData[$field])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate known additive host DTO fields, then project them away before the
     * plugin's exact cache schema is checked. Unknown additions fail closed.
     */
    private function projectKnownHostTmdbDetailsExtras(array $details, string $mediaType): ?array
    {
        $extraSchema = [
            'logo_url' => 'image',
            'cast_list' => 'cast',
            'certification' => 'string',
            'recommendations' => 'recommendations',
            ...match ($mediaType) {
                'tv' => ['networks' => 'companies'],
                'movie' => ['studios' => 'companies'],
                default => [],
            },
        ];
        $canonical = $mediaType === 'tv'
            ? ['tmdb_id', '_media_type', 'tvdb_id', 'imdb_id', 'name', 'original_name', 'overview', 'poster_url', 'backdrop_url', 'first_air_date', 'genres', 'vote_average', 'vote_count', 'status', 'number_of_seasons', 'number_of_episodes', 'cast', 'director', 'youtube_trailer']
            : ['tmdb_id', '_media_type', 'imdb_id', 'title', 'original_title', 'overview', 'poster_url', 'backdrop_url', 'release_date', 'genres', 'vote_average', 'vote_count', 'runtime', 'status', 'cast', 'director', 'youtube_trailer'];
        if (array_diff_key($details, array_fill_keys(array_merge($canonical, array_keys($extraSchema)), true)) !== []) {
            return null;
        }
        $projected = array_diff_key($details, $extraSchema);
        if (! $this->hasValidTmdbDetailsShape($projected, $mediaType)) {
            return null;
        }
        foreach (array_diff_key($details, $projected) as $field => $value) {
            $valid = match ($extraSchema[$field] ?? null) {
                'image' => $value === null || (is_string($value) && $this->isTrustedTmdbImageUrl($value)),
                'string' => is_string($value) || $value === null,
                'cast' => $this->validHostCast($value),
                'companies' => $this->validHostCompanies($value),
                'recommendations' => $this->validHostRecommendations($value, $mediaType),
                default => false,
            };
            if (! $valid) {
                return null;
            }
        }
        return $projected;
    }

    private function validHostCast(mixed $value): bool
    {
        if (! is_array($value) || ! array_is_list($value)) return false;
        foreach ($value as $item) {
            if (! is_array($item) || ! $this->hasExactKeys($item, ['id', 'name', 'character', 'photo'])
                || (! is_int($item['id']) && $item['id'] !== null) || ! is_string($item['name'])
                || ! is_string($item['character']) || (! is_string($item['photo']) && $item['photo'] !== null)
                || (is_string($item['photo']) && ! $this->isTrustedTmdbImageUrl($item['photo']))) return false;
        }
        return true;
    }

    private function validHostCompanies(mixed $value): bool
    {
        if (! is_array($value) || ! array_is_list($value)) return false;
        foreach ($value as $item) {
            if (! is_array($item) || ! $this->hasExactKeys($item, ['id', 'name', 'logo'])
                || ! is_int($item['id']) || $item['id'] <= 0 || ! is_string($item['name'])
                || (! is_string($item['logo']) && $item['logo'] !== null)
                || (is_string($item['logo']) && ! $this->isTrustedTmdbImageUrl($item['logo']))) return false;
        }
        return true;
    }

    private function validHostRecommendations(mixed $value, string $mediaType): bool
    {
        if (! is_array($value) || ! array_is_list($value)) return false;
        foreach ($value as $item) {
            if (! is_array($item) || ! $this->hasExactKeys($item, ['tmdb_id', 'title', 'poster_url', 'media_type'])
                || ! is_int($item['tmdb_id']) || $item['tmdb_id'] <= 0 || ! is_string($item['title'])
                || (! is_string($item['poster_url']) && $item['poster_url'] !== null)
                || (is_string($item['poster_url']) && ! $this->isTrustedTmdbImageUrl($item['poster_url']))
                || $item['media_type'] !== $mediaType) return false;
        }
        return true;
    }

    /** @param list<string> $keys */
    private function hasExactKeys(array $value, array $keys): bool
    {
        $schema = array_fill_keys($keys, true);
        return array_diff_key($schema, $value) === [] && array_diff_key($value, $schema) === [];
    }

    private function normalizeTmdbDetails(array $details, string $mediaType): ?array
    {
        return $this->projectKnownHostTmdbDetailsExtras($details, $mediaType);
    }

    private function isValidTmdbDetailValue(mixed $value, string $type, ?string $mediaType = null): bool
    {
        return match ($type) {
            'positive-int' => is_int($value) && $value > 0,
            'media-type' => $value === $mediaType,
            'int-null' => is_int($value) || $value === null,
            'string' => is_string($value),
            'string-null' => is_string($value) || $value === null,
            'number-null' => is_int($value) || is_float($value) || $value === null,
            'string-list' => is_array($value) && array_is_list($value) && count(array_filter($value, 'is_string')) === count($value),
            'tmdb-image-url-null' => $value === null || (is_string($value) && $this->isTrustedTmdbImageUrl($value)),
            'structured-list' => is_array($value) && array_is_list($value) && ! array_filter($value, fn (mixed $item): bool => ! is_array($item)),
            default => false,
        };
    }

    private function isTrustedTmdbImageUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && ($parts['host'] ?? null) === 'image.tmdb.org'
            && ! isset($parts['port'], $parts['user'], $parts['pass'], $parts['query'], $parts['fragment'])
            && str_starts_with((string) ($parts['path'] ?? ''), '/t/p/');
    }

    private function isValidTmdbCacheEntry(mixed $tmdbData, bool $allowRuntimeLegacy = false): bool
    {
        if (! is_array($tmdbData)) {
            return false;
        }

        $mediaType = $tmdbData['_media_type'] ?? null;
        if (is_string($mediaType)
            && $this->hasValidTmdbDetailsShape($tmdbData, $mediaType)) {
            return true;
        }

        if (! $allowRuntimeLegacy
            || ($tmdbData['_runtime_trusted_legacy'] ?? null) !== true
            || ! in_array($mediaType, ['tv', 'movie'], true)
            || ! is_int($tmdbData['tmdb_id'] ?? null)
            || $tmdbData['tmdb_id'] <= 0) {
            return false;
        }

        foreach (['poster_url', 'backdrop_url', 'overview', 'genres'] as $field) {
            if (array_key_exists($field, $tmdbData)
                && ! is_string($tmdbData[$field])
                && $tmdbData[$field] !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $cache
     */
    private function sanitizeTmdbCache(array &$cache): void
    {
        foreach ($cache as $key => $entry) {
            if ($key === '__language') {
                if (! is_string($entry)) {
                    unset($cache[$key]);
                }

                continue;
            }

            if (! $this->isValidTmdbCacheEntry($entry)) {
                unset($cache[$key]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $cache
     * @param  array<int, string|null>  $keys
     */
    private function removeInvalidTmdbCacheEntries(array &$cache, array $keys): void
    {
        foreach (array_unique(array_filter($keys, 'is_string')) as $key) {
            if (array_key_exists($key, $cache)
                && ! $this->isValidTmdbCacheEntry($cache[$key], true)) {
                unset($cache[$key]);
            }
        }
    }

    private function isReusableBaseSeriesMatch(mixed $tmdbData, string $baseTitle): bool
    {
        if (! $this->isValidTmdbCacheEntry($tmdbData, true)
            || $tmdbData['_media_type'] !== 'tv') {
            return false;
        }

        $baseTitle = $this->normalizeIdentityText($baseTitle);
        foreach (['name', 'original_name'] as $field) {
            if ($this->normalizeIdentityText((string) ($tmdbData[$field] ?? '')) === $baseTitle) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compute a similarity score (0.0-1.0) between an EPG search title and a TMDB result title.
     *
     * Uses multiple strategies to handle real-world mismatches:
     *   - Exact match (after normalization)
     *   - Containment (one title contains the other)
     *   - Token overlap (word-by-word matching)
     *   - Levenshtein distance for short titles
     *
     * Examples:
     *   "sturm der liebe"  vs "Sturm der Liebe"  → 1.0  (exact)
     *   "grand hotel"      vs "Gran Hotel"        → ~0.8 (levenshtein)
     *   "sturm der liebe"  vs "Fanaa"             → ~0.0 (no match)
     *   "tatort"           vs "Tatort"             → 1.0  (exact)
     */
    private function titleMatchScore(string $searchNorm, string $tmdbTitle): float
    {
        $searchNorm = $this->foldUnicodeText($searchNorm);
        $tmdbNorm = $this->foldUnicodeText($tmdbTitle);

        if ($searchNorm === '' || $tmdbNorm === '') {
            return 0.0;
        }

        // Exact match
        if ($searchNorm === $tmdbNorm) {
            return 1.0;
        }

        if ($this->normalizeInstallmentTitle($searchNorm) === $this->normalizeInstallmentTitle($tmdbNorm)) {
            return 1.0;
        }

        // TMDB commonly qualifies numbered sequel titles after a colon (for
        // example, "Name 3: Subtitle") while guide feeds retain only "Name 3".
        // Treat that provider-owned suffix as exact evidence only when the guide
        // title ends in a bounded installment marker; ordinary short base-title
        // containment must keep using the conservative fuzzy score below.
        $colonPosition = mb_strpos($tmdbTitle, ':');
        if ($colonPosition !== false) {
            $qualifiedBase = trim(mb_substr($tmdbTitle, 0, $colonPosition));
            $qualifiedSuffix = trim(mb_substr($tmdbTitle, $colonPosition + 1));
            $normalizedSearch = $this->normalizeIdentityText($searchNorm);
            $normalizedInstallmentSearch = $this->normalizeInstallmentTitle($normalizedSearch);
            if ($qualifiedBase !== ''
                && $qualifiedSuffix !== ''
                && $normalizedInstallmentSearch !== $normalizedSearch
                && $normalizedInstallmentSearch === $this->normalizeInstallmentTitle($qualifiedBase)) {
                return 1.0;
            }
        }

        // Containment: one title fully contains the other as a substring.
        // Only boost if the shorter string is a substantial portion of the longer one.
        // This prevents "All In" (6 chars) matching inside "All In - Die Bundesliga Show" (38 chars)
        // while allowing "Sturm der Liebe" (16) inside "Sturm der Liebe - Mysteriöse Botschaft" (39).
        if (str_contains($tmdbNorm, $searchNorm) || str_contains($searchNorm, $tmdbNorm)) {
            $ratio = min(mb_strlen($searchNorm), mb_strlen($tmdbNorm)) / max(mb_strlen($searchNorm), mb_strlen($tmdbNorm));
            if ($ratio >= 0.3) {
                return max(0.6, $ratio);
            }
            // Very short substring in very long title; fall through to token matching
        }

        // Bidirectional token overlap scoring.
        // Forward: how many search tokens appear in the TMDB result?
        // Reverse: how many TMDB tokens appear in the search title?
        // Use the minimum; both sides must have reasonable coverage.
        $searchTokens = preg_split('/[\s\-:.,]+/u', $searchNorm, -1, PREG_SPLIT_NO_EMPTY);
        $tmdbTokens = preg_split('/[\s\-:.,]+/u', $tmdbNorm, -1, PREG_SPLIT_NO_EMPTY);

        if (empty($searchTokens) || empty($tmdbTokens)) {
            return 0.0;
        }

        $significantSearch = array_values(array_filter($searchTokens, fn ($t) => mb_strlen($t) >= 2));
        $significantTmdb = array_values(array_filter($tmdbTokens, fn ($t) => mb_strlen($t) >= 2));

        if (empty($significantSearch) || empty($significantTmdb)) {
            return 0.0;
        }

        // Forward: search → TMDB
        $forwardMatches = $this->countTokenMatches($significantSearch, $significantTmdb);
        $forwardScore = $forwardMatches / count($significantSearch);

        // Reverse: TMDB → search
        $reverseMatches = $this->countTokenMatches($significantTmdb, $significantSearch);
        $reverseScore = $reverseMatches / count($significantTmdb);

        // The final score is the minimum of both directions.
        // "grand hotel aufgeflogen" vs "The Grand Budapest Hotel":
        //   forward 2/3=0.67, reverse 2/3=0.67 → 0.67 (but "budapest" unmatched in BOTH → suspicious)
        //   We penalize further by also considering the ratio of total significant tokens.
        $tokenScore = min($forwardScore, $reverseScore);

        // For very short titles (1-2 words), also check overall Levenshtein
        if (count($significantSearch) <= 2 && mb_strlen($searchNorm) <= 20 && mb_strlen($tmdbNorm) <= 30) {
            $maxLen = max(mb_strlen($searchNorm), mb_strlen($tmdbNorm));
            $dist = levenshtein($searchNorm, $tmdbNorm);
            $levScore = 1.0 - ($dist / $maxLen);

            return max($tokenScore, $levScore);
        }

        return $tokenScore;
    }

    private function normalizeInstallmentTitle(string $title): string
    {
        $normalized = $this->normalizeIdentityText($title);
        $tokens = preg_split('/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($tokens) || count($tokens) < 2) {
            return $normalized;
        }

        $lastIndex = count($tokens) - 1;
        $token = $tokens[$lastIndex];
        $value = ctype_digit($token) ? (int) $token : $this->boundedRomanInstallmentValue($token);
        if ($value === null || $value < 2 || $value > 20) {
            return $normalized;
        }
        $tokens[$lastIndex] = '#'.$value;

        return implode(' ', $tokens);
    }

    private function boundedRomanInstallmentValue(string $token): ?int
    {
        $roman = strtoupper($token);
        if (in_array($roman, ['I', 'V', 'X'], true)
            || preg_match('/^(?:X{0,2})(?:IX|IV|V?I{0,3})$/', $roman) !== 1) {
            return null;
        }
        $values = ['I' => 1, 'V' => 5, 'X' => 10];
        $total = 0;
        $previous = 0;
        for ($index = strlen($roman) - 1; $index >= 0; $index--) {
            $current = $values[$roman[$index]];
            $total += $current < $previous ? -$current : $current;
            $previous = $current;
        }

        return $total;
    }

    /**
     * Count how many tokens from $source have a match in $target (exact or fuzzy).
     */
    private function countTokenMatches(array $source, array $target): int
    {
        $matches = 0;
        foreach ($source as $token) {
            foreach ($target as $candidate) {
                if ($token === $candidate) {
                    $matches++;

                    break;
                }
                // Fuzzy match for minor spelling differences across languages
                // e.g. "grand" vs "gran", "hotel" vs "hôtel"
                if (mb_strlen($token) >= 4 && mb_strlen($candidate) >= 4) {
                    $maxLen = max(mb_strlen($token), mb_strlen($candidate));
                    if (levenshtein($token, $candidate) <= max(1, (int) ($maxLen * 0.2))) {
                        $matches++;

                        break;
                    }
                }
            }
        }

        return $matches;
    }

    /**
     * Detect an EPG category from keywords found in the programme title.
     * Used as a fallback when TMDB lookup fails (live sports, news, etc.).
     *
     * @return string|null The matched category, or null if no keywords match
     */
    private function detectCategoryFromTitle(string $title): ?string
    {
        $titleLower = mb_strtolower($title);

        foreach (self::TITLE_KEYWORD_CATEGORIES as $category => $keywords) {
            foreach ($keywords as $keyword) {
                // Use word boundary matching to avoid false positives
                // e.g. "art" should not match inside "Karting"
                $pattern = '/(?:^|[\s\-\/\|:.,;!?\(\[])'.preg_quote($keyword, '/').'(?:$|[\s\-\/\|:.,;!?\)\]])/u';
                if (preg_match($pattern, $titleLower)) {
                    return $category;
                }
            }
        }

        return null;
    }

    /**
     * Detect whether a programme likely represents an episodic TV series.
     *
     * @return array{is_series_episode: bool, season: int|null, episode: int|null, confidence: string}
     */
    private function detectSeriesSignals(array $programme): array
    {
        $rawSubtitle = $programme['subtitle'] ?? null;
        $rawEpisodeNum = $programme['episode_num'] ?? null;
        $subtitle = is_string($rawSubtitle) ? trim($rawSubtitle) : '';
        $episodeNum = is_string($rawEpisodeNum) ? trim($rawEpisodeNum) : '';

        $season = null;
        $episode = null;
        $typedEpisodeNums = is_array($programme['episode_nums'] ?? null)
            ? $programme['episode_nums']
            : [];
        foreach ($typedEpisodeNums as $typedEpisodeNum) {
            if (! is_array($typedEpisodeNum)
                || ! is_string($typedEpisodeNum['system'] ?? null)
                || strtolower(trim($typedEpisodeNum['system'])) !== 'xmltv_ns'
                || ! is_string($typedEpisodeNum['value'] ?? null)) {
                continue;
            }

            $value = trim($typedEpisodeNum['value']);
            if (preg_match('/^(\d+)\.(\d+)(?:\.\d*)?(?:\/\d+)?$/', $value, $matches)) {
                $season = (int) $matches[1] + 1;
                $episode = (int) $matches[2] + 1;
                break;
            }
        }

        if ($season === null && $episode === null) {
            [$season, $episode] = $this->parseSeasonEpisode($episodeNum);
        }
        $seFromText = false;
        if ($season === null && $episode === null) {
            $rawDescription = $programme['desc'] ?? null;
            $description = is_string($rawDescription) ? trim($rawDescription) : '';
            $haystack = $subtitle.' '.$description;
            if (trim($haystack) !== '') {
                [$season, $episode] = $this->parseSeasonEpisodeFromText($haystack);
                if ($season !== null || $episode !== null) {
                    $seFromText = true;
                }
            }
        }

        $hasSubtitle = $subtitle !== '';
        $hasParsedEpisode = $season !== null || $episode !== null;
        $hasEpisodicProviderId = (bool) preg_match('/^(EP|SH)\d+/i', $episodeNum);

        $isSeriesEpisode = $hasSubtitle || $hasParsedEpisode || $hasEpisodicProviderId;

        $confidence = 'none';
        if ($hasSubtitle && ($hasParsedEpisode || $hasEpisodicProviderId) && ! $seFromText) {
            $confidence = 'high';
        } elseif ($isSeriesEpisode) {
            $confidence = 'medium';
        }

        return [
            'is_series_episode' => $isSeriesEpisode,
            'season' => $season,
            'episode' => $episode,
            'confidence' => $confidence,
        ];
    }

    /**
     * Parse season/episode numbers from common XMLTV episode formats.
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function parseSeasonEpisode(string $episodeNum): array
    {
        $value = mb_strtolower(trim($episodeNum));
        if ($value === '') {
            return [null, null];
        }

        // xmltv_ns format: season.episode.part/total (zero-based season/episode)
        if (preg_match('/^(\d+)\.(\d+)(?:\.\d+)?(?:\/\d+)?$/', $value, $m)) {
            return [(int) $m[1] + 1, (int) $m[2] + 1];
        }

        // On-screen formats: S01E02, 1x02
        if (preg_match('/s(\d{1,2})\s*e(\d{1,3})/i', $value, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }
        if (preg_match('/(\d{1,2})x(\d{1,3})/', $value, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }

        // Localized wording: Staffel 3 Folge 12 / Folge 12
        if (preg_match('/staffel\s*(\d{1,2}).{0,12}(?:folge|episode|ep\.?|teil)\s*(\d{1,3})/u', $value, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }
        if (preg_match('/(?:folge|episode|ep\.?|teil)\s*(\d{1,3})/u', $value, $m)) {
            return [null, (int) $m[1]];
        }

        return [null, null];
    }

    /**
     * Parse season/episode from arbitrary text (subtitle/desc) covering DE/EN/ES/FR markers.
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function parseSeasonEpisodeFromText(string $text): array
    {
        $value = mb_strtolower(trim($text));
        if ($value === '') {
            return [null, null];
        }

        $patterns = [
            '/\bs(\d{1,2})\s?e(\d{1,3})\b/i',
            '/\b(\d{1,2})x(\d{1,3})\b/',
            '/\bstaffel\s*(\d{1,2})[\s,.\-]+(?:folge|episode|ep\.?|teil)\s*(\d{1,3})/iu',
            '/\btemporada\s*(\d{1,2})[\s,.\-]+(?:cap[ií]tulo|episodio|ep\.?)\s*(\d{1,3})/iu',
            '/\bseason\s*(\d{1,2})[\s,.\-]+episode\s*(\d{1,3})/i',
            '/\bsaison\s*(\d{1,2})[\s,.\-]+(?:[ée]pisode|ep\.?)\s*(\d{1,3})/iu',
            '/\bt(\d{1,2})\s*[\.\-x]\s*e?(\d{1,3})/i',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $value, $m)) {
                return [(int) $m[1], (int) $m[2]];
            }
        }

        if (preg_match('/(?:folge|episode|ep\.?|teil|cap[ií]tulo|episodio)\s*(\d{1,3})/iu', $value, $m)) {
            return [null, (int) $m[1]];
        }

        return [null, null];
    }

    /**
     * Cheap heuristic: does $text plausibly match the requested language?
     * Used to reject TMDB overview fallbacks (e.g. Spanish text returned for de-DE).
     * Returns true on inconclusive (short text, no markers) so we do not over-reject.
     */
    private function looksLikeLanguage(string $text, string $iso639_1): bool
    {
        $text = trim($text);
        if (mb_strlen($text) < 30) {
            return true; // too short to judge, accept
        }
        $lower = mb_strtolower($text);
        $iso = strtolower($iso639_1);

        // Marker characters / common stopwords per language (cheap, not exhaustive).
        $markers = [
            'de' => ['ä','ö','ü','ß',' der ',' die ',' das ',' und ',' ist ',' nicht ',' eine ',' einen ',' nach ',' wird '],
            'en' => [' the ',' and ',' is ',' of ',' to ',' with ',' from ',' that ',' this ',' when ',' which '],
            'es' => ['ñ','¿','¡',' el ',' la ',' los ',' las ',' que ',' una ',' por ',' con ',' para ',' del ',' está '],
            'fr' => [' le ',' la ',' les ',' une ',' des ',' que ',' qui ',' avec ',' pour ',' dans ',' est ',' c\'est '],
            'it' => [' il ',' la ',' che ',' una ',' con ',' per ',' del ',' degli ',' nella ',' sono '],
            'pt' => ['ã',' o ',' a ',' os ',' as ',' que ',' uma ',' com ',' para ',' está ',' não '],
        ];

        $countMarkers = function (string $haystack, array $list): int {
            $n = 0;
            foreach ($list as $m) {
                if (str_contains($haystack, $m)) {
                    $n++;
                }
            }
            return $n;
        };

        $expected = $markers[$iso] ?? null;
        if ($expected === null) {
            return true; // unknown language code, accept
        }

        $expectedHits = $countMarkers($lower, $expected);

        // Score every other supported language and keep the max.
        $maxOther = 0;
        foreach ($markers as $code => $list) {
            if ($code === $iso) {
                continue;
            }
            $hits = $countMarkers($lower, $list);
            if ($hits > $maxOther) {
                $maxOther = $hits;
            }
        }

        // Reject only when another language is strongly dominant.
        // Threshold: other has >=3 hits AND at least 2 more than expected.
        if ($maxOther >= 3 && $maxOther >= $expectedHits + 2) {
            return false;
        }
        return true;
    }

    /**
     * Detect known series-franchise keywords in programme titles.
     */
    private function hasEpisodicTitleKeyword(string $title): bool
    {
        $titleLower = mb_strtolower($title);

        foreach (self::EPISODIC_TITLE_KEYWORDS as $keyword) {
            if (str_contains($titleLower, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve episode details from TMDB by season/episode, using cached season payloads.
     *
     * @param  array<string, array|null>  $seasonCache
     * @return array<string, mixed>|null
     */
    private function resolveEpisodeDetails(
        TmdbService $tmdb,
        array &$seasonCache,
        int $tmdbId,
        ?int $season,
        ?int $episode,
        string $language = '',
    ): ?array {
        if ($tmdbId <= 0 || $season === null || $episode === null || $season <= 0 || $episode <= 0) {
            return null;
        }

        $language = $language !== '' ? $language : $this->effectiveTmdbLanguage([]);
        $cacheKey = "{$tmdbId}:{$season}:".strtolower($language);
        if (isset($seasonCache[$cacheKey])) {
            $seasonData = $seasonCache[$cacheKey];
        } else {
            $this->setTmdbLanguage($tmdb, $language);
            $seasonData = $tmdb->getSeasonDetails($tmdbId, $season);
            $seasonCache[$cacheKey] = $seasonData;
        }

        if (! is_array($seasonData)) {
            return null;
        }

        foreach (($seasonData['episodes'] ?? []) as $episodeData) {
            if ((int) ($episodeData['episode_number'] ?? 0) !== $episode) {
                continue;
            }

            $stillPath = trim((string) ($episodeData['still_path'] ?? ''));
            if ($stillPath !== '' && ! str_starts_with($stillPath, 'http')) {
                $stillPath = "https://image.tmdb.org/t/p/original{$stillPath}";
            }

            $episodeData['still_url'] = $stillPath;

            return $episodeData;
        }

        return null;
    }

    /**
     * Resolve TMDB api credentials from GeneralSettings.
     * Returns null if not configured (caller should skip image fetch silently).
     *
     * @return array{key: string, language: string}|null
     */
    private function getTmdbCredentials(string $language = ''): ?array
    {
        try {
            $settings = app(GeneralSettings::class);
            $key = trim((string) ($settings->tmdb_api_key ?? ''));
            if ($key === '') {
                return null;
            }
            $language = trim($language) !== '' ? trim($language) : ($settings->tmdb_language ?? 'de-DE');

            return ['key' => $key, 'language' => $language];
        } catch (\Throwable $e) {
            Log::warning('[EpgEnricher] Failed to resolve TMDB credentials', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Override the TmdbService's protected language property via reflection.
     */
    private function setTmdbLanguage(TmdbService $tmdb, string $language): void
    {
        $property = new ReflectionProperty($tmdb, 'language');
        $property->setValue($tmdb, $language);
    }

    /**
     * Resolve the per-plugin override once, falling back to the host-wide TMDB language.
     */
    private function effectiveTmdbLanguage(array $settings): string
    {
        $language = trim((string) ($settings['tmdb_language'] ?? ''));
        if ($language !== '') {
            return $language;
        }

        try {
            $language = trim((string) (app(GeneralSettings::class)->tmdb_language ?? ''));
        } catch (\Throwable) {
            $language = '';
        }

        return $language !== '' ? $language : 'de-DE';
    }

    /**
     * Compute a hash over enrichment-relevant settings to detect config changes.
     */
    private function computeSettingsHash(array $settings): string
    {
        $relevant = [
            'logic_version' => self::ENRICHMENT_LOGIC_VERSION,
            'enrich_from_tmdb' => $settings['enrich_from_tmdb'] ?? true,
            'overwrite_existing' => $settings['overwrite_existing'] ?? false,
            'replace_existing_artwork' => $settings['replace_existing_artwork'] ?? false,
            'enrich_categories' => $settings['enrich_categories'] ?? true,
            'enrich_descriptions' => $settings['enrich_descriptions'] ?? true,
            'enrich_posters' => $settings['enrich_posters'] ?? true,
            'enrich_backdrops' => $settings['enrich_backdrops'] ?? true,
            'map_genres_to_epg_categories' => $settings['map_genres_to_epg_categories']
                ?? $settings['map_emby_genres']
                ?? false,
            'map_genres_to_kodi_guide_genres' => $settings['map_genres_to_kodi_guide_genres'] ?? false,
            'keyword_category_detection' => $settings['keyword_category_detection'] ?? true,
            'enrich_episode_details' => $settings['enrich_episode_details'] ?? true,
            'tmdb_language' => $settings['tmdb_language'] ?? '',
        ];

        return md5(json_encode($relevant));
    }

    /**
     * Compute a hash over sorted target channel IDs to detect mapping changes.
     *
     * @param  array<string>  $channelIds
     */
    private function computeChannelsHash(array $channelIds): string
    {
        $sorted = $channelIds;
        sort($sorted);

        return md5(json_encode($sorted));
    }

    /**
     * Clear plugin-owned TMDB lookup decisions; host-owned EPG cache state is untouched.
     */
    private function clearEnrichmentState(PluginExecutionContext $context): PluginActionResult
    {
        $paths = [
            'plugin-data/epg-enricher/tmdb-cache.json',
            'plugin-data/epg-enricher/tmdb-season-cache.json',
            'plugin-data/epg-enricher/tmdb-images-cache.json',
        ];
        $cleared = 0;
        foreach ($paths as $path) {
            if (Storage::disk('local')->exists($path) && Storage::disk('local')->delete($path)) {
                $cleared++;
            }
        }

        $context->info("Cleared {$cleared} plugin-owned TMDB lookup cache(s).");

        return PluginActionResult::success(
            "TMDB lookup cache cleared ({$cleared} cache(s)); host EPG data was not changed.",
            ['tmdb_caches_cleared' => $cleared]
        );
    }
}
