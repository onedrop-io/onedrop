<?php

namespace App\Marketing;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Symfony\Component\Finder\SplFileInfo;

/**
 * The docs' side of APP_EXPOSE_SOURCE (HOME-007): shows or hides OneDrop's source and self-hosting on
 * docs.onedrop.io. Mintlify builds the docs straight from git, so they can't read the app's env; this
 * rewrites them instead (`composer docs:source on|off`, then commit).
 *
 * Where the two differ, a page keeps both wordings in blocks, each marker on its own line with a blank
 * line before and after the block. A live block reads `{/* source:on *\/}`, its lines, `{/* /source:on *\/}`;
 * a hidden one is an MDX comment, which the built site leaves out: `{/* source:on`, its lines,
 * `/source:on *\/}`. `source:off` blocks are shown while the source is hidden. In frontmatter, a live line
 * ends in `# source:on` and a hidden one starts with it. docs.json's Self-hosting & development tab and
 * the GitHub link in the footer follow along.
 */
class SourceDocs
{
    /** The docs tab with installing, self-hosting and development. */
    public const string TAB = 'Self-hosting & development';

    public const string REPOSITORY_URL = 'https://github.com/onedrop-io/onedrop';

    /** Pages that are never public, so they need no source blocks (and may show the markers as examples). */
    public const array PRIVATE_PAGES = ['install.mdx', 'quickstart.mdx', 'self-hosting/', 'development/', 'testing/', 'internal/', 'node_modules/'];

    public function __construct(private string $root) {}

    public static function make(): self
    {
        return new self(base_path('docs'));
    }

    /**
     * Whether the docs show the source now: their self-hosting tab is visible.
     */
    public function exposed(): bool
    {
        return ! (self::tab($this->config())->hidden ?? false);
    }

    /**
     * Rewrite every page and docs.json to show or hide the source.
     *
     * @return list<string> the files that changed, relative to the docs folder
     */
    public function switch(bool $exposed): array
    {
        $changed = [];

        foreach ($this->pages() as $file) {
            $mdx = $file->getContents();
            $rewritten = self::page($mdx, $exposed);

            if ($rewritten !== $mdx) {
                File::put($file->getPathname(), $rewritten);
                $changed[] = $file->getRelativePathname();
            }
        }

        $json = File::get($this->root.'/docs.json');
        $rewritten = self::encode(self::navigation($this->config(), $exposed));

        if ($rewritten !== $json) {
            File::put($this->root.'/docs.json', $rewritten);
            $changed[] = 'docs.json';
        }

        return $changed;
    }

    /**
     * What's wrong with each page's markers, by page.
     *
     * @return array<string, list<string>>
     */
    public function problems(): array
    {
        $problems = [];

        foreach ($this->pages() as $file) {
            if ($found = self::pageProblems($file->getContents())) {
                $problems[$file->getRelativePathname()] = $found;
            }
        }

        return $problems;
    }

    /**
     * The pages that can be public, the ones the switch rewrites.
     *
     * @return list<SplFileInfo>
     */
    public function pages(): array
    {
        return collect(File::allFiles($this->root))
            ->filter(fn (SplFileInfo $file): bool => $file->getExtension() === 'mdx'
                && ! Str::startsWith($file->getRelativePathname(), self::PRIVATE_PAGES))
            ->values()
            ->all();
    }

    /**
     * Show the blocks for the given state and hide the others.
     */
    public static function page(string $mdx, bool $exposed): string
    {
        foreach (['on' => $exposed, 'off' => ! $exposed] as $state => $show) {
            $mdx = $show
                ? preg_replace_callback(self::hiddenBlock($state), fn (array $m): string => "{$m[1]}{/* source:{$state} */}\n{$m[2]}\n{$m[1]}{/* /source:{$state} */}", $mdx)
                : preg_replace_callback(self::liveBlock($state), fn (array $m): string => "{$m[1]}{/* source:{$state}\n{$m[2]}\n{$m[1]}/source:{$state} */}", $mdx);
        }

        return preg_replace_callback('/\A---\n.*?\n---\n/s', fn (array $m): string => self::frontmatter($m[0], $exposed), $mdx);
    }

    /**
     * Markers that aren't part of a well-formed block, and blocks that can't be hidden safely.
     *
     * @return list<string>
     */
    public static function pageProblems(string $mdx): array
    {
        $problems = [];
        $lines = explode("\n", $mdx);

        foreach (['on', 'off'] as $state) {
            foreach ([self::liveBlock($state), self::hiddenBlock($state)] as $pattern) {
                preg_match_all($pattern, $mdx, $blocks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

                foreach ($blocks as $block) {
                    [$text, $offset] = $block[0];
                    $first = substr_count($mdx, "\n", 0, $offset);
                    $last = $first + substr_count($text, "\n");

                    if (str_contains($block[2][0], '*/')) {
                        $problems[] = 'Line '.($first + 1).": a source:{$state} block can't contain */.";
                    }

                    if (str_contains($block[2][0], 'source:on') || str_contains($block[2][0], 'source:off')) {
                        $problems[] = 'Line '.($first + 1).": source blocks can't be nested.";
                    }

                    if ($first > 0 && trim($lines[$first - 1]) !== '' && ! str_starts_with(trim($lines[$first - 1]), '<')) {
                        $problems[] = 'Line '.($first + 1).': leave a blank line before a source block.';
                    }

                    if ($last + 1 < count($lines) && trim($lines[$last + 1]) !== '' && ! str_starts_with(trim($lines[$last + 1]), '</')) {
                        $problems[] = 'Line '.($last + 1).': leave a blank line after a source block.';
                    }
                }
            }
        }

        $rest = preg_replace([
            self::liveBlock('on'), self::hiddenBlock('on'), self::liveBlock('off'), self::hiddenBlock('off'),
            '/^.* # source:(on|off)$/m', '/^# source:(on|off) .*$/m',
        ], '', $mdx);

        if (preg_match_all('/^.*source:(on|off).*$/m', $rest, $strays)) {
            foreach ($strays[0] as $stray) {
                $problems[] = 'A marker outside a block: '.trim($stray);
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * Show the self-hosting tab and the GitHub footer link, or hide them.
     */
    public static function navigation(stdClass $config, bool $exposed): stdClass
    {
        $tab = self::tab($config);

        if ($exposed) {
            unset($tab->hidden);
            foreach ($tab->groups as $group) {
                unset($group->public);
            }
            $config->footer ??= new stdClass;
            $config->footer->socials ??= new stdClass;
            $config->footer->socials->github = self::REPOSITORY_URL;
        } else {
            foreach ($tab->groups as $group) {
                $group->public = false;
            }
            $tab->hidden = true;
            unset($config->footer->socials->github);
            if (isset($config->footer->socials) && (array) $config->footer->socials === []) {
                unset($config->footer->socials);
            }
            if (isset($config->footer) && (array) $config->footer === []) {
                unset($config->footer);
            }
        }

        return $config;
    }

    public static function encode(stdClass $config): string
    {
        return json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }

    private function config(): stdClass
    {
        return json_decode(File::get($this->root.'/docs.json'), flags: JSON_THROW_ON_ERROR);
    }

    private static function tab(stdClass $config): stdClass
    {
        foreach ($config->navigation->tabs as $tab) {
            if ($tab->tab === self::TAB) {
                return $tab;
            }
        }

        throw new RuntimeException('docs.json has no "'.self::TAB.'" tab.');
    }

    /**
     * A shown block: its indent, then its lines.
     */
    private static function liveBlock(string $state): string
    {
        return '#^([ \t]*)\{/\* source:'.$state.' \*/\}\n(.*?)\n\1\{/\* /source:'.$state.' \*/\}$#ms';
    }

    /**
     * A hidden block, an MDX comment: its indent, then its lines.
     */
    private static function hiddenBlock(string $state): string
    {
        return '#^([ \t]*)\{/\* source:'.$state.'\n(.*?)\n\1/source:'.$state.' \*/\}$#ms';
    }

    private static function frontmatter(string $frontmatter, bool $exposed): string
    {
        foreach (['on' => $exposed, 'off' => ! $exposed] as $state => $show) {
            $frontmatter = $show
                ? preg_replace('/^# source:'.$state.' (.*)$/m', '$1 # source:'.$state, $frontmatter)
                : preg_replace('/^(.*) # source:'.$state.'$/m', '# source:'.$state.' $1', $frontmatter);
        }

        return $frontmatter;
    }
}
