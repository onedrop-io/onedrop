import { Link, usePage } from '@inertiajs/react';
import { FEATURES } from '@/components/home/features';
import { GitHubMark } from '@/components/home/github-mark';
import { GONE_MS, usePoppingCursor } from '@/components/home/popping-cursor';
import { ProductMenu } from '@/components/home/product-menu';
import {
    TypingWordmark,
    useTypingWordmark,
} from '@/components/home/typing-wordmark';
import { OneDropMark } from '@/components/onedrop-mark';
import { DOCUMENTATION_URL, REPOSITORY_URL } from '@/lib/links';
import { dashboard, installScript, login, pricing, register } from '@/routes';
import { index as recipes } from '@/routes/recipes';

/**
 * The marketing pages' sticky top bar: logo, Product menu, page links, Docs, GitHub,
 * and log in / sign up (or Dashboard when logged in). Self-host and GitHub only on an
 * install that exposes its source (HOME-007).
 */
export function SiteHeader({ isLoggedIn }: { isLoggedIn: boolean }) {
    const { pop, cursor } = usePoppingCursor();
    const typing = useTypingWordmark({ occasionally: true });

    /** Hovering pops the cursor (HOME-003), then the word types itself out once it's back (BRAND-001). */
    const typeOnHover = () => {
        if (typing.isTyping) {
            return;
        }

        if (pop()) {
            window.setTimeout(typing.retype, GONE_MS + 400);
        } else {
            typing.retype();
        }
    };
    const { exposeSource } = usePage().props;

    return (
        <div className="sticky top-0 z-50 border-b border-white/5 bg-[#0A0807]/70 backdrop-blur-lg">
            <header className="mx-auto flex max-w-6xl items-center gap-8 px-6 py-4">
                <Link
                    href="/"
                    aria-label="OneDrop"
                    onPointerEnter={typeOnHover}
                    className="flex items-center gap-2.5 text-xl font-medium tracking-[-0.02em]"
                >
                    <OneDropMark className="size-8 rounded-[9px] ring-1 ring-white/10" />
                    <TypingWordmark
                        typing={typing}
                        cursor={cursor}
                        cursorClassName="ml-[3px] inline-block h-1 w-3 shrink-0 bg-[#FF9F2E]"
                    />
                </Link>
                <nav className="hidden items-center gap-6 text-sm text-[#B3A69C] md:flex">
                    <ProductMenu
                        features={FEATURES}
                        exposeSource={exposeSource}
                    />
                    <a href="/#how-it-works" className="hover:text-white">
                        How it works
                    </a>
                    <Link
                        href={recipes()}
                        className="hover:text-white"
                        data-test="header-recipes"
                    >
                        Recipes
                    </Link>
                    <Link
                        href={installScript('cli')}
                        className="hover:text-white"
                        data-test="header-cli"
                    >
                        CLI
                    </Link>
                    <Link href={pricing()} className="hover:text-white">
                        Pricing
                    </Link>
                    <a href="/#desktop" className="hover:text-white">
                        Download
                    </a>
                    {exposeSource && (
                        <a href="/#install" className="hover:text-white">
                            Self-host
                        </a>
                    )}
                    <a href="/#faq" className="hover:text-white">
                        FAQ
                    </a>
                    <a href={DOCUMENTATION_URL} className="hover:text-white">
                        Docs
                    </a>
                </nav>
                <div className="ml-auto flex items-center gap-2 text-sm">
                    {exposeSource && (
                        <a
                            href={REPOSITORY_URL}
                            aria-label="OneDrop on GitHub"
                            data-test="header-github"
                            className="hidden size-9 place-items-center rounded-lg text-[#B3A69C] hover:bg-white/5 hover:text-white sm:grid"
                        >
                            <GitHubMark className="size-5" />
                        </a>
                    )}
                    {isLoggedIn ? (
                        <Link
                            href={dashboard()}
                            className="rounded-lg bg-[#F5EFEA] px-4 py-2 font-medium whitespace-nowrap text-[#0A0807] hover:bg-white"
                        >
                            Dashboard
                        </Link>
                    ) : (
                        <>
                            <Link
                                href={login()}
                                className="rounded-lg px-3 py-2 font-medium whitespace-nowrap text-[#B3A69C] hover:text-white"
                            >
                                Log in
                            </Link>
                            <Link
                                href={register()}
                                className="rounded-lg bg-[#F5EFEA] px-4 py-2 font-medium whitespace-nowrap text-[#0A0807] hover:bg-white"
                            >
                                Start building
                            </Link>
                        </>
                    )}
                </div>
            </header>
        </div>
    );
}
