<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\DocumentFontResource;
use App\Jobs\ActivateDocumentFontsJob;
use App\Models\DocumentFont;
use App\Support\DocxTypography;
use App\Support\FontFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The office's own fonts («تضيفلي خانة اقدر ارفع بيها انا الخطوط و تتضاف»، 2026-12-16).
 *
 * Their documents are typed in Windows fonts the server cannot ship — above all the
 * Windows Calibri, whose Arabic no public copy has. A file uploaded here lands on the
 * disk the converter mounts, so it draws every document that names it, whether or not
 * anyone picks it in the preview.
 */
class DocumentFontController extends Controller
{
    private const MAX_FILES = 20;

    private const MAX_FILE_KB = 30720; // 30 MB — a large CJK font; Calibri is under 2

    public function index(): AnonymousResourceCollection
    {
        return DocumentFontResource::collection(
            DocumentFont::query()->with('uploader:id,name')->orderBy('family')->orderBy('bold')->orderBy('italic')->get(),
        );
    }

    /** The names the preview offers — translators read it too, so names only. */
    public function names(): JsonResponse
    {
        return response()->json(['data' => DocxTypography::fonts()]);
    }

    /**
     * Several at once, because one family is up to four files. A file that is not a
     * font is named in `rejected` and does not hold back the ones that are.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:'.self::MAX_FILES],
            'files.*' => ['file', 'max:'.self::MAX_FILE_KB],
        ]);

        $stored = [];
        $rejected = [];

        foreach ($request->file('files') as $upload) {
            $font = $this->add($upload, $request->user()->id);

            if ($font === null) {
                $rejected[] = $upload->getClientOriginalName();
            } else {
                $stored[$font->id] = $font;
            }
        }

        abort_if($stored === [], 422, __('letterheads.not_a_font', ['files' => implode('، ', $rejected)]));

        ActivateDocumentFontsJob::dispatch();

        return DocumentFontResource::collection(array_values($stored))
            ->additional(['rejected' => $rejected])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Documents that name this font go back to the installed one, or a stand-in. A file
     * whose preview was confirmed in it is refused at the merge rather than swapped —
     * see DocumentMergeService::convert().
     */
    public function destroy(DocumentFont $font): JsonResponse
    {
        $font->delete();
        Storage::disk(DocumentFont::DISK)->delete($font->disk_path);

        return response()->json(['message' => 'ok']);
    }

    private function add(UploadedFile $upload, int $userId): ?DocumentFont
    {
        $bytes = (string) file_get_contents($upload->getRealPath());
        $details = FontFile::read($bytes);

        if ($details === null) {
            return null;
        }

        // A name of our own every time: the converter may be reading the old file, and
        // a client's file name has no business in a path.
        $path = Str::uuid().(str_starts_with($bytes, 'OTTO') ? '.otf' : '.ttf');
        Storage::disk(DocumentFont::DISK)->put($path, $bytes);

        $face = ['family' => $details['family'], 'bold' => $details['bold'], 'italic' => $details['italic']];
        $previous = DocumentFont::query()->where($face)->value('disk_path');

        $font = DocumentFont::query()->updateOrCreate($face, [
            ...$details,
            'disk_path' => $path,
            'original_name' => $upload->getClientOriginalName(),
            'size_bytes' => strlen($bytes),
            'status' => DocumentFont::STATUS_PENDING,
            'uploaded_by' => $userId,
        ]);

        if ($previous !== null) {
            Storage::disk(DocumentFont::DISK)->delete($previous);
        }

        return $font;
    }
}
