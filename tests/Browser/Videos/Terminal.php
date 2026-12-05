<?php

namespace Tests\Browser\Videos;

/**
 * A terminal in a recipe video (VIDEO-001): the stand-in page `fixtures/terminal.html`, its lines written in its
 * colors, and commands typed into it a few letters at a time, as `onedrop` and the tools around it print them.
 */
class Terminal
{
    /**
     * A line of terminal text, escaped, in one of the terminal page's colors (p, c, b, d, g, y, r, a, brand, u).
     */
    public static function text(string $text, ?string $class = null): string
    {
        $text = e($text);

        return $class ? "<span class=\"{$class}\">{$text}</span>" : $text;
    }

    /**
     * The prompt in a folder, and what's typed after it.
     */
    public static function prompt(string $folder, string $typed = '', bool $cursor = false): string
    {
        return self::text("{$folder} \$", 'p').' '.self::text($typed, 'c').($cursor ? '<span class="cursor"></span>' : '');
    }

    /**
     * Show these lines, with the prompt and cursor after them.
     *
     * @param  list<string>  $lines
     */
    public static function show(mixed $terminal, array $lines): void
    {
        $terminal->script('window.show('.json_encode($lines).')');
    }

    /**
     * Type a command after the lines already on the screen, a few letters at a time, then show what it prints.
     *
     * @param  list<string>  $screen
     * @param  list<string>  $output
     * @return list<string> the screen afterwards
     */
    public static function type(Film $film, mixed $terminal, array $screen, string $folder, string $command, array $output, int $hold = 2400): array
    {
        $letters = mb_str_split($command);

        for ($end = 3; $end < count($letters) + 3; $end += 3) {
            self::show($terminal, [...$screen, self::prompt($folder, implode('', array_slice($letters, 0, $end)), true)]);
            $film->shot($terminal, 110);
        }

        $screen = [...$screen, self::prompt($folder, $command), ...$output];
        self::show($terminal, [...$screen, self::prompt($folder, '', true)]);
        $film->shot($terminal, $hold);

        return $screen;
    }
}
