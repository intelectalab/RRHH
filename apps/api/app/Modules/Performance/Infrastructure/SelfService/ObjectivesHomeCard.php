<?php

namespace App\Modules\Performance\Infrastructure\SelfService;

use App\Modules\Performance\Application\Objectives;
use App\Modules\Performance\Domain\ObjectiveProgress;
use App\Shared\SelfService\HomeCard;

/** OKR-4 · Tarjeta del inicio: mis objetivos abiertos con su avance y los que están sin actualizar (RN-OKR-06). */
final class ObjectivesHomeCard implements HomeCard
{
    public function __construct(private readonly Objectives $objectives) {}

    public function key(): string
    {
        return 'objectives';
    }

    public function permission(): string
    {
        return 'performance.objectives.view';
    }

    public function order(): int
    {
        return 35;
    }

    public function card(string $userId, string $employmentId): array
    {
        $mine = array_values(array_filter($this->objectives->mine($userId), fn (array $g): bool => $g['owner_employment_id'] === $employmentId));
        $active = array_values(array_filter($mine, fn (array $g): bool => in_array($g['status'], ['active', 'at_risk'], true)));
        $stale = count(array_filter($active, fn (array $g): bool => $g['stale']));
        $sum = '0';
        foreach ($active as $g) {
            $sum = ObjectiveProgress::sum($sum, (string) $g['progress_pct']);
        }

        return [
            'href' => '/mi/objetivos',
            'pending' => $stale,
            'data' => [
                'count' => count($mine),
                'active' => count($active),
                'stale' => $stale,
                'avg_progress_pct' => ObjectiveProgress::average($sum, count($active)),
                'items' => array_map(fn (array $g): array => ['id' => $g['id'], 'title' => $g['title'], 'progress_pct' => $g['progress_pct'], 'status' => $g['status'], 'stale' => $g['stale']], array_slice($mine, 0, 5)),
            ],
        ];
    }
}
