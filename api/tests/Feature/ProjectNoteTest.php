<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Language;
use App\Models\Project;
use App\Models\ProjectNote;
use App\Models\User;
use App\Notifications\ProjectNoteNotification;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The PM's note to the translator working on the file (2026-11-25): «لو حابب يبعت ملحوظة
 * جديدة للمترجم بعد استلام الملف». It reaches the translator's bell and file card, and the
 * PM sees when it was read.
 */
class ProjectNoteTest extends TestCase
{
    use RefreshDatabase;

    private User $pm;

    private User $translator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LanguageSeeder::class);

        $this->pm = User::factory()->create()->assignRole('project_manager');
        $this->translator = User::factory()->create()->assignRole('translator');
    }

    public function test_the_pm_sends_a_note_to_the_translator_holding_the_file(): void
    {
        Notification::fake();
        $project = $this->heldProject();

        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/notes", ['body' => '  الاسم في الجواز «محمد» لا «محمود»  '])
            ->assertCreated()
            ->assertJsonPath('data.body', 'الاسم في الجواز «محمد» لا «محمود»')
            ->assertJsonPath('data.read_at', null);

        $note = ProjectNote::sole();
        $this->assertSame($project->assignments()->sole()->id, $note->assignment_id);
        $this->assertSame($this->pm->id, $note->author_id);

        Notification::assertSentTo(
            $this->translator,
            ProjectNoteNotification::class,
            fn (ProjectNoteNotification $n): bool => $n->note->is($note),
        );
    }

    /** A revision round is the translator working on it again — notes reach them too. */
    public function test_a_note_reaches_the_translator_during_a_revision(): void
    {
        Notification::fake();
        $project = $this->heldProject(Project::STATUS_REVISION_REQUESTED, Assignment::STATUS_DELIVERED);

        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/notes", ['body' => 'راجع التاريخ في الصفحة الثانية'])
            ->assertCreated();

        Notification::assertSentTo($this->translator, ProjectNoteNotification::class);
    }

    /** Before anyone claims it the instructions say it all; after delivery it is a review. */
    public function test_a_note_needs_a_translator_working_on_the_file(): void
    {
        Notification::fake();

        foreach ([Project::STATUS_AVAILABLE, Project::STATUS_DELIVERED] as $status) {
            $project = $status === Project::STATUS_AVAILABLE
                ? $this->makeProject($status)
                : $this->heldProject($status, Assignment::STATUS_DELIVERED);

            $this->actingAs($this->pm, 'sanctum')
                ->postJson("/api/v1/projects/{$project->id}/notes", ['body' => 'ملاحظة'])
                ->assertStatus(422);
        }

        $this->assertSame(0, ProjectNote::count());
        Notification::assertNothingSent();
    }

    public function test_the_translator_sees_the_notes_and_the_pm_sees_them_read(): void
    {
        Notification::fake();
        $project = $this->heldProject();

        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/notes", ['body' => 'أضف ختم الوزارة في الصفحة الأخيرة'])
            ->assertCreated();

        $this->actingAs($this->translator, 'sanctum')
            ->getJson('/api/v1/portal/current')
            ->assertOk()
            ->assertJsonPath('notes.0.body', 'أضف ختم الوزارة في الصفحة الأخيرة')
            ->assertJsonPath('notes.0.is_new', true);

        // Seen once: no longer new to them, and read for the office.
        $this->actingAs($this->translator, 'sanctum')
            ->getJson('/api/v1/portal/current')
            ->assertJsonPath('notes.0.is_new', false);

        $response = $this->actingAs($this->pm, 'sanctum')
            ->getJson("/api/v1/projects/{$project->id}/notes")
            ->assertOk()
            ->assertJsonPath('data.0.translator_name', $this->translator->name)
            ->assertJsonPath('data.0.author_name', $this->pm->name);

        $this->assertNotNull($response->json('data.0.read_at'), 'The PM sees that it was read.');
    }

    public function test_a_translator_cannot_send_or_list_the_offices_notes(): void
    {
        $project = $this->heldProject();

        $this->actingAs($this->translator, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/notes", ['body' => 'x'])
            ->assertForbidden();
        $this->actingAs($this->translator, 'sanctum')
            ->getJson("/api/v1/projects/{$project->id}/notes")
            ->assertForbidden();
    }

    public function test_an_empty_or_overlong_note_is_refused(): void
    {
        $project = $this->heldProject();

        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/notes", ['body' => ''])
            ->assertJsonValidationErrors('body');
        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/notes", ['body' => str_repeat('م', ProjectNote::MAX_LENGTH + 1)])
            ->assertJsonValidationErrors('body');
    }

    private function heldProject(string $status = Project::STATUS_CLAIMED, string $assignment = Assignment::STATUS_ACTIVE): Project
    {
        $project = $this->makeProject($status);

        $project->assignments()->create([
            'translator_id' => $this->translator->id,
            'status' => $assignment,
            'claimed_at' => now()->subHour(),
            'delivered_at' => $assignment === Assignment::STATUS_DELIVERED ? now()->subMinutes(10) : null,
        ]);

        return $project;
    }

    private function makeProject(string $status): Project
    {
        return Project::create([
            'code' => 'BM-2026-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'title' => 'جواز سفر',
            'source_language_id' => Language::where('code', 'en')->firstOrFail()->id,
            'target_language_id' => Language::where('code', 'ar')->firstOrFail()->id,
            'service_type' => 'certified',
            'priority' => 'normal',
            'status' => $status,
            'deadline_at' => now()->addDays(2),
            'created_by' => $this->pm->id,
            'published_at' => now()->subDay(),
        ]);
    }
}
