<?php

namespace App\Marketing;

/**
 * The recipes on the Recipes page (RECIPE-001), in the order they're shown: the simplest first.
 */
class Recipes
{
    /**
     * @return list<Recipe>
     */
    public function all(): array
    {
        return [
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
