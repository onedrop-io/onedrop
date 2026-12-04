<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

#[Signature('videos:music {names?* : Videos to make music for (all in tracks.json when none are given)}')]
#[Description('Make each recipe video\'s own track with ElevenLabs Music, from its styles and lyrics in resources/videos/music/tracks.json (or, for a video in another language, its translation).')]
class MakeVideoMusic extends Command
{
    /** How many times a busy ElevenLabs is asked again, and how long to wait in between (seconds). */
    private const TRIES = 8;

    private const WAIT = 30;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $key = config('services.elevenlabs.api_key');

        if (! $key) {
            $this->components->error('Set ELEVENLABS_API_KEY (a paid plan: the Music API isn\'t on the free one) to make music.');

            return self::FAILURE;
        }

        $dir = resource_path('videos/music');
        /** @var array<string, array{styles: list<string>, avoid: list<string>, sections: list<array{name: string, ms: int, styles: list<string>, lines: list<string>}>}> $tracks */
        $tracks = json_decode(File::get("{$dir}/tracks.json"), true, flags: JSON_THROW_ON_ERROR);
        $names = $this->argument('names') ?: array_keys($tracks);

        foreach ($names as $name) {
            // A video in another language keeps its track with its words (VIDEO-002).
            $translation = resource_path("videos/translations/{$name}.json");
            $track = (is_file($translation) ? json_decode(File::get($translation), true, flags: JSON_THROW_ON_ERROR)['track'] ?? null : null)
                ?? $tracks[$name] ?? null;

            if ($track === null) {
                $this->components->error("No track for {$name} in resources/videos/music/tracks.json or its translation.");

                return self::FAILURE;
            }

            $response = $this->compose($key, $track);

            if (! $response->successful()) {
                $this->components->error("{$name}: ElevenLabs said {$response->status()}: {$response->body()}");

                return self::FAILURE;
            }

            File::put("{$dir}/{$name}.mp3", $response->body());
            $this->components->info("{$name}: resources/videos/music/{$name}.mp3");
        }

        return self::SUCCESS;
    }

    /**
     * Ask ElevenLabs Music for the track, again while it's busy.
     *
     * @param  array{styles: list<string>, avoid: list<string>, sections: list<array{name: string, ms: int, styles: list<string>, lines: list<string>}>}  $track
     */
    private function compose(string $key, array $track): Response
    {
        $plan = [
            'positive_global_styles' => $track['styles'],
            'negative_global_styles' => $track['avoid'],
            'sections' => array_map(fn (array $section) => [
                'section_name' => $section['name'],
                'positive_local_styles' => $section['styles'],
                'negative_local_styles' => [],
                'duration_ms' => $section['ms'],
                'lines' => $section['lines'],
            ], $track['sections']),
        ];

        for ($try = 1; ; $try++) {
            $response = Http::withHeaders(['xi-api-key' => $key])
                ->timeout(600)
                ->post('https://api.elevenlabs.io/v1/music?output_format=mp3_44100_128', ['model_id' => 'music_v1', 'composition_plan' => $plan]);

            if ($response->status() !== 429 || $try >= self::TRIES) {
                return $response;
            }

            $this->components->warn('ElevenLabs is busy; trying again in '.self::WAIT.' seconds.');
            Sleep::for(self::WAIT)->seconds();
        }
    }
}
