<?php

use App\Marketing\Media;
use Inertia\Testing\AssertableInertia as Assert;

it('serves the shell install script as plain text', function () {
    $this->get('/cli', ['Accept' => '*/*'])
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertSee('#!/bin/sh', false);
})->group('WT-001');

it('serves the PowerShell install script', function () {
    $this->get('/cli.ps1', ['Accept' => '*/*'])
        ->assertOk()
        ->assertSee('onedrop', false);
})->group('WT-001');

it('serves no other file from the scripts folder', function () {
    $this->get('/onedrop.rb')->assertNotFound();
})->group('WT-001');

it('gives curl the script at /cli, whatever else it accepts', function (string $accept) {
    $this->get('/cli', ['Accept' => $accept])
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertHeader('Vary', 'X-Inertia, Accept, Origin')
        ->assertSee('#!/bin/sh', false);
})->with([
    'curl and wget' => '*/*',
    'plain text' => 'text/plain',
    'plain text first' => 'text/plain, text/html;q=0.5',
])->group('WT-001', 'HOME-008');

it('shows a browser the page about the command at /cli, with the recipe video and link preview', function () {
    $manifest = tempnam(sys_get_temp_dir(), 'published');
    file_put_contents($manifest, json_encode(['every-worktree-running' => [
        'video' => 'recipes/a.mp4', 'poster' => 'recipes/a.jpg', 'card' => 'recipes/a-card.jpg',
    ]]));
    app()->instance(Media::class, new Media($manifest, 'https://media.example.com'));

    $response = $this->get('/cli', ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'])
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('cli')
            ->where('video', 'https://media.example.com/recipes/a.mp4')
            ->where('poster', 'https://media.example.com/recipes/a.jpg')
            ->where('recipe', 'every-worktree-running'))
        ->assertSee('<meta property="og:image" content="https://media.example.com/recipes/a-card.jpg">', false)
        ->assertSee('<meta property="og:title" content="onedrop: every worktree, running at its own URL">', false);

    expect($response->headers->get('Vary'))->toContain('Accept');
})->group('HOME-008');

it('shows the page without a video before one is published', function () {
    app()->instance(Media::class, new Media(tempnam(sys_get_temp_dir(), 'published'), 'https://media.example.com'));

    $this->get('/cli', ['Accept' => 'text/html'])
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('cli')
            ->where('video', null)
            ->where('poster', null));
})->group('HOME-008');

it('keeps /cli.ps1 a script even for a browser', function () {
    $this->get('/cli.ps1', ['Accept' => 'text/html'])
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8');
})->group('WT-001', 'HOME-008');
