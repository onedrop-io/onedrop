import { usePage } from '@inertiajs/react';

import AppLogoIcon from '@/components/app-logo-icon';
import { cn } from '@/lib/utils';

/** The mark, then the name with the same amber cursor, which blinks while hovered (BRAND-001). */
export default function AppLogo() {
    const { name, logo } = usePage().props;

    return (
        <>
            {/* Wrapped: the sidebar button shrinks an svg that is its direct child to 16px. */}
            <span
                className={cn(
                    'flex size-8 shrink-0 overflow-hidden',
                    logo
                        ? 'rounded-md'
                        : 'rounded-[9px] shadow-[0_1px_2px_rgb(0_0_0/0.2)]',
                )}
            >
                <AppLogoIcon className="size-full" />
            </span>
            <div className="group/logo ml-1.5 flex flex-1 items-baseline text-left">
                <span className="truncate text-[17px] leading-none font-medium tracking-[-0.02em] lowercase">
                    {name}
                </span>
                <span
                    aria-hidden
                    className="ml-[3px] inline-block h-[3px] w-[9px] shrink-0 bg-[#FF9F2E] group-hover/logo:motion-safe:animate-cursor-blink"
                />
            </div>
        </>
    );
}
