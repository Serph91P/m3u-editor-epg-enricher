<?php

use App\Models\Channel;
use App\Models\EpgChannel;
use AppLocalPlugins\EpgEnricher\Services\PreservedPrimaryKey;
use AppLocalPlugins\EpgEnricher\Services\PreservedPrimaryRepository as Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('builds a complete seven day HTTP snapshot with a channel bounded SQL budget', function (int $perStream, string $format) {
    $f = primaryHttpFixture();
    $streams = [$f['channel']->id];
    $programmes = [];
    $ledger = [];
    $start = strtotime('2030-01-01T00:00:00Z');
    for ($channel = 0; $channel < 100; $channel++) {
        $rawId = $channel === 0 ? 'synthetic' : 'synthetic-'.$channel;
        if ($channel > 0) {
            $raw = EpgChannel::factory()->create(['epg_id' => $f['epg']->id, 'channel_id' => $rawId]);
            $streams[] = Channel::factory()->create(['user_id' => $f['user']->id, 'playlist_id' => $f['playlist']->id,
                'epg_channel_id' => $raw->id, 'enabled' => true, 'tvg_shift' => 0])->id;
        }
        for ($i = 0; $i < $perStream; $i++) {
            $p = primaryProgramme(['subtitle' => '', 'episode_num' => '', 'episode_nums' => [], 'channel' => $rawId, 'title' => 'Synthetic '.$channel.' '.$i,
                'start' => gmdate('c', $start + $i * 3600), 'stop' => gmdate('c', $start + ($i + 1) * 3600),
                'images' => [['url' => 'https://example.invalid/poster.jpg', 'type' => 'poster', 'width' => 500, 'height' => 750, 'orient' => 'P']]]);
            $programmes[] = $p;
            $ledger[] = ['epg_id' => $f['epg']->id, 'programme_key' => PreservedPrimaryKey::slot($f['epg']->id, $rawId, $start + $i * 3600, $start + ($i + 1) * 3600),
                'identity_hash' => PreservedPrimaryKey::identity($p), 'url' => $p['icon'], 'stop_timestamp' => $start + ($i + 1) * 3600];
        }
    }
    primarySeed($f['epg'], $programmes);
    DB::table(Repository::TABLE)->delete();
    foreach (array_chunk($ledger, 100) as $chunk) {
        DB::table(Repository::TABLE)->insert($chunk);
    }
    $payload = ['stream_ids' => $streams, 'start_timestamp' => $start, 'stop_timestamp' => $start + 7 * 86400, 'format' => $format];
    $sql = [];
    DB::listen(function ($event) use (&$sql) {
        $sql[] = $event->sql;
    });
    $began = microtime(true);
    $page = $this->post('/player_api.php', $f['body'] + ['payload' => json_encode($payload)])->assertOk()->json('data');
    $firstSeconds = microtime(true) - $began;
    $firstSql = count($sql);
    $ledgerSql = count(array_filter($sql, fn ($query) => str_contains($query, Repository::TABLE)));
    $snapshot = $page['snapshot_id'];
    $entries = [];
    $pages = 0;
    do {
        expect($page['total'])->toBe(100 * $perStream)->and($page['snapshot_id'])->toBe($snapshot);
        expect(count($page['entries']))->toBeLessThanOrEqual(256);
        array_push($entries, ...$page['entries']);
        $pages++;
        $cursor = $page['next_cursor'];
        if ($cursor !== null) {
            $page = $this->post('/player_api.php', $f['body'] + ['payload' => json_encode($payload + ['cursor' => $cursor])])->assertOk()->json('data');
        }
    } while ($cursor !== null);
    $seen = [];
    foreach ($entries as $entry) {
        $stream = array_search($entry['stream_id'], $streams, true);
        expect($stream)->not->toBeFalse();
        $i = (int) (($entry['start_timestamp'] - $start) / 3600);
        expect($entry)->toMatchArray(['title' => 'Synthetic '.$stream.' '.$i, 'stop_timestamp' => $start + ($i + 1) * 3600,
            'primary' => ['url' => 'https://example.invalid/primary.jpg', 'width' => 0, 'height' => 0]]);
        expect($entry['guide']['primary_icon_url'])->toBe($format === 'json' ? null : 'https://example.invalid/primary.jpg')
            ->and($entry['guide']['poster_url'])->toBe('https://example.invalid/poster.jpg');
        $seen[$entry['stream_id'].':'.$i] = true;
    }
    expect($seen)->toHaveCount(100 * $perStream)->and($pages)->toBe((int) ceil(100 * $perStream / 256));
    fwrite(STDERR, sprintf("\nSynthetic HTTP scope: format=%s programmes=%d first_sql=%d ledger_sql=%d first_seconds=%.3f pages=%d\n", $format, count($entries), $firstSql, $ledgerSql, $firstSeconds, $pages));
    // At most two schema checks plus one schema/read pair per channel, for either programme count.
    expect($ledgerSql)->toBeLessThanOrEqual(202)->and($firstSql)->toBeLessThanOrEqual(600);
    DB::table(Repository::TABLE)->delete();
    $this->post('/player_api.php', $f['body'] + ['payload' => json_encode($payload)])->assertOk()->assertJsonPath('data.total', 0);
    Http::assertNothingSent();
})->with([[1, 'xmltv'], [120, 'xmltv'], [1, 'json'], [120, 'json']]);
