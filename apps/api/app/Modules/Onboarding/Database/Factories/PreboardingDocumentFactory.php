<?php

namespace App\Modules\Onboarding\Database\Factories;

use App\Modules\Onboarding\Infrastructure\Models\PreboardingDocument;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PreboardingDocument>
 */
class PreboardingDocumentFactory extends Factory
{
    protected $model = PreboardingDocument::class;

    public function definition(): array
    {
        return [
            'preboarding_submission_id' => fn (): string => (string) PreboardingSubmissionFactory::new()->createOne()->getKey(),
            'document_code' => 'doc_'.Str::lower(Str::random(6)),
            'title' => 'Documento',
            'status' => 'requested',
        ];
    }
}
