<?php

namespace App\Http\Controllers;

use App\Marketing\Recipe;
use App\Marketing\Recipes;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class RecipeController extends Controller
{
    /**
     * The Recipes page: what OneDrop can do, one recipe at a time (RECIPE-001).
     */
    public function index(Recipes $recipes): Response
    {
        return Inertia::render('recipes/index', [
            'recipes' => array_map(fn (Recipe $recipe) => $recipe->toArray(), $recipes->all()),
        ]);
    }

    /**
     * One recipe, with its video and steps; its picture and sentence are the link preview. With a language
     * (`/recipes/<slug>/fr`, VIDEO-002) it opens on the video in that language, and the preview is that video's card.
     */
    public function show(Request $request, Recipes $recipes, string $recipe, ?string $language = null): SymfonyResponse
    {
        $found = $recipes->find($recipe) ?? abort(404);

        if ($language === 'en') {
            return to_route('recipes.show', $found->slug, 301);
        }

        $version = $language === null ? null : (collect($found->videos())->firstWhere('code', $language) ?? abort(404));

        // Its own address plays the video in the browser's language when there is one (English is first, so it wins
        // ties and is the fallback); the link preview stays English, as crawlers ask for it.
        $codes = array_column($found->videos(), 'code') ?: ['en'];
        $playing = $version['code'] ?? $request->getPreferredLanguage($codes) ?? 'en';

        $page = Inertia::render('recipes/show', [
            'recipe' => $found->toArray(),
            'language' => $playing,
        ])->withViewData(['meta' => array_filter([
            'title' => ($version['title'] ?? $found->title).' · OneDrop recipes',
            'description' => $found->summary,
            'image' => $version['card'] ?? $found->card(),
            'image_alt' => $version['title'] ?? $found->title,
        ])]);

        // So a cache never hands one visitor's language to another.
        return $page->toResponse($request)->setVary('Accept-Language', false);
    }
}
