<?php

namespace App\Marketing;

/**
 * One recipe on the Recipes page (RECIPE-001): a thing OneDrop does, told for the people it's for, with its video and
 * picture recorded from the real app (VIDEO-001). They live in the marketing bucket once `composer videos:publish`
 * has uploaded them (Media); until then the page goes without.
 */
final readonly class Recipe
{
    /** What each language's button says (VIDEO-002): its own name and its flag. Add a language here when its first video is made. */
    public const LANGUAGES = [
        'en' => ['label' => 'English', 'flag' => '🇬🇧'],
        'fr' => ['label' => 'Français', 'flag' => '🇫🇷'],
        'es' => ['label' => 'Español', 'flag' => '🇪🇸'],
        'zh' => ['label' => '中文', 'flag' => '🇨🇳'],
    ];

    /**
     * @param  list<string>  $needs  What they need before starting.
     * @param  list<array{title: string, body: string, code?: string}>  $steps  `code`: what to type, shown under the step.
     * @param  string|null  $guide  The docs page with everything about it; its page then sends people there, not to sign up (a recipe that needs no account).
     */
    public function __construct(
        public string $slug,
        public string $title,
        public string $summary,
        public string $level,
        public string $time,
        public string $description,
        public array $needs,
        public array $steps,
        public ?string $guide = null,
    ) {}

    /**
     * The rendered video's address, or null before it's rendered.
     */
    public function video(): ?string
    {
        return $this->asset('video');
    }

    /**
     * The video's poster picture (16:9), or null before it's rendered.
     */
    public function poster(): ?string
    {
        return $this->asset('poster');
    }

    /**
     * The link preview's picture (1200×630), or null before it's rendered.
     */
    public function card(): ?string
    {
        return $this->asset('card');
    }

    /**
     * The video in each language it was published in, English (the recording's own) first; empty before it's rendered.
     *
     * @return list<array{code: string, label: string, flag: string, title: string, video: string, poster: string|null, card: string|null}>
     */
    public function videos(): array
    {
        if ($this->video() === null) {
            return [];
        }

        $media = app(Media::class);
        // In the buttons' order, not the bucket's.
        $codes = array_values(array_intersect(array_keys(self::LANGUAGES), $media->translations($this->slug)));

        return array_map(fn (string $code) => [
            'code' => $code,
            ...self::LANGUAGES[$code],
            'title' => $code === 'en' ? $this->title : $this->translatedTitle($code),
            'video' => $code === 'en' ? $this->video() : $media->url("{$this->slug}-{$code}", 'video'),
            'poster' => $code === 'en' ? $this->poster() : $media->url("{$this->slug}-{$code}", 'poster'),
            'card' => $code === 'en' ? $this->card() : $media->url("{$this->slug}-{$code}", 'card'),
        ], ['en', ...$codes]);
    }

    /**
     * The video's title in that language, from its words (resources/videos/translations), for its link preview.
     */
    private function translatedTitle(string $code): string
    {
        $path = resource_path("videos/translations/{$this->slug}-{$code}.json");

        return is_file($path) ? (json_decode((string) file_get_contents($path), true)['title'] ?? $this->title) : $this->title;
    }

    /**
     * @return array{slug: string, title: string, summary: string, level: string, time: string, description: string, needs: list<string>, steps: list<array{title: string, body: string, code?: string}>, guide: string|null, video: string|null, poster: string|null, videos: list<array{code: string, label: string, flag: string, title: string, video: string, poster: string|null, card: string|null}>}
     */
    public function toArray(): array
    {
        return [
            'slug' => $this->slug,
            'title' => $this->title,
            'summary' => $this->summary,
            'level' => $this->level,
            'time' => $this->time,
            'description' => $this->description,
            'needs' => $this->needs,
            'steps' => $this->steps,
            'guide' => $this->guide,
            'video' => $this->video(),
            'poster' => $this->poster(),
            'videos' => $this->videos(),
        ];
    }

    private function asset(string $kind): ?string
    {
        return app(Media::class)->url($this->slug, $kind);
    }
}
