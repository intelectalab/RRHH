<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Application\EmploymentClock;
use App\Modules\Attendance\Application\KioskCredentials;
use App\Modules\Attendance\Application\PunchLedger;
use App\Modules\Attendance\Application\PunchPresenter;
use App\Modules\Attendance\Application\WebPunchPolicy;
use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Shared\Settings\ParameterResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ASI-2 · ASI-4 · Asistencia propia: marcas del día con el tiempo trabajado (lo calcula la API, regla 11),
 * QR personal rotativo y PIN para el kiosko.
 */
final class MyAttendanceController
{
    public function __construct(
        private readonly EmploymentClock $clock,
        private readonly PunchLedger $ledger,
        private readonly PunchPresenter $presenter,
        private readonly WebPunchPolicy $policy,
        private readonly KioskCredentials $credentials,
        private readonly ParameterResolver $parameters,
    ) {}

    public function today(Request $request): JsonResponse
    {
        $input = $request->validate(['employment_id' => ['sometimes', 'nullable', 'uuid']]);
        $employmentId = $this->clock->own($this->viewerPerson($request), $input['employment_id'] ?? null);
        $now = CarbonImmutable::now();
        [$from, $to, $date] = $this->clock->dayBounds($employmentId, $now);
        $context = $this->clock->of($employmentId, $now);
        $all = AttendancePunch::query()->where('employment_id', $employmentId)
            ->where('punched_at', '>=', $from)->where('punched_at', '<', $to)->orderBy('punched_at')->orderBy('created_at')->get();
        $effective = $this->ledger->effective($employmentId, $from, $to);
        $worked = $this->ledger->worked($effective, $now);
        $network = $this->policy->network($context['legal_entity_id'], $context['site_id'], $request->ip());
        $allowed = $this->parameters->value('asistencia.metodos_permitidos', $context['legal_entity_id']);

        return response()->json(['data' => [
            'employment_id' => $employmentId,
            'date' => $date,
            'timezone' => $context['timezone'],
            'server_time' => $now->toIso8601String(),
            'punches' => $this->presenter->many($all),
            'worked_minutes' => $worked['worked_minutes'],
            'in_progress' => $worked['open'],
            'next_kind' => $this->ledger->nextKind($worked['last_kind']),
            'web_allowed' => ! is_array($allowed) || in_array('web', $allowed, true),
            'network_restricted' => $network['restricted'],
            'inside_network' => $network['inside'],
            'has_pin' => $this->credentials->hasPin($employmentId),
        ]]);
    }

    public function qr(Request $request): JsonResponse
    {
        $input = $request->validate(['employment_id' => ['sometimes', 'nullable', 'uuid']]);
        $employmentId = $this->clock->own($this->viewerPerson($request), $input['employment_id'] ?? null);

        return response()->json(['data' => $this->credentials->issueQr($employmentId)]);
    }

    public function pin(Request $request): JsonResponse
    {
        $input = $request->validate([
            'employment_id' => ['sometimes', 'nullable', 'uuid'],
            'pin' => ['required', 'string', 'regex:/^\d{4,8}$/', 'confirmed'],
        ]);
        $employmentId = $this->clock->own($this->viewerPerson($request), $input['employment_id'] ?? null);
        $this->credentials->setPin($employmentId, (string) $input['pin']);

        return response()->json(['data' => ['has_pin' => true]]);
    }

    private function viewerPerson(Request $request): ?string
    {
        $user = $request->user();
        $person = $user === null ? null : DB::table('users')->where('id', $user->getAuthIdentifier())->value('person_id');

        return $person === null ? null : (string) $person;
    }
}
