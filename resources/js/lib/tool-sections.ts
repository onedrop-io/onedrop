import {
    Activity,
    Clapperboard,
    CodeXml,
    Database,
    Globe,
    GitBranch,
    GitPullRequest,
    HardDrive,
    House,
    Image as ImageIcon,
    KeyRound,
    Laptop,
    TrendingUp,
    Plug,
    Rocket,
    ShieldCheck,
    Sparkles,
    ToggleRight,
    UserCog,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';

/** A section of the workspace's Tools tab (TOOL-001), also named by the agent's links to it (AGT-022). */
export type ToolSection = {
    id: string;
    label: string;
    icon: LucideIcon;
    description: string;
};

/** Grouped like Replit's Tools menu. */
export const TOOL_GROUPS: { label: string; sections: ToolSection[] }[] = [
    {
        label: 'Cloud',
        sections: [
            {
                id: 'publishing',
                label: 'Publishing',
                icon: Rocket,
                description:
                    'Share your app at its own URL, privately with your team or publicly.',
            },
            {
                id: 'domains',
                label: 'Domains',
                icon: Globe,
                description: 'Use your own domain name for the published app.',
            },
            {
                id: 'monitoring',
                label: 'Monitoring',
                icon: Activity,
                description:
                    'Requests, errors, response times and resource use for your app.',
            },
            {
                id: 'database',
                label: 'Database',
                icon: Database,
                description:
                    "Browse and edit your app's data, or run queries against it.",
            },
            {
                id: 'auth',
                label: 'Users & Auth',
                icon: UserCog,
                description:
                    'Let people sign up and sign in to your app, and see who has.',
            },
            {
                id: 'growth',
                label: 'Growth',
                icon: TrendingUp,
                description:
                    'Review opportunities to grow your app and acquire new users.',
            },
            {
                id: 'demo',
                label: 'Demo',
                icon: Clapperboard,
                description:
                    'A demo video of your app, made from its tests: pick the scenes, caption them, and render.',
            },
            {
                id: 'flags',
                label: 'Feature Flags',
                icon: ToggleRight,
                description:
                    'Turn parts of your app on or off without changing its code.',
            },
            {
                id: 'security',
                label: 'Security',
                icon: ShieldCheck,
                description: 'Check your app for common security problems.',
            },
            {
                id: 'storage',
                label: 'App Storage',
                icon: HardDrive,
                description:
                    'Host and save uploads like images, videos, and documents.',
            },
        ],
    },
    {
        label: 'Setup',
        sections: [
            {
                id: 'icon',
                label: 'App Icon',
                icon: ImageIcon,
                description:
                    'The icon in browser tabs and bookmarks, and on the project in your sidebar.',
            },
            {
                id: 'secrets',
                label: 'Secrets',
                icon: KeyRound,
                description:
                    'API keys and passwords your app uses, kept out of the code.',
            },
            {
                id: 'home',
                label: 'Home folder',
                icon: House,
                description:
                    'What of your home folder (~), sign-ins and dotfiles included, this project gets.',
            },
            {
                id: 'integrations',
                label: 'Integrations',
                icon: Plug,
                description: 'Connect services like email, payments and Slack.',
            },
            {
                id: 'git',
                label: 'Source Control',
                icon: GitBranch,
                description:
                    "Your app's changes, history and the agent's checkpoints, in their own tab.",
            },
            {
                id: 'pulls',
                label: 'Pull requests',
                icon: GitPullRequest,
                description:
                    'Pull requests on GitHub: review them, check them out as tasks, and fix their failing checks.',
            },
            {
                id: 'skills',
                label: 'Agent Skills',
                icon: Sparkles,
                description: 'Teach the agent how your team likes things done.',
            },
            {
                id: 'developer',
                label: 'Developer',
                icon: CodeXml,
                description:
                    "Networking, resources and SSH access for your app's sandbox.",
            },
            {
                id: 'computer',
                label: 'This computer',
                icon: Laptop,
                description:
                    'Its ports on your computer, your editor, your network, and running it on your computer, in the desktop app.',
            },
        ],
    },
];

export const TOOL_SECTIONS = TOOL_GROUPS.flatMap((group) => group.sections);

/** The Tools section with this id, if there is one. */
export function toolSection(id: string): ToolSection | undefined {
    return TOOL_SECTIONS.find((section) => section.id === id);
}
