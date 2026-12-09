<?php

namespace App\Modules\Performance\Application;

use App\Modules\Performance\Infrastructure\Models\EmploymentSkill;
use App\Modules\Performance\Infrastructure\Models\Skill;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * CMP-3 · Matriz de habilidades: el colaborador declara (RN-CMP-04), su jefe valida o rechaza; al validar se fija la
 * fecha de revalidación con la vigencia de la habilidad o el parámetro habilidades.vigencia_validacion_meses
 * (RN-CMP-06). Las certificaciones registran su vencimiento; una tarea diaria avisa las que vencen dentro de
 * habilidades.aviso_vencimiento_dias y marca vencidas las pasadas.
 *
 * Estado efectivo: declared | validated | rejected | expired, y «por revalidar» (needs_revalidation) cuando una
 * validada pasó su fecha de revalidación.
 */
final class Skills
{
    public function __construct(
        private readonly PerformanceAccess $access,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly Notifier $notifier,
        private readonly ParameterResolver $parameters,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function declare(string $userId, string $employmentId, array $input): EmploymentSkill
    {
        $skill = $this->activeSkill((string) $input['skill_id']);
        $this->assertLevel($skill, (int) $input['declared_level']);
        if (EmploymentSkill::query()->where('employment_id', $employmentId)->where('skill_id', $skill->id)->exists()) {
            throw new AyniException('duplicate', 409, (string) trans('performance.skills.already_declared'));
        }
        $this->assertExpiry($skill, $input);

        return DB::transaction(function () use ($employmentId, $skill, $input): EmploymentSkill {
            $row = new EmploymentSkill;
            $row->fill([
                'employment_id' => $employmentId, 'skill_id' => $skill->id, 'declared_level' => (int) $input['declared_level'], 'source' => 'self',
                'status' => 'declared', 'expires_on' => $input['expires_on'] ?? null, 'certificate_number' => $input['certificate_number'] ?? null,
                'issuer' => $input['issuer'] ?? null, 'evidence_note' => $input['evidence_note'] ?? null,
            ])->save();
            $this->audit->record('performance.skill.declared', 'employment_skill', (string) $row->id, null, $this->snapshot($row));
            $this->declared($row, $skill);

            return $row->refresh();
        });
    }

    /**
     * Cambiar la propia declaración (nivel, vencimiento, evidencia) la vuelve a dejar declarada para que el jefe valide.
     *
     * @param  array<string, mixed>  $input
     */
    public function redeclare(string $userId, EmploymentSkill $row, array $input): EmploymentSkill
    {
        $skill = $this->activeSkill((string) $row->skill_id);
        if (isset($input['declared_level'])) {
            $this->assertLevel($skill, (int) $input['declared_level']);
        }
        $this->assertExpiry($skill, $input + ['expires_on' => $row->expires_on]);

        return DB::transaction(function () use ($row, $skill, $input): EmploymentSkill {
            $before = $this->snapshot($row);
            $row->fill(array_intersect_key($input, array_flip(['declared_level', 'expires_on', 'certificate_number', 'issuer', 'evidence_note'])));
            $row->fill(['status' => 'declared', 'decision_comment' => null, 'expiry_alerted_on' => null])->save();
            $this->audit->record('performance.skill.redeclared', 'employment_skill', (string) $row->id, $before, $this->snapshot($row));
            $this->declared($row, $skill);

            return $row->refresh();
        });
    }

    public function validate(string $userId, EmploymentSkill $row, ?int $level, ?string $comment): EmploymentSkill
    {
        $this->assertValidator($userId, $row);
        if (! in_array($row->status, ['declared', 'expired'], true) && ! $this->needsRevalidation($row)) {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.skills.not_pending'));
        }
        $skill = Skill::query()->whereKey($row->skill_id)->firstOrFail();
        $final = $level ?? (int) ($row->declared_level ?? $row->level);
        $this->assertLevel($skill, $final);
        $months = $skill->validity_months !== null ? (int) $skill->validity_months : (int) ($this->parameters->value('habilidades.vigencia_validacion_meses') ?? 24);

        return DB::transaction(function () use ($userId, $row, $skill, $final, $comment, $months): EmploymentSkill {
            $before = $this->snapshot($row);
            $row->fill(['level' => $final, 'status' => 'validated', 'validated_by_user_id' => $userId, 'validated_at' => now(), 'source' => 'manager',
                'revalidate_on' => CarbonImmutable::now()->addMonths($months)->toDateString(), 'decision_comment' => $comment])->save();
            $this->audit->record('performance.skill.validated', 'employment_skill', (string) $row->id, $before, $this->snapshot($row));
            $this->outbox->record(DomainEventTypes::SKILL_VALIDATED, 'employment_skill', (string) $row->id,
                ['employment_skill_id' => (string) $row->id, 'employment_id' => (string) $row->employment_id, 'skill_id' => (string) $skill->id, 'level' => $final]);

            return $row->refresh();
        });
    }

    public function reject(string $userId, EmploymentSkill $row, string $comment): EmploymentSkill
    {
        $this->assertValidator($userId, $row);
        if ($row->status !== 'declared') {
            throw new AyniException('invalid_transition', 409, (string) trans('performance.skills.not_pending'));
        }
        $before = $this->snapshot($row);
        $row->fill(['status' => 'rejected', 'decision_comment' => $comment, 'validated_by_user_id' => $userId, 'validated_at' => now()])->save();
        $this->audit->record('performance.skill.rejected', 'employment_skill', (string) $row->id, $before, $this->snapshot($row));

        return $row->refresh();
    }

    public function needsRevalidation(EmploymentSkill $row, ?string $today = null): bool
    {
        return $row->status === 'validated' && $row->revalidate_on !== null && substr((string) $row->revalidate_on, 0, 10) < ($today ?? now()->toDateString());
    }

    /**
     * Tarea diaria: certificaciones vencidas pasan a «vencida»; las que vencen dentro del aviso y las validaciones que
     * pasaron su vigencia avisan al titular y a su jefe una sola vez por fecha.
     */
    public function sweep(string $today): int
    {
        $notice = (int) ($this->parameters->value('habilidades.aviso_vencimiento_dias') ?? 30);
        $limit = CarbonImmutable::parse($today)->addDays($notice)->toDateString();
        $count = 0;
        $rows = EmploymentSkill::query()->whereIn('status', ['declared', 'validated'])
            ->where(fn ($q) => $q->where(fn ($w) => $w->whereNotNull('expires_on')->where('expires_on', '<=', $limit))
                ->orWhere(fn ($w) => $w->whereNotNull('revalidate_on')->where('revalidate_on', '<=', $limit)))
            ->get();
        foreach ($rows as $row) {
            $date = collect([$row->expires_on, $row->revalidate_on])->filter()->map(fn ($d): string => substr((string) $d, 0, 10))->sort()->first();
            DB::transaction(function () use ($row, $date, $today, &$count): void {
                if ($row->expires_on !== null && substr((string) $row->expires_on, 0, 10) < $today) {
                    $before = $this->snapshot($row);
                    $row->status = 'expired';
                    $row->save();
                    $this->audit->record('performance.skill.expired', 'employment_skill', (string) $row->id, $before, $this->snapshot($row));
                }
                if ($row->expiry_alerted_on !== null && substr((string) $row->expiry_alerted_on, 0, 10) >= substr((string) $date, 0, 10)) {
                    return;
                }
                $row->expiry_alerted_on = $today;
                $row->save();
                $this->outbox->record(DomainEventTypes::SKILL_CERTIFICATION_EXPIRING, 'employment_skill', (string) $row->id,
                    ['employment_skill_id' => (string) $row->id, 'employment_id' => (string) $row->employment_id, 'expires_on' => (string) $date]);
                $skill = (string) DB::table('skills')->where('id', $row->skill_id)->value('name');
                $users = array_values(array_unique(array_merge($this->access->ownerUsers((string) $row->employment_id), $this->access->managerUsers((string) $row->employment_id))));
                $this->notifier->notify('skills.expiring', $users, ['employee' => (string) $this->access->personName((string) $row->employment_id), 'skill' => $skill, 'date' => (string) $date], 'employment_skill', (string) $row->id);
                $count++;
            });
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    public function view(EmploymentSkill $row): array
    {
        $skill = DB::table('skills')->where('id', $row->skill_id)->first(['code', 'name', 'category', 'kind', 'max_level']);
        $today = now()->toDateString();
        $expiresOn = $row->expires_on === null ? null : substr((string) $row->expires_on, 0, 10);

        return [
            'id' => (string) $row->id, 'employment_id' => (string) $row->employment_id,
            'person_name' => $this->access->personName((string) $row->employment_id),
            'skill_id' => (string) $row->skill_id, 'skill_code' => $skill?->code, 'skill_name' => $skill?->name, 'category' => $skill?->category,
            'kind' => $skill?->kind, 'max_level' => $skill === null ? null : (int) $skill->max_level,
            'declared_level' => $row->declared_level === null ? null : (int) $row->declared_level,
            'level' => $row->level === null ? null : (int) $row->level,
            'status' => (string) $row->status,
            'needs_revalidation' => $this->needsRevalidation($row),
            'expires_on' => $expiresOn, 'expired' => $expiresOn !== null && $expiresOn < $today,
            'revalidate_on' => $row->revalidate_on === null ? null : substr((string) $row->revalidate_on, 0, 10),
            'certificate_number' => $row->certificate_number, 'issuer' => $row->issuer, 'evidence_note' => $row->evidence_note,
            'decision_comment' => $row->decision_comment,
            'validated_at' => $row->validated_at === null ? null : CarbonImmutable::parse($row->validated_at)->toIso8601String(),
            'validated_by_name' => $row->validated_by_user_id === null ? null : DB::table('users')->where('id', $row->validated_by_user_id)->value('display_name'),
            'updated_at' => $row->updated_at === null ? null : CarbonImmutable::parse($row->updated_at)->toIso8601String(),
        ];
    }

    public function canValidate(string $userId, EmploymentSkill $row): bool
    {
        return ! in_array((string) $row->employment_id, $this->access->ownEmployments($userId), true)
            && $this->access->reaches($userId, 'performance.skills.validate', (string) $row->employment_id, false);
    }

    private function assertValidator(string $userId, EmploymentSkill $row): void
    {
        if (! $this->canValidate($userId, $row)) {
            throw new AyniException('forbidden', 403, (string) trans('performance.skills.not_validator'));
        }
    }

    private function declared(EmploymentSkill $row, Skill $skill): void
    {
        $this->outbox->record(DomainEventTypes::SKILL_DECLARED, 'employment_skill', (string) $row->id,
            ['employment_skill_id' => (string) $row->id, 'employment_id' => (string) $row->employment_id, 'skill_id' => (string) $skill->id]);
        $this->notifier->notify('skills.validation_requested', $this->access->managerUsers((string) $row->employment_id),
            ['employee' => (string) $this->access->personName((string) $row->employment_id), 'skill' => (string) $skill->name], 'employment_skill', (string) $row->id);
    }

    private function activeSkill(string $id): Skill
    {
        $skill = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? Skill::query()->whereKey($id)->first() : null;
        if (! $skill instanceof Skill || $skill->status !== 'active') {
            throw new AyniException('validation_failed', 422, (string) trans('performance.skills.unknown'));
        }

        return $skill;
    }

    private function assertLevel(Skill $skill, int $level): void
    {
        if ($level < 1 || $level > (int) $skill->max_level) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.skills.level_out_of_scale', ['max' => (int) $skill->max_level]));
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function assertExpiry(Skill $skill, array $input): void
    {
        if ($skill->kind === 'certification' && empty($input['expires_on']) && empty($input['certificate_number'])) {
            throw new AyniException('validation_failed', 422, (string) trans('performance.skills.certificate_data'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(EmploymentSkill $row): array
    {
        return ['status' => (string) $row->status, 'declared_level' => $row->declared_level, 'level' => $row->level,
            'expires_on' => $row->expires_on === null ? null : substr((string) $row->expires_on, 0, 10)];
    }
}
