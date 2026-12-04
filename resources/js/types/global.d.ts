import type { RealtimeConfig } from '@/lib/realtime';
import type { Auth } from '@/types/auth';
import type {
    CurrentOrganization,
    OrganizationSummary,
} from '@/types/organizations';
import type {
    OpenProject,
    PendingStart,
    SidebarProjects,
} from '@/types/projects';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            /** The install's own logo (ADMIN-001), or null for the OneDrop mark. */
            logo: string | null;
            auth: Auth;
            /** The organization the page is in (ORG-002); null when signed out. */
            currentOrganization: CurrentOrganization | null;
            /** Every organization the user belongs to, for the switcher. */
            userOrganizations: OrganizationSummary[] | null;
            /** Organizations that verified the domain of the user's email, to join (ORG-008). */
            joinableOrganizations: OrganizationSummary[];
            /** Whether the install serves many organizations (hosted) rather than one (self-hosted). */
            multiTenant: boolean;
            /** Whether to show the GitHub links and the self-hosting pitch (HOME-007; `APP_EXPOSE_SOURCE`). */
            exposeSource: boolean;
            /** LogRocket session recording (ADMIN-008); null unless the install sets `LOGROCKET_APP_ID`. */
            logRocket: { appId: string; proxyUrl: string | null } | null;
            /** Sentry browser error reporting (ADMIN-009); null unless the install sets `SENTRY_FRONTEND_DSN`. */
            sentry: {
                dsn: string;
                environment: string;
                release: string | null;
                tracesSampleRate: number;
            } | null;
            /** The admin signed in as this user (USR-003); null when nobody is impersonating. */
            impersonator: { id: number; name: string } | null;
            sidebarOpen: boolean;
            sidebarWidth: number | null;
            sidebarProjects: SidebarProjects | null;
            /** The project the user opened (TASK-001); the sidebar shows just it on its pages. */
            openProject: OpenProject | null;
            /** Where the browser connects for live updates (LIVE-001); null when the app doesn't broadcast. */
            realtime: RealtimeConfig | null;
            /** What they picked on the home page, until the new-project page takes it (HOME-004). */
            pendingStart: PendingStart | null;
            /** Whether the sidebar offers the desktop app (DESK-005): they've a project, are in a browser, and haven't signed it in anywhere. */
            offerDesktopApp: boolean;
            /** Whether the desktop app is signed in on any computer, for "Open in the desktop app" (DESK-011). */
            desktopAppSignedIn: boolean;
            [key: string]: unknown;
        };
    }
}
