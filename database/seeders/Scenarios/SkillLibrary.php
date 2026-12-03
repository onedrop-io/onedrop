<?php

namespace Database\Seeders\Scenarios;

use App\Enums\MessageRole;
use App\Enums\SkillSource;
use App\Models\Project;
use App\Models\Skill;
use App\Models\User;
use App\Sandbox\SkillDocument;

/**
 * A support inbox with the dev user's own skills and ones Sam shared, some turned on in it (SKILL-001..003). Skills in
 * the project's repository come from the sandbox, so tests fake those.
 */
class SkillLibrary extends Scenario
{
    public function name(): string
    {
        return 'skills';
    }

    public function description(): string
    {
        return 'A project with your skills and shared ones, some turned on.';
    }

    public function projectName(): string
    {
        return 'Support Inbox';
    }

    protected function build(User $dev): Project
    {
        $sam = User::query()->where('email', 'sam@example.com')->first() ?? $dev;

        $project = Project::factory()->for($dev)->create([
            'name' => $this->projectName(),
            'prompt' => 'A shared support inbox: customer emails come in, we assign them, reply and tag them.',
            'read_at' => now(),
        ]);
        $this->sandbox($project);

        $message = $project->messages()->create(['role' => MessageRole::User, 'content' => $project->prompt]);
        $message->forceFill(['created_at' => now()->subHour(), 'updated_at' => now()->subHour()])->saveQuietly();

        $skills = [
            [$dev, 'release-notes', 'Writes release notes from the git log in our format. Use when asked for release notes or a changelog entry.', false, true],
            [$dev, 'reply-tone', 'How we write to customers: warm, short, no jargon. Use when drafting or reviewing a reply to a customer.', true, true],
            [$dev, 'migration-names', 'Names database migrations and their columns our way. Use when adding or changing a table.', false, false],
            [$sam, 'code-review', 'Reviews a change the way the team does: tests first, then naming, then everything else.', true, true],
            [$sam, 'accessibility-check', 'Checks a screen for keyboard use, contrast and labels. Use before shipping a new page.', true, false],
        ];

        foreach ($skills as [$owner, $name, $description, $shared, $on]) {
            $skill = Skill::query()->where('user_id', $owner->id)->where('name', $name)->first() ?? $owner->skills()->create([
                'name' => $name,
                'description' => $description,
                'content' => SkillDocument::compose($name, $description, '# '.str($name)->replace('-', ' ')->ucfirst()),
                'files' => [],
                'shared' => $shared,
                'source' => SkillSource::Written,
            ]);

            if ($on) {
                $project->skills()->attach($skill);
            }
        }

        return $project;
    }
}
