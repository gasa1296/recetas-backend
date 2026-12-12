<?php

namespace App\DTOs;

use App\Models\User;
use Carbon\Carbon;

readonly class AnalyticsFilter
{
    public function __construct(
        public ?Carbon $from = null,
        public ?Carbon $to = null,
        public ?int $roomId = null,
        public ?int $userId = null,
        public int $limit = 10,
        public ?string $period = null,
        public ?User $actor = null,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromValidated(array $validated, ?User $actor = null): self
    {
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : 10;
        $limit = max(1, min(100, $limit));

        return new self(
            from: ! empty($validated['from']) ? Carbon::parse((string) $validated['from'])->startOfDay() : null,
            to: ! empty($validated['to']) ? Carbon::parse((string) $validated['to'])->endOfDay() : null,
            roomId: isset($validated['room_id']) ? (int) $validated['room_id'] : null,
            userId: isset($validated['user_id']) ? (int) $validated['user_id'] : null,
            limit: $limit,
            period: isset($validated['period']) ? (string) $validated['period'] : null,
            actor: $actor,
        );
    }
}
