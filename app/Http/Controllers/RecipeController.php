<?php

namespace App\Http\Controllers;

use App\Marketing\Recipe;
use App\Marketing\Recipes;
use Inertia\Inertia;
use Inertia\Response;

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
     * One recipe, with its video and steps; its picture and sentence are the link preview.
     */
    public function show(Recipes $recipes, string $recipe): Response
    {
        $found = $recipes->find($recipe) ?? abort(404);

        return Inertia::render('recipes/show', [
            'recipe' => $found->toArray(),
        ])->withViewData(['meta' => array_filter([
            'title' => "{$found->title} · OneDrop recipes",
            'description' => $found->summary,
            'image' => $found->card(),
            'image_alt' => $found->title,
        ])]);
    }
}
