<?php

namespace App\Marketing;

use Illuminate\Support\Facades\File;

/**
 * The marketing videos and their pictures (VIDEO-001), kept in an R2 bucket, never in git. `composer videos:publish`
 * uploads them under names that change with their contents and lists them in resources/videos/published.json, which
 * is in git, so the site knows what each recipe has without asking the bucket.
 */
class Media
{
    /** @var array<string, array<string, string>>|null */
    private ?array $published = null;

    public function __construct(
        public readonly string $manifest,
        public readonly string $baseUrl,
    ) {}

    public static function fromConfig(): self
    {
        return new self(resource_path('videos/published.json'), (string) config('services.marketing_media.url'));
    }

    /**
     * The address of a recipe's file ("video", "poster" or "card"), or null when none was published.
     */
    public function url(string $slug, string $kind): ?string
    {
        $key = $this->published()[$slug][$kind] ?? null;

        return $key === null ? null : rtrim($this->baseUrl, '/').'/'.$key;
    }

    /**
     * The languages a recipe's video was also published in (VIDEO-002): each `<slug>-<code>` entry, by its code.
     *
     * @return list<string>
     */
    public function translations(string $slug): array
    {
        return collect(array_keys($this->published()))
            ->map(fn (string $name) => preg_match('/^'.preg_quote($slug, '/').'-([a-z]{2})$/', $name, $match) ? $match[1] : null)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Record a recipe's uploaded files (bucket keys by kind).
     *
     * @param  array<string, string>  $keys
     */
    public function record(string $slug, array $keys): void
    {
        $published = $this->published();
        $published[$slug] = $keys;
        ksort($published);
        $this->published = $published;

        File::put($this->manifest, json_encode($published, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function published(): array
    {
        return $this->published ??= is_file($this->manifest)
            ? (json_decode((string) file_get_contents($this->manifest), true) ?: [])
            : [];
    }
}
