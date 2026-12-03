<?php

namespace App\Marketing;

/**
 * One recipe on the Recipes page (RECIPE-001): a thing OneDrop does, told for the people it's for, with its video and
 * picture recorded from the real app (VIDEO-001). They live in the marketing bucket once `composer videos:publish`
 * has uploaded them (Media); until then the page goes without.
 */
final readonly class Recipe
{
    /**
     * @param  list<string>  $needs  What they need before starting.
     * @param  list<array{title: string, body: string}>  $steps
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
     * @return array{slug: string, title: string, summary: string, level: string, time: string, description: string, needs: list<string>, steps: list<array{title: string, body: string}>, video: string|null, poster: string|null}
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
            'video' => $this->video(),
            'poster' => $this->poster(),
        ];
    }

    private function asset(string $kind): ?string
    {
        return app(Media::class)->url($this->slug, $kind);
    }
}
