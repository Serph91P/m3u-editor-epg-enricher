<?php

use App\Models\Channel;
use App\Models\CustomPlaylist;
use App\Models\Epg;
use App\Models\EpgChannel;
use App\Models\MergedPlaylist;
use App\Models\Playlist;
use App\Models\PlaylistAlias;
use App\Models\Plugin as HostPlugin;
use App\Models\PluginRun;
use App\Models\User;
use App\Plugins\PluginSchemaManager;
use App\Plugins\Support\PluginExecutionContext;
use App\Services\EpgProgrammeStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

function primaryProgramme(array $changes = []): array
{
    return array_replace(['channel' => 'synthetic', 'start' => '2030-01-01T12:00:00Z', 'stop' => '2030-01-01T13:00:00Z', 'title' => 'Synthetic Harbour', 'icon' => 'https://example.invalid/primary.jpg'], $changes);
}

function primaryOutputPlaylist(array $fixture, string $kind): object
{
    if ($kind === 'custom' || $kind === 'custom-alias') {
        $out = CustomPlaylist::factory()->create(['user_id' => $fixture['user']->id]);
        $out->channels()->attach($fixture['channel']->id);
    } elseif ($kind === 'merged') {
        $out = MergedPlaylist::factory()->create(['user_id' => $fixture['user']->id]);
        $out->playlists()->attach($fixture['playlist']->id);
    } else {
        $out = $fixture['playlist'];
    }
    if (str_contains($kind, 'alias')) {
        $out = PlaylistAlias::query()->create([
            'name' => 'Synthetic Alias', 'uuid' => (string) Str::uuid(), 'user_id' => $fixture['user']->id,
            'playlist_id' => $kind === 'alias' ? $out->id : null,
            'custom_playlist_id' => $kind === 'custom-alias' ? $out->id : null,
        ]);
    }

    return $out;
}

function primaryNativeSetup(array $settings = []): array
{
    Storage::fake('local');
    Bus::fake();
    $manifest = json_decode(file_get_contents(dirname(__DIR__, 2).'/plugin.json'), true, flags: JSON_THROW_ON_ERROR);
    app(PluginSchemaManager::class)->apply($manifest['schema']);
    $user = User::factory()->create();
    $epg = Epg::factory()->create(['user_id' => $user->id]);
    $playlist = Playlist::factory()->create(['user_id' => $user->id]);
    $raw = EpgChannel::factory()->create(['epg_id' => $epg->id, 'channel_id' => 'synthetic']);
    $channel = Channel::factory()->create(['user_id' => $user->id, 'playlist_id' => $playlist->id, 'epg_channel_id' => $raw->id, 'enabled' => true, 'shift' => 0]);
    $plugin = HostPlugin::query()->create([
        'plugin_id' => 'epg-enricher', 'name' => 'Synthetic Enricher', 'version' => $manifest['version'],
        'api_version' => '1.0.0', 'capabilities' => $manifest['capabilities'], 'hooks' => [],
        'permissions' => $manifest['permissions'], 'schema_definition' => $manifest['schema'],
        'actions' => [], 'settings_schema' => $manifest['settings'], 'settings' => $settings,
        'data_ownership' => ['tables' => [], 'directories' => [], 'files' => []],
        'source_type' => 'local_directory', 'path' => dirname(__DIR__, 2),
        'available' => true, 'enabled' => true, 'installation_status' => 'installed',
        'trust_state' => 'trusted', 'validation_status' => 'valid', 'integrity_status' => 'verified',
    ]);
    $run = PluginRun::query()->create(['extension_plugin_id' => $plugin->id, 'user_id' => $user->id,
        'status' => 'running', 'trigger' => 'manual', 'invocation_type' => 'action', 'dry_run' => false, 'payload' => []]);
    $context = new PluginExecutionContext($plugin, $run, 'manual', false, null, $user, $settings);

    return compact('user', 'epg', 'playlist', 'raw', 'channel', 'plugin', 'context');
}

function primarySeed(Epg $epg, array $programmes): void
{
    $directory = "epg-cache/{$epg->uuid}/v2";
    Storage::disk('local')->put($directory.'/metadata.json', json_encode(['cache_created' => time(), 'cache_version' => 'v2']));
    $store = new EpgProgrammeStore;
    $store->beginWrite(Storage::disk('local')->path($directory.'/programmes.sqlite'));
    foreach ($programmes as $programme) {
        $start = CarbonImmutable::parse($programme['start']);
        $stop = CarbonImmutable::parse($programme['stop']);
        $store->insert($programme['channel'], $start->format('Y-m-d'), $start->timestamp, $stop->timestamp, $programme);
    }
    $store->finish();
}

/** Calls the endpoint the way an external guide client does. */
function primaryApi(array $fixture, array $payload, array $login = [], string $endpoint = 'preserved_primary_v1'): TestResponse
{
    $login += $fixture['body'];
    if (is_array($payload['stream_ids'] ?? null)) {
        $payload['stream_ids'] = array_map(strval(...), $payload['stream_ids']);
    }

    return test()->postJson('/api/plugins/epg-enricher/'.$endpoint, ['payload' => $payload],
        ['Authorization' => 'Basic '.base64_encode($login['username'].':'.$login['password'])]);
}
