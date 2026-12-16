<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Language;
use App\Models\LetterheadTemplate;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\User;
use App\Services\DocumentMergeService;
use App\Support\PlacementConfig;
use Database\Seeders\LanguageSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\Concerns\FakesDocumentConversion;
use Tests\TestCase;
use ZipArchive;

/**
 * Per-file certification (2026-11-14): each delivered document carries its own
 * letterhead, letterhead pages and seals.
 *
 * The office's round is a source and a target — «السورس بيتختم بس بالختم بدون
 * ليترهيد», while the target takes the letterhead and the seal, or the letterhead
 * alone — each on its own pages. The translator chooses per file at delivery, the PM
 * confirms or changes it at approval, and the merge certifies each file as chosen.
 */
class FileCertificationTest extends TestCase
{
    use FakesDocumentConversion, RefreshDatabase;

    private User $admin;

    private User $pm;

    private User $translator;

    private LetterheadTemplate $letterhead;

    private LetterheadTemplate $sourceSeal;

    private LetterheadTemplate $targetSeal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(LanguageSeeder::class);
        Storage::fake('local');
        $this->fakeGotenberg();

        $this->admin = User::factory()->create()->assignRole('admin');
        $this->pm = User::factory()->create()->assignRole('project_manager');
        $this->translator = User::factory()->create()->assignRole('translator');

        $this->letterhead = LetterheadTemplate::factory()->create(['created_by' => $this->admin->id]);
        $this->sourceSeal = LetterheadTemplate::factory()->stamp()->create([
            'name' => 'ختم السورس — المكتب',
            'created_by' => $this->admin->id,
        ]);
        $this->targetSeal = LetterheadTemplate::factory()->stamp()->create([
            'name' => 'ختم التارجت — المكتب',
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_the_translator_chooses_what_each_file_carries(): void
    {
        $project = $this->claimedProject();

        $this->actingAs($this->translator, 'sanctum')
            ->post('/api/v1/portal/deliver', [
                'files' => [
                    UploadedFile::fake()->create('source.pdf', 12, 'application/pdf'),
                    UploadedFile::fake()->create('target.docx', 12),
                ],
                'certification' => [
                    0 => json_encode(['letterhead_id' => null, 'stamp_ids' => [$this->sourceSeal->id]]),
                    1 => json_encode([
                        'letterhead_id' => $this->letterhead->id,
                        'letterhead_pages' => '1 - 2، 4',
                        'stamp_ids' => [$this->targetSeal->id],
                    ]),
                ],
                'stamp_placements' => [
                    0 => json_encode([$this->sourceSeal->id => ['pages' => 'all']]),
                ],
            ])
            ->assertOk();

        [$source, $target] = $project->files()
            ->where('category', ProjectFile::CATEGORY_DELIVERABLE)->orderBy('id')->get();

        $this->assertSame(
            ['letterhead_id' => null, 'letterhead_pages' => 'all', 'stamp_ids' => [$this->sourceSeal->id]],
            $source->certification,
            'The source carries its seal and no letterhead.',
        );
        $this->assertSame(
            ['letterhead_id' => $this->letterhead->id, 'letterhead_pages' => '1-2,4', 'stamp_ids' => [$this->targetSeal->id]],
            $target->certification,
            'The page list is stored in its one spelling, Arabic comma and spaces included.',
        );
        $this->assertSame([$this->sourceSeal->id => ['pages' => 'all']], $source->stamp_placements);
    }

    /** A retired seal in a stale tab is dropped — the delivery itself must land. */
    public function test_a_retired_template_in_the_translators_choice_is_dropped(): void
    {
        $project = $this->claimedProject();
        $retired = LetterheadTemplate::factory()->stamp()->inactive()->create(['created_by' => $this->admin->id]);

        $this->actingAs($this->translator, 'sanctum')
            ->post('/api/v1/portal/deliver', [
                'files' => [UploadedFile::fake()->create('target.docx', 12)],
                'certification' => [0 => json_encode([
                    'letterhead_id' => $this->sourceSeal->id, // a seal is not a letterhead
                    'stamp_ids' => [$retired->id, $this->targetSeal->id, 999999],
                ])],
            ])
            ->assertOk();

        $this->assertSame(
            ['letterhead_id' => null, 'letterhead_pages' => 'all', 'stamp_ids' => [$this->targetSeal->id]],
            $project->files()->where('category', ProjectFile::CATEGORY_DELIVERABLE)->sole()->certification,
        );
    }

    public function test_a_malformed_choice_is_dropped_and_the_delivery_still_lands(): void
    {
        $project = $this->claimedProject();

        $this->actingAs($this->translator, 'sanctum')
            ->post('/api/v1/portal/deliver', [
                'files' => [UploadedFile::fake()->create('target.docx', 12)],
                'certification' => [0 => '{not json', 5 => json_encode(['stamp_ids' => [1]])],
            ])
            ->assertOk();

        $this->assertNull($project->files()->where('category', ProjectFile::CATEGORY_DELIVERABLE)->sole()->certification);
    }

    /**
     * The point of the change: the source is merged with its seal alone and no
     * letterhead, the target with the letterhead on its own pages and its own seal.
     */
    public function test_approval_certifies_each_file_as_chosen(): void
    {
        Notification::fake();
        [$project, $source, $target] = $this->approvableRound();

        $calls = [];
        $this->mock(DocumentMergeService::class, function (MockInterface $mock) use (&$calls): void {
            $mock->shouldReceive('mergeStoredFile')->andReturnUsing(function (...$args) use (&$calls): string {
                $calls[] = $args;

                return $this->samplePdf();
            });
        });

        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/review/approve", [
                'certification' => [
                    $source->id => ['letterhead_id' => null, 'stamp_ids' => [$this->sourceSeal->id]],
                    $target->id => [
                        'letterhead_id' => $this->letterhead->id,
                        'letterhead_pages' => '1-2',
                        'stamp_ids' => [$this->targetSeal->id],
                    ],
                ],
                'stamp_placements' => [
                    $source->id => [$this->sourceSeal->id => ['pages' => 'all']],
                    $target->id => [$this->targetSeal->id => ['pages' => '2', 'anchor' => 'top-left', 'offset_x_mm' => 30, 'offset_y_mm' => 200]],
                ],
            ])
            ->assertOk();

        $this->assertSame(Project::STATUS_COMPLETED, $project->fresh()->status);
        $this->assertCount(2, $calls, 'One certified final per delivered file.');

        // mergeStoredFile(path, name, letterhead, stamps, watermark, placements, letterheadPages)
        [$sourceCall, $targetCall] = $calls;

        $this->assertNull($sourceCall[2], 'The source carries no letterhead.');
        $this->assertSame([$this->sourceSeal->id], array_map(fn ($s) => $s->id, $sourceCall[3]));
        $this->assertSame([$this->sourceSeal->id => ['pages' => 'all']], $sourceCall[5]);

        $this->assertSame($this->letterhead->id, $targetCall[2]?->id);
        $this->assertSame([$this->targetSeal->id], array_map(fn ($s) => $s->id, $targetCall[3]));
        $this->assertSame('2', $targetCall[5][$this->targetSeal->id]['pages']);
        $this->assertSame('1-2', $targetCall[6], 'The letterhead goes on the target pages only.');

        // The project carries what its files carry — the project page reads it, and it
        // keeps a template in use from being deleted.
        $project = $project->fresh();
        $this->assertSame($this->letterhead->id, $project->letterhead_id);
        $this->assertEqualsCanonicalizing(
            [$this->sourceSeal->id, $this->targetSeal->id],
            $project->stamps()->pluck('letterhead_templates.id')->all(),
        );
    }

    /** End to end through the real merge: per-file choices produce one valid final each. */
    public function test_the_real_merge_follows_each_files_choice(): void
    {
        Notification::fake();
        [$project, $source, $target] = $this->approvableRound();

        foreach ([$this->letterhead, $this->sourceSeal, $this->targetSeal] as $template) {
            Storage::disk('local')->put($template->disk_path, $this->png());
        }

        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/review/approve", [
                'certification' => [
                    $source->id => ['letterhead_id' => null, 'stamp_ids' => [$this->sourceSeal->id]],
                    $target->id => ['letterhead_id' => $this->letterhead->id, 'stamp_ids' => [$this->targetSeal->id]],
                ],
            ])
            ->assertOk();

        $finals = $project->fresh()->files()->where('category', ProjectFile::CATEGORY_FINAL)->orderBy('id')->get();

        $this->assertSame(Project::STATUS_COMPLETED, $project->fresh()->status);
        $this->assertCount(2, $finals);
        foreach ($finals as $final) {
            $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get($final->disk_path));
        }
    }

    /** A file the dialog left out must not fall back to another file's letterhead. */
    public function test_approval_refuses_a_choice_that_leaves_a_file_out(): void
    {
        [$project, $source] = $this->approvableRound();

        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/review/approve", [
                'certification' => [
                    $source->id => ['letterhead_id' => null, 'stamp_ids' => [$this->sourceSeal->id]],
                ],
            ])
            ->assertStatus(422);

        $this->assertSame(Project::STATUS_IN_REVIEW, $project->fresh()->status);
    }

    public function test_approval_refuses_pages_that_are_not_pages(): void
    {
        [$project, $source, $target] = $this->approvableRound();

        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/review/approve", [
                'certification' => [
                    $source->id => ['letterhead_id' => null, 'stamp_ids' => [$this->sourceSeal->id]],
                    $target->id => ['letterhead_id' => $this->letterhead->id, 'letterhead_pages' => 'الكل', 'stamp_ids' => []],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors("certification.{$target->id}.letterhead_pages");
    }

    /** The same seal on the source and the target is the normal case, not a duplicate. */
    public function test_the_same_seal_may_go_on_several_files(): void
    {
        Notification::fake();
        [$project, $source, $target] = $this->approvableRound();
        $this->stubMerge();

        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/review/approve", [
                'certification' => [
                    $source->id => ['letterhead_id' => null, 'stamp_ids' => [$this->targetSeal->id]],
                    $target->id => ['letterhead_id' => $this->letterhead->id, 'stamp_ids' => [$this->targetSeal->id]],
                ],
            ])
            ->assertOk();

        $this->assertSame([$this->targetSeal->id], $source->fresh()->certification['stamp_ids']);
    }

    /**
     * An approval dialog loaded before the change sends one project-wide choice. It
     * must apply to every file — a translator's per-file proposal left standing would
     * quietly overrule the PM.
     */
    public function test_an_older_dialogs_approval_clears_the_translators_choice(): void
    {
        Notification::fake();
        [$project, $source, $target] = $this->approvableRound(withTranslatorChoice: true);
        $this->stubMerge();

        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/review/approve", [
                'letterhead_id' => $this->letterhead->id,
                'stamp_ids' => [$this->targetSeal->id],
            ])
            ->assertOk();

        $this->assertNull($source->fresh()->certification);
        $this->assertNull($target->fresh()->certification);
        $this->assertSame($this->letterhead->id, $project->fresh()->letterhead_id);
    }

    /** The PM's dialog opens on the translator's choice — it has to reach the browser. */
    public function test_the_pm_receives_each_files_choice(): void
    {
        [$project, $source] = $this->approvableRound(withTranslatorChoice: true);

        $files = collect($this->actingAs($this->pm, 'sanctum')
            ->getJson("/api/v1/projects/{$project->id}")
            ->assertOk()
            ->json('data.files'))->keyBy('id');

        $this->assertSame(
            ['letterhead_id' => null, 'letterhead_pages' => 'all', 'stamp_ids' => [$this->sourceSeal->id]],
            $files[$source->id]['certification'],
        );
    }

    /**
     * A seal on page 2 only, through the real merge: moving it to page 1 must change the
     * output, so a page list that never reached the draw call would fail here.
     */
    public function test_a_seal_follows_its_page_list(): void
    {
        Storage::disk('local')->put('deliverables/two.pdf', $this->samplePdf(3));
        Storage::disk('local')->put($this->targetSeal->disk_path, $this->png());

        $merger = app(DocumentMergeService::class);
        // TCPDF writes a fresh document id and timestamp into every file, so those are
        // taken out before comparing — what is left is the pages themselves.
        $merge = fn (string $pages): string => preg_replace(
            ['/uuid:[0-9a-f-]+/', '/\/ID \[[^\]]*\]/', '/D:\d{14}[^)]*/', '/\d{4}-\d\d-\d\dT[\d:+-]+/'],
            '',
            $merger->mergeStoredFile(
                'deliverables/two.pdf', 'two.pdf', null, [$this->targetSeal], null,
                [$this->targetSeal->id => ['pages' => $pages]],
            ),
        );

        $this->assertNotSame($merge('1'), $merge('2'), 'The seal must follow its page list.');
        $this->assertSame($merge('1-3'), $merge('all'), 'Every page listed is every page.');
    }

    /**
     * «معاينة» in the PM's window: the file rendered as approval would certify it, with
     * the dialog's current choice — and nothing saved.
     */
    public function test_the_pm_previews_a_file_as_it_will_be_certified(): void
    {
        [$project, , $target] = $this->approvableRound();

        foreach ([$this->letterhead, $this->targetSeal] as $template) {
            Storage::disk('local')->put($template->disk_path, $this->png());
        }

        $response = $this->actingAs($this->pm, 'sanctum')
            ->post("/api/v1/projects/{$project->id}/files/{$target->id}/preview", [
                'certification' => json_encode([
                    'letterhead_id' => $this->letterhead->id,
                    'letterhead_pages' => '1',
                    'stamp_ids' => [$this->targetSeal->id],
                ]),
                'stamp_placements' => json_encode([$this->targetSeal->id => ['pages' => 'all']]),
            ])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertSame(Project::STATUS_IN_REVIEW, $project->fresh()->status);
        $this->assertSame(0, $project->files()->where('category', ProjectFile::CATEGORY_FINAL)->count());
        $this->assertNull($target->fresh()->certification, 'A preview saves nothing.');
    }

    public function test_the_preview_is_only_for_this_projects_deliverables(): void
    {
        [$project, $source] = $this->approvableRound();
        [$other] = $this->approvableRound();
        $body = ['certification' => json_encode(['letterhead_id' => null, 'stamp_ids' => [$this->sourceSeal->id]])];

        $this->actingAs($this->pm, 'sanctum')
            ->post("/api/v1/projects/{$other->id}/files/{$source->id}/preview", $body)
            ->assertNotFound();

        $this->actingAs($this->translator, 'sanctum')
            ->post("/api/v1/projects/{$project->id}/files/{$source->id}/preview", $body)
            ->assertForbidden();
    }

    /**
     * 2026-12-16: the font and size chosen in the preview are the ones the final comes
     * out in. Both are read off what was actually handed to the converter.
     */
    public function test_the_final_is_set_in_the_font_and_size_chosen_in_the_preview(): void
    {
        Notification::fake();
        [$project, $source, $target] = $this->approvableRound();
        $this->makeDocx($target);

        foreach ([$this->letterhead, $this->sourceSeal, $this->targetSeal] as $template) {
            Storage::disk('local')->put($template->disk_path, $this->png());
        }

        $choice = [
            'letterhead_id' => $this->letterhead->id,
            'letterhead_pages' => 'all',
            'stamp_ids' => [$this->targetSeal->id],
            'font' => 'Sakkal Majalla',
            'font_size_delta' => 2,
        ];

        $this->actingAs($this->pm, 'sanctum')
            ->post("/api/v1/projects/{$project->id}/files/{$target->id}/preview", [
                'certification' => json_encode($choice),
            ])
            ->assertOk();
        $this->actingAs($this->pm, 'sanctum')
            ->getJson("/api/v1/projects/{$project->id}/files/{$target->id}/stamp-surface?".http_build_query([
                'letterhead_id' => $this->letterhead->id,
                'font' => 'Sakkal Majalla',
                'font_size_delta' => 2,
            ]))
            ->assertOk();
        $this->actingAs($this->pm, 'sanctum')
            ->postJson("/api/v1/projects/{$project->id}/review/approve", [
                'certification' => [
                    $source->id => ['letterhead_id' => null, 'stamp_ids' => [$this->sourceSeal->id]],
                    $target->id => $choice,
                ],
            ])
            ->assertOk();

        $this->assertSame(Project::STATUS_COMPLETED, $project->fresh()->status);
        $this->assertSame($choice, $target->fresh()->certification);

        $sent = Http::recorded()->map(fn (array $pair): string => $this->documentXml($pair[0]->body()))->all();
        $this->assertCount(3, $sent, 'Preview, seal surface and final.');
        $this->assertStringContainsString('w:cs="Sakkal Majalla"', $sent[0]);
        $this->assertStringContainsString('<w:sz w:val="28"/>', $sent[0]);
        $this->assertSame([$sent[0], $sent[0], $sent[0]], $sent);
    }

    public function test_the_translators_font_and_size_reach_the_pm(): void
    {
        $project = $this->claimedProject();

        $this->actingAs($this->translator, 'sanctum')
            ->post('/api/v1/portal/deliver', [
                'files' => [UploadedFile::fake()->create('target.docx', 12), UploadedFile::fake()->create('b.docx', 12)],
                'certification' => [
                    0 => json_encode(['stamp_ids' => [], 'font' => 'Arial', 'font_size_delta' => -1]),
                    1 => json_encode(['stamp_ids' => [], 'font' => 'Papyrus', 'font_size_delta' => 0]),
                ],
            ])
            ->assertOk();

        [$first, $second] = $project->files()
            ->where('category', ProjectFile::CATEGORY_DELIVERABLE)->orderBy('id')->get();

        $this->assertSame('Arial', $first->certification['font']);
        $this->assertSame(-1, $first->certification['font_size_delta']);
        $this->assertArrayNotHasKey('font', $second->certification, 'A font the converter lacks is never kept.');
    }

    public function test_a_pdf_refuses_a_font_change_instead_of_ignoring_it(): void
    {
        [$project, , $target] = $this->approvableRound();

        $this->actingAs($this->pm, 'sanctum')
            ->post("/api/v1/projects/{$project->id}/files/{$target->id}/preview", [
                'certification' => json_encode(['stamp_ids' => [], 'font' => 'Arial']),
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('message', __('projects.typography_unsupported', ['file' => 'target.pdf']));
    }

    /** Turn a delivered fixture into a Word file with a body set in 12pt Calibri. */
    private function makeDocx(ProjectFile $file): void
    {
        $path = tempnam(sys_get_temp_dir(), 'docx-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/styles.xml', '<w:styles xmlns:w="w"></w:styles>');
        $zip->addFromString('word/document.xml', '<w:document><w:rFonts w:cs="Calibri"/><w:sz w:val="24"/></w:document>');
        $zip->close();

        Storage::disk('local')->put($file->disk_path, file_get_contents($path));
        $file->forceFill(['original_name' => 'target.docx'])->save();
        unlink($path);
    }

    /** The document.xml inside the .docx of a multipart conversion request. */
    private function documentXml(string $body): string
    {
        $path = tempnam(sys_get_temp_dir(), 'docx-');
        $end = strpos($body, "\r\n--", strpos($body, 'PK'));
        file_put_contents($path, substr($body, strpos($body, "PK\x03\x04"), $end - strpos($body, "PK\x03\x04")));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        unlink($path);

        return $xml;
    }

    public function test_page_lists_are_read_the_way_people_type_them(): void
    {
        $this->assertSame('1-3,5', PlacementConfig::pages('5, 1-3'));
        $this->assertSame('1-3,7', PlacementConfig::pages('٣-١، ٧'));
        $this->assertSame('1-4', PlacementConfig::pages('1-3,4'));
        $this->assertSame('last', PlacementConfig::pages('last'));
        $this->assertNull(PlacementConfig::pages('0'));
        $this->assertNull(PlacementConfig::pages('1-1000'));
        $this->assertNull(PlacementConfig::pages('الكل'));

        $this->assertTrue(PlacementConfig::appliesToPage('1-3,5', 5, 6));
        $this->assertFalse(PlacementConfig::appliesToPage('1-3,5', 4, 6));
        $this->assertTrue(PlacementConfig::appliesToPage('last', 6, 6));
        $this->assertFalse(PlacementConfig::appliesToPage('first', 2, 6));
    }

    private function stubMerge(): void
    {
        $this->mock(DocumentMergeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('mergeStoredFile')->andReturnUsing(fn (): string => $this->samplePdf());
        });
    }

    /** A project the translator is holding, ready to deliver. */
    private function claimedProject(): Project
    {
        $project = $this->makeProject(Project::STATUS_CLAIMED);

        $project->assignments()->create([
            'translator_id' => $this->translator->id,
            'status' => Assignment::STATUS_ACTIVE,
            'claimed_at' => now()->subHour(),
        ]);

        return $project;
    }

    /**
     * A project in review with a delivered source and target.
     *
     * @return array{0: Project, 1: ProjectFile, 2: ProjectFile}
     */
    private function approvableRound(bool $withTranslatorChoice = false): array
    {
        $project = $this->makeProject(Project::STATUS_IN_REVIEW);

        $deliver = function (string $name, ?array $certification) use ($project): ProjectFile {
            $path = "projects/{$project->id}/deliverable/{$name}";
            Storage::disk('local')->put($path, $this->samplePdf(2));

            return $project->files()->create([
                'category' => ProjectFile::CATEGORY_DELIVERABLE,
                'uploaded_by' => $this->translator->id,
                'original_name' => $name,
                'disk_path' => $path,
                'mime_type' => 'application/pdf',
                'size_bytes' => 12,
                'count_status' => ProjectFile::COUNT_NOT_APPLICABLE,
                'certification' => $certification,
            ]);
        };

        $source = $deliver('source.pdf', $withTranslatorChoice
            ? ['letterhead_id' => null, 'letterhead_pages' => 'all', 'stamp_ids' => [$this->sourceSeal->id]]
            : null);
        $target = $deliver('target.pdf', $withTranslatorChoice
            ? ['letterhead_id' => $this->letterhead->id, 'letterhead_pages' => 'all', 'stamp_ids' => [$this->targetSeal->id]]
            : null);

        $project->assignments()->create([
            'translator_id' => $this->translator->id,
            'status' => Assignment::STATUS_DELIVERED,
            'claimed_at' => now()->subHour(),
            'delivered_at' => now(),
            'work_seconds' => 3600,
        ]);

        return [$project, $source, $target];
    }

    private function makeProject(string $status): Project
    {
        return Project::create([
            'code' => 'BM-2026-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'title' => 'شهادة ميلاد',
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

    /** A small opaque square — enough for the merge to have something to draw. */
    private function png(): string
    {
        $image = imagecreatetruecolor(120, 120);
        imagefill($image, 0, 0, imagecolorallocate($image, 190, 30, 45));
        ob_start();
        imagepng($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }
}
