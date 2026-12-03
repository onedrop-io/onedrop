import { Head, usePage } from '@inertiajs/react';
import { RecipeCard, useMarketingBackground } from '@/components/home/recipes';
import type { Recipe } from '@/components/home/recipes';
import { SiteFooter } from '@/components/home/site-footer';
import { SiteHeader } from '@/components/home/site-header';

/** The Recipes page (RECIPE-001): what you can do with OneDrop, one short recipe at a time. */
export default function Recipes({ recipes }: { recipes: Recipe[] }) {
    const { auth } = usePage().props;
    useMarketingBackground();

    return (
        <>
            <Head title="Recipes" />

            <div className="min-h-screen bg-[#0A0807] font-sans text-[#F5EFEA] antialiased [color-scheme:dark]">
                <SiteHeader isLoggedIn={Boolean(auth.user)} />

                <main>
                    <section className="relative overflow-hidden">
                        <div
                            aria-hidden="true"
                            className="pointer-events-none absolute inset-x-0 -top-40 h-[480px] bg-[radial-gradient(50%_60%_at_50%_0%,rgba(255,77,28,0.28),transparent_70%)]"
                        />
                        <div className="relative mx-auto max-w-6xl px-6 pt-16 pb-12 text-center md:pt-24">
                            <p className="font-medium text-[#FF9A5C]">
                                Recipes
                            </p>
                            <h1 className="mx-auto mt-3 max-w-3xl bg-gradient-to-b from-white via-white to-[#FFC7A8] bg-clip-text pb-2 font-display text-5xl leading-[0.95] font-extrabold tracking-[-0.035em] text-balance text-transparent sm:text-6xl">
                                See what you can make. Then make it.
                            </h1>
                            <p className="mx-auto mt-6 max-w-xl text-lg leading-relaxed text-[#B3A69C]">
                                Short, step-by-step recipes for the things
                                OneDrop does, each with a one-minute video. No
                                coding needed for the first one.
                            </p>
                        </div>
                    </section>

                    <section className="mx-auto max-w-6xl px-6 pb-24">
                        <ul className="grid gap-6 md:grid-cols-2">
                            {recipes.map((recipe, index) => (
                                <li
                                    key={recipe.slug}
                                    className={
                                        index === 0 ? 'md:col-span-2' : ''
                                    }
                                >
                                    <RecipeCard
                                        recipe={recipe}
                                        featured={index === 0}
                                    />
                                </li>
                            ))}
                        </ul>
                        <p className="mt-10 text-center text-sm text-[#7D7068]">
                            More recipes are on the way.
                        </p>
                    </section>
                </main>

                <SiteFooter />
            </div>
        </>
    );
}
