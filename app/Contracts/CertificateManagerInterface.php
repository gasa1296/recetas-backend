<?php

namespace App\Contracts;

use App\Models\User;

interface CertificateManagerInterface
{
    /**
     * Generate a user X.509 certificate signed by the institutional Root CA.
     *
     * @return array{certificate_path: string, key_path: string, expires_at: string}
     */
    public function generateForUser(User $user, ?int $validityDays = null): array;

    /**
     * Ensure an institutional fallback certificate exists in private storage.
     *
     * @return array{certificate_path: string, key_path: string, passphrase: string}
     */
    public function ensureFallbackCertificate(): array;

    /**
     * Check if a certificate needs refresh (expired or expiring within given days).
     */
    public function needsRefresh(User $user, int $daysBeforeExpiry = 5): bool;

    /**
     * Refresh a user's certificate.
     *
     * @return array{certificate_path: string, key_path: string, expires_at: string}
     */
    public function refreshForUser(User $user, ?int $validityDays = null): array;

    /**
     * Delete a user's certificate files.
     */
    public function deleteForUser(User $user): void;

    /**
     * Get the symmetric passphrase used to protect a user's private key.
     */
    public function getPrivateKeyPassphrase(User $user): string;
}
