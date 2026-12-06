---
name: phishy-marketing-videos
description: 'Marketing videos of a product made from the real app: a storyboard of scenes, each a scripted walk through the app loaded with scenarios, recorded with Playwright and composed with Remotion, with a generated music track checked by machine, a designed poster, and versions in other languages. Use when asked for a product, launch, recipe or feature video, a home-page clip or a social clip of the app, its music or poster, or a video in another language.'
---

# Marketing videos

Marketing videos are recordings of the real app, never mockups. Each scene loads scenarios (`phishy-scenarios`), walks through a flow the way a person would, and is recorded. The scenes are then composed into a finished video. When the UI changes, the video is re-recorded, not redrawn.

## First, look

Check the project's instructions and the repo for what already exists:

- **a video pipeline or Remotion composition** to reuse;
- **the project's own video rules** (OneDrop: "Rules for every video" in `docs/development/videos.mdx`): its brand moments, its music's genre, its commands. They come on top of the rules here;
- **the brand:** logo component, colors, fonts;
- **where storyboards live.**

If there's no pipeline, build the smallest one that does the steps below, write down where it lives in the project's instructions, and reuse it next time. Use the Remotion skills for the composition.

## Making one

1. **Story first.** Write the storyboard before recording:
    - who it's for;
    - the one idea it sells;
    - 3–6 scenes of 5–20 seconds, each one moment worth caring about.

    Captions name a benefit ("Live in one click"), not a feature. Keep it under 90 seconds unless asked.

2. **Scenarios for the data.**
    - Every scene starts from a scenario. Extend one when a scene needs more.
    - Never show real secrets or a real person's data.
3. **Fake what's slow or live.**
    - AI replies, builds and deploys come from fakes or a scenario's finished state, so the video never waits.
    - Embedded live frames get stand-in pages, as the docs pictures do (`phishy-docs`).
4. **Record** with Playwright:
    - at 1920×1080, in the app's default theme unless the video calls for the other;
    - with developer-only UI hidden;
    - with actions slowed so they can be followed;
    - with long still pauses cut.
    - A flow on a phone is recorded at the phone's own size (e.g. 390×844), never squeezed into a desktop window. Show it in a phone frame at one CSS pixel per video pixel, with the caption large beside it and a finger dot for each tap instead of a cursor.
    - Do what a person would: dismiss a suggestion with its own button rather than hiding it with CSS.
    - A command-line tool is recorded in a real terminal too: run each command in a pseudo-terminal and keep what it printed with its timing, then play that back in the composition (its colours, spinners and pace). Shorten long waits, and say on screen when a shot plays faster. Never type out what a command "would" print.
5. **Compose** with Remotion:
    - a title card and an end card with the logo;
    - each scene with its caption;
    - a cursor that glides to each click, with a zoom towards it;
    - music only when the project has a track for it (see below).
6. **Check it.** Sample frames with ffmpeg and look at them. Make sure nothing is loading, empty, cut off or showing a developer notice.
7. **Store.** Keep the storyboard and code in git, never the renders: git keeps every version forever, and a video is megabytes. Put them in object storage behind a CDN (OneDrop: `composer videos:publish`, an R2 bucket), under names made from their contents, and commit only the small list that says which file is which. Ignore `*.mp4`, `*.mov` and `*.webm` in `.gitignore`.

If recording shows a real UI bug, fix it or report it. Don't hide it with editing.

## Music

A generated track is a draft until a machine check passes. A take that sounds plausible in a transcript can still be the wrong genre, or can drop the brand line. Both have shipped before.

- **The lyrics sell the product, not the demo.** Sing what the product does in each scene: what you click, what happens, what you get. The app on screen is only a stand-in, so leave its name, its words and its data out of the song. Write "tap Preview, your app's in your hand", not "Saturday soccer, sign up fast". On-screen words that belong to the product (its buttons and tabs) are fine.
- **Timed to the video.** Write the lyrics in sections whose lengths add up to the video's. Use one section per scene or pair of scenes. The brand's opening call and closing tag are the same in every video.
- **Say what you want and what you don't.** Name the delivery in the styles ("rhythmic spoken rap flow, not sung") and list the opposite in what to avoid ("sung verses", "melodic singing on the verses"). A genre name alone ("hip hop") often comes back sung.
- **Check every take with `scripts/check-track.py`.** It separates the vocals with Demucs, then:
    - transcribes the opening with Whisper and looks for the brand words. Whisper on the full mix can't hear vocals under a beat. If it invents "Thanks for watching", it heard nothing, so it's not a pass;
    - measures how sung the verses are: the share of voiced moments whose pitch holds within half a semitone for 150 ms. Rap is low (about 0.03–0.19), singing is high (0.25 and up).

    Run it on the tracks the owner already likes first, and set the bar just above them.

- **Take until it passes.** Make up to five takes. Keep the first that passes every check, and copy each take aside before making the next. If none pass, keep the published track, or the take closest to passing when it beats what's published. Say which, and why.
- **Credits run out.** Check the account's quota before a batch. When it's empty, the API answers 401 or "quota exceeded". Stop and tell the owner rather than retrying.

## Posters and cards

- **Design the poster for the video's one idea:** a big headline on one side, and crops of the real recorded frames on the other. Never draw screens. Leave the middle clear for the play button.
- **Make the link-preview card from the video too.** A video recorded on a phone shows a phone screen in a phone, not a stretched crop.
- **Render posters on their own** after a design change. They take seconds; the video takes minutes.

## In another language

- **Reuse the recording.** Change only the words: title, captions, steps, messages, cards, the poster's headline and labels, and the verses. Keep all of a language's words in one file per video and language.
- **Keep the brand's opening call and tag in the original language.** Check for them on every take: a track in another language drops them more often.
- **Check each language's track on its own:** the brand words, the genre, and that the verses are in that language.
- **Mind the script.** Text in Chinese, Japanese or Korean needs a font that has it, and looser letter spacing than Latin text.
