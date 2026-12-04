<?php

namespace App\Modules\Payroll\Http\Controllers;

use App\Modules\Payroll\Application\Accounting\LaborCostSimulator;
use App\Shared\Integrations\IntegrationManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * PRV-5 · Simulador público de costo laboral para el sitio comercial (sin sesión ni organización). Antiabuso:
 * verificación antirrobot por el puerto de captcha y límite de uso por dirección de red (ruta). No guarda datos
 * personales: no los pide y el caso se arma y se revierte dentro de una transacción.
 */
final class PublicLaborCostController
{
    public function __construct(
        private readonly LaborCostSimulator $simulator,
        private readonly IntegrationManager $integrations,
    ) {}

    public function simulate(Request $request): JsonResponse
    {
        if (! $this->integrations->captcha()->verify((string) $request->input('captcha_token', ''), $request->ip())) {
            throw ValidationException::withMessages(['captcha_token' => [(string) trans('platform.web.captcha_failed')]]);
        }
        $input = $request->only(['monthly_salary', 'labor_regime', 'pension_system', 'family_allowance']);
        $out = $this->simulator->simulate($input);

        return response()->json(['data' => $out]);
    }
}
