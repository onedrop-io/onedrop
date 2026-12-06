<?php

namespace App\Marketing;

/**
 * The recipes on the Recipes page (RECIPE-001), in the order they're shown: `onedrop up` (every worktree running on your computer) first, as everyone's
 * introduction, then the simplest first.
 */
class Recipes
{
    /**
     * @return list<Recipe>
     */
    public function all(): array
    {
        return [
            // RECIPE-011, recorded by tests/Browser/Videos/EveryWorktreeRunningTest.php. First: everyone's introduction.
            new Recipe(
                slug: 'every-worktree-running',
                title: 'Every worktree, running at its own URL',
                summary: 'Your coding agents each work in their own git worktree. One command runs each one’s whole app on your computer, at its own URL, and puts it to sleep when nobody’s using it.',
                level: 'Beginner',
                time: 'About 5 minutes',
                description: 'Claude Code, Codex and Cursor each work in their own git worktree, so they never step on each other’s code. Running their work is the hard part: every worktree needs its own app, its own database and its own ports, and starting them all by hand clashes and eats your laptop. With onedrop, every worktree gets its own copy of the whole stack, started from your main checkout’s data, at its own URL. Opening the URL wakes it, it sleeps when nobody’s looking, and your agent can run its tests there. No account, nothing leaves your computer, and when your team needs to see it, OneDrop’s cloud is one command away.',
                needs: [
                    'A git repository, with worktrees your agents work in',
                    'Docker: Docker Desktop, OrbStack, Colima or Docker Engine',
                    'A Mac, Linux or Windows computer. No account needed',
                ],
                steps: [
                    [
                        'title' => 'Install the onedrop command',
                        'body' => 'On a Mac or Linux, with Homebrew. Without it, run curl -fsSL https://onedrop.io/cli | sh. You don’t need to sign in.',
                        'code' => 'brew install onedrop-io/tap/onedrop',
                    ],
                    [
                        'title' => 'Give your agents the onedrop skill',
                        'body' => 'It teaches Claude Code, Codex and Cursor how onedrop works: how to check their work at their worktree’s URL and run its tests there. No sign-in.',
                        'code' => 'onedrop agents',
                    ],
                    [
                        'title' => 'Run it in your main checkout',
                        'body' => 'onedrop starts your app the usual way for its kind (Node, Rails, Laravel, Django, Go, Rust, Phoenix, your Docker Compose stack and more), with your Compose services first. If your app could start more than one way, or needs special steps, it says why, and your agent writes .onedrop/dev (the script that starts it) for you. Every new worktree starts as a copy of main, data included, so get main the way new worktrees should start: seeded, migrated, signed in.',
                        'code' => "onedrop up\n# ✓ main is at http://main.shop.localhost:7400\n# › Started with npm run dev (package.json's dev script)",
                    ],
                    [
                        'title' => 'Open any worktree’s URL',
                        'body' => 'Every worktree of the repository now has a URL, even those your agents make later. Opening a new one copies the main checkout’s files and data in seconds and says what it’s doing until the app answers. Stacks sleep 30 seconds after you stop using them and wake the moment you’re back.',
                        'code' => "onedrop status\n# shop\n#   ● main       running  http://main.shop.localhost:7400\n#   ● fix-cart   asleep   http://fix-cart.shop.localhost:7400",
                    ],
                    [
                        'title' => 'Let your agent check its own work',
                        'body' => 'In its worktree, your agent runs tests, migrations and scripts in its own stack.',
                        'code' => 'onedrop exec -- npm test',
                    ],
                    [
                        'title' => 'Share it on OneDrop’s cloud',
                        'body' => 'When your team needs to see a worktree, link the repository to OneDrop’s cloud. Its worktrees get addresses anyone on the project can open, from any computer or phone, and the same commands keep working.',
                        'code' => "onedrop login\nonedrop link",
                    ],
                ],
                guide: 'https://docs.onedrop.io/guides/local-worktrees',
            ),
            // RECIPE-002, recorded by tests/Browser/Videos/FirstAppTest.php.
            new Recipe(
                slug: 'first-app-with-your-ai',
                title: 'Your first app, on the AI you already pay for',
                summary: 'Turn your Claude or ChatGPT plan into a real app with a link you can send anyone. No code.',
                level: 'Beginner',
                time: 'About 10 minutes',
                description: 'You already pay for Claude or ChatGPT. In OneDrop, that same plan builds apps: you say what you want in plain words, the AI builds it while you watch, and one click puts it online for anyone to open. No coding, no servers, nothing to install.',
                needs: [
                    'A Claude Pro or Max plan, or ChatGPT Plus or Pro',
                    'A free OneDrop account',
                    'An idea, in a sentence',
                ],
                steps: [
                    [
                        'title' => 'Connect the AI you pay for',
                        'body' => 'Pick Claude or ChatGPT and choose to use your plan. You sign in to it yourself, so OneDrop never sees your password, and there are no AI credits to buy.',
                    ],
                    [
                        'title' => 'Say what you want',
                        'body' => 'Describe your app the way you’d tell a friend: “A sign-up sheet for our potluck, so we know who’s bringing what.” No tech words needed.',
                    ],
                    [
                        'title' => 'Watch it get built',
                        'body' => 'The AI plans it, builds it and checks it, telling you what it’s doing as it goes. Your app appears beside the chat, ready to click around in. Want something changed? Just ask.',
                    ],
                    [
                        'title' => 'Publish it',
                        'body' => 'Click Publish and your app gets its own link. Make it public and anyone you send it to can open it, on their phone or computer.',
                    ],
                ],
            ),
            // RECIPE-009, recorded by tests/Browser/Videos/BuildFromYourPhoneTest.php.
            new Recipe(
                slug: 'build-it-from-your-phone',
                title: 'Build it from your phone',
                summary: 'Got an idea away from your desk? Describe it on your phone, watch it get built, try it and publish it, all from the same screen.',
                level: 'Beginner',
                time: 'About 10 minutes',
                description: 'Ideas don’t wait until you’re at a computer. OneDrop works the same on your phone as on a laptop: say what you want, the AI builds it while you watch, you try it with a tap, and one more tap puts it online with a link you can send to the group chat. Nothing to install, and the project is right there when you’re back at your desk.',
                needs: [
                    'A phone with a web browser: iPhone or Android',
                    'A free OneDrop account',
                    'A Claude or ChatGPT plan, or OneDrop’s AI credits',
                ],
                steps: [
                    [
                        'title' => 'Open OneDrop on your phone',
                        'body' => 'Go to onedrop.io in your phone’s browser and sign in. Your projects are all there, the same as on your computer.',
                    ],
                    [
                        'title' => 'Say what you want',
                        'body' => 'Type your idea, or dictate it with your keyboard’s microphone: “Our Saturday pickup soccer: tap I’m in, see who’s coming, and split us into two even teams.” Then send it.',
                    ],
                    [
                        'title' => 'Watch it, then try it',
                        'body' => 'The Chat tab shows the AI planning, building and checking your app. When it’s done, tap Preview in the bar along the bottom to use it. Want a change? Tap Chat and ask.',
                    ],
                    [
                        'title' => 'Publish it',
                        'body' => 'Tap Publish at the top, choose who can open it, and tap Publish again. Copy its link and send it to the group: it opens on any phone.',
                    ],
                ],
            ),
            // RECIPE-003, recorded by tests/Browser/Videos/OpenSourceAppTest.php.
            new Recipe(
                slug: 'make-an-open-source-app-yours',
                title: 'Make an open-source app yours, and host it where you like',
                summary: 'Start from a free app someone already built, have the AI change it to fit you, and put it online on Vercel, or on Fly.io and Cloudflare.',
                level: 'Intermediate',
                time: 'About 15 minutes',
                description: 'Thousands of good apps on GitHub are free to copy and change. In OneDrop you paste one’s name, say what you’d do differently in plain words, and the AI makes the changes while you watch. Then you pick where it runs, and it stays online when you close the tab. It’s your copy: change it again whenever you like.',
                needs: [
                    'An open-source app on GitHub you like: its link, or its owner/name',
                    'A Claude or ChatGPT plan, or OneDrop’s AI credits',
                    'A free OneDrop account',
                ],
                steps: [
                    [
                        'title' => 'Pick the app',
                        'body' => 'On the new-project page, choose Something that exists, and paste the app’s GitHub link, or start typing its owner’s name and pick it from the suggestions. Check its licence allows changes (most do: MIT, Apache, GPL).',
                    ],
                    [
                        'title' => 'Say what to change',
                        'body' => 'Tell the AI what you want different, the way you’d tell a friend: “Call it Nana’s Kitchen, use warm colors, and add a Print button to each recipe.”',
                    ],
                    [
                        'title' => 'Check it in the preview',
                        'body' => 'OneDrop copies the app into your project, gets it running and makes your changes, telling you what it touched. Click around in the preview, and ask for more until it’s right.',
                    ],
                    [
                        'title' => 'Host it where you like',
                        'body' => 'Click Publish, choose Hosting, then where it runs: Vercel, or Fly.io and Cloudflare. It gets its own address and keeps running while your project sleeps. Changed it again? Click Update.',
                    ],
                ],
            ),
            // RECIPE-004, recorded by tests/Browser/Videos/LiveLinkPerTaskTest.php.
            new Recipe(
                slug: 'a-live-link-for-every-task',
                title: 'A live link for every task',
                summary: 'Start every fix and feature at once. Each runs in its own copy of your app, at its own address you can send to your team.',
                level: 'Intermediate',
                time: 'About 10 minutes',
                description: 'An AI on your laptop works on one thing at a time, in one copy of your app, and only you can see it. In OneDrop every card on your board gets its own copy of the app, with its own data, running at its own address. Start three at once, open each one\'s link to try it, send a link to a teammate, and add the one you like to the main app. Nothing collides, and it all keeps running when your laptop is closed.',
                needs: [
                    'A project in OneDrop, new or brought in from GitHub',
                    'A few things to do: features, bugs, ideas',
                    'A Claude or ChatGPT plan, or OneDrop’s AI credits',
                ],
                steps: [
                    [
                        'title' => 'Put them on the board',
                        'body' => 'Open your project’s Board and add a card for each thing to do, in a sentence: “Dark mode”, “Color-code shifts”, “Fix: swapped shifts show the old name”.',
                    ],
                    [
                        'title' => 'Start them all',
                        'body' => 'Click Start on each card. Every card gets its own copy of the app, with its own files and data, and its own AI gets to work. They run side by side, so none waits for another.',
                    ],
                    [
                        'title' => 'Open each one’s link',
                        'body' => 'Open a card to see its chat and its preview. Each preview has its own address: open it in a new tab, or send it to a teammate on the project to try on their phone. Main doesn’t change until you say so.',
                    ],
                    [
                        'title' => 'Ship the one you like',
                        'body' => 'Click Apply to Main on the task you want. Its work is merged into the main app, the AI sets up anything it needs, and the card moves to Done. Not right yet? Keep chatting in that task; the others aren’t affected.',
                    ],
                ],
            ),
            // RECIPE-010, recorded by tests/Browser/Videos/WorktreeAddressesTest.php.
            new Recipe(
                slug: 'a-live-address-for-every-worktree',
                title: 'A live address for every worktree',
                summary: 'Your coding agents already work in git worktrees. Give each one its own running copy of the app, at its own address, without running every stack on your laptop.',
                level: 'Intermediate',
                time: 'About 10 minutes',
                description: 'Claude Code, Codex and Cursor each work in their own git worktree, so they never step on each other’s code. Checking their work is the hard part: every worktree needs its own running app, its own database and its own port, on your laptop, and none of it has an address you can send anyone. With the onedrop command, every worktree gets its own copy of the whole stack in OneDrop, at its own address. Your agents’ changes reach it in a second or two, it sleeps when nobody’s looking, and your agent can run its tests there.',
                needs: [
                    'A git repository you and your agents work in',
                    'A Mac, Linux or Windows computer, a remote dev box included',
                    'A coding agent such as Claude Code, Codex or Cursor, or plain git worktree add',
                ],
                steps: [
                    [
                        'title' => 'Install the onedrop command and sign in',
                        'body' => 'Run brew install onedrop-io/tap/onedrop (or curl -fsSL https://onedrop.io/cli | sh), then onedrop login. Your browser opens on OneDrop: click Allow.',
                    ],
                    [
                        'title' => 'Link the repository',
                        'body' => 'Run onedrop link in it. Choose OneDrop’s cloud, let it keep your worktrees in sync in the background, and let it tell your coding agents about OneDrop. Nothing is written into the repository.',
                    ],
                    [
                        'title' => 'Open any worktree’s address',
                        'body' => 'Every worktree, whoever made it, gets its own address. onedrop status lists them all, and onedrop open opens the one you’re in. The first visit says Starting… while its copy is made from Main, with its data.',
                    ],
                    [
                        'title' => 'Let your agent check its own work',
                        'body' => 'Your agent knows its worktree’s address, and runs tests and migrations in its copy with onedrop exec. Each worktree is also a task on the project’s board, so a teammate can open its address too.',
                    ],
                ],
            ),
            // RECIPE-005, recorded by tests/Browser/Videos/RunOnYourComputerTest.php.
            new Recipe(
                slug: 'run-it-on-your-computer',
                title: 'Run it on your computer, with OneDrop Desktop',
                summary: 'Move a project into your own computer’s Docker with one click. Its database on localhost, your editor, your network, and nothing to pay to run it.',
                level: 'Advanced',
                time: 'About 10 minutes',
                description: 'OneDrop runs your projects in the cloud, but some work belongs on your own computer: a database you want to open in your own tools, a server only your network can reach, or a project you’d rather not pay to run. The OneDrop desktop app moves a project into your computer’s Docker with one click, files and tasks included. The agent, the preview and the Shell work as before, and teammates still open the preview through OneDrop.',
                needs: [
                    'The OneDrop desktop app, for macOS, Windows or Linux',
                    'Docker on your computer: Docker Desktop, OrbStack, Colima or Docker Engine',
                    'A project in OneDrop that you own',
                ],
                steps: [
                    [
                        'title' => 'Open the project in the desktop app',
                        'body' => 'Install the OneDrop desktop app and sign in with your browser. Your projects are all there, the same as on the web.',
                    ],
                    [
                        'title' => 'Run it on this computer',
                        'body' => 'Open Tools, then This computer, and click Run it on this computer. The app checks for Docker, downloads the sandbox image the first time, and moves the project over with its files and tasks.',
                    ],
                    [
                        'title' => 'Use it with your own tools',
                        'body' => 'Under Ports on this computer, click Postgres (or any port) to reach it at localhost, then open it in TablePlus, DBeaver or psql. Click Open in VS Code or Cursor to edit its files directly.',
                    ],
                    [
                        'title' => 'Reach your network',
                        'body' => 'On your computer, the project reaches whatever your computer can: an intranet, a database behind your VPN, a service on your own localhost. It works while the app is open, sleeps when you’re not using it, and costs nothing to run. Move it back to the cloud whenever you like.',
                    ],
                ],
            ),
            // RECIPE-006, recorded by tests/Browser/Videos/OwnAccountsTest.php.
            new Recipe(
                slug: 'your-apps-on-your-own-accounts',
                title: 'Your apps, on your own accounts',
                summary: 'Connect your team’s hosting accounts once. Then one click puts each part of an app where it fits, hooked up and billed to you.',
                level: 'Intermediate',
                time: 'About 10 minutes',
                description: 'Most apps are more than one thing: the app itself, somewhere to keep its data, somewhere for photos and files, something to send reminders. Your team connects its own hosting accounts once. After that, anyone can click Publish, and OneDrop puts each part of the app in the account that suits it and hooks them all up. The apps run on your accounts, and the bills come to you.',
                needs: [
                    'An app in OneDrop you’d like to put online',
                    'Your team’s accounts with the hosting providers you use: Fly.io, Cloudflare, Neon, Upstash or Vercel',
                    'To be an owner or admin of your organization in OneDrop, to connect them',
                ],
                steps: [
                    [
                        'title' => 'Connect your accounts, once',
                        'body' => 'In Settings, open Hosting accounts, click Connect beside each provider your team uses, and paste its key. Connect one or all of them; anything you don’t connect uses OneDrop’s.',
                    ],
                    [
                        'title' => 'Build your app as usual',
                        'body' => 'Ask for what you need in plain words: “customers book a slot, upload a photo of their dog, and get a reminder the day before.” You don’t have to say where anything goes.',
                    ],
                    [
                        'title' => 'Click Publish',
                        'body' => 'Choose Hosting and click Publish. OneDrop works out what your app is made of and puts each part where it fits: the app on Fly.io, its data on Neon, reminders on Upstash, photos on Cloudflare. It hooks them together and checks the app starts before it goes live.',
                    ],
                    [
                        'title' => 'See what went where',
                        'body' => 'Click Manage hosting to see each part, the provider it’s on, and that it’s in your account. Change the app later and click Update: everything stays where it is, data included.',
                    ],
                ],
            ),
            // RECIPE-007, recorded by tests/Browser/Videos/ShareFromYourComputerTest.php.
            new Recipe(
                slug: 'share-it-from-your-computer',
                title: 'Share it from your computer, no hosting needed',
                summary: 'Your app already runs on your computer. Publish it through Tailscale and your team opens it at its own address, with nothing to host and nothing to pay.',
                level: 'Advanced',
                time: 'About 5 minutes',
                description: 'Once a project runs on your computer with the OneDrop desktop app, you don’t need hosting to share it. Publish it through Tailscale and it gets its own https address: private to your team’s tailnet, or open to anyone with the link. It runs on your computer the whole time, so there’s no server to set up and no bill. You approve it in Tailscale once, and it keeps its address from then on.',
                needs: [
                    'A project running on your computer with the OneDrop desktop app (see Run it on your computer)',
                    'A Tailscale account; the free plan is enough',
                    'For links anyone can open: Funnel turned on for your tailnet',
                ],
                steps: [
                    [
                        'title' => 'Open the project on your computer',
                        'body' => 'Open a project you’ve moved to your computer. It works as before: the agent, the preview and the Shell.',
                    ],
                    [
                        'title' => 'Click Publish',
                        'body' => 'Choose who can open it: Private, for people on your team’s tailnet, or Public, for anyone with the link. Then click Publish.',
                    ],
                    [
                        'title' => 'Approve it in Tailscale, once',
                        'body' => 'Click Approve in Tailscale and sign in. The panel updates by itself, and the app is live at its ts.net address. You only do this once per project.',
                    ],
                    [
                        'title' => 'Send your team the link',
                        'body' => 'Copy the address and share it. Keep your computer on and awake while people use it; when the project wakes after a break, it comes back at the same address.',
                    ],
                ],
            ),
            // RECIPE-008, recorded by tests/Browser/Videos/BuiltInToolsTest.php.
            new Recipe(
                slug: 'everything-your-app-needs',
                title: 'Everything your app needs, already built in',
                summary: 'Your own domain, visitor numbers, your data, your customers’ accounts, switches for new features and a place for photos. Every app has them, in Tools.',
                level: 'Beginner',
                time: 'About 5 minutes',
                description: 'A real app needs more than its pages: an address of its own, a way to see who visits, its data, its customers’ accounts, a way to try new features, and somewhere to keep photos and files. In OneDrop every app already has them, in the Tools tab beside the chat. There’s nothing more to sign up for and no keys to copy around.',
                needs: [
                    'An app in OneDrop',
                    'For your own domain: a domain name, and access to its DNS settings',
                ],
                steps: [
                    [
                        'title' => 'Open Tools',
                        'body' => 'Open your app and click the Tools tab beside the chat. Everything below is in its list.',
                    ],
                    [
                        'title' => 'Give it your own domain',
                        'body' => 'In Domains, type your domain and click Add, then add the record it shows at your domain’s provider. It turns Active by itself, with HTTPS.',
                    ],
                    [
                        'title' => 'See who visits, and look at your data',
                        'body' => 'Monitoring shows visits, errors and how busy the app is. Database shows each table like a spreadsheet: look, edit, add rows or ask for a query.',
                    ],
                    [
                        'title' => 'Look after your customers',
                        'body' => 'Users & Auth lists who signed up and when they last signed in. Reset a password, turn an account off or sign in as someone to see what they see.',
                    ],
                    [
                        'title' => 'Turn features on, and keep your files',
                        'body' => 'Feature Flags switches a feature on or off without changing the app. App Storage holds its photos and files in folders you can upload to and browse.',
                    ],
                ],
            ),
        ];
    }

    /**
     * The recipe with the given slug, or null.
     */
    public function find(string $slug): ?Recipe
    {
        return collect($this->all())->first(fn (Recipe $recipe) => $recipe->slug === $slug);
    }
}
