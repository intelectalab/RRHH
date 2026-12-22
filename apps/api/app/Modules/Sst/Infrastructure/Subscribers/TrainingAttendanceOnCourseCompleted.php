<?php

namespace App\Modules\Sst\Infrastructure\Subscribers;

use App\Modules\Sst\Application\Trainings;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * SST-6 · Una capacitación de SST apoyada en un curso del módulo de aprendizaje marca la asistencia cuando el
 * colaborador completa el curso. Idempotente: repetir el evento no duplica la asistencia.
 */
final class TrainingAttendanceOnCourseCompleted implements DomainEventSubscriber
{
    public function __construct(private readonly Trainings $trainings) {}

    public function consumerName(): string
    {
        return 'sst.training_attendance_on_course_completed';
    }

    public function handles(): array
    {
        return [DomainEventTypes::COURSE_COMPLETED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            $course = (string) ($event->payload['course_id'] ?? '');
            $employment = (string) ($event->payload['employment_id'] ?? '');
            if ($course === '' || $employment === '') {
                return;
            }
            $enrollment = (string) ($event->payload['enrollment_id'] ?? '');
            $row = $enrollment === '' ? null : DB::table('enrollments')->where('id', $enrollment)->first(['completed_at', 'score']);
            DB::transaction(fn (): int => $this->trainings->courseCompleted($course, $employment,
                $row?->completed_at === null ? LocalDate::string() : substr((string) $row->completed_at, 0, 10), $row?->score));
        });
    }
}
