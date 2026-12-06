import { Link, usePage } from '@inertiajs/react';
import { GitHubMark } from '@/components/home/github-mark';
import {
    TypingWordmark,
    useTypingWordmark,
} from '@/components/home/typing-wordmark';
import { OneDropMark } from '@/components/onedrop-mark';
import { DOCUMENTATION_URL, REPOSITORY_URL } from '@/lib/links';
import { installScript, pricing } from '@/routes';
import { index as recipes } from '@/routes/recipes';

/** The marketing pages' footer, whose wordmark types itself out on hover and now and then (BRAND-001); the GitHub link only on an install that exposes its source (HOME-007). */
export function SiteFooter() {
    const { exposeSource } = usePage().props;
    const typing = useTypingWordmark({ occasionally: true });

    return (
        <footer className="border-t border-[#2A2320]">
            <div className="mx-auto flex max-w-6xl flex-col gap-4 px-6 py-8 text-sm text-[#B3A69C] sm:flex-row sm:items-center">
                <span
                    onPointerEnter={typing.retype}
                    className="flex items-center gap-2 font-medium tracking-[-0.02em] text-[#F5EFEA]"
                >
                    <OneDropMark className="size-5 rounded-md ring-1 ring-white/10" />
                    <TypingWordmark
                        typing={typing}
                        cursorClassName="ml-[2px] inline-block h-[3px] w-2 bg-[#FF9F2E]"
                    />
                </span>
                <span>Vibe-code it. Ship it anywhere.</span>
                <Link
                    href={recipes()}
                    className="hover:text-white sm:ml-auto"
                    data-test="footer-recipes"
                >
                    Recipes
                </Link>
                <Link
                    href={installScript('cli')}
                    className="hover:text-white"
                    data-test="footer-cli"
                >
                    CLI
                </Link>
                <Link href={pricing()} className="hover:text-white">
                    Pricing
                </Link>
                <a href={DOCUMENTATION_URL} className="hover:text-white">
                    Docs
                </a>
                {exposeSource && (
                    <a
                        href={REPOSITORY_URL}
                        className="flex items-center gap-1.5 hover:text-white"
                    >
                        <GitHubMark className="size-4" />
                        Source on GitHub
                    </a>
                )}
            </div>
            <p className="mx-auto max-w-6xl px-6 pb-6 text-xs text-[#7D7068]">
                Planet maps by{' '}
                <a
                    href="https://www.solarsystemscope.com/textures/"
                    className="underline-offset-2 hover:text-[#B3A69C] hover:underline"
                >
                    Solar System Scope
                </a>
                , resized, under{' '}
                <a
                    href="https://creativecommons.org/licenses/by/4.0/"
                    className="underline-offset-2 hover:text-[#B3A69C] hover:underline"
                >
                    CC BY 4.0
                </a>
                . Moon maps by{' '}
                <a
                    href="https://svs.gsfc.nasa.gov/4720"
                    className="underline-offset-2 hover:text-[#B3A69C] hover:underline"
                >
                    NASA's Scientific Visualization Studio
                </a>
                . Hurricane Isabel photo by{' '}
                <a
                    href="https://science.nasa.gov/earth/earth-observatory/hurricane-isabel-12116/"
                    className="underline-offset-2 hover:text-[#B3A69C] hover:underline"
                >
                    Jeff Schmaltz, MODIS Land Rapid Response Team, NASA GSFC
                </a>
                . Apollo 11 moonwalk footage by{' '}
                <a
                    href="https://commons.wikimedia.org/wiki/File:Apollo_11_Moonwalk_Montage.webm"
                    className="underline-offset-2 hover:text-[#B3A69C] hover:underline"
                >
                    NASA
                </a>
                . Voyager and Pioneer models and the Golden Record photo by{' '}
                <a
                    href="https://science.nasa.gov/3d-resources/"
                    className="underline-offset-2 hover:text-[#B3A69C] hover:underline"
                >
                    NASA
                </a>
                ; Pioneer plaque drawing by{' '}
                <a
                    href="https://commons.wikimedia.org/wiki/File:Pioneer_plaque.svg"
                    className="underline-offset-2 hover:text-[#B3A69C] hover:underline"
                >
                    Oona Räisänen
                </a>
                , from NASA's photo. Laniakea's galaxies from the{' '}
                <a
                    href="https://doi.org/10.26093/cds/vizier.21990026"
                    className="underline-offset-2 hover:text-[#B3A69C] hover:underline"
                >
                    2MASS Redshift Survey
                </a>{' '}
                (Huchra et al. 2012), via VizieR, CDS, Strasbourg.
            </p>
        </footer>
    );
}
