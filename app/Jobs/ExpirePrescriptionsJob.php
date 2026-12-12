<?php

namespace App\Jobs;

use App\Models\Prescription;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ExpirePrescriptionsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Execute the job.
     */
    public function handle(): int
    {
        $activeStatus = (string) config('custom.prescription.status_keys.active', '1');
        $partialStatus = (string) config('custom.prescription.status_keys.partially_dispensed', '2');
        $expiredStatus = (string) config('custom.prescription.status_keys.expired', '4');
        $todayStart = now()->startOfDay()->toDateString();

        $updated = 0;

        Prescription::query()
            ->whereIn('status', [$activeStatus, $partialStatus])
            ->whereNotNull('expires_at')
            ->whereDate('expires_at', '<', $todayStart)
            ->chunkById(100, function ($prescriptions) use ($expiredStatus, &$updated): void {
                foreach ($prescriptions as $prescription) {
                    $prescription->forceFill(['status' => $expiredStatus])->save();
                    $updated++;
                }
            });

        return $updated;
    }
}
