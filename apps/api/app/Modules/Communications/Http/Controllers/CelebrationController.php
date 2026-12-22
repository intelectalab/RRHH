<?php

namespace App\Modules\Communications\Http\Controllers;

use App\Modules\Communications\Application\Celebrations;
use App\Modules\Communications\Application\Posts;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CIN-4 · Celebraciones (RN-CIN-04: solo el día del cumpleaños, de quienes lo muestran), preferencia personal y
 * plantillas de las publicaciones automáticas.
 */
final class CelebrationController extends CommunicationsController
{
    public function __construct(private readonly Celebrations $celebrations) {}

    public function index(Request $request): JsonResponse
    {
        try {
            $from = CarbonImmutable::parse($request->string('from')->toString() ?: LocalDate::string())->startOfDay();
            $to = CarbonImmutable::parse($request->string('to')->toString() ?: $from->addDays(30)->toDateString())->startOfDay();
        } catch (\Throwable) {
            throw Posts::invalid('from', (string) trans('communications.posts.date_invalid'));
        }

        return $this->many($this->celebrations->between($from, $to));
    }

    public function preferences(Request $request): JsonResponse
    {
        return $this->one($this->celebrations->preferences($this->userId($request)));
    }

    public function setPreferences(Request $request): JsonResponse
    {
        return $this->one($this->celebrations->setPreference($this->userId($request), $request->input('show_birthday')));
    }

    public function templates(): JsonResponse
    {
        return $this->many($this->celebrations->templates());
    }

    public function template(string $id): JsonResponse
    {
        return $this->one($this->celebrations->template($id));
    }

    public function updateTemplate(Request $request, string $id): JsonResponse
    {
        return $this->one($this->celebrations->updateTemplate($id, $request->all()));
    }
}
