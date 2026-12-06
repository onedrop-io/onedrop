#!/usr/bin/env node
// Renders OneDrop's marketing videos (VIDEO-001) from what tests/Browser/Videos recorded into storage/app/videos/<name>:
// the MP4, a poster picture and a link-preview card, into storage/app/videos/rendered (never git: `composer videos:publish`
// uploads them to the marketing bucket). Runs in the sandbox image, which has Remotion and Chromium
// (`composer videos:render [name]` starts it):
//
//   node resources/videos/render.mjs [name ...]     every recording when no name is given
//   node resources/videos/render.mjs --posters [name ...]
//                                                    only the posters and cards, keeping the rendered video
import {
    copyFileSync,
    linkSync,
    existsSync,
    mkdirSync,
    readFileSync,
    readdirSync,
    rmSync,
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

    // The terminal's font, kept here (SIL Open Font License, OFL-jetbrains-mono.txt): the app has none.
    for (const file of [
        'jetbrains-mono-400.woff2',
        'jetbrains-mono-700.woff2',
    ]) {
        copyFileSync(
            join(ROOT, 'resources/videos/fonts', file),
            join(dir, 'fonts', file),
        );
    }
}

async function render(name, postersOnly) {
    // A video in another language (resources/videos/translations/<name>.json) is its original's recording with its own
    // words: title, captions, messages and cards. Its music is its own track, <name>.mp3.
    const translationPath = join(
        ROOT,
        'resources/videos/translations',
        `${name}.json`,
    );
    const translation = existsSync(translationPath)
        ? JSON.parse(readFileSync(translationPath, 'utf8'))
        : null;
    // Its own folder, with the original's frames hard-linked in (no copies), so two languages of one video can render
    // at once without sharing a music.mp3.
    const dir = join(RECORDINGS, name);
    const source = join(RECORDINGS, translation?.from ?? name);

    if (translation) {
        // A recipe's frames, or a recording's pictures and clips (a composition of its own, like Worktrees).
        for (const folder of ['frames', 'shots', 'clips']) {
            if (!existsSync(join(source, folder))) {
                continue;
            }

            rmSync(join(dir, folder), { recursive: true, force: true });
            mkdirSync(join(dir, folder), { recursive: true });

            for (const file of readdirSync(join(source, folder))) {
                linkSync(join(source, folder, file), join(dir, folder, file));
            }
        }
    }

    const recorded = JSON.parse(
        readFileSync(join(source, 'film.json'), 'utf8'),
    );
    const film = translation
        ? {
              ...recorded,
              ...translation,
              music: null,
              scenes: recorded.scenes?.map((scene, index) => ({
                  ...scene,
                  ...translation.scenes[index],
              })),
          }
        : recorded;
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
        words: film.words ?? null,
        scenes: film.scenes ?? [],
    };
    // A recording made for a composition of its own (film.json's `composition`) gets the recording as its props.
    const videoProps = film.composition
        ? {
              casts: film.casts,
              shots: film.shots,
              wake: film.wake,
              repository: film.repository,
              // What the video itself says (a translation's `lines`); `words` stays the cards'.
              words: film.lines ?? null,
              music: true,
          }
        : inputProps;
    const composition = await selectComposition({
        serveUrl,
        id: film.composition ?? 'Recipe',
        inputProps: videoProps,
        ...browser,
    });

    let reported = 0;
    await (postersOnly
        ? Promise.resolve()
        : renderMedia({
              serveUrl,
              composition,
              inputProps: videoProps,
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
          }));

    // The picture a poster without its own design falls back to, and the card's: the last frame in a browser or desktop
    // app window, or, in a video all on a phone, its last frame of OneDrop on the phone (the card shows it in a phone).
    let picture = film.picture ?? null;
    let mobile = null;

    for (const scene of film.scenes ?? []) {
        if (scene.kind === 'browser' || scene.kind === 'app') {
            picture = scene.frames.at(-1)?.src ?? picture;
        }

        if (scene.kind === 'mobile') {
            mobile = scene.frames.at(-1)?.src ?? mobile;
        }
    }

    const onPhone = picture === null && mobile !== null;
    picture ??= mobile;

    // The poster: its design in Thumbnail.tsx, made to sell the video's idea at a glance.
    const posterProps = {
        name,
        picture,
        from: translation?.from ?? null,
        poster: translation?.poster ?? null,
    };
    await renderStill({
        serveUrl,
        composition: await selectComposition({
            serveUrl,
            id: 'Thumbnail',
            inputProps: posterProps,
            ...browser,
        }),
        inputProps: posterProps,
        imageFormat: 'jpeg',
        jpegQuality: 90,
        output: join(OUT, `${name}.jpg`),
        ...browser,
    });

    const card = await selectComposition({
        serveUrl,
        id: 'Card',
        inputProps: { ...inputProps, picture, onPhone },
        ...browser,
    });
    await renderStill({
        serveUrl,
        composition: card,
        inputProps: { ...inputProps, picture, onPhone },
        imageFormat: 'jpeg',
        jpegQuality: 88,
        output: join(OUT, `${name}-card.jpg`),
        ...browser,
    });

    console.log(
        `${name}: storage/app/videos/rendered/${name}.mp4, .jpg and -card.jpg`,
    );
}

// --posters: only the poster and card, from the recording, without rendering the video again.
const postersOnly = process.argv.includes('--posters');
const args = process.argv.slice(2).filter((arg) => arg !== '--posters');
const names = args.length
    ? args
    : readdirSync(RECORDINGS).filter((name) =>
          existsSync(join(RECORDINGS, name, 'film.json')),
      );

for (const name of names) {
    await render(name, postersOnly);
}
