import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, Check } from 'lucide-react';
import { useState } from 'react';
import type { SyntheticEvent } from 'react';
import {
    RecipeChips,
    RecipePicture,
    useMarketingBackground,
} from '@/components/home/recipes';
import type { Recipe } from '@/components/home/recipes';
import { SiteFooter } from '@/components/home/site-footer';
import { SiteHeader } from '@/components/home/site-header';
import { dashboard, installScript, register } from '@/routes';
import { index as recipes, show } from '@/routes/recipes';

/**
 * On a phone or tablet, a recipe video fills the screen when it starts playing,
 * turned sideways where the browser allows it (RECIPE-001). Leaving full screen
 * keeps it playing in the page; computers play it in the page.
 */
function fillPhoneScreen(event: SyntheticEvent<HTMLVideoElement>): void {
    const video = event.currentTarget as HTMLVideoElement & {
        webkitEnterFullscreen?: () => void;
        webkitDisplayingFullscreen?: boolean;
    };

    if (
        !window.matchMedia('(pointer: coarse)').matches ||
        document.fullscreenElement ||
        video.webkitDisplayingFullscreen
    ) {
        return;
    }

    if (typeof video.requestFullscreen === 'function') {
        video
            .requestFullscreen()
            .then(() =>
                (
                    screen.orientation as ScreenOrientation & {
                        lock?: (orientation: string) => Promise<void>;
                    }
                )
                    .lock?.('landscape')
                    .catch(() => {}),
            )
            .catch(() => {});

        return;
    }

    // iPhone Safari has no full screen for elements, only its own video player.
    video.webkitEnterFullscreen?.();
}

/** One recipe (RECIPE-001): its video, what you need, its steps, and a button to start. */
export default function RecipePage({
    recipe,
    language: opened,
}: {
    recipe: Recipe;
    /** The language its address asked for (`/recipes/<slug>/fr`, VIDEO-002), English otherwise. */
    language: string;
}) {
    const { auth } = usePage().props;
    const isLoggedIn = Boolean(auth.user);
    useMarketingBackground();
    const [language, setLanguage] = useState(opened);
    const [switched, setSwitched] = useState(false);
    const shown =
        recipe.videos.find((version) => version.code === language) ??
        recipe.videos[0];

    return (
        <>
            <Head title={shown?.title ?? recipe.title} />

            <div className="min-h-screen bg-[#0A0807] font-sans text-[#F5EFEA] antialiased [color-scheme:dark]">
                <SiteHeader isLoggedIn={isLoggedIn} />

                <main>
                    <section className="relative overflow-hidden">
                        <div
                            aria-hidden="true"
                            className="pointer-events-none absolute inset-x-0 -top-40 h-[480px] bg-[radial-gradient(50%_60%_at_50%_0%,rgba(255,77,28,0.24),transparent_70%)]"
                        />
                        <div className="relative mx-auto max-w-5xl px-6 pt-10 md:pt-16">
                            <Link
                                href={recipes()}
                                className="inline-flex items-center gap-1.5 text-sm text-[#B3A69C] hover:text-white"
                            >
                                <ArrowLeft
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                All recipes
                            </Link>
                            <div className="mt-6">
                                <RecipeChips recipe={recipe} />
                            </div>
                            <h1
                                className="mt-4 max-w-4xl font-display text-4xl leading-[1.02] font-extrabold tracking-[-0.035em] text-balance sm:text-6xl"
                                data-test="recipe-title"
                            >
                                {recipe.title}
                            </h1>
                            <p className="mt-5 max-w-2xl text-lg leading-relaxed text-[#B3A69C] sm:text-xl">
                                {recipe.summary}
                            </p>

                            <div className="mt-10">
                                {shown ? (
                                    <video
                                        key={shown.code}
                                        src={shown.video}
                                        poster={shown.poster ?? undefined}
                                        autoPlay={switched}
                                        lang={shown.code}
                                        controls
                                        playsInline
                                        preload="metadata"
                                        onPlay={fillPhoneScreen}
                                        className="aspect-video w-full rounded-2xl bg-black shadow-[0_40px_120px_rgba(0,0,0,0.6)] ring-1 ring-white/10"
                                        data-test="recipe-video"
                                    />
                                ) : (
                                    <RecipePicture recipe={recipe} />
                                )}
                                {recipe.videos.length > 1 && (
                                    <div
                                        role="group"
                                        aria-label="Video language"
                                        className="mt-4 flex flex-wrap justify-center gap-2"
                                        data-test="recipe-languages"
                                    >
                                        {recipe.videos.map((version) => (
                                            <button
                                                key={version.code}
                                                type="button"
                                                lang={version.code}
                                                aria-pressed={
                                                    version.code === shown?.code
                                                }
                                                onClick={() => {
                                                    setLanguage(version.code);
                                                    // Its own address, to share it in that language.
                                                    window.history.replaceState(
                                                        window.history.state,
                                                        '',
                                                        show.url({
                                                            recipe: recipe.slug,
                                                            language:
                                                                version.code ===
                                                                'en'
                                                                    ? undefined
                                                                    : version.code,
                                                        }),
                                                    );
                                                    setSwitched(true);
                                                }}
                                                className="inline-flex items-center gap-2 rounded-full px-4 py-2 text-sm font-medium text-[#B3A69C] ring-1 ring-white/10 transition hover:text-white focus-visible:ring-2 focus-visible:ring-[#FF9A5C] focus-visible:outline-none aria-pressed:bg-white/10 aria-pressed:text-white aria-pressed:ring-white/25"
                                                data-test={`recipe-language-${version.code}`}
                                            >
                                                <span
                                                    aria-hidden="true"
                                                    className="text-base leading-none"
                                                >
                                                    {version.flag}
                                                </span>
                                                {version.label}
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </div>
                    </section>

                    <section className="mx-auto grid max-w-5xl grid-cols-1 gap-14 px-6 py-20 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.6fr)]">
                        <div className="space-y-8">
                            <p className="text-lg leading-relaxed text-[#D9CFC7]">
                                {recipe.description}
                            </p>
                            <div className="rounded-2xl bg-white/[0.03] p-6 ring-1 ring-white/10">
                                <h2 className="font-display text-lg font-bold">
                                    What you need
                                </h2>
                                <ul
                                    className="mt-4 space-y-3"
                                    data-test="recipe-needs"
                                >
                                    {recipe.needs.map((need) => (
                                        <li
                                            key={need}
                                            className="flex gap-3 text-[#B3A69C]"
                                        >
                                            <Check
                                                className="mt-0.5 size-5 shrink-0 text-[#FF9A5C]"
                                                aria-hidden="true"
                                            />
                                            {need}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        </div>

                        <div>
                            <h2 className="font-display text-3xl font-bold tracking-[-0.02em]">
                                Step by step
                            </h2>
                            <ol
                                className="mt-8 space-y-8"
                                data-test="recipe-steps"
                            >
                                {recipe.steps.map((step, index) => (
                                    <li key={step.title} className="flex gap-5">
                                        <span className="grid size-10 shrink-0 place-items-center rounded-full bg-[#FF4D1C] font-display text-lg font-bold text-[#0A0807]">
                                            {index + 1}
                                        </span>
                                        <div className="min-w-0">
                                            <h3 className="font-display text-xl font-bold">
                                                {step.title}
                                            </h3>
                                            <p className="mt-2 leading-relaxed text-[#B3A69C]">
                                                {step.body}
                                            </p>
                                            {step.code && (
                                                <pre className="mt-4 overflow-x-auto rounded-xl border border-white/10 bg-[#141110] p-4 font-mono text-sm leading-relaxed text-[#F5EDE6]">
                                                    <code>{step.code}</code>
                                                </pre>
                                            )}
                                        </div>
                                    </li>
                                ))}
                            </ol>

                            <div className="mt-12 flex flex-wrap items-center gap-4">
                                {recipe.guide ? (
                                    <>
                                        <a
                                            href={recipe.guide}
                                            className="inline-flex items-center justify-center rounded-xl bg-[#FF4D1C] px-6 py-3.5 font-semibold text-[#0A0807] hover:bg-[#FF6A3D] focus-visible:ring-2 focus-visible:ring-[#FF9A5C] focus-visible:outline-none"
                                            data-test="recipe-guide"
                                        >
                                            Read the full guide
                                        </a>
                                        <Link
                                            href={installScript('cli')}
                                            className="inline-flex items-center justify-center rounded-xl px-6 py-3.5 font-semibold text-[#F5EFEA] ring-1 ring-[#3A302B] hover:bg-white/[0.04] focus-visible:ring-2 focus-visible:ring-[#FF9A5C] focus-visible:outline-none"
                                            data-test="recipe-cli"
                                        >
                                            Install onedrop
                                        </Link>
                                        <Link
                                            href={
                                                isLoggedIn
                                                    ? dashboard()
                                                    : register()
                                            }
                                            className="inline-flex items-center justify-center rounded-xl px-6 py-3.5 font-semibold text-[#F5EFEA] ring-1 ring-[#3A302B] hover:bg-white/[0.04] focus-visible:ring-2 focus-visible:ring-[#FF9A5C] focus-visible:outline-none"
                                            data-test="recipe-cloud"
                                        >
                                            {isLoggedIn
                                                ? 'Open your dashboard'
                                                : 'Try OneDrop’s cloud'}
                                        </Link>
                                        <span className="text-sm text-[#7D7068]">
                                            No account needed to start. Your
                                            team can join you on the cloud
                                            later.
                                        </span>
                                    </>
                                ) : (
                                    <>
                                        <Link
                                            href={
                                                isLoggedIn
                                                    ? dashboard()
                                                    : register()
                                            }
                                            className="inline-flex items-center justify-center rounded-xl bg-[#FF4D1C] px-6 py-3.5 font-semibold text-[#0A0807] hover:bg-[#FF6A3D] focus-visible:ring-2 focus-visible:ring-[#FF9A5C] focus-visible:outline-none"
                                            data-test="recipe-start"
                                        >
                                            {isLoggedIn
                                                ? 'Open your dashboard'
                                                : 'Start this recipe, free'}
                                        </Link>
                                        {!isLoggedIn && (
                                            <span className="text-sm text-[#7D7068]">
                                                Free to start, on the AI plan
                                                you already have.
                                            </span>
                                        )}
                                    </>
                                )}
                            </div>
                        </div>
                    </section>
                </main>

                <SiteFooter />
            </div>
        </>
    );
}
