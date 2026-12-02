<?php

namespace App\Services;

use App\Contracts\CertificateManagerInterface;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class CertificateService implements CertificateManagerInterface
{
    private const ROOT_CA_CERT_PATH = 'pki/ca/root-ca.pem';

    private const ROOT_CA_KEY_PATH = 'pki/ca/root-ca.key';

    /**
     * Generate an X.509 certificate for a user signed by the institutional Root CA.
     *
     * @return array{certificate_path: string, key_path: string, expires_at: string}
     */
    public function generateForUser(User $user, ?int $validityDays = null): array
    {
        $validityDays ??= config('custom.prescription.certificate.validity_days', 365);

        $dn = [
            'countryName' => 'VE',
            'stateOrProvinceName' => 'Distrito Capital',
            'localityName' => 'Caracas',
            'organizationName' => config('app.name'),
            'organizationalUnitName' => 'Medicina',
            'commonName' => "{$user->first_name} {$user->last_name}",
            'emailAddress' => $user->email,
        ];

        $certDir = "certificates/{$user->id}";
        $certPath = "{$certDir}/certificate.pem";
        $keyPath = "{$certDir}/private.key";
        $passphrase = $this->getPrivateKeyPassphrase($user);
        $serial = (int) sprintf('%u', crc32("user-{$user->id}-".microtime(true)));

        $this->issueLeafCertificate($dn, $validityDays, $certPath, $keyPath, $passphrase, $serial, $user->id);

        $expiresAt = now()->addDays($validityDays);

        return [
            'certificate_path' => $certPath,
            'key_path' => $keyPath,
            'expires_at' => $expiresAt->toDateTimeString(),
        ];
    }

    /**
     * Ensure an institutional Root CA exists in private storage.
     *
     * @return array{certificate_path: string, key_path: string, passphrase: string, cert_pem: string, key_pem: string}
     */
    public function ensureRootCa(): array
    {
        $disk = Storage::disk('local');
        $passphrase = $this->derivePassphrase('institutional-root-ca');

        if ($disk->exists(self::ROOT_CA_CERT_PATH) && $disk->exists(self::ROOT_CA_KEY_PATH)) {
            $certPem = (string) $disk->get(self::ROOT_CA_CERT_PATH);
            $keyPem = (string) $disk->get(self::ROOT_CA_KEY_PATH);
            $parsed = @openssl_x509_parse($certPem);

            if (is_array($parsed) && ($parsed['validTo_time_t'] ?? 0) > time()) {
                return [
                    'certificate_path' => self::ROOT_CA_CERT_PATH,
                    'key_path' => self::ROOT_CA_KEY_PATH,
                    'passphrase' => $passphrase,
                    'cert_pem' => $certPem,
                    'key_pem' => $keyPem,
                ];
            }
        }

        $opensslConfig = $this->resolveOpenSslConfig();
        $privateKey = $this->createPrivateKey($opensslConfig, 2048);

        $dn = [
            'countryName' => 'VE',
            'stateOrProvinceName' => 'Distrito Capital',
            'localityName' => 'Caracas',
            'organizationName' => (string) config('app.name', 'CreaMed'),
            'organizationalUnitName' => 'Autoridad Certificadora Institucional',
            'commonName' => config('app.name', 'CreaMed').' Root CA',
        ];

        $csrConfig = ['digest_alg' => 'sha256'];
        if ($opensslConfig) {
            $csrConfig['config'] = $opensslConfig;
        }

        $csr = openssl_csr_new($dn, $privateKey, $csrConfig);
        if (! $csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new \RuntimeException('Failed to generate Root CA CSR');
        }

        $signConfig = ['digest_alg' => 'sha256'];
        if ($opensslConfig) {
            $signConfig['config'] = $opensslConfig;
        }

        $certificate = openssl_csr_sign($csr, null, $privateKey, 3650, $signConfig, 1);
        if (! $certificate instanceof \OpenSSLCertificate) {
            throw new \RuntimeException('Failed to sign Root CA certificate');
        }

        $certContent = '';
        if (! openssl_x509_export($certificate, $certContent)) {
            throw new \RuntimeException('Failed to export Root CA certificate');
        }

        $exportConfig = $opensslConfig ? ['config' => $opensslConfig] : [];
        $keyContent = '';
        if (! openssl_pkey_export($privateKey, $keyContent, $passphrase, $exportConfig)) {
            throw new \RuntimeException('Failed to export Root CA private key');
        }

        $disk->put(self::ROOT_CA_CERT_PATH, $certContent);
        $disk->put(self::ROOT_CA_KEY_PATH, $keyContent);

        return [
            'certificate_path' => self::ROOT_CA_CERT_PATH,
            'key_path' => self::ROOT_CA_KEY_PATH,
            'passphrase' => $passphrase,
            'cert_pem' => $certContent,
            'key_pem' => $keyContent,
        ];
    }

    /**
     * Ensure an institutional fallback certificate exists in private storage.
     *
     * @return array{certificate_path: string, key_path: string, passphrase: string}
     */
    public function ensureFallbackCertificate(): array
    {
        $disk = Storage::disk('local');
        $certPath = config('custom.prescription.signature.default_certificate.path', 'pki/fallback/certificate.pem');
        $keyPath = config('custom.prescription.signature.default_certificate.key_path', 'pki/fallback/private.key');
        $passphrase = $this->derivePassphrase('institutional-fallback');

        if ($disk->exists($certPath) && $disk->exists($keyPath)) {
            $parsed = @openssl_x509_parse((string) $disk->get($certPath));
            if (is_array($parsed) && ($parsed['validTo_time_t'] ?? 0) > time()) {
                return [
                    'certificate_path' => $disk->path($certPath),
                    'key_path' => $disk->path($keyPath),
                    'passphrase' => $passphrase,
                ];
            }
        }

        $dn = [
            'countryName' => 'VE',
            'stateOrProvinceName' => 'Distrito Capital',
            'localityName' => 'Caracas',
            'organizationName' => (string) config('app.name', 'CreaMed'),
            'organizationalUnitName' => 'Firma Institucional',
            'commonName' => config('app.name', 'CreaMed').' Institutional Signer',
        ];

        $validityDays = (int) config('custom.prescription.certificate.validity_days', 365);
        $serial = (int) sprintf('%u', crc32('fallback-'.microtime(true)));
        $this->issueLeafCertificate($dn, $validityDays, $certPath, $keyPath, $passphrase, $serial);

        return [
            'certificate_path' => $disk->path($certPath),
            'key_path' => $disk->path($keyPath),
            'passphrase' => $passphrase,
        ];
    }

    /**
     * Get the symmetric passphrase used to protect a user's private key.
     */
    public function getPrivateKeyPassphrase(User $user): string
    {
        return $this->derivePassphrase((string) $user->id);
    }

    /**
     * Check if a certificate needs refresh (expired or expiring within given days).
     */
    public function needsRefresh(User $user, int $daysBeforeExpiry = 5): bool
    {
        if (is_null($user->certificate_expires_at)) {
            return true;
        }

        $expiresAt = Carbon::parse($user->certificate_expires_at);

        return $expiresAt->lte(now()->addDays($daysBeforeExpiry));
    }

    /**
     * Refresh a user's certificate.
     */
    public function refreshForUser(User $user, ?int $validityDays = null): array
    {
        $validityDays ??= config('custom.prescription.certificate.validity_days', 365);

        $this->deleteForUser($user);

        return $this->generateForUser($user, $validityDays);
    }

    /**
     * Delete a user's certificate files.
     */
    public function deleteForUser(User $user): void
    {
        if ($user->certificate_path && Storage::disk('local')->exists($user->certificate_path)) {
            Storage::disk('local')->delete($user->certificate_path);
        }
        if ($user->certificate_key_path && Storage::disk('local')->exists($user->certificate_key_path)) {
            Storage::disk('local')->delete($user->certificate_key_path);
        }
    }

    /**
     * @param  array<string, string>  $dn
     */
    protected function issueLeafCertificate(
        array $dn,
        int $validityDays,
        string $certPath,
        string $keyPath,
        string $passphrase,
        int $serial,
        ?int $userId = null,
    ): void {
        $opensslConfig = $this->resolveOpenSslConfig();
        $privateKey = $this->createPrivateKey($opensslConfig, 2048, $userId);

        $csrConfig = ['digest_alg' => 'sha256'];
        if ($opensslConfig) {
            $csrConfig['config'] = $opensslConfig;
        }

        $csr = openssl_csr_new($dn, $privateKey, $csrConfig);
        if (! $csr instanceof \OpenSSLCertificateSigningRequest) {
            Log::error('Failed to generate CSR', ['user_id' => $userId]);

            throw new \RuntimeException('Failed to generate CSR');
        }

        $signConfig = ['digest_alg' => 'sha256'];
        if ($opensslConfig) {
            $signConfig['config'] = $opensslConfig;
        }

        $ca = $this->ensureRootCa();
        $certificate = openssl_csr_sign(
            $csr,
            $ca['cert_pem'],
            [$ca['key_pem'], $ca['passphrase']],
            $validityDays,
            $signConfig,
            $serial
        );

        if (! $certificate instanceof \OpenSSLCertificate) {
            Log::error('Failed to generate certificate', ['user_id' => $userId]);

            throw new \RuntimeException('Failed to generate certificate');
        }

        $certContent = '';
        if (! openssl_x509_export($certificate, $certContent)) {
            Log::error('Failed to export certificate', ['user_id' => $userId]);

            throw new \RuntimeException('Failed to export certificate');
        }

        $exportConfig = $opensslConfig ? ['config' => $opensslConfig] : [];
        $keyContent = '';
        if (! openssl_pkey_export($privateKey, $keyContent, $passphrase, $exportConfig)) {
            Log::error('Failed to export private key', ['user_id' => $userId]);

            throw new \RuntimeException('Failed to export private key');
        }

        Storage::disk('local')->put($certPath, $certContent);
        Storage::disk('local')->put($keyPath, $keyContent);
    }

    protected function resolveOpenSslConfig(): ?string
    {
        $candidates = array_filter([
            config('custom.prescription.certificate.openssl_conf'),
            getenv('OPENSSL_CONF') ?: null,
            '/etc/pki/tls/openssl.cnf',
            '/etc/ssl/openssl.cnf',
            dirname(PHP_BINARY).'/extras/ssl/openssl.cnf',
            dirname(PHP_BINARY).'/openssl.cnf',
        ]);

        foreach ($candidates as $cand) {
            if ($cand && file_exists($cand)) {
                return $cand;
            }
        }

        return null;
    }

    protected function createPrivateKey(?string $opensslConfig, int $bits = 2048, ?int $userId = null): \OpenSSLAsymmetricKey
    {
        $keyConfig = [
            'private_key_bits' => $bits,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        if ($opensslConfig) {
            $keyConfig['config'] = $opensslConfig;
        }

        $privateKey = openssl_pkey_new($keyConfig);
        if ($privateKey === false) {
            Log::error('Failed to generate private key', ['user_id' => $userId]);

            throw new \RuntimeException('Failed to generate private key');
        }

        return $privateKey;
    }

    protected function derivePassphrase(string $context): string
    {
        $secret = (string) (config('custom.prescription.certificate.pki_passphrase_key') ?: config('app.key'));

        return hash_hmac('sha256', $context, $secret);
    }
}
