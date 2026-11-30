<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class UploadPolicy
{
    /**
     * Real MIME types accepted for Office documents. OOXML files are ZIP
     * containers, so some servers detect them as application/zip.
     */
    private const DOCUMENT_MIME_TYPES = [
        'docx' => [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
            'application/x-zip-compressed',
            'application/octet-stream',
        ],
        'pptx' => [
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/zip',
            'application/x-zip-compressed',
            'application/octet-stream',
        ],
    ];

    /** Validates the file limits required by BR-09 and returns its category. */
    public function validate(UploadedFile $file, string $field = 'file'): string
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $groups = [
            'image' => [['jpg', 'jpeg', 'png', 'gif', 'webp'], 5 * 1024],
            'pdf' => [['pdf'], 10 * 1024],
            'document' => [['docx', 'pptx'], 10 * 1024],
            'audio' => [['mp3', 'wav', 'm4a', 'aac', 'ogg'], 15 * 1024],
            'video' => [['mp4', 'mov', 'avi', 'webm', 'mkv'], 50 * 1024],
        ];

        foreach ($groups as $type => [$extensions, $maxKilobytes]) {
            if (in_array($extension, $extensions, true)) {
                if ($file->getSize() > $maxKilobytes * 1024) {
                    throw ValidationException::withMessages([$field => ["Ukuran file {$type} melebihi batas yang diizinkan."]]);
                }

                if ($type === 'document') {
                    $this->assertDocumentMime($file, $extension, $field);
                }

                return $type;
            }
        }

        throw ValidationException::withMessages([$field => ['Format file tidak diizinkan.']]);
    }

    private function assertDocumentMime(UploadedFile $file, string $extension, string $field): void
    {
        $mime = strtolower((string) $file->getMimeType());

        if (! in_array($mime, self::DOCUMENT_MIME_TYPES[$extension] ?? [], true)) {
            throw ValidationException::withMessages([$field => ['Isi file tidak sesuai dengan format dokumen Office.']]);
        }

        // OOXML files are ZIP archives and must start with the "PK" signature.
        $handle = @fopen($file->getRealPath(), 'rb');
        $signature = $handle ? fread($handle, 2) : '';
        if ($handle) {
            fclose($handle);
        }

        if ($signature !== 'PK') {
            throw ValidationException::withMessages([$field => ['Isi file tidak sesuai dengan format dokumen Office.']]);
        }
    }
}
