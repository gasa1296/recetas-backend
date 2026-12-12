<?php

namespace App\Services\Prescription;

use App\Models\Prescription;
use App\Services\Audit\AuditLoggerService;
use Illuminate\Http\Request;

class PhiAccessGuard
{
    private const UNLOCK_TTL_MINUTES = 15;

    public function __construct(
        protected AuditLoggerService $auditLogger,
    ) {}

    public function isUnlocked(Request $request, Prescription $prescription): bool
    {
        $user = auth('sanctum')->user() ?? auth()->user();

        if ($user && ($user->hasRole('farmacia') || $user->hasRole('admin') || (int) $user->id === (int) $prescription->user_id)) {
            return true;
        }

        $patientId = $this->normalizeAlnum($prescription->patient?->identification);
        if ($patientId === '') {
            return false;
        }

        if ($this->hasValidSessionUnlock($request, $prescription)) {
            return true;
        }

        $headerToken = (string) $request->header('X-Phi-Unlock-Token', '');
        if ($headerToken !== '' && $this->verifyUnlockToken($headerToken, $prescription)) {
            return true;
        }

        return false;
    }

    /**
     * @return array{unlocked: bool, token: string|null, expires_at: string|null}
     */
    public function attemptUnlock(Request $request, Prescription $prescription, string $verificationCode): array
    {
        $prescription->loadMissing('patient');

        $patientId = $this->normalizeAlnum($prescription->patient?->identification);
        $providedCode = $this->normalizeAlnum($verificationCode);

        if ($patientId === '' || strlen($providedCode) < 4) {
            $this->logFailedAttempt($prescription, $request, 'invalid_or_empty_identifier');

            return ['unlocked' => false, 'token' => null, 'expires_at' => null];
        }

        $expectedSuffix = strtolower(substr($patientId, -4));
        $providedSuffix = strtolower(substr($providedCode, -4));

        if (! hash_equals($expectedSuffix, $providedSuffix)) {
            $this->logFailedAttempt($prescription, $request, 'code_mismatch');

            return ['unlocked' => false, 'token' => null, 'expires_at' => null];
        }

        $expiresAt = now()->addMinutes(self::UNLOCK_TTL_MINUTES);
        $token = $this->issueUnlockToken($prescription, $expiresAt->timestamp);

        if ($request->hasSession()) {
            $request->session()->put(
                $this->sessionKey($prescription),
                $expiresAt->timestamp
            );
        }

        $this->auditLogger->log(
            'prescription.phi_unlocked',
            $prescription,
            [
                'prescription_hash' => $prescription->prescription_hash,
                'channel' => $request->expectsJson() ? 'api' : 'web',
                'expires_at' => $expiresAt->toIso8601String(),
            ],
            null,
            $request
        );

        return [
            'unlocked' => true,
            'token' => $token,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    public function maskName(?string $firstName, ?string $lastName): string
    {
        $full = trim("{$firstName} {$lastName}");
        if ($full === '') {
            return 'N/A';
        }

        $parts = preg_split('/\s+/', $full) ?: [];

        return implode(' ', array_map(function (string $part): string {
            $first = mb_substr($part, 0, 1);

            return $first.'***';
        }, $parts));
    }

    public function maskIdentification(?string $identification): ?string
    {
        if (empty($identification)) {
            return null;
        }

        $len = strlen($identification);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return substr($identification, 0, 2).str_repeat('*', $len - 2);
    }

    protected function hasValidSessionUnlock(Request $request, Prescription $prescription): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        $expiresTimestamp = $request->session()->get($this->sessionKey($prescription));

        return is_numeric($expiresTimestamp) && (int) $expiresTimestamp > now()->timestamp;
    }

    protected function issueUnlockToken(Prescription $prescription, int $expiresTimestamp): string
    {
        $payload = base64_encode((string) json_encode([
            'hash' => (string) $prescription->prescription_hash,
            'exp' => $expiresTimestamp,
        ], JSON_THROW_ON_ERROR));

        $signature = hash_hmac('sha256', $payload, $this->hmacKey());

        return "{$payload}.{$signature}";
    }

    protected function verifyUnlockToken(string $token, Prescription $prescription): bool
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return false;
        }

        [$payload, $signature] = $parts;
        $expectedSignature = hash_hmac('sha256', $payload, $this->hmacKey());

        if (! hash_equals($expectedSignature, $signature)) {
            return false;
        }

        $decoded = json_decode((string) base64_decode($payload, true), true);
        if (! is_array($decoded)) {
            return false;
        }

        $tokenHash = (string) ($decoded['hash'] ?? '');
        $exp = (int) ($decoded['exp'] ?? 0);

        return $tokenHash !== ''
            && hash_equals((string) $prescription->prescription_hash, $tokenHash)
            && $exp > now()->timestamp;
    }

    protected function sessionKey(Prescription $prescription): string
    {
        return 'phi_unlocked.'.$prescription->prescription_hash;
    }

    protected function normalizeAlnum(?string $value): string
    {
        return (string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($value ?? ''));
    }

    protected function hmacKey(): string
    {
        return hash('sha256', 'phi-unlock|'.(string) config('app.key'));
    }

    protected function logFailedAttempt(Prescription $prescription, Request $request, string $reason): void
    {
        $this->auditLogger->log(
            'prescription.phi_unlock_failed',
            $prescription,
            [
                'prescription_hash' => $prescription->prescription_hash,
                'reason' => $reason,
                'channel' => $request->expectsJson() ? 'api' : 'web',
            ],
            null,
            $request
        );
    }
}
