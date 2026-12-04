<?php

use App\Marketing\Recipes;
use Illuminate\Support\Facades\File;

/**
 * Each video in another language (resources/videos/translations) is a recipe's recording with its own words and its
 * own track, so render.mjs can make it without recording it again.
 */
dataset('translations', fn () => collect(glob(dirname(__DIR__, 2).'/resources/videos/translations/*.json'))
    ->mapWithKeys(fn (string $path) => [basename($path, '.json') => [basename($path, '.json')]])
    ->all());

it('is a recipe\'s video with its own track and words for every scene', function (string $name) {
    $translation = json_decode(File::get(resource_path("videos/translations/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
    $tracks = json_decode(File::get(resource_path('videos/music/tracks.json')), true, flags: JSON_THROW_ON_ERROR);

    expect(app(Recipes::class)->find($translation['from']))->not->toBeNull()
        ->and($tracks)->toHaveKey($name)
        ->and(resource_path("videos/music/{$name}.mp3"))->toBeFile()
        ->and($translation)->toHaveKeys(['title', 'tagline', 'texts', 'words'])
        ->and($translation['scenes'])->not->toBeEmpty()
        ->and(collect($translation['scenes'])->every(fn (array $scene) => filled($scene['caption'] ?? null) && filled($scene['step'] ?? null)))->toBeTrue();
})->with('translations')->group('VIDEO-002');
