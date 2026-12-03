import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, Check } from 'lucide-react';
import {
    RecipeChips,
    RecipePicture,
    useMarketingBackground,
} from '@/components/home/recipes';
import type { Recipe } from '@/components/home/recipes';
import { SiteFooter } from '@/components/home/site-footer';
import { SiteHeader } from '@/components/home/site-header';
import { dashboard, register } from '@/routes';
import { index as recipes } from '@/routes/recipes';

/** One recipe (RECIPE-001): its video, what you need, its steps, and a button to start. */
export default function RecipePage({ recipe }: { recipe: Recipe }) {
    const { auth } = usePage().props;
    const isLoggedIn = Boolean(auth.user);
    useMarketingBackground();

    return (
        <>
            <Head title={recipe.title} />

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
                                {recipe.video ? (
                                    <video
                                        src={recipe.video}
                                        poster={recipe.poster ?? undefined}
                                        controls
                                        playsInline
                                        preload="metadata"
                                        className="aspect-video w-full rounded-2xl bg-black shadow-[0_40px_120px_rgba(0,0,0,0.6)] ring-1 ring-white/10"
                                        data-test="recipe-video"
                                    />
                                ) : (
                                    <RecipePicture recipe={recipe} />
                                )}
                                {recipe.video && (
                                    <p
                                        className="mt-3 text-xs text-[#7D7068]"
                                        data-test="recipe-music-credit"
                                    >
                                        Music: “Daily Beetle” by{' '}
                                        <a
                                            href="https://incompetech.com"
                                            className="underline-offset-2 hover:text-[#B3A69C] hover:underline"
                                        >
                                            Kevin MacLeod
                                        </a>
                                        , under{' '}
                                        <a
                                            href="https://creativecommons.org/licenses/by/4.0/"
                                            className="underline-offset-2 hover:text-[#B3A69C] hover:underline"
                                        >
                                            CC BY 4.0
                                        </a>
                                        .
                                    </p>
                                )}
                            </div>
                        </div>
                    </section>

                    <section className="mx-auto grid max-w-5xl gap-14 px-6 py-20 lg:grid-cols-[1fr_1.6fr]">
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
                                        <div>
                                            <h3 className="font-display text-xl font-bold">
                                                {step.title}
                                            </h3>
                                            <p className="mt-2 leading-relaxed text-[#B3A69C]">
                                                {step.body}
                                            </p>
                                        </div>
                                    </li>
                                ))}
                            </ol>

                            <div className="mt-12 flex flex-wrap items-center gap-4">
                                <Link
                                    href={isLoggedIn ? dashboard() : register()}
                                    className="inline-flex items-center justify-center rounded-xl bg-[#FF4D1C] px-6 py-3.5 font-semibold text-[#0A0807] hover:bg-[#FF6A3D] focus-visible:ring-2 focus-visible:ring-[#FF9A5C] focus-visible:outline-none"
                                    data-test="recipe-start"
                                >
                                    {isLoggedIn
                                        ? 'Open your dashboard'
                                        : 'Start this recipe, free'}
                                </Link>
                                {!isLoggedIn && (
                                    <span className="text-sm text-[#7D7068]">
                                        Free to start, on the AI plan you
                                        already have.
                                    </span>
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
