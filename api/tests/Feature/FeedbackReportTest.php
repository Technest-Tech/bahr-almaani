<?php

namespace Tests\Feature;

use App\Models\FeedbackReport;
use App\Models\User;
use App\Notifications\FeedbackReportedNotification;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Bug reports and suggestions from the floating button on every staff page. */
class FeedbackReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $translator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('local');

        $this->admin = User::factory()->create();
        $this->admin->syncRoles(['admin']);

        $this->translator = User::factory()->create();
        $this->translator->syncRoles(['translator']);
    }

    private function send(User $user, array $overrides = []): FeedbackReport
    {
        $response = $this->actingAs($user, 'sanctum')->post('/api/v1/feedback', [
            'type' => 'bug',
            'priority' => 'high',
            'title' => 'عدد الكلمات صفر',
            'description' => 'رفعت ملف PDF ولم يظهر عدد الكلمات.',
            'steps' => "1. افتح المشروع\n2. ارفع الملف",
            'expected' => 'يظهر عدد الكلمات',
            'page_url' => 'https://bahr.test/projects/5',
            'context' => json_encode([
                'path' => '/projects/5',
                'viewport' => ['width' => 1440, 'height' => 900],
                'errors' => [['message' => 'TypeError: x is undefined', 'at' => '10:01:02']],
                'requests' => [['method' => 'POST', 'path' => '/projects/5/files', 'status' => 500, 'message' => 'Server Error', 'at' => '10:01:00']],
                'trail' => [['path' => '/projects', 'at' => '10:00:00']],
            ]),
            'attachments' => [UploadedFile::fake()->image('screen.png', 800, 600)],
            ...$overrides,
        ], ['Accept' => 'application/json']);

        $response->assertCreated();

        return FeedbackReport::findOrFail($response->json('data.id'));
    }

    public function test_anyone_signed_in_reports_with_a_screenshot_and_context(): void
    {
        Notification::fake();

        $report = $this->send($this->translator);

        $this->assertSame($this->translator->id, $report->user_id);
        $this->assertSame('open', $report->status);
        $this->assertSame(1440, $report->context['viewport']['width']);
        $this->assertCount(1, $report->attachments);
        Storage::disk('local')->assertExists($report->attachments[0]['path']);

        Notification::assertSentTo($this->admin, FeedbackReportedNotification::class);
        Notification::assertNotSentTo($this->translator, FeedbackReportedNotification::class);
    }

    public function test_a_reporter_sees_only_their_own_and_the_admin_sees_all(): void
    {
        Notification::fake();
        $mine = $this->send($this->translator);
        $other = User::factory()->create();
        $other->syncRoles(['project_manager']);
        $theirs = $this->send($other);

        $this->actingAs($this->translator, 'sanctum')->getJson('/api/v1/feedback')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->id)
            ->assertJsonPath('counts.open', 1);

        $this->actingAs($this->translator, 'sanctum')->getJson("/api/v1/feedback/{$theirs->id}")->assertForbidden();
        $this->actingAs($this->translator, 'sanctum')->getJson("/api/v1/feedback/{$mine->id}/attachments/0")->assertOk();

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/feedback')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('counts.open', 2);
    }

    public function test_only_a_manager_triages_and_closing_is_stamped(): void
    {
        Notification::fake();
        $report = $this->send($this->translator);

        $this->actingAs($this->translator, 'sanctum')
            ->patchJson("/api/v1/feedback/{$report->id}", ['status' => 'resolved'])
            ->assertForbidden();

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/feedback/{$report->id}", ['status' => 'resolved', 'admin_note' => 'أُصلح في الإصدار القادم'])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.resolver.id', $this->admin->id);

        $this->assertNotNull($report->fresh()->resolved_at);

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/feedback/{$report->id}", ['status' => 'open'])
            ->assertOk()
            ->assertJsonPath('data.resolved_at', null);
    }

    public function test_export_writes_markdown_with_the_captured_context(): void
    {
        Notification::fake();
        $report = $this->send($this->translator);

        $markdown = $this->actingAs($this->admin, 'sanctum')
            ->get("/api/v1/feedback/export?ids={$report->id}")
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString("## #{$report->id} — عدد الكلمات صفر", $markdown);
        $this->assertStringContainsString('### Steps to reproduce', $markdown);
        $this->assertStringContainsString('POST /projects/5/files → 500', $markdown);
        $this->assertStringContainsString('TypeError: x is undefined', $markdown);
        $this->assertStringContainsString("/feedback/{$report->id}/attachments/0", $markdown);

        $this->actingAs($this->translator, 'sanctum')->get('/api/v1/feedback/export')->assertForbidden();

        $this->artisan('feedback:export')->assertSuccessful();
    }

    public function test_bad_input_is_refused(): void
    {
        $this->actingAs($this->translator, 'sanctum')->postJson('/api/v1/feedback', [
            'type' => 'complaint',
            'title' => '',
            'description' => '',
        ])->assertUnprocessable()->assertJsonValidationErrors(['type', 'title', 'description']);

        $this->actingAs($this->translator, 'sanctum')->post('/api/v1/feedback', [
            'type' => 'bug',
            'title' => 'x',
            'description' => 'y',
            'attachments' => [UploadedFile::fake()->create('run.exe', 10)],
        ], ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_deleting_a_report_removes_its_files(): void
    {
        Notification::fake();
        $report = $this->send($this->translator);
        $path = $report->attachments[0]['path'];

        $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/v1/feedback/{$report->id}")->assertNoContent();

        $this->assertDatabaseMissing('feedback_reports', ['id' => $report->id]);
        Storage::disk('local')->assertMissing($path);
    }
}
