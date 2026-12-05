<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Application\AppPunchCapture;
use App\Modules\Attendance\Application\EmploymentClock;
use App\Modules\Attendance\Application\KioskCredentials;
use App\Modules\Attendance\Application\PunchLedger;
use App\Modules\Attendance\Application\PunchPresenter;
use App\Modules\Attendance\Application\SelfieConsent;
use App\Modules\Attendance\Application\WebPunchPolicy;
use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Shared\Exceptions\AyniException;
use App\Shared\Settings\ParameterResolver;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ASI-2 · ASI-3 · ASI-4 · Asistencia propia: marcas del día con el tiempo trabajado (lo calcula la API, regla 11),
 * QR personal rotativo y PIN para el kiosko. Marcación desde la app (PWA) con
 * ubicación y selfie, y el consentimiento para la selfie (ADR 0036).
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
        private readonly AppPunchCapture $app,
        private readonly SelfieConsent $consent,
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
            'app' => $this->app->conditions($employmentId, $now),
        ]]);
    }

    /**
     * ASI-3 · Marca propia desde la app: hora del servidor, ubicación del teléfono y selfie opcional (base64).
     */
    public function appPunch(Request $request): JsonResponse
    {
        $input = $request->validate([
            'kind' => ['required', 'in:'.implode(',', AttendancePunch::KINDS)],
            'employment_id' => ['sometimes', 'nullable', 'uuid'],
            'client_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'accuracy_m' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'selfie' => ['sometimes', 'nullable', 'string', 'max:3000000'],
            'selfie_mime' => ['sometimes', 'nullable', 'in:'.implode(',', AppPunchCapture::SELFIE_MIMES)],
        ]);
        $employmentId = $this->clock->own($this->viewerPerson($request), $input['employment_id'] ?? null);
        $result = $this->app->capture($employmentId, [
            'kind' => (string) $input['kind'],
            'client_id' => isset($input['client_id']) ? (string) $input['client_id'] : null,
            'latitude' => isset($input['latitude']) ? (float) $input['latitude'] : null,
            'longitude' => isset($input['longitude']) ? (float) $input['longitude'] : null,
            'accuracy_m' => isset($input['accuracy_m']) ? (float) $input['accuracy_m'] : null,
            'selfie' => isset($input['selfie']) ? (string) $input['selfie'] : null,
            'selfie_mime' => isset($input['selfie_mime']) ? (string) $input['selfie_mime'] : null,
        ], [
            'ip' => $request->ip(),
            'user_id' => $this->userId($request),
        ]);

        return response()->json(['data' => $this->presenter->one($result['punch'])], 201);
    }

    /**
     * RN-ASI-08 · Consentimiento propio para la selfie de marcación (finalidad asistencia_selfie). Revocarlo deja
     * de pedir la foto: se marca por el método alternativo.
     */
    public function grantSelfieConsent(Request $request): JsonResponse
    {
        $person = $this->viewerPerson($request);
        if ($person === null) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.punches.no_employment'));
        }
        $this->consent->grant($person, 'portal', $this->userId($request));

        return response()->json(['data' => ['selfie_consent' => true]]);
    }

    public function revokeSelfieConsent(Request $request): JsonResponse
    {
        $person = $this->viewerPerson($request);
        if ($person === null || ! $this->consent->revoke($person)) {
            throw new AyniException('invalid_transition', 409, (string) trans('attendance.app.no_consent'));
        }

        return response()->json(['data' => ['selfie_consent' => false]]);
    }

    private function userId(Request $request): ?string
    {
        $user = $request->user();

        return $user === null ? null : (string) $user->getAuthIdentifier();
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
