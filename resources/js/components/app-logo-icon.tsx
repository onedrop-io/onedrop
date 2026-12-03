import { usePage } from '@inertiajs/react';
import { OneDropMark } from '@/components/onedrop-mark';
import { cn } from '@/lib/utils';

/**
 * The install's mark: the logo an admin uploaded (ADMIN-001), or the OneDrop mark (BRAND-001).
 * Size it with `className`; it brings its own colors.
 */
export default function AppLogoIcon({ className }: { className?: string }) {
    const { logo } = usePage().props;

    if (logo) {
        return (
            <img
                src={logo}
                alt=""
                className={cn('object-contain', className)}
                data-test="custom-logo"
            />
        );
    }

    return <OneDropMark className={className} />;
}
