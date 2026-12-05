<?php

it('serves the shell install script as plain text', function () {
    $this->get('/cli')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertSee('#!/bin/sh', false);
})->group('WT-001');

it('serves the PowerShell install script', function () {
    $this->get('/cli.ps1')
        ->assertOk()
        ->assertSee('onedrop', false);
})->group('WT-001');

it('serves no other file from the scripts folder', function () {
    $this->get('/onedrop.rb')->assertNotFound();
})->group('WT-001');
