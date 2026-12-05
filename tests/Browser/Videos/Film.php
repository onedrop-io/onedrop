<?php

namespace Tests\Browser\Videos;

use Illuminate\Support\Facades\File;
use Pest\Browser\Playwright\Client;
use ReflectionProperty;

/**
 * Records a marketing video's scenes from a browser test (VIDEO-001): each moment is a picture of the real page, held
 * for as long as the video should show it, with where the pointer goes and when it clicks. `resources/videos` turns
 * the recording (`storage/app/videos/<name>/film.json` and its pictures) into the video, gliding a cursor between
 * the clicks, so the test sets the pace, not the machine: slow requests never show.
 *
 * Times are ms from the start of each scene. Positions are fractions of the page, so they don't depend on the
 * pictures' pixel density.
 */
final class Film
{
    /** How long the cursor takes to glide to what it clicks, shown on the picture before the click. */
    public const GLIDE_MS = 700;

    /** @var list<array{caption: string, step: string, kind: string, durationMs: int, frames: list<array{src: string, t: int}>, mouse: list<array{t: int, type: string, x: float, y: float}>, urls: list<array{t: int, address: string}>}> */
    private array $scenes = [];

    private int $clock = 0;

    private int $shots = 0;

    private string $dir;

    /**
     * Text the test server shows that a real install wouldn't (its own address), and what to show instead.
     *
     * @var array<string, string>
     */
    public array $standIns = [];

    /** The track under the video, from `resources/videos/music`; render.mjs uses its own default when null. */
    public ?string $music = null;

    /** Who the video is for, on its title card. */
    public string $audience = 'for beginners';

    /** @var array{sent: string, reply: string}|null The phone scene's messages: the link is sent with `sent`, and a friend replies. */
    public ?array $texts = null;

    /** @var array{recipe?: string, card?: string, start?: string, promise?: string, watch?: string}|null The cards' words, where the defaults (made for beginners: "No code.") don't fit. */
    public ?array $words = null;

    /** The address to show in the scene's bar instead of the page's own, e.g. a published app's on a phone. */
    private ?string $address = null;

    /**
     * @param  string  $title  The title card's headline.
     * @param  string  $tagline  The line under it.
     */
    public function __construct(public readonly string $name, private readonly string $title = '', private readonly string $tagline = '')
    {
        $this->dir = storage_path("app/videos/{$name}");
        File::deleteDirectory($this->dir);
        File::ensureDirectoryExists("{$this->dir}/frames");
    }

    /**
     * Start a scene with its caption and its step's one-word name (the video's progress bar): 'browser' shows the
     * page in a browser window, 'phone' in a phone (one picture: a published app, beside the messages that sent its
     * link), with $address in its bar, 'mobile' in a phone with taps instead of a cursor (OneDrop itself on a phone,
     * recorded at a phone's size), and 'app' in a desktop app's window (the desktop app, or another app on the
     * computer), with $address as its title.
     */
    public function scene(string $caption, string $step, string $kind = 'browser', ?string $address = null): self
    {
        $this->finishScene();
        $this->address = $address;
        $this->scenes[] = ['caption' => $caption, 'step' => $step, 'kind' => $kind, 'durationMs' => 0, 'frames' => [], 'mouse' => [], 'urls' => []];
        $this->clock = 0;

        return $this;
    }

    /**
     * Show another address in the scene's bar from the next picture on (a second address opened in the same window).
     */
    public function showing(string $address): self
    {
        $this->address = $address;

        return $this;
    }

    /**
     * Picture the page as it is now, held for $hold ms.
     */
    public function shot(mixed $page, int $hold = 1000): self
    {
        $src = sprintf('frames/%04d.png', ++$this->shots);
        $this->replaceStandIns($page);
        File::put("{$this->dir}/{$src}", $this->picture($page));

        $scene = &$this->scenes[array_key_last($this->scenes)];
        $scene['frames'][] = ['src' => $src, 't' => $this->clock];
        $address = $this->address ?? $this->address($page->url());

        if (($scene['urls'][array_key_last($scene['urls']) ?? -1]['address'] ?? null) !== $address) {
            $scene['urls'][] = ['t' => $this->clock, 'address' => $address];
        }

        $this->clock += $hold;

        return $this;
    }

    /**
     * Glide to an element, click it, and picture what it opened, held for $hold ms. `$act` does the click (and waits
     * for what it opens) when a plain click isn't enough.
     */
    public function click(mixed $page, string $selector, int $hold = 1400, ?\Closure $act = null): self
    {
        [$x, $y] = $this->centre($page, $selector);
        $this->mouse('move', $x, $y, $this->clock + self::GLIDE_MS);
        $this->shot($page, self::GLIDE_MS + 250);
        $this->mouse('down', $x, $y, $this->clock - 250);

        $act ? $act($page) : $page->click($selector);

        return $this->shot($page, $hold);
    }

    /**
     * Glide to a field and type into it a few letters at a time, as a person would, then hold the full text.
     */
    public function type(mixed $page, string $selector, string $text, int $msPerLetter = 38, int $hold = 900): self
    {
        [$x, $y] = $this->centre($page, $selector);
        $this->mouse('move', $x, $y, $this->clock + self::GLIDE_MS);
        $this->shot($page, self::GLIDE_MS);
        $this->mouse('focus', $x, $y, $this->clock);

        $letters = mb_str_split($text);
        $chunk = 4;

        for ($end = $chunk; $end < count($letters) + $chunk; $end += $chunk) {
            $page->fill($selector, implode('', array_slice($letters, 0, min($end, count($letters)))));
            $this->shot($page, $end >= count($letters) ? $hold : $chunk * $msPerLetter);
        }

        return $this;
    }

    /**
     * Hold the last picture a while longer.
     */
    public function hold(int $ms): self
    {
        $this->clock += $ms;

        return $this;
    }

    /**
     * Write the recording for the render; returns its path.
     */
    public function save(): string
    {
        $this->finishScene();
        $path = "{$this->dir}/film.json";
        File::put($path, json_encode(['name' => $this->name, 'title' => $this->title, 'tagline' => $this->tagline, 'music' => $this->music, 'audience' => $this->audience, 'texts' => $this->texts, 'words' => $this->words, 'scenes' => $this->scenes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    /**
     * The page's viewport at the device's pixel density (Pest's own screenshots are at CSS pixels, too soft once the
     * video zooms in).
     */
    private function picture(mixed $page): string
    {
        $playwright = (new ReflectionProperty($page, 'page'))->getValue($page);
        $guid = (new ReflectionProperty($playwright, 'guid'))->getValue($playwright);

        foreach (Client::instance()->execute($guid, 'screenshot', ['type' => 'png', 'fullPage' => false, 'caret' => 'hide', 'animations' => 'disabled', 'scale' => 'device']) as $message) {
            if (isset($message['result']['binary'])) {
                return (string) base64_decode($message['result']['binary'], true);
            }
        }

        throw new \RuntimeException('The page could not be pictured.');
    }

    private function replaceStandIns(mixed $page): void
    {
        if ($this->standIns === []) {
            return;
        }

        $page->script('(() => { const swaps = '.json_encode($this->standIns).'; const swap = (text) => Object.entries(swaps).reduce((t, [from, to]) => t.split(from).join(to), text); const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT); while (walker.nextNode()) { const node = walker.currentNode; const next = swap(node.nodeValue); if (next !== node.nodeValue) node.nodeValue = next; } document.querySelectorAll("input").forEach((input) => { const next = swap(input.value); if (next !== input.value) input.value = next; }); })()');
    }

    private function finishScene(): void
    {
        if ($this->scenes !== []) {
            $this->scenes[array_key_last($this->scenes)]['durationMs'] = $this->clock;
        }
    }

    private function mouse(string $type, float $x, float $y, int $t): void
    {
        $this->scenes[array_key_last($this->scenes)]['mouse'][] = ['t' => $t, 'type' => $type, 'x' => $x, 'y' => $y];
    }

    /**
     * Where an element's centre is, as fractions of the page. `@name` is a `data-test` name, as in Pest.
     *
     * @return array{0: float, 1: float}
     */
    private function centre(mixed $page, string $selector): array
    {
        $css = str_starts_with($selector, '@') ? '[data-test="'.substr($selector, 1).'"]' : $selector;
        $box = $page->script('(() => { const r = document.querySelector('.json_encode($css).').getBoundingClientRect(); return [(r.left + r.width / 2) / innerWidth, (r.top + r.height / 2) / innerHeight]; })()');

        return [round((float) $box[0], 4), round((float) $box[1], 4)];
    }

    /**
     * The address as the video's browser bar shows it: the hosted install's, not the test server's.
     */
    private function address(string $url): string
    {
        $parts = parse_url($url);

        return 'onedrop.io'.(($parts['path'] ?? '/') === '/' ? '' : $parts['path']);
    }
}
