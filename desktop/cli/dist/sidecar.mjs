#!/usr/bin/env node
// Builds the `onedrop` command for the desktop app to bundle (WT-010): Tauri's `externalBin` wants it at
// src-tauri/binaries/onedrop-cli-<target triple> (not
// `onedrop`, which Tauri would copy over the command's own build in target/). Run by tauri.conf.json's beforeDevCommand (`--debug`) and
// beforeBuildCommand, from desktop/. The target is Tauri's (TAURI_ENV_TARGET_TRIPLE), else this machine's.
import { execFileSync } from 'node:child_process';
import { copyFileSync, mkdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const desktop = join(dirname(fileURLToPath(import.meta.url)), '../..');
const debug = process.argv.includes('--debug');
const target =
    process.env.TAURI_ENV_TARGET_TRIPLE ||
    /host: (\S+)/.exec(execFileSync('rustc', ['-vV'], { encoding: 'utf8' }))[1];
const version =
    process.env.ONEDROP_VERSION ||
    JSON.parse(readFileSync(join(desktop, 'src-tauri/tauri.conf.json'), 'utf8'))
        .version;
const exe = target.includes('windows') ? '.exe' : '';

execFileSync(
    'cargo',
    [
        'build',
        '-p',
        'onedrop',
        '--target',
        target,
        ...(debug ? [] : ['--release']),
    ],
    {
        cwd: desktop,
        stdio: 'inherit',
        env: { ...process.env, ONEDROP_VERSION: version },
    },
);

mkdirSync(join(desktop, 'src-tauri/binaries'), { recursive: true });
copyFileSync(
    join(
        desktop,
        'target',
        target,
        debug ? 'debug' : 'release',
        `onedrop${exe}`,
    ),
    join(desktop, 'src-tauri/binaries', `onedrop-cli-${target}${exe}`),
);
