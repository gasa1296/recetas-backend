<?php

namespace App\Jobs;

use App\Actions\Prescription\IssuePrescriptionAction;
use App\Models\Prescription;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class IssuePrescriptionJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const SIGNATURE_CACHE_PREFIX = 'prescription_sig:';

    public int $uniqueFor = 300;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public readonly Prescription $prescription,
        public readonly User $doctor,
        public readonly ?string $signatureCacheKey = null,
        public readonly bool $saveSignature = false,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->prescription->id;
    }

    /**
     * Encrypt and store a temporary signature in cache so raw base64 is never persisted in the jobs payload.
     */
    public static function storeEphemeralSignature(?string $signature): ?string
    {
        if (empty($signature)) {
            return null;
        }

        $key = self::SIGNATURE_CACHE_PREFIX.Str::uuid();
        Cache::put($key, Crypt::encryptString($signature), now()->addMinutes(15));

        return $key;
    }

    /**
     * Execute the job.
     */
    public function handle(IssuePrescriptionAction $action): Prescription
    {
        $signature = null;
        if (! empty($this->signatureCacheKey)) {
            if (str_starts_with($this->signatureCacheKey, self::SIGNATURE_CACHE_PREFIX)) {
                $encrypted = Cache::pull($this->signatureCacheKey);
                if (is_string($encrypted) && $encrypted !== '') {
                    $signature = Crypt::decryptString($encrypted);
                }
            } else {
                $signature = $this->signatureCacheKey;
            }
        }

        return $action->execute(
            $this->prescription,
            $this->doctor,
            $signature,
            $this->saveSignature
        );
    }
}
