<?php

namespace App\Http\Controllers;

use App\Models\RkaPlatform\Book;
use App\Services\RkaPlatform\{BookExportService, TenantAccess};
use Illuminate\Http\Request;

class RkaPlatformExportController extends Controller
{
    public function __invoke(Request $request, Book $book, string $format,
        TenantAccess $access, BookExportService $export)
    {
        abort_unless(in_array($format, ['pdf','docx','xlsx'], true), 404);
        $access->requireRole($book->organization_id, (int)$request->user()->id,
            // Question reviewer membership alone does not authorize full-book exports.
            ['owner','admin','editor','publisher']);
        if ($request->boolean('preview')) {
            abort_unless($book->status === 'draft' && $book->kind === 'planning', 404);
            try {
                return $export->exportDraft($book, (int)$request->user()->id, $format);
            } catch (\Illuminate\Validation\ValidationException $e) {
                abort(422, collect($e->errors())->flatten()->first() ?? 'Periksa sumber data draf.');
            }
        }
        abort_unless($book->status === 'published', 404);
        return $export->export($book, $format);
    }
}
