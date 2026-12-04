<?php

use App\Marketing\SourceDocs;
use Illuminate\Support\Facades\File;

/** A page with both wordings, as it's kept while the source is hidden. */
const HIDDEN_PAGE = <<<'MDX'
---
title: 'Plans'
description: 'Hosted plans.' # source:off
# source:on description: 'Self-host it, or pick a plan.'
---

Intro.

{/* source:on
## Self-hosting

Run it yourself: [install](/install).
/source:on */}

{/* source:off */}
Pick a hosted plan.
{/* /source:off */}

<Note>
    {/* source:on
    Rebuild the image.
    /source:on */}

    {/* source:off */}
    It updates itself.
    {/* /source:off */}
</Note>

MDX;

/**
 * What readers see of a page: everything but its MDX comments and hidden frontmatter lines.
 */
function visibleDocs(string $mdx): string
{
    return preg_replace(['#\{/\*.*?\*/\}#s', '/^# source:(on|off) .*$/m'], '', $mdx);
}

test('hiding the source shows only the source:off wording', function () {
    $page = SourceDocs::page(HIDDEN_PAGE, false);

    expect($page)->toBe(HIDDEN_PAGE)
        ->and(visibleDocs($page))->toContain('Pick a hosted plan.', 'It updates itself.', "description: 'Hosted plans.'")
        ->not->toContain('Self-host', '/install', 'Rebuild the image.');
})->group('HOME-007');

test('exposing the source shows the source:on wording, and hiding it again restores the page', function () {
    $page = SourceDocs::page(HIDDEN_PAGE, true);

    expect(visibleDocs($page))->toContain('## Self-hosting', '[install](/install)', '    Rebuild the image.', "description: 'Self-host it, or pick a plan.'")
        ->not->toContain('Pick a hosted plan.', 'It updates itself.', "description: 'Hosted plans.'")
        ->and(SourceDocs::pageProblems($page))->toBe([])
        ->and(SourceDocs::page($page, false))->toBe(HIDDEN_PAGE);
})->group('HOME-007');

test('markers outside a well-formed block are reported', function (string $mdx, string $problem) {
    expect(implode(' ', SourceDocs::pageProblems($mdx)))->toContain($problem);
})->with([
    'unclosed' => ["Text.\n\n{/* source:on */}\nSelf-host it.\n", 'A marker outside a block'],
    'no blank line before' => ["Text.\n{/* source:on\nSelf-host it.\n/source:on */}\n", 'blank line before'],
    'no blank line after' => ["{/* source:off */}\nHosted.\n{/* /source:off */}\nText.\n", 'blank line after'],
    'a comment inside' => ["{/* source:off */}\nHosted {/* note */}.\n{/* /source:off */}\n", "can't contain */"],
])->group('HOME-007');

test('the self-hosting tab and the GitHub footer link follow the switch', function () {
    $config = json_decode(File::get(base_path('docs/docs.json')));

    $shown = SourceDocs::navigation($config, true);
    $tab = collect($shown->navigation->tabs)->firstWhere('tab', SourceDocs::TAB);
    expect($tab)->not->toHaveProperty('hidden')
        ->and(collect($tab->groups)->filter(fn ($group) => isset($group->public)))->toBeEmpty()
        ->and($shown->footer->socials->github)->toBe(SourceDocs::REPOSITORY_URL);

    $hidden = SourceDocs::navigation($shown, false);
    $tab = collect($hidden->navigation->tabs)->firstWhere('tab', SourceDocs::TAB);
    expect($tab->hidden)->toBeTrue()
        ->and(collect($tab->groups)->pluck('public')->unique()->all())->toBe([false])
        ->and($hidden)->not->toHaveProperty('footer');
})->group('HOME-007');

test('switching a copy of the docs rewrites its pages and docs.json', function () {
    $root = storage_path('framework/testing/source-docs');
    File::deleteDirectory($root);
    File::ensureDirectoryExists($root.'/guides');
    File::copy(base_path('docs/docs.json'), $root.'/docs.json');
    File::put($root.'/guides/plans.mdx', HIDDEN_PAGE);
    $docs = new SourceDocs($root);
    $docs->switch(false);

    expect($docs->exposed())->toBeFalse()
        ->and($docs->switch(true))->toBe(['guides/plans.mdx', 'docs.json'])
        ->and($docs->exposed())->toBeTrue()
        ->and(File::get($root.'/guides/plans.mdx'))->toContain("{/* source:on */}\n## Self-hosting")
        ->and($docs->switch(true))->toBe([]);

    $docs->switch(false);
    expect(File::get($root.'/guides/plans.mdx'))->toBe(HIDDEN_PAGE);

    File::deleteDirectory($root);
})->group('HOME-007');

test('every docs page has well-formed source blocks and switches both ways', function () {
    foreach (SourceDocs::make()->pages() as $file) {
        $mdx = $file->getContents();

        expect(SourceDocs::pageProblems($mdx))->toBe([], $file->getRelativePathname())
            ->and(SourceDocs::page(SourceDocs::page($mdx, true), false))->toBe(SourceDocs::page($mdx, false), $file->getRelativePathname());
    }
})->group('HOME-007');

test('with the source hidden, public docs pages never mention it or link into the self-hosting tab', function () {
    $public = collect(SourceDocs::make()->pages())->filter(fn ($file) => in_array($file->getRelativePathname(), ['introduction.mdx', 'pricing.mdx'], true)
        || in_array($file->getRelativePath(), ['guides', 'recipes'], true));

    expect($public)->not->toBeEmpty();

    foreach ($public as $file) {
        $visible = visibleDocs(SourceDocs::page($file->getContents(), false));

        expect($visible)->not->toMatch('/self-host|source available|Elastic License|github\.com\/onedrop-io|\]\(\/(install|quickstart|self-hosting\/|development\/)/i', $file->getRelativePathname());
    }
})->group('HOME-007');

test('the command says whether the docs show the source', function () {
    $this->artisan('docs:source')
        ->expectsOutputToContain(SourceDocs::make()->exposed() ? 'The docs show the source' : 'The docs hide the source')
        ->assertSuccessful();

    $this->artisan('docs:source', ['state' => 'maybe'])->assertFailed();
})->group('HOME-007');
