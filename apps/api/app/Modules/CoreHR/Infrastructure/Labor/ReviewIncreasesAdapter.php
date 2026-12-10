<?php

namespace App\Modules\CoreHR\Infrastructure\Labor;

use App\Modules\CoreHR\Application\CompensationService;
use App\Modules\CoreHR\Infrastructure\Models\Employment;
use App\Shared\Labor\ReviewIncreases;

/** COM-6 · Implementación de Core HR del puerto de aumentos aprobados en campañas de revisión. */
final class ReviewIncreasesAdapter implements ReviewIncreases
{
    public function __construct(private readonly CompensationService $compensation) {}

    public function apply(string $employmentId, string $amount, string $currency, string $effectiveOn, string $proposalId, string $userId): string
    {
        $employment = Employment::query()->whereKey($employmentId)->firstOrFail();

        return $this->compensation->applyReviewIncrease($employment, $amount, $currency, $effectiveOn, $proposalId, $userId);
    }
}
