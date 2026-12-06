<?php

use App\Enums\MessageRole;
use App\Models\AgentConnection;
use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->user = User::where('email', 'dev@example.com')->sole();
    AgentConnection::factory()->for($this->user)->create();
    $this->project = Project::factory()->for($this->user)->create();
    Sandbox::factory()->for($this->project)->create(['preview_url' => null]);
});

test('agent replies render as markdown with highlighted code and user messages stay plain', function () {
    $this->project->messages()->create(['role' => MessageRole::User, 'content' => 'make it **bold**']);
    $this->project->messages()->create([
        'role' => MessageRole::Assistant,
        'content' => "## Done\n\nI added **tags** and [docs](https://example.com).\n\n- `npm run dev`\n- <b>raw</b>\n\n```php\necho 'hi';\n```",
    ]);

    $this->actingAs($this->user);

    visit("/projects/{$this->project->id}")
        ->assertSeeIn('[data-test="message-assistant"] h2', 'Done')
        ->assertSeeIn('[data-test="message-assistant"] strong', 'tags')
        ->assertAttribute('[data-test="message-assistant"] a', 'target', '_blank')
        ->assertSeeIn('[data-test="message-assistant"] li code', 'npm run dev')
        ->assertSeeIn('[data-test="message-assistant"] pre', "echo 'hi';")
        ->assertSeeIn('[data-test="message-assistant"] pre .tok-string', "'hi'")
        ->assertSeeIn('@message-assistant', '<b>raw</b>')
        ->assertSeeIn('@message-user', 'make it **bold**')
        ->assertNoJavaScriptErrors();
})->group('AGT-005');

test('a mermaid block in an agent reply is drawn as a diagram', function () {
    $this->project->messages()->create([
        'role' => MessageRole::Assistant,
        'content' => "Here's how they relate:\n\n```mermaid\nflowchart LR\n  users --> posts\n```",
    ]);

    $this->actingAs($this->user);

    visit("/projects/{$this->project->id}")
        ->assertPresent('[data-test="message-assistant"] [data-streamdown="mermaid"] svg')
        ->assertSeeIn('[data-test="message-assistant"] [data-streamdown="mermaid"]', 'posts')
        ->assertNoJavaScriptErrors();
})->group('AGT-005');

test('a link to a Tools section in an agent reply is a button that opens it next to the chat', function () {
    $this->project->messages()->create([
        'role' => MessageRole::Assistant,
        'content' => 'You have a `users` table. See it in the [Database](#tool=database) tool.',
    ]);

    $this->actingAs($this->user);

    visit("/projects/{$this->project->id}")
        ->assertPresent('[data-test="message-assistant"] button[data-tool="database"] svg')
        ->assertSeeIn('[data-test="message-assistant"] button[data-tool="database"]', 'Database')
        ->click('[data-test="message-assistant"] button[data-tool="database"]')
        ->assertQueryStringHas('tool', 'database')
        ->assertNoJavaScriptErrors();
})->group('AGT-022');

test('a diagram in an agent reply opens full screen when tapped', function () {
    $this->project->messages()->create([
        'role' => MessageRole::Assistant,
        'content' => "```mermaid\nflowchart LR\n  users --> posts\n```",
    ]);

    $this->actingAs($this->user);

    visit("/projects/{$this->project->id}")
        ->on()->mobile()
        ->assertSeeIn('[data-test="chat-diagram"] [data-streamdown="mermaid"]', 'posts')
        ->click('@chat-diagram')
        ->assertSeeIn('@chat-diagram-full-screen', 'posts')
        ->assertPresent('[data-test="chat-diagram-full-screen"] svg[id^="mermaid"]')
        ->assertNoJavaScriptErrors();
})->group('AGT-005');

test('a full-screen diagram zooms in on a double tap and moves with one finger', function () {
    $this->project->messages()->create([
        'role' => MessageRole::Assistant,
        'content' => "```mermaid\nflowchart LR\n  users --> posts\n```",
    ]);

    $this->actingAs($this->user);

    $page = visit("/projects/{$this->project->id}")
        ->on()->mobile()
        ->assertSeeIn('[data-test="chat-diagram"] [data-streamdown="mermaid"]', 'posts')
        ->click('@chat-diagram')
        ->assertSeeIn('@chat-diagram-full-screen', 'posts');

    // One finger, as touch events arrive: two quick taps, then a drag.
    $transform = fn (): string => $page->script(<<<'JS'
        () => document.querySelector('[data-test="pan-zoom-content"]').style.transform
    JS);
    $finger = fn (string $type, int $x, int $y) => $page->script(<<<JS
        () => document.querySelector('[data-test="pan-zoom"]').dispatchEvent(new PointerEvent('{$type}', {
            bubbles: true, pointerId: 1, pointerType: 'touch', isPrimary: true, clientX: {$x}, clientY: {$y},
        }))
    JS);

    $finger('pointerdown', 150, 300);
    $finger('pointerup', 150, 300);
    $finger('pointerdown', 150, 300);
    $finger('pointerup', 150, 300);

    $zoomed = $transform();

    expect($zoomed)->toContain('scale(2.5)');

    $finger('pointerdown', 150, 300);
    $finger('pointermove', 100, 250);
    $finger('pointerup', 100, 250);

    // The diagram followed the finger: 50px left and up.
    preg_match('/translate\(([-\d.]+)px, ([-\d.]+)px\)/', $zoomed, $before);
    preg_match('/translate\(([-\d.]+)px, ([-\d.]+)px\)/', $transform(), $after);

    expect(round($after[1] - $before[1]))->toEqual(-50)
        ->and(round($after[2] - $before[2]))->toEqual(-50);
})->group('AGT-005');
