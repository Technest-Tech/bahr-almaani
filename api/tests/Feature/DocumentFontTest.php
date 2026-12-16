<?php

namespace Tests\Feature;

use App\Jobs\ActivateDocumentFontsJob;
use App\Models\DocumentFont;
use App\Models\User;
use App\Services\DocumentMergeService;
use App\Support\DocxTypography;
use App\Support\FileCertification;
use App\Support\FontFile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** The office uploads its own fonts (2026-12-16), and they are offered once proven. */
class DocumentFontTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('local');
        Storage::fake('fonts');
        Sleep::fake();

        $this->admin = User::factory()->create()->assignRole('admin');
    }

    public function test_a_font_is_read_from_the_file_not_its_name(): void
    {
        $this->assertSame(
            ['family' => 'Office Sans', 'postscript_name' => 'OfficeSans-Bold', 'bold' => true, 'italic' => false, 'has_arabic' => true],
            FontFile::read($this->font('Office Sans', 'OfficeSans-Bold', bold: true)),
        );
        $this->assertFalse(FontFile::read($this->font('Latin', 'Latin', arabic: false))['has_arabic']);
        $this->assertNull(FontFile::read('%PDF-1.4'));
        $this->assertNull(FontFile::read(substr($this->font('Cut', 'Cut'), 0, 90)), 'A cut-short file is refused, not guessed at.');
    }

    public function test_an_uploaded_font_is_offered_once_the_converter_draws_with_it(): void
    {
        // Two conversions before LibreOffice restarts and sees the file.
        $conversions = 0;
        Http::fake(function () use (&$conversions) {
            return Http::response(++$conversions < 3 ? '/BaseFont/BAAAAA+ArialMT' : '/BaseFont/BAAAAA+Calibri2');
        });

        $this->upload(['calibri.ttf' => $this->font('Office Calibri', 'Calibri2')])
            ->assertCreated()
            ->assertJsonPath('data.0.family', 'Office Calibri')
            ->assertJsonPath('data.0.has_arabic', true)
            ->assertJsonPath('rejected', []);

        $font = DocumentFont::sole();
        $this->assertSame(DocumentFont::STATUS_READY, $font->status);
        $this->assertSame(3, $conversions);
        Storage::disk('fonts')->assertExists($font->disk_path);

        $translator = User::factory()->create()->assignRole('translator');
        $this->assertContains('Office Calibri', $this->actingAs($translator, 'sanctum')
            ->getJson('/api/v1/document-fonts')->assertOk()->json('data'));
    }

    /** The old Calibri: its name is on the page, but Arial drew the Arabic. */
    public function test_a_font_the_converter_does_not_draw_with_is_never_offered(): void
    {
        Http::fake(['*' => Http::response('/BaseFont/BAAAAA+Calibri2 /BaseFont/CAAAAA+ArialMT')]);

        $this->upload(['calibri.ttf' => $this->font('Office Calibri', 'Calibri2')])->assertCreated();

        $this->assertSame(DocumentFont::STATUS_FAILED, DocumentFont::sole()->status);
        $this->assertNotContains('Office Calibri', DocxTypography::fonts());
    }

    public function test_a_file_that_is_not_a_font_does_not_hold_back_the_others(): void
    {
        Queue::fake();

        $this->upload(['a.ttf' => $this->font('A', 'A'), 'notes.ttf' => 'hello'])
            ->assertCreated()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('rejected', ['notes.ttf']);
        Queue::assertPushed(ActivateDocumentFontsJob::class, 1);

        $this->upload(['notes.ttf' => 'hello'])->assertStatus(422);
    }

    public function test_uploading_the_same_face_again_replaces_it(): void
    {
        Queue::fake();
        $this->upload(['a.ttf' => $this->font('A', 'A'), 'ab.ttf' => $this->font('A', 'A-Bold', bold: true)])->assertCreated();
        $old = DocumentFont::where('bold', false)->value('disk_path');

        $this->upload(['a2.ttf' => $this->font('A', 'A-2')])->assertCreated();

        $this->assertSame(2, DocumentFont::count());
        $this->assertSame('A-2', DocumentFont::where('bold', false)->value('postscript_name'));
        Storage::disk('fonts')->assertMissing($old);
        $this->assertCount(2, Storage::disk('fonts')->files());
    }

    /** «مفيش حاجة اتغيرت»: Calibri was in the list before the upload, so no name was added. */
    public function test_it_says_when_an_upload_updates_a_font_already_in_the_list(): void
    {
        Queue::fake();

        $this->upload(['c.ttf' => $this->font('Calibri', 'Calibri'), 'o.ttf' => $this->font('Office Sans', 'OfficeSans')])
            ->assertCreated()
            ->assertJsonPath('data.0.replaces_installed', true)
            ->assertJsonPath('data.1.replaces_installed', false);
    }

    /** A font confirmed in the preview and deleted since stops the merge, by name. */
    public function test_a_removed_font_is_refused_rather_than_swapped(): void
    {
        $font = DocumentFont::create([
            'family' => 'Office Calibri', 'postscript_name' => 'C', 'disk_path' => 'c.ttf',
            'original_name' => 'c.ttf', 'size_bytes' => 1, 'status' => DocumentFont::STATUS_READY,
        ]);
        $this->assertSame('Office Calibri', DocxTypography::sanitize('Office Calibri', 0)['font']);

        $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/v1/fonts/{$font->id}")->assertOk();

        $this->assertNull(DocxTypography::sanitize('Office Calibri', 0), 'Not offered to a new choice.');
        $stored = FileCertification::typography(['font' => 'Office Calibri']);
        $this->assertSame('Office Calibri', $stored['font'], 'Still there for a choice already made.');

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Office Calibri');
        app(DocumentMergeService::class)->mergeStoredFile('x.docx', 'x.docx', null, typography: $stored);
    }

    public function test_only_offered_fonts_and_sizes_are_kept(): void
    {
        $this->assertNull(DocxTypography::sanitize(null, 0));
        $this->assertNull(DocxTypography::sanitize('Comic Sans MS', null));
        $this->assertSame(['font' => 'Arial', 'font_size_delta' => 0], DocxTypography::sanitize('Arial', null));
        $this->assertSame(['font' => null, 'font_size_delta' => 8], DocxTypography::sanitize(null, '99'));
    }

    public function test_only_the_office_administration_manages_fonts(): void
    {
        foreach (['project_manager', 'translator'] as $role) {
            $user = User::factory()->create()->assignRole($role);
            $this->actingAs($user, 'sanctum')->getJson('/api/v1/fonts')->assertForbidden();
            $this->actingAs($user, 'sanctum')->postJson('/api/v1/fonts')->assertForbidden();
        }
    }

    /** @param  array<string, string>  $files  name → bytes */
    private function upload(array $files)
    {
        return $this->actingAs($this->admin, 'sanctum')->post('/api/v1/fonts', [
            'files' => array_map(
                fn (string $name, string $bytes) => UploadedFile::fake()->createWithContent($name, $bytes),
                array_keys($files),
                $files,
            ),
        ], ['Accept' => 'application/json']);
    }

    /** The smallest font FontFile can read: name, head and a one-letter cmap. */
    private function font(string $family, string $postscript, bool $bold = false, bool $arabic = true): string
    {
        $names = [1 => mb_convert_encoding($family, 'UTF-16BE'), 6 => mb_convert_encoding($postscript, 'UTF-16BE')];
        $records = $text = '';
        foreach ($names as $id => $value) {
            $records .= pack('n6', 3, 1, 0x0409, $id, strlen($value), strlen($text));
            $text .= $value;
        }
        $name = pack('n3', 0, 2, 6 + strlen($records)).$records.$text;
        $head = str_repeat("\0", 44).pack('n', $bold ? 1 : 0).str_repeat("\0", 8);

        $char = $arabic ? 0x0628 : 0x0041;
        $segments = pack('n2', $char, 0xFFFF).pack('n', 0).pack('n2', $char, 0xFFFF).pack('n2', (1 - $char) & 0xFFFF, 1).pack('n2', 0, 0);
        $cmap = pack('n2', 0, 1).pack('n2N', 3, 1, 12).pack('n7', 4, 14 + strlen($segments), 0, 4, 0, 0, 0).$segments;

        $offset = 12 + 3 * 16;
        $directory = $body = '';
        foreach (['cmap' => $cmap, 'head' => $head, 'name' => $name] as $tag => $table) {
            $directory .= $tag.pack('N3', 0, $offset + strlen($body), strlen($table));
            $body .= $table;
        }

        return "\x00\x01\x00\x00".pack('n4', 3, 0, 0, 0).$directory.$body;
    }
}
