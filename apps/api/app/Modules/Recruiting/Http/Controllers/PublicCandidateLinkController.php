<?php

namespace App\Modules\Recruiting\Http\Controllers;

use App\Modules\Recruiting\Application\Interviews;
use App\Modules\Recruiting\Application\JobOffers;
use App\Shared\Exceptions\ModuleNotEnabledException;
use App\Shared\Permissions\ModuleGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ENT-1 · ENT-5 · Enlaces del candidato, sin cuenta: confirmar o pedir reprogramar la entrevista, y ver, aceptar o
 * rechazar la oferta. La organización sale del host; el enlace se guarda solo como huella y deja de valer al
 * responder, al vencer o al reprogramar.
 */
final class PublicCandidateLinkController
{
    public function __construct(
        private readonly Interviews $interviews,
        private readonly JobOffers $offers,
        private readonly ModuleGate $modules,
    ) {}

    public function interview(string $token): JsonResponse
    {
        $this->assertModule();

        return response()->json(['data' => $this->interviews->forCandidate($this->interviews->byToken($token))]);
    }

    public function confirmInterview(string $token): JsonResponse
    {
        $this->assertModule();

        return response()->json(['data' => $this->interviews->respond($token, 'confirmed', null)]);
    }

    public function requestReschedule(Request $request, string $token): JsonResponse
    {
        $this->assertModule();
        $note = $request->input('note');

        return response()->json(['data' => $this->interviews->respond($token, 'reschedule_requested', is_string($note) ? $note : null)]);
    }

    public function offer(string $token): JsonResponse
    {
        $this->assertModule();

        return response()->json(['data' => $this->offers->forCandidate($this->offers->byToken($token))]);
    }

    public function acceptOffer(Request $request, string $token): JsonResponse
    {
        $this->assertModule();

        return response()->json(['data' => $this->offers->respond($token, 'accept', $request->only(['signed_name', 'accept_terms']),
            (string) $request->ip(), (string) $request->userAgent())]);
    }

    public function declineOffer(Request $request, string $token): JsonResponse
    {
        $this->assertModule();

        return response()->json(['data' => $this->offers->respond($token, 'decline', $request->only(['reason']), (string) $request->ip(), (string) $request->userAgent())]);
    }

    private function assertModule(): void
    {
        if (! $this->modules->isEnabled('recruiting')) {
            throw new ModuleNotEnabledException('recruiting');
        }
    }
}
