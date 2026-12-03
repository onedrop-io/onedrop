<?php

namespace App\Console\Commands;

use App\Marketing\Media;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

#[Signature('videos:publish {names?* : Rendered videos to publish (all when none are given)}')]
#[Description('Upload rendered marketing videos and their pictures to the marketing bucket, and list them in resources/videos/published.json.')]
class PublishVideos extends Command
{
    /** What render.mjs writes for each video, by kind: the file's suffix and its type. */
    private const FILES = [
        'video' => ['.mp4', 'video/mp4'],
        'poster' => ['.jpg', 'image/jpeg'],
        'card' => ['-card.jpg', 'image/jpeg'],
    ];

    /**
     * Execute the console command.
     */
    public function handle(Media $media): int
    {
        $rendered = storage_path('app/videos/rendered');
        $token = config('hosting.providers.cloudflare.api_token');
        $bucket = config('services.marketing_media.bucket');

        if (! $token) {
            $this->components->error('Set CLOUDFLARE_API_TOKEN to upload to the marketing bucket.');

            return self::FAILURE;
        }

        $names = $this->argument('names') ?: collect(File::glob("{$rendered}/*.mp4"))
            ->map(fn (string $path) => basename($path, '.mp4'))
            ->all();

        if ($names === []) {
            $this->components->error('Nothing rendered yet: run composer videos:render first.');

            return self::FAILURE;
        }

        $account = config('hosting.providers.cloudflare.account_id')
            ?: Http::withToken($token)->get('https://api.cloudflare.com/client/v4/accounts')->throw()->json('result.0.id');

        foreach ($names as $name) {
            $keys = [];

            foreach (self::FILES as $kind => [$suffix, $type]) {
                $path = "{$rendered}/{$name}{$suffix}";

                if (! is_file($path)) {
                    $this->components->error("No {$name}{$suffix} in storage/app/videos/rendered: run composer videos:render {$name}.");

                    return self::FAILURE;
                }

                // A new name for new contents, so the file can be cached forever and a new render is never stale.
                $contents = File::get($path);
                $extension = pathinfo($suffix, PATHINFO_EXTENSION);
                $key = 'recipes/'.basename($name.$suffix, ".{$extension}").'-'.substr(hash('sha256', $contents), 0, 10).".{$extension}";

                Http::withToken($token)
                    ->withBody($contents, $type)
                    ->timeout(300)
                    ->put("https://api.cloudflare.com/client/v4/accounts/{$account}/r2/buckets/{$bucket}/objects/{$key}")
                    ->throw();

                $keys[$kind] = $key;
            }

            $media->record($name, $keys);
            $this->components->info("{$name}: {$media->url($name, 'video')}");
        }

        return self::SUCCESS;
    }
}
