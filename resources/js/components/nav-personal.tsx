import { Link, usePage } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import { HardDrive, LayoutGrid, Monitor, SquareTerminal } from 'lucide-react';
import {
    SidebarMenu,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useIsMobile } from '@/hooks/use-mobile';
import { useOrganization } from '@/hooks/use-organization';
import { cn } from '@/lib/utils';
import { index as apps } from '@/routes/apps';
import { show as computer } from '@/routes/computers';
import { index as drive } from '@/routes/drive';
import { show as shell } from '@/routes/shells';

type PersonalLink = {
    label: string;
    icon: LucideIcon;
    href: string;
    test: string;
    prefetch?: boolean;
};

/**
 * The organization's Apps (APPS-001) and the user's own Computer (CMP-001), Drive (DRIVE-001) and Shell (DRIVE-006) as a
 * quiet row of icons in the sidebar's
 * footer, above the account menu (PRJ-005), so New project stays the one obvious thing to do at the top.
 */
export function NavPersonal() {
    const organization = useOrganization();
    const currentUrl = usePage().url;
    const { state } = useSidebar();
    const isMobile = useIsMobile();
    const collapsed = state === 'collapsed' && !isMobile;

    const links: PersonalLink[] = [
        {
            label: 'Apps',
            icon: LayoutGrid,
            href: apps.url(organization.slug),
            test: 'sidebar-apps',
            prefetch: true,
        },
        ...(organization.computers
            ? [
                  {
                      label: 'Computer',
                      icon: Monitor,
                      href: computer.url(organization.slug),
                      test: 'sidebar-computer',
                  },
              ]
            : []),
        {
            label: 'Drive',
            icon: HardDrive,
            href: drive.url(organization.slug),
            test: 'sidebar-drive',
            prefetch: true,
        },
        {
            label: 'Shell',
            icon: SquareTerminal,
            href: shell.url(organization.slug),
            test: 'sidebar-shell',
        },
    ];

    return (
        <SidebarMenu
            className="flex-row gap-0.5 px-1 group-data-[collapsible=icon]:flex-col group-data-[collapsible=icon]:px-0"
            data-test="sidebar-personal"
        >
            {links.map(({ label, icon: Icon, href, test, prefetch }) => {
                const active = currentUrl.startsWith(href);

                return (
                    <SidebarMenuItem key={test}>
                        <Tooltip>
                            <TooltipTrigger asChild>
                                <Link
                                    href={href}
                                    prefetch={prefetch}
                                    aria-label={label}
                                    aria-current={active ? 'page' : undefined}
                                    data-test={test}
                                    className={cn(
                                        'flex size-8 items-center justify-center rounded-md text-muted-foreground outline-hidden hover:bg-sidebar-accent hover:text-sidebar-accent-foreground focus-visible:ring-2 focus-visible:ring-sidebar-ring [&>svg]:size-4',
                                        active &&
                                            'bg-sidebar-accent text-sidebar-accent-foreground',
                                    )}
                                >
                                    <Icon />
                                </Link>
                            </TooltipTrigger>
                            <TooltipContent side={collapsed ? 'right' : 'top'}>
                                {label}
                            </TooltipContent>
                        </Tooltip>
                    </SidebarMenuItem>
                );
            })}
        </SidebarMenu>
    );
}
