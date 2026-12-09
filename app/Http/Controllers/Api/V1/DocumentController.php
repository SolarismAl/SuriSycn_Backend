<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DocumentController extends BaseApiController
{
    private const MAX_FILE_BYTES = 10485760; // 10 MB

    private const ALLOWED_MIME_TYPES = [
        'application/pdf' => ['pdf'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/gif' => ['gif'],
        'image/webp' => ['webp'],
        'text/plain' => ['txt'],
        'text/csv' => ['csv'],
        'application/csv' => ['csv'],
        'application/msword' => ['doc'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
        'application/vnd.ms-excel' => ['xls'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
        'application/vnd.ms-powerpoint' => ['ppt'],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['pptx'],
    ];

    /**
     * Explicit container/text MIME signatures that finfo may report for valid Office/CSV files.
     */
    private const CONTAINER_MIME_EQUIVALENTS = [
        'application/zip' => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ],
        'application/vnd.ms-office' => [
            'application/msword',
            'application/vnd.ms-excel',
            'application/vnd.ms-powerpoint',
        ],
        'application/x-ole-storage' => [
            'application/msword',
            'application/vnd.ms-excel',
            'application/vnd.ms-powerpoint',
        ],
        'application/cdfv2' => [
            'application/msword',
            'application/vnd.ms-excel',
            'application/vnd.ms-powerpoint',
        ],
        'text/plain' => [
            'text/plain',
            'text/csv',
            'application/csv',
        ],
    ];

    private function resolveValidatedMime(string $decoded, string $declaredMime): ?string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $rawDetected = strtolower((string) $finfo->buffer($decoded));
        $detectedMime = trim(explode(';', $rawDetected)[0]);

        if (isset(self::CONTAINER_MIME_EQUIVALENTS[$detectedMime])) {
            if (in_array($declaredMime, self::CONTAINER_MIME_EQUIVALENTS[$detectedMime], true)) {
                return $declaredMime;
            }
        }

        if (isset(self::ALLOWED_MIME_TYPES[$detectedMime])) {
            return $detectedMime;
        }

        return null;
    }

    private function sanitizeFilename(string $name, string $fallback = 'document'): string
    {
        $clean = basename(str_replace(['\\', "\0"], ['/', ''], $name));
        $clean = preg_replace('/[^\w.\- ]+/', '_', $clean) ?: $fallback;

        return Str::limit(trim($clean, ' .'), 200, '') ?: $fallback;
    }

    private function canAccessDocument($user, Document $doc): bool
    {
        return $user->isAdmin() || $user->isManager() || $doc->owner_id === $user->id;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $parentId = $request->query('parent_id');
        $query = Document::with('owner')->orderBy('type', 'desc')->orderBy('name', 'asc');

        if (! ($user->isAdmin() || $user->isManager())) {
            $query->where('owner_id', $user->id);
        }

        if ($parentId) {
            $parent = Document::findOrFail($parentId);
            if (! $this->canAccessDocument($user, $parent)) {
                return $this->errorResponse('Unauthorized to view this folder.', 403);
            }
            $query->where('parent_id', $parentId);
        } else {
            $query->whereNull('parent_id');
        }

        $documents = $query->get()->map(function ($doc) {
            $data = $doc->toArray();
            if ($doc->file_path) {
                $data['url'] = '/documents/' . $doc->id . '/download';
            }
            return $data;
        });

        return $this->successResponse($documents, 'Documents retrieved');
    }

    public function show(Request $request, string $id)
    {
        $doc = Document::with('owner')->findOrFail($id);
        if (! $this->canAccessDocument($request->user(), $doc)) {
            return $this->errorResponse('Unauthorized to view this document.', 403);
        }

        $data = $doc->toArray();
        if ($doc->file_path) {
            $data['url'] = '/documents/' . $doc->id . '/download';
        }

        return $this->successResponse($data, 'Document retrieved');
    }

    public function download(Request $request, string $id)
    {
        $doc = Document::findOrFail($id);
        if (! $this->canAccessDocument($request->user(), $doc)) {
            return $this->errorResponse('Unauthorized to download this document.', 403);
        }

        if ($doc->type === 'folder' || ! $doc->file_path) {
            return $this->errorResponse('Requested item is not a downloadable file.', 400);
        }

        $safeDownloadName = $this->sanitizeFilename((string) $doc->name);
        $downloadHeaders = ['X-Content-Type-Options' => 'nosniff'];

        if (Storage::disk('local')->exists($doc->file_path)) {
            return Storage::disk('local')->download($doc->file_path, $safeDownloadName, $downloadHeaders);
        }

        // Backward compatibility for files previously stored on the public disk
        if (Storage::disk('public')->exists($doc->file_path)) {
            return Storage::disk('public')->download($doc->file_path, $safeDownloadName, $downloadHeaders);
        }

        return $this->errorResponse('File not found on storage.', 404);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $isFolder = filter_var($request->input('is_folder'), FILTER_VALIDATE_BOOLEAN);
        $parentId = $request->input('parent_id');

        if ($parentId) {
            $parent = Document::findOrFail($parentId);
            if ($parent->type !== 'folder') {
                return $this->errorResponse('Parent must be a folder.', 422);
            }
            if (! $this->canAccessDocument($user, $parent)) {
                return $this->errorResponse('Unauthorized to add items to this folder.', 403);
            }
        }

        if ($isFolder) {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'parent_id' => 'nullable|uuid|exists:documents,id',
            ]);
            $doc = Document::create([
                'name' => trim($validated['name']),
                'type' => 'folder',
                'parent_id' => $parentId,
                'owner_id' => $user->id,
            ]);
            $doc->load('owner');
            return $this->successResponse($doc, 'Folder created', 201);
        }

        if ($request->has('file_data')) {
            $validated = $request->validate([
                'file_name' => 'required|string|max:255',
                'file_data' => 'required|string',
                'parent_id' => 'nullable|uuid|exists:documents,id',
            ]);

            $base64Data = $validated['file_data'];
            if (! preg_match('/^data:([a-zA-Z0-9.+_-]+\/[a-zA-Z0-9.+_-]+);base64,(.+)$/s', $base64Data, $matches)) {
                return $this->errorResponse('Invalid file data URI format.', 422);
            }

            $declaredMime = strtolower($matches[1]);
            $decoded = base64_decode($matches[2], true);

            if ($decoded === false || $decoded === '') {
                return $this->errorResponse('Invalid or empty base64 file payload.', 422);
            }

            $actualSize = strlen($decoded);
            if ($actualSize > self::MAX_FILE_BYTES) {
                return $this->errorResponse('File size exceeds the 10MB maximum limit.', 422);
            }

            $mime = $this->resolveValidatedMime($decoded, $declaredMime);

            if ($mime === null || ! isset(self::ALLOWED_MIME_TYPES[$mime])) {
                return $this->errorResponse('Unsupported or disallowed file type.', 422);
            }

            $rawName = $this->sanitizeFilename($validated['file_name']);
            $extension = strtolower(pathinfo($rawName, PATHINFO_EXTENSION));
            $allowedExtensions = self::ALLOWED_MIME_TYPES[$mime];
            if (! $extension || ! in_array($extension, $allowedExtensions, true)) {
                $extension = $allowedExtensions[0];
            }

            $baseName = pathinfo($rawName, PATHINFO_FILENAME) ?: 'document';
            $displayName = Str::limit($baseName, 200, '') . '.' . $extension;

            $docType = 'other';
            if ($mime === 'application/pdf') {
                $docType = 'pdf';
            } elseif (str_starts_with($mime, 'image/')) {
                $docType = 'image';
            } elseif (str_contains($mime, 'spreadsheet') || str_contains($mime, 'excel') || str_contains($mime, 'csv')) {
                $docType = 'sheet';
            } elseif (str_contains($mime, 'word') || str_contains($mime, 'msword')) {
                $docType = 'doc';
            }

            $storageFilename = Str::uuid() . '.' . $extension;
            $path = 'documents/' . $storageFilename;

            Storage::disk('local')->put($path, $decoded);

            $doc = Document::create([
                'name' => $displayName,
                'type' => $docType,
                'file_path' => $path,
                'size' => $actualSize,
                'parent_id' => $parentId,
                'owner_id' => $user->id,
            ]);
            $doc->load('owner');

            $docData = $doc->toArray();
            $docData['url'] = '/documents/' . $doc->id . '/download';

            return $this->successResponse($docData, 'File uploaded', 201);
        }

        return $this->errorResponse('No file provided', 400);
    }

    public function update(Request $request, string $id)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $doc = Document::findOrFail($id);
        if (! $this->canAccessDocument($request->user(), $doc)) {
            return $this->errorResponse('Unauthorized to update this document.', 403);
        }

        $doc->update(['name' => $this->sanitizeFilename($validated['name'], $doc->name)]);
        $doc->load('owner');

        return $this->successResponse($doc, 'Document renamed');
    }

    public function destroy(Request $request, string $id)
    {
        $doc = Document::findOrFail($id);
        if (! $this->canAccessDocument($request->user(), $doc)) {
            return $this->errorResponse('Unauthorized to delete this document.', 403);
        }

        $this->deleteRecursive($doc);
        return $this->successResponse(null, 'Document deleted');
    }

    private function deleteRecursive(Document $doc)
    {
        if ($doc->type === 'folder') {
            $children = Document::where('parent_id', $doc->id)->get();
            foreach ($children as $child) {
                $this->deleteRecursive($child);
            }
        } else {
            if ($doc->file_path) {
                if (Storage::disk('local')->exists($doc->file_path)) {
                    Storage::disk('local')->delete($doc->file_path);
                }
                if (Storage::disk('public')->exists($doc->file_path)) {
                    Storage::disk('public')->delete($doc->file_path);
                }
            }
        }
        $doc->delete();
    }
}

