#!/usr/bin/env node
// Renders OneDrop's marketing videos (VIDEO-001) from what tests/Browser/Videos recorded into storage/app/videos/<name>:
// the MP4, a poster picture and a link-preview card, into storage/app/videos/rendered (never git: `composer videos:publish`
// uploads them to the marketing bucket). Runs in the sandbox image, which has Remotion and Chromium
// (`composer videos:render [name]` starts it):
//
//   node resources/videos/render.mjs [name ...]     every recording when no name is given
import {
    copyFileSync,
    existsSync,
    mkdirSync,
    readFileSync,
    readdirSync,
} from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '../..');
const RECORDINGS = join(ROOT, 'storage/app/videos');
const OUT = join(RECORDINGS, 'rendered');
const REMOTION = process.env.ONEDROP_REMOTION || '/opt/onedrop/remotion';
const CHROMIUM = process.env.CHROMIUM || '/usr/bin/chromium';
const require = createRequire(join(REMOTION, 'package.json'));
const { bundle } = require('@remotion/bundler');
const {
    renderMedia,
    renderStill,
    selectComposition,
} = require('@remotion/renderer');
const browser = {
    browserExecutable: existsSync(CHROMIUM) ? CHROMIUM : null,
    chromiumOptions: { enableMultiProcessOnLinux: true },
    logLevel: 'warn',
};

/** The brand fonts from the app's build, under the names the composition loads (`npm run build` first). */
function copyFonts(dir) {
    const assets = join(ROOT, 'public/build/assets');
    const wanted = [
        'schibsted-grotesk-700',
        'schibsted-grotesk-800',
        'instrument-sans-400',
        'instrument-sans-500',
        'instrument-sans-600',
    ];
    mkdirSync(join(dir, 'fonts'), { recursive: true });

    for (const font of wanted) {
        const file = readdirSync(assets).find(
            (name) =>
                name.startsWith(`${font}-normal-`) && name.endsWith('.woff2'),
        );

        if (!file) {
            throw new Error(
                `No ${font} font in public/build/assets: run npm run build first.`,
            );
        }

        copyFileSync(join(assets, file), join(dir, 'fonts', `${font}.woff2`));
    }
}

async function render(name) {
    const dir = join(RECORDINGS, name);
    const film = JSON.parse(readFileSync(join(dir, 'film.json'), 'utf8'));
    copyFonts(dir);
    // Each video's own track (VIDEO-001), made by `composer videos:music`: see resources/videos/music/CREDITS.md.
    const music = join(
        ROOT,
        'resources/videos/music',
        film.music ?? `${name}.mp3`,
    );

    if (!existsSync(music)) {
        throw new Error(
            `${name}: no music at ${music}. Add its track to resources/videos/music/tracks.json and run composer videos:music ${name}.`,
        );
    }

    copyFileSync(music, join(dir, 'music.mp3'));
    mkdirSync(OUT, { recursive: true });

    console.log(`${name}: bundling…`);
    const serveUrl = await bundle({
        entryPoint: join(ROOT, 'resources/videos/src/index.ts'),
        publicDir: dir,
        webpackOverride: (config) => ({
            ...config,
            resolve: {
                ...config.resolve,
                modules: [join(REMOTION, 'node_modules'), 'node_modules'],
            },
        }),
    });
    const inputProps = {
        title: film.title,
        tagline: film.tagline,
        audience: film.audience,
        texts: film.texts,
        scenes: film.scenes,
    };
    const composition = await selectComposition({
        serveUrl,
        id: 'Recipe',
        inputProps,
        ...browser,
    });

    let reported = 0;
    await renderMedia({
        serveUrl,
        composition,
        inputProps,
        codec: 'h264',
        crf: 22,
        pixelFormat: 'yuv420p',
        imageFormat: 'jpeg',
        jpegQuality: 92,
        outputLocation: join(OUT, `${name}.mp4`),
        concurrency: null,
        onProgress: ({ progress }) => {
            if (progress - reported >= 0.1 || progress === 1) {
                reported = progress;
                console.log(`${name}: ${Math.round(progress * 100)}%`);
            }
        },
        ...browser,
    });

    // The poster: the moment the app goes live, at the end of the last scene in a browser or desktop app window (not on
    // a phone, nor the opening title, which every video shares).
    const fps = composition.fps;
    const sceneFrames = (scene) =>
        Math.max(30, Math.ceil((scene.durationMs / 1000) * fps) + 10);
    let from = 108;
    let poster = 0;
    let picture = null;

    for (const scene of film.scenes) {
        if (scene.kind === 'browser' || scene.kind === 'app') {
            poster = from + sceneFrames(scene) - 14;
            picture = scene.frames.at(-1)?.src ?? picture;
        }

        from += sceneFrames(scene);
    }

    await renderStill({
        serveUrl,
        composition,
        inputProps,
        frame: poster,
        imageFormat: 'jpeg',
        jpegQuality: 88,
        output: join(OUT, `${name}.jpg`),
        ...browser,
    });

    const card = await selectComposition({
        serveUrl,
        id: 'Card',
        inputProps: { ...inputProps, picture },
        ...browser,
    });
    await renderStill({
        serveUrl,
        composition: card,
        inputProps: { ...inputProps, picture },
        imageFormat: 'jpeg',
        jpegQuality: 88,
        output: join(OUT, `${name}-card.jpg`),
        ...browser,
    });

    console.log(
        `${name}: storage/app/videos/rendered/${name}.mp4, .jpg and -card.jpg`,
    );
}

const names = process.argv.slice(2).length
    ? process.argv.slice(2)
    : readdirSync(RECORDINGS).filter((name) =>
          existsSync(join(RECORDINGS, name, 'film.json')),
      );

for (const name of names) {
    await render(name);
}
