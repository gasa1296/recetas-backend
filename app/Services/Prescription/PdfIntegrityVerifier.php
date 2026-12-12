<?php

namespace App\Services\Prescription;

use App\Models\Prescription;
use Illuminate\Support\Facades\Storage;

class PdfIntegrityVerifier
{
    /**
     * Verify the cryptographic integrity of the prescription's signed PDF on disk.
     *
     * @return array{is_signed: bool, integrity_status: string, pdf_sha256: string|null}
     */
    public function verify(Prescription $prescription): array
    {
        $signedFile = $prescription->signed_file;

        if (! $signedFile) {
            return [
                'is_signed' => false,
                'integrity_status' => 'unsigned',
                'pdf_sha256' => null,
            ];
        }

        $disk = $signedFile->location ?: config('filesystems.default', 'local');

        if (! Storage::disk($disk)->exists($signedFile->path)) {
            return [
                'is_signed' => true,
                'integrity_status' => 'missing_file',
                'pdf_sha256' => null,
            ];
        }

        $actualHash = hash('sha256', (string) Storage::disk($disk)->get($signedFile->path));
        $storedHash = $signedFile->meta['sha256'] ?? null;

        if (empty($storedHash)) {
            return [
                'is_signed' => true,
                'integrity_status' => 'missing_hash',
                'pdf_sha256' => $actualHash,
            ];
        }

        if (! hash_equals((string) $storedHash, $actualHash)) {
            return [
                'is_signed' => true,
                'integrity_status' => 'tampered',
                'pdf_sha256' => $actualHash,
            ];
        }

        return [
            'is_signed' => true,
            'integrity_status' => 'verified',
            'pdf_sha256' => $actualHash,
        ];
    }
}
