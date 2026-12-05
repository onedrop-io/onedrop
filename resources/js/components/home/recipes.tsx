import { Link } from '@inertiajs/react';
import { Clock, Play, Sprout } from 'lucide-react';
import { useEffect } from 'react';
import { show } from '@/routes/recipes';

/** One recipe on the Recipes page (RECIPE-001), as `App\Marketing\Recipe::toArray()` sends it. */
export type Recipe = {
    slug: string;
    title: string;
    summary: string;
    level: string;
    time: string;
    description: string;
    needs: string[];
    /** `code`: what to type for the step. */
    steps: { title: string; body: string; code?: string }[];
    /** The docs page with everything about it, for a recipe that needs no account: its page sends people there instead of to sign up. */
    guide: string | null;
    /** The rendered video and its poster (VIDEO-001), or null until they're rendered. */
    video: string | null;
    poster: string | null;
    /** The video in each language it was made in (VIDEO-002), English first; empty until it's rendered. */
    videos: {
        code: string;
        label: string;
        flag: string;
        title: string;
        video: string;
        poster: string | null;
        card: string | null;
    }[];
};

/** Keeps the page's overscroll the marketing pages' dark while it's open, like the pricing page. */
export function useMarketingBackground() {
    useEffect(() => {
        const previous = document.documentElement.style.backgroundColor;
        document.documentElement.style.backgroundColor = '#0A0807';

        return () => {
            document.documentElement.style.backgroundColor = previous;
        };
    }, []);
}

/** Who a recipe is for and about how long it takes, as two small chips. */
export function RecipeChips({ recipe }: { recipe: Recipe }) {
    return (
        <div className="flex flex-wrap items-center gap-2 text-xs font-medium">
            <span className="inline-flex items-center gap-1.5 rounded-full bg-[#FF4D1C]/15 px-2.5 py-1 text-[#FF9A5C] ring-1 ring-[#FF4D1C]/30">
                <Sprout className="size-3.5" aria-hidden="true" />
                {recipe.level}
            </span>
            <span className="inline-flex items-center gap-1.5 rounded-full bg-white/5 px-2.5 py-1 text-[#B3A69C] ring-1 ring-white/10">
                <Clock className="size-3.5" aria-hidden="true" />
                {recipe.time}
            </span>
        </div>
    );
}

/** The recipe's picture with a play mark, or a warm placeholder before its video is rendered. */
export function RecipePicture({
    recipe,
    className = '',
}: {
    recipe: Recipe;
    className?: string;
}) {
    return (
        <div
            className={`relative aspect-video overflow-hidden rounded-2xl bg-[radial-gradient(70%_80%_at_30%_20%,rgba(255,77,28,0.35),transparent_70%),#151110] ring-1 ring-white/10 ${className}`}
        >
            {recipe.poster && (
                <img
                    src={recipe.poster}
                    alt=""
                    loading="lazy"
                    className="absolute inset-0 size-full object-cover transition duration-500 group-hover:scale-[1.02]"
                />
            )}
            {recipe.video && (
                <span className="absolute inset-0 grid place-items-center">
                    <span className="grid size-16 place-items-center rounded-full bg-black/55 text-white ring-1 ring-white/20 backdrop-blur transition group-hover:scale-110 group-hover:bg-[#FF4D1C]">
                        <Play
                            className="ml-0.5 size-6 fill-current"
                            aria-hidden="true"
                        />
                    </span>
                </span>
            )}
        </div>
    );
}

/** A recipe as a card on the Recipes page; the first one is shown wide. */
export function RecipeCard({
    recipe,
    featured = false,
}: {
    recipe: Recipe;
    featured?: boolean;
}) {
    return (
        <Link
            href={show({ recipe: recipe.slug })}
            className={`group grid gap-6 rounded-3xl p-3 ring-1 ring-white/10 transition hover:bg-white/[0.03] hover:ring-[#FF4D1C]/40 focus-visible:ring-2 focus-visible:ring-[#FF9A5C] focus-visible:outline-none ${featured ? 'lg:grid-cols-[1.35fr_1fr] lg:items-center' : ''}`}
            data-test={`recipe-${recipe.slug}`}
        >
            <RecipePicture recipe={recipe} />
            <div className="space-y-4 px-3 pb-4 lg:pb-0">
                <RecipeChips recipe={recipe} />
                <h2
                    className={`font-display font-bold tracking-[-0.02em] text-balance ${featured ? 'text-3xl sm:text-4xl' : 'text-2xl'}`}
                >
                    {recipe.title}
                </h2>
                <p className="text-lg leading-relaxed text-[#B3A69C]">
                    {recipe.summary}
                </p>
                <span className="inline-flex items-center gap-1 font-semibold text-[#FF9A5C] group-hover:text-white">
                    {recipe.video ? 'Watch the recipe' : 'Read the recipe'}
                    <span aria-hidden="true">→</span>
                </span>
            </div>
        </Link>
    );
}
