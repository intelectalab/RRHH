<?php

namespace App\Modules\Onboarding\Http\Controllers;

use App\Modules\Onboarding\Application\PreboardingService;
use App\Modules\Onboarding\Infrastructure\Models\PreboardingSubmission;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\ModuleNotEnabledException;
use App\Shared\Permissions\ModuleGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * ONB-1 · Portal de pre-ingreso del futuro colaborador: sin cuenta ni correo corporativo. Entra con su enlace
 * personal (la organización se resuelve por el host), verifica su documento y un código que recibe en su correo, y
 * con esa sesión temporal (cabecera X-Preboarding-Session) completa solo su expediente (RN-ONB-06).
 */
final class PublicPreboardingController
{
    public const SESSION_HEADER = 'X-Preboarding-Session';

    private const MIMES = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg'];

    public function __construct(private readonly PreboardingService $preboarding, private readonly ModuleGate $modules) {}

    public function show(string $token): JsonResponse
    {
        return response()->json(['data' => $this->preboarding->presentForCandidate($this->submission($token), false)]);
    }

    public function requestCode(Request $request, string $token): JsonResponse
    {
        $submission = $this->submission($token);
        $input = $request->validate([
            'document_type' => ['required', 'string', 'max:20'],
            'document_number' => ['required', 'string', 'min:4', 'max:30'],
        ]);
        $this->preboarding->requestCode($submission, (string) $input['document_type'], (string) $input['document_number']);

        return response()->json(['data' => ['sent' => true]]);
    }

    public function openSession(Request $request, string $token): JsonResponse
    {
        $submission = $this->submission($token);
        $input = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);

        return response()->json(['data' => $this->preboarding->openSession($submission, (string) $input['code'])]);
    }

    public function form(Request $request, string $token): JsonResponse
    {
        $submission = $this->submission($token);
        $this->preboarding->assertSession($submission, $request->header(self::SESSION_HEADER));

        return response()->json(['data' => $this->preboarding->presentForCandidate($submission, true)]);
    }

    public function save(Request $request, string $token): JsonResponse
    {
        $submission = $this->submission($token);
        $this->preboarding->assertSession($submission, $request->header(self::SESSION_HEADER));
        $input = $request->validate([
            'personal' => ['sometimes', 'array'],
            'personal.birth_date' => ['required_with:personal', 'date_format:Y-m-d', 'before:today'],
            'personal.nationality_code' => ['sometimes', 'nullable', 'string', 'size:2', Rule::exists('countries', 'code')],
            'personal.marital_status' => ['sometimes', 'nullable', Rule::in(['single', 'married', 'cohabiting', 'divorced', 'widowed'])],
            'personal.mobile_phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'personal.personal_email' => ['sometimes', 'nullable', 'email:rfc', 'max:150'],
            'personal.address' => ['sometimes', 'nullable', 'array'],
            'personal.address.address' => ['required_with:personal.address', 'string', 'min:3', 'max:300'],
            'personal.address.district_code' => ['sometimes', 'nullable', 'string', 'regex:/^\d{6}$/'],
            'emergency_contact' => ['sometimes', 'array'],
            'emergency_contact.full_name' => ['required_with:emergency_contact', 'string', 'min:2', 'max:150'],
            'emergency_contact.relationship' => ['sometimes', 'nullable', 'string', 'max:60'],
            'emergency_contact.phone' => ['required_with:emergency_contact', 'string', 'min:6', 'max:30'],
            'bank_account' => ['sometimes', 'nullable', 'array'],
            'bank_account.bank_code' => ['required_with:bank_account', 'string', 'max:40'],
            'bank_account.account_type' => ['required_with:bank_account', Rule::in(['savings', 'checking', 'wallet'])],
            'bank_account.account_number' => ['required_with:bank_account', 'string', 'max:40'],
            'bank_account.interbank_code' => ['sometimes', 'nullable', 'string', 'max:40'],
            'bank_account.currency' => ['required_with:bank_account', 'string', 'size:3', Rule::exists('currencies', 'code')],
        ]);
        if ($input === []) {
            throw new AyniException('validation_failed', 422, (string) trans('onboarding.preboarding.nothing_to_save'));
        }
        $submission = $this->preboarding->save($submission, array_intersect_key($input, array_flip(PreboardingService::SECTIONS)));

        return response()->json(['data' => $this->preboarding->presentForCandidate($submission, true)]);
    }

    public function upload(Request $request, string $token, string $code): JsonResponse
    {
        $submission = $this->submission($token);
        $this->preboarding->assertSession($submission, $request->header(self::SESSION_HEADER));
        $input = $request->validate([
            'file_base64' => ['required', 'string', 'max:14000000'],
            'file_name' => ['required', 'string', 'max:150'],
            'mime' => ['required', Rule::in(array_keys(self::MIMES))],
        ]);
        $contents = base64_decode((string) $input['file_base64'], true);
        if ($contents === false || $contents === '') {
            throw new AyniException('validation_failed', 422, (string) trans('onboarding.preboarding.file_invalid'));
        }
        $this->preboarding->upload($submission, $code, $contents, (string) $input['file_name'], (string) $input['mime']);

        return response()->json(['data' => $this->preboarding->presentForCandidate($submission->refresh(), true)]);
    }

    public function submit(Request $request, string $token): JsonResponse
    {
        $submission = $this->submission($token);
        $this->preboarding->assertSession($submission, $request->header(self::SESSION_HEADER));

        return response()->json(['data' => $this->preboarding->presentForCandidate($this->preboarding->submit($submission), true)]);
    }

    /** Expediente del enlace; con el módulo de onboarding apagado responde 403 module_not_enabled (regla 10). */
    private function submission(string $token): PreboardingSubmission
    {
        if (! $this->modules->isEnabled('onboarding')) {
            throw new ModuleNotEnabledException('onboarding');
        }

        return $this->preboarding->byToken($token);
    }
}
