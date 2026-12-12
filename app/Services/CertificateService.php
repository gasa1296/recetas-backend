<?php

namespace App\Services;

use App\Contracts\CertificateManagerInterface;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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

        $dn = $this->buildUserDn($user);
        $certDir = "certificates/{$user->id}";
        $certPath = "{$certDir}/certificate.pem";
        $keyPath = "{$certDir}/private.key";
        $passphrase = $this->getPrivateKeyPassphrase($user);
        $serial = $this->generateSerial();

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
        $existing = $this->readValidRootCa();
        if ($existing !== null) {
            return $existing;
        }

        return Cache::lock('pki:root-ca', 10)->block(5, function (): array {
            $existing = $this->readValidRootCa();
            if ($existing !== null) {
                return $existing;
            }

            $disk = Storage::disk('local');
            $passphrase = $this->derivePassphrase('institutional-root-ca');
            $baseConfig = $this->resolveOpenSslConfig();
            $tempConfig = $this->createRootCaOpenSslConfig($baseConfig);

            try {
                $privateKey = $this->createPrivateKey($tempConfig, 2048);

                $dn = [
                    'countryName' => 'VE',
                    'stateOrProvinceName' => 'Distrito Capital',
                    'localityName' => 'Caracas',
                    'organizationName' => (string) config('app.name', 'CreaMed'),
                    'organizationalUnitName' => 'Autoridad Certificadora Institucional',
                    'commonName' => config('app.name', 'CreaMed').' Root CA',
                ];

                $csrConfig = [
                    'digest_alg' => 'sha256',
                    'config' => $tempConfig,
                ];

                $csr = openssl_csr_new($dn, $privateKey, $csrConfig);
                if (! $csr instanceof \OpenSSLCertificateSigningRequest) {
                    throw new \RuntimeException('Failed to generate Root CA CSR');
                }

                $signConfig = [
                    'digest_alg' => 'sha256',
                    'config' => $tempConfig,
                    'x509_extensions' => 'v3_ca',
                ];

                $certificate = openssl_csr_sign($csr, null, $privateKey, 3650, $signConfig, $this->generateSerial());
                if (! $certificate instanceof \OpenSSLCertificate) {
                    throw new \RuntimeException('Failed to sign Root CA certificate');
                }

                $certContent = '';
                if (! openssl_x509_export($certificate, $certContent)) {
                    throw new \RuntimeException('Failed to export Root CA certificate');
                }

                $keyContent = '';
                if (! openssl_pkey_export($privateKey, $keyContent, $passphrase, ['config' => $tempConfig])) {
                    throw new \RuntimeException('Failed to export Root CA private key');
                }

                $disk->put(self::ROOT_CA_CERT_PATH, $certContent);
                $disk->put(self::ROOT_CA_KEY_PATH, $keyContent);
                $this->restrictKeyPermissions(self::ROOT_CA_KEY_PATH);

                return [
                    'certificate_path' => self::ROOT_CA_CERT_PATH,
                    'key_path' => self::ROOT_CA_KEY_PATH,
                    'passphrase' => $passphrase,
                    'cert_pem' => $certContent,
                    'key_pem' => $keyContent,
                ];
            } finally {
                if (file_exists($tempConfig)) {
                    @unlink($tempConfig);
                }
            }
        });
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

        return Cache::lock('pki:fallback-cert', 10)->block(5, function () use ($disk, $certPath, $keyPath, $passphrase): array {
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
            $this->issueLeafCertificate($dn, $validityDays, $certPath, $keyPath, $passphrase, $this->generateSerial());

            return [
                'certificate_path' => $disk->path($certPath),
                'key_path' => $disk->path($keyPath),
                'passphrase' => $passphrase,
            ];
        });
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
     * Atomically refresh a user's certificate: generate the new pair before deleting the previous one.
     */
    public function refreshForUser(User $user, ?int $validityDays = null): array
    {
        $validityDays ??= config('custom.prescription.certificate.validity_days', 365);

        $oldCertPath = $user->certificate_path;
        $oldKeyPath = $user->certificate_key_path;

        $suffix = now()->format('YmdHis').'_'.Str::lower(Str::random(6));
        $certDir = "certificates/{$user->id}";
        $newCertPath = "{$certDir}/certificate_{$suffix}.pem";
        $newKeyPath = "{$certDir}/private_{$suffix}.key";

        $dn = $this->buildUserDn($user);
        $passphrase = $this->getPrivateKeyPassphrase($user);
        $this->issueLeafCertificate(
            $dn,
            $validityDays,
            $newCertPath,
            $newKeyPath,
            $passphrase,
            $this->generateSerial(),
            $user->id
        );

        $expiresAt = now()->addDays($validityDays);

        if ($user->exists) {
            $user->forceFill([
                'certificate_path' => $newCertPath,
                'certificate_key_path' => $newKeyPath,
                'certificate_expires_at' => $expiresAt,
            ])->save();
        }

        $disk = Storage::disk('local');
        if ($oldCertPath && $oldCertPath !== $newCertPath && $disk->exists($oldCertPath)) {
            $disk->delete($oldCertPath);
        }
        if ($oldKeyPath && $oldKeyPath !== $newKeyPath && $disk->exists($oldKeyPath)) {
            $disk->delete($oldKeyPath);
        }

        return [
            'certificate_path' => $newCertPath,
            'key_path' => $newKeyPath,
            'expires_at' => $expiresAt->toDateTimeString(),
        ];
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
     * @return array<string, string>
     */
    protected function buildUserDn(User $user): array
    {
        return [
            'countryName' => 'VE',
            'stateOrProvinceName' => 'Distrito Capital',
            'localityName' => 'Caracas',
            'organizationName' => (string) config('app.name', 'CreaMed'),
            'organizationalUnitName' => 'Medicina',
            'commonName' => trim("{$user->first_name} {$user->last_name}"),
            'emailAddress' => (string) $user->email,
        ];
    }

    /**
     * @return array{certificate_path: string, key_path: string, passphrase: string, cert_pem: string, key_pem: string}|null
     */
    protected function readValidRootCa(): ?array
    {
        $disk = Storage::disk('local');
        $passphrase = $this->derivePassphrase('institutional-root-ca');

        if (! $disk->exists(self::ROOT_CA_CERT_PATH) || ! $disk->exists(self::ROOT_CA_KEY_PATH)) {
            return null;
        }

        $certPem = (string) $disk->get(self::ROOT_CA_CERT_PATH);
        $keyPem = (string) $disk->get(self::ROOT_CA_KEY_PATH);
        $parsed = @openssl_x509_parse($certPem);

        if (! is_array($parsed) || ($parsed['validTo_time_t'] ?? 0) <= time()) {
            return null;
        }

        $keyResource = @openssl_pkey_get_private($keyPem, $passphrase);
        if ($keyResource === false) {
            return null;
        }

        return [
            'certificate_path' => self::ROOT_CA_CERT_PATH,
            'key_path' => self::ROOT_CA_KEY_PATH,
            'passphrase' => $passphrase,
            'cert_pem' => $certPem,
            'key_pem' => $keyPem,
        ];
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

        $disk = Storage::disk('local');
        $disk->put($certPath, $certContent);
        $disk->put($keyPath, $keyContent);
        $this->restrictKeyPermissions($keyPath);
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

    protected function createRootCaOpenSslConfig(?string $baseConfigPath): string
    {
        $baseContent = ($baseConfigPath && file_exists($baseConfigPath))
            ? (string) file_get_contents($baseConfigPath)
            : "[req]\ndistinguished_name = req_distinguished_name\n[req_distinguished_name]\n";

        $extensionSection = <<<'CNF'

[v3_ca]
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid:always,issuer
basicConstraints = critical,CA:TRUE
keyUsage = critical,keyCertSign,cRLSign
CNF;

        $tempPath = tempnam(sys_get_temp_dir(), 'openssl_ca_');
        if ($tempPath === false) {
            throw new \RuntimeException('Unable to create temporary OpenSSL configuration.');
        }

        file_put_contents($tempPath, $baseContent.$extensionSection."\n");

        return $tempPath;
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

    protected function generateSerial(): int
    {
        return random_int(1, PHP_INT_MAX);
    }

    protected function restrictKeyPermissions(string $relativePath): void
    {
        $fullPath = Storage::disk('local')->path($relativePath);
        if (file_exists($fullPath)) {
            @chmod($fullPath, 0600);
        }
    }

    protected function derivePassphrase(string $context): string
    {
        $secret = (string) config('custom.prescription.certificate.pki_passphrase_key');

        if (trim($secret) === '') {
            if (app()->isProduction()) {
                throw new \RuntimeException('PKI_PASSPHRASE_KEY debe estar definida en producción.');
            }

            $secret = (string) config('app.key');
        }

        return hash_hmac('sha256', $context, $secret);
    }
}
