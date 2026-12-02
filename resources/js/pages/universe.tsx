import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { CosmicZoomControl } from '@/components/home/cosmic-zoom-control';
import { Droppy } from '@/components/home/droppy';
import { HeroScene } from '@/components/home/hero-scene';
import { ParticleUniverse } from '@/components/home/particle-universe';
import { SiteFooter } from '@/components/home/site-footer';
import { home } from '@/routes';

/**
 * The home page's animation on its own (HOME-006): the drop, the black hole,
 * the galaxy with its cosmic zoom and close-ups, and Droppy. It's here so the
 * animation lives on whatever happens to the home page. Change it if asked,
 * but never delete this page; see REQ.md, Marketing.
 */
export default function Universe() {
    const dropRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const previousBackground =
            document.documentElement.style.backgroundColor;
        document.documentElement.style.backgroundColor = '#0A0807';

        return () => {
            document.documentElement.style.backgroundColor = previousBackground;
        };
    }, []);

    return (
        <>
            <Head title="Universe" />

            <div className="min-h-screen bg-[#0A0807] font-sans text-[#F5EFEA] antialiased [color-scheme:dark]">
                <ParticleUniverse originRef={dropRef} />

                <main
                    data-test="universe"
                    className="relative h-svh min-h-[760px] overflow-hidden"
                >
                    <HeroScene
                        centerRef={dropRef}
                        centerClassName="top-1/2 left-1/2"
                    />
                    <Link
                        href={home()}
                        className="absolute top-6 left-6 z-10 inline-flex items-center gap-1.5 rounded-full bg-[#151110]/70 px-3 py-1.5 text-sm text-[#B3A69C] ring-1 ring-[#3A302B] backdrop-blur hover:text-[#F5EFEA]"
                    >
                        <ArrowLeft className="size-4" />
                        Home
                    </Link>
                    <CosmicZoomControl className="absolute top-[calc(50%+200px)] left-1/2 z-10 hidden -translate-x-1/2 md:flex" />
                </main>

                <SiteFooter />
                <Droppy />
            </div>
        </>
    );
}
