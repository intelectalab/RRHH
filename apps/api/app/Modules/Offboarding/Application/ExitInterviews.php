<?php

namespace App\Modules\Offboarding\Application;

use App\Modules\Offboarding\Infrastructure\Models\OffboardingProcess;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * OFF-3 · Entrevista de salida confidencial (RN-OFF-05). Las respuestas de la guía y las notas se guardan cifradas;
 * solo las lee quien tiene onboarding.offboardings.exit_reason.view y cada lectura queda en data_access_logs (regla 7).
 * El motivo principal declarado alimenta la analítica de rotación en cantidades.
 */
final class ExitInterviews
{
    /** Guía de la entrevista (claves de lang/offboarding.php). */
    public const GUIDE = ['main_reason', 'manager_relationship', 'growth', 'compensation', 'workload', 'would_return', 'suggestions'];

    public function __construct(private readonly OffboardingProcesses $processes, private readonly AuditLogger $audit) {}

    /**
     * @return array<string, mixed>
     */
    public function show(OffboardingProcess $process, ?string $userId): array
    {
        $row = DB::table('exit_interviews')->where('termination_id', $process->termination_id)->first();
        $data = $this->view($process, $row);
        if ($row !== null) {
            DB::table('data_access_logs')->insert([
                'tenant_id' => TenancyScope::requireTenant(), 'user_id' => $userId, 'access_kind' => 'api', 'data_category' => 'other',
                'subject_person_id' => $process->person_id, 'entity_type' => 'ExitInterview', 'entity_id' => $row->id,
                'fields' => '{answers,notes,main_reason_code}', 'ip' => request()->ip(), 'occurred_at' => now()->format('Y-m-d H:i:s.uP'),
            ]);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function save(OffboardingProcess $process, array $input, ?string $userId): array
    {
        if (in_array($process->status, ['completed', 'cancelled'], true)) {
            throw new AyniException('invalid_transition', 409, (string) trans('offboarding.process.closed'));
        }
        if (isset($input['interviewer_user_id']) && ! DB::table('users')->where('id', $input['interviewer_user_id'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('offboarding.interview.interviewer_unknown'), [['field' => 'interviewer_user_id', 'rule' => 'exists', 'message' => (string) trans('offboarding.interview.interviewer_unknown')]]);
        }
        $existing = DB::table('exit_interviews')->where('termination_id', $process->termination_id)->first();
        $previous = $existing === null || $existing->answers_enc === null ? [] : (array) json_decode(Crypt::decryptString((string) $existing->answers_enc), true);
        $payload = [
            'answers' => array_key_exists('answers', $input) ? array_values(array_map(fn (array $a): array => ['question' => (string) $a['question'], 'answer' => (string) ($a['answer'] ?? '')], (array) $input['answers'])) : ($previous['answers'] ?? []),
            'notes' => array_key_exists('notes', $input) ? $input['notes'] : ($previous['notes'] ?? null),
        ];
        $values = ['answers_enc' => Crypt::encryptString((string) json_encode($payload))];
        foreach (['interviewer_user_id', 'scheduled_at', 'conducted_at', 'main_reason_code', 'would_recommend'] as $k) {
            if (array_key_exists($k, $input)) {
                $values[$k] = $input[$k];
            }
        }

        DB::transaction(function () use ($process, $existing, $values): void {
            if ($existing === null) {
                DB::table('exit_interviews')->insert($values + ['tenant_id' => TenancyScope::requireTenant(), 'termination_id' => $process->termination_id]);
            } else {
                DB::table('exit_interviews')->where('id', $existing->id)->update($values + ['updated_at' => now()]);
            }
            // El contenido es confidencial: la auditoría registra que se guardó, no qué dice.
            $this->audit->record('offboarding.exit_interview.saved', 'offboarding_process', (string) $process->id, $existing === null ? null : ['recorded' => true],
                ['recorded' => true, 'conducted' => ($values['conducted_at'] ?? $existing?->conducted_at) !== null]);
        });
        $this->processes->sync($process->refresh(), $userId);

        return $this->view($process, DB::table('exit_interviews')->where('termination_id', $process->termination_id)->first());
    }

    /**
     * @return array<string, mixed>
     */
    private function view(OffboardingProcess $process, ?\stdClass $row): array
    {
        $payload = $row === null || $row->answers_enc === null ? [] : (array) json_decode(Crypt::decryptString((string) $row->answers_enc), true);
        $iso = fn ($v): ?string => $v === null ? null : CarbonImmutable::parse((string) $v)->toIso8601String();

        return [
            'id' => $row === null ? null : (string) $row->id,
            'process_id' => (string) $process->id,
            'interviewer_user_id' => $row?->interviewer_user_id,
            'interviewer_name' => $row?->interviewer_user_id === null ? null : DB::table('users')->where('id', $row->interviewer_user_id)->value('display_name'),
            'scheduled_at' => $iso($row?->scheduled_at),
            'conducted_at' => $iso($row?->conducted_at),
            'main_reason_code' => $row?->main_reason_code,
            'would_recommend' => $row?->would_recommend === null ? null : (int) $row->would_recommend,
            'answers' => $payload['answers'] ?? [],
            'notes' => $payload['notes'] ?? null,
            'guide' => array_map(fn (string $k): array => ['key' => $k, 'question' => (string) trans('offboarding.interview.guide.'.$k)], self::GUIDE),
        ];
    }
}
