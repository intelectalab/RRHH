<?php

namespace App\Modules\Vacations\Infrastructure\Channels;

use App\Modules\Vacations\Application\VacationRequestService;
use App\Shared\Exceptions\AyniException;
use App\Shared\Time\VacationRequestChannel;
use Illuminate\Support\Facades\DB;

/**
 * WHA-4 · Solicitudes de vacaciones desde WhatsApp con el mismo servicio que el portal (VAC-3): la evaluación es la
 * simulación con rol de colaborador y la solicitud se crea y se envía al flujo de aprobación igual que en el portal,
 * con origen «whatsapp» (RN-WHA-04).
 */
final class ServiceVacationRequestChannel implements VacationRequestChannel
{
    public function __construct(private readonly VacationRequestService $requests) {}

    public function evaluate(string $employmentId, string $startsOn, string $endsOn): array
    {
        $result = $this->requests->evaluate($employmentId, $startsOn, $endsOn, 'employee');

        return [
            'days' => (string) $result['days'],
            'available' => (string) $result['balance']['available'],
            'blocking' => array_map(fn (array $i): string => $i['message'], $result['issues']),
            'warnings' => array_map(fn (array $w): string => $w['message'], $result['warnings']),
        ];
    }

    public function requestAndSubmit(string $employmentId, string $startsOn, string $endsOn, string $userId, string $channel): array
    {
        return DB::transaction(function () use ($employmentId, $startsOn, $endsOn, $userId, $channel): array {
            $draft = $this->requests->create(['employment_id' => $employmentId, 'starts_on' => $startsOn, 'ends_on' => $endsOn, 'channel' => $channel], $userId);
            $sent = $this->requests->submit($draft, 'employee', $userId)['request'];
            if ($sent->status === 'draft') {
                throw new AyniException('invalid_transition', 409);
            }

            return ['id' => (string) $sent->id, 'status' => (string) $sent->status, 'days' => (string) $sent->days, 'approval_request_id' => $sent->workflow_instance_id];
        });
    }
}
