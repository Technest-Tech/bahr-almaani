<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\DocumentRequest;
use App\Models\Language;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\User;
use App\Notifications\DocumentRequestedNotification;
use App\Notifications\DocumentSuppliedNotification;
use App\Notifications\RequestedDocumentArrivedNotification;
use App\Notifications\TranslatorRequestedDocumentNotification;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The translator asks for the holder's ID, and the ask goes to whoever uploaded the
 * file (2026-10-11).
 *
 * Three properties carry it: the ask reaches the right person — the client for a
 * file the client sent, the uploader in the office otherwise; the client never sees
 * an ask addressed to the office; and the answer comes back to the translator's
 * bell without naming the client.
 */
class TranslatorDocumentRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $pm;

    private User $translator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LanguageSeeder::class);
        Storage::fake('local');

        $this->pm = User::factory()->create();
        $this->pm->syncRoles(['project_manager']);

        $this->translator = User::factory()->create(['name' => 'سارة المترجمة']);
        $this->translator->syncRoles(['translator']);
    }

    private function client(): Client
    {
        return Client::create([
            'name' => 'شركة النور',
            'type' => 'company',
            'email' => 'noor@example.com',
            'password' => 'secret-passphrase',
            'created_by' => $this->pm->id,
        ]);
    }

    /** A claimed project the translator is working on. */
    private function heldProject(?Client $client = null): Project
    {
        $project = Project::create([
            'code' => 'BM-2026-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'client_id' => $client?->id,
            'title' => 'شهادة ميلاد',
            'source_language_id' => Language::where('code', 'ar')->first()->id,
            'target_language_id' => Language::where('code', 'en')->first()->id,
            'service_type' => 'certified',
            'priority' => 'normal',
            'status' => Project::STATUS_CLAIMED,
            'deadline_at' => now()->addDay(),
            'created_by' => $this->pm->id,
        ]);

        $project->assignments()->create([
            'translator_id' => $this->translator->id,
            'status' => 'active',
            'claimed_at' => now(),
        ]);

        return $project;
    }

    private function sourceFile(Project $project, array $attributes = []): ProjectFile
    {
        return $project->files()->create([
            'category' => ProjectFile::CATEGORY_SOURCE,
            'uploaded_by' => $this->pm->id,
            'original_name' => 'شهادة-ميلاد.pdf',
            'disk_path' => "projects/{$project->id}/source/".uniqid().'.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 1024,
            'count_status' => ProjectFile::COUNT_DONE,
            ...$attributes,
        ]);
    }

    private function ask(ProjectFile $file, string $note = 'محتاج البطاقة عشان تهجئة الاسم'): TestResponse
    {
        return $this->actingAs($this->translator, 'sanctum')
            ->postJson('/api/v1/portal/document-requests', [
                'project_file_id' => $file->id,
                'kind' => 'identity',
                'note' => $note,
            ]);
    }

    public function test_a_file_the_office_uploaded_sends_the_ask_to_whoever_uploaded_it(): void
    {
        Notification::fake();

        $uploader = User::factory()->create();
        $uploader->syncRoles(['project_manager']);

        $client = $this->client();
        $project = $this->heldProject($client);
        $file = $this->sourceFile($project, ['uploaded_by' => $uploader->id]);

        $this->ask($file)
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.addressed_to', 'office')
            ->assertJsonPath('data.raised_by_translator', true)
            ->assertJsonPath('data.mine', true);

        $request = DocumentRequest::sole();
        $this->assertSame($uploader->id, $request->addressed_to_user_id);
        $this->assertSame($this->translator->id, $request->requested_by);

        Notification::assertSentTo(
            $uploader,
            TranslatorRequestedDocumentNotification::class,
            fn ($n) => str_contains($n->toArray($uploader)['message'], 'محتاج البطاقة'),
        );
        // Not the project's owner, and not the client: the uploader has it in hand.
        Notification::assertNotSentTo($this->pm, TranslatorRequestedDocumentNotification::class);
        Notification::assertNotSentTo($client, DocumentRequestedNotification::class);
    }

    public function test_a_file_the_client_sent_sends_the_ask_to_the_client(): void
    {
        Notification::fake();

        $client = $this->client();
        $project = $this->heldProject($client);
        $file = $this->sourceFile($project, ['uploaded_by' => null, 'uploaded_by_client_id' => $client->id]);

        $this->ask($file)->assertCreated()->assertJsonPath('data.addressed_to', 'client');

        $this->assertNull(DocumentRequest::sole()->addressed_to_user_id);

        Notification::assertSentTo($client, DocumentRequestedNotification::class);
        // The PM hears what their client was asked for.
        Notification::assertSentTo($this->pm, TranslatorRequestedDocumentNotification::class);

        // And the client's area shows the upload box for it.
        $this->actingAs($client, 'client')
            ->getJson("/api/v1/client/projects/{$project->id}")
            ->assertOk()
            ->assertJsonPath('data.awaiting_documents', true)
            ->assertJsonCount(1, 'data.document_requests');
    }

    public function test_the_client_never_sees_an_ask_addressed_to_the_office(): void
    {
        Notification::fake();

        $client = $this->client();
        $project = $this->heldProject($client);
        $file = $this->sourceFile($project);

        $this->ask($file)->assertCreated();
        $request = DocumentRequest::sole();

        $this->actingAs($client, 'client')
            ->getJson("/api/v1/client/projects/{$project->id}")
            ->assertOk()
            ->assertJsonPath('data.awaiting_documents', false)
            ->assertJsonCount(0, 'data.document_requests');

        $this->assertFalse(
            collect($this->actingAs($client, 'client')->getJson('/api/v1/client/projects')->json('data'))
                ->firstWhere('id', $project->id)['awaiting_documents'],
        );

        // Nor can they answer it by guessing its id.
        $this->actingAs($client, 'client')
            ->post("/api/v1/client/projects/{$project->id}/files", [
                'document_request_id' => $request->id,
                'files' => [UploadedFile::fake()->image('id.jpg')],
            ])
            ->assertNotFound();
    }

    public function test_the_office_answering_brings_the_document_to_the_translator(): void
    {
        Notification::fake();

        $project = $this->heldProject($this->client());
        $file = $this->sourceFile($project);
        $this->ask($file)->assertCreated();
        $request = DocumentRequest::sole();

        $this->actingAs($this->pm, 'sanctum')
            ->post("/api/v1/projects/{$project->id}/files", [
                'category' => 'reference',
                'document_request_id' => $request->id,
                'files' => [UploadedFile::fake()->image('id-front.jpg')],
            ])
            ->assertCreated();

        $this->assertSame(DocumentRequest::STATUS_FULFILLED, $request->fresh()->status);
        Notification::assertSentTo($this->translator, RequestedDocumentArrivedNotification::class);

        $current = $this->actingAs($this->translator, 'sanctum')->getJson('/api/v1/portal/current');
        $this->assertTrue(collect($current->json('data.project.files'))->pluck('original_name')->contains('id-front.jpg'));
        $current->assertJsonPath('document_requests.0.status', 'fulfilled');
    }

    public function test_the_client_answering_tells_the_translator_without_naming_the_client(): void
    {
        Notification::fake();

        $client = $this->client();
        $project = $this->heldProject($client);
        $file = $this->sourceFile($project, ['uploaded_by' => null, 'uploaded_by_client_id' => $client->id]);
        $this->ask($file)->assertCreated();

        $this->actingAs($client, 'client')
            ->post("/api/v1/client/projects/{$project->id}/files", [
                'document_request_id' => DocumentRequest::sole()->id,
                'files' => [UploadedFile::fake()->image('id.jpg')],
            ])
            ->assertCreated();

        Notification::assertSentTo(
            $this->translator,
            RequestedDocumentArrivedNotification::class,
            fn ($n) => ! str_contains($n->toArray($this->translator)['message'], $client->name),
        );
        // The office's notice names the client, so it does not go to the translator.
        Notification::assertNotSentTo($this->translator, DocumentSuppliedNotification::class);
        Notification::assertSentTo($this->pm, DocumentSuppliedNotification::class);
    }

    public function test_the_pm_forwards_an_office_ask_to_the_client(): void
    {
        Notification::fake();

        $client = $this->client();
        $project = $this->heldProject($client);
        $file = $this->sourceFile($project);
        $this->ask($file)->assertCreated();
        $request = DocumentRequest::sole();

        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/document-requests/{$request->id}/forward", [
                'note' => 'من فضلك صورة البطاقة بالوجهين.',
            ])
            ->assertOk()
            ->assertJsonPath('data.addressed_to', 'client')
            ->assertJsonPath('data.note', 'من فضلك صورة البطاقة بالوجهين.');

        Notification::assertSentTo($client, DocumentRequestedNotification::class);

        // Same row: the client's answer still comes back to the translator.
        $this->actingAs($client, 'client')
            ->post("/api/v1/client/projects/{$project->id}/files", [
                'document_request_id' => $request->id,
                'files' => [UploadedFile::fake()->image('id.jpg')],
            ])
            ->assertCreated();

        Notification::assertSentTo($this->translator, RequestedDocumentArrivedNotification::class);

        // Forwarding twice has nothing left to do.
        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/document-requests/{$request->id}/forward")
            ->assertUnprocessable();
    }

    public function test_the_note_is_required_and_the_file_must_be_the_held_projects(): void
    {
        $project = $this->heldProject();
        $file = $this->sourceFile($project);

        $this->ask($file, '')->assertUnprocessable()->assertJsonValidationErrors('note');

        $other = Project::create([
            ...$project->only(['source_language_id', 'target_language_id', 'service_type', 'priority', 'deadline_at', 'created_by']),
            'code' => 'BM-2026-99998',
            'title' => 'مشروع آخر',
            'status' => Project::STATUS_AVAILABLE,
        ]);

        $this->ask($this->sourceFile($other))->assertUnprocessable()->assertJsonValidationErrors('project_file_id');
    }

    public function test_a_translator_holding_nothing_cannot_ask(): void
    {
        $project = $this->heldProject();
        $file = $this->sourceFile($project);
        $project->assignments()->update(['status' => 'withdrawn']);

        $this->ask($file)->assertNotFound();
    }

    public function test_the_same_ask_twice_is_refused_whoever_asked_first(): void
    {
        Notification::fake();

        $project = $this->heldProject($this->client());
        $file = $this->sourceFile($project);

        // The office already asked the client for this ID.
        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/document-requests", [
                'project_file_id' => $file->id,
                'kind' => 'identity',
            ])
            ->assertCreated();

        $this->ask($file)
            ->assertUnprocessable()
            ->assertJsonPath('message', __('projects.document_request_duplicate'));

        // And the portal shows the office's ask, so the refusal is not a surprise.
        $this->actingAs($this->translator, 'sanctum')
            ->getJson('/api/v1/portal/current')
            ->assertJsonPath('document_requests.0.addressed_to', 'client')
            ->assertJsonPath('document_requests.0.mine', false)
            ->assertJsonMissingPath('document_requests.0.requester_name');
    }

    public function test_the_translator_withdraws_only_their_own_open_ask(): void
    {
        Notification::fake();

        $project = $this->heldProject();
        $file = $this->sourceFile($project);
        $this->ask($file)->assertCreated();
        $request = DocumentRequest::sole();

        $someoneElse = User::factory()->create();
        $someoneElse->syncRoles(['translator']);

        $this->actingAs($someoneElse, 'sanctum')
            ->deleteJson("/api/v1/portal/document-requests/{$request->id}")
            ->assertNotFound();

        $this->actingAs($this->translator, 'sanctum')
            ->deleteJson("/api/v1/portal/document-requests/{$request->id}")
            ->assertOk();

        $this->assertSame(DocumentRequest::STATUS_CANCELLED, $request->fresh()->status);
    }

    public function test_the_office_sees_who_asked_and_who_was_asked(): void
    {
        Notification::fake();

        $project = $this->heldProject($this->client());
        $this->ask($this->sourceFile($project))->assertCreated();

        $this->actingAs($this->pm, 'sanctum')
            ->getJson("/api/v1/projects/{$project->id}")
            ->assertOk()
            ->assertJsonPath('data.awaiting_documents', true)
            ->assertJsonPath('data.document_requests.0.raised_by_translator', true)
            ->assertJsonPath('data.document_requests.0.requester_name', 'سارة المترجمة')
            ->assertJsonPath('data.document_requests.0.addressee_name', $this->pm->name);
    }
}
