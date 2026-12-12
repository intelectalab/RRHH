<?php

namespace App\Modules\Reports\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Notifications\Notifier;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * RPT-5 · Programación de reportes: periodicidad (diaria, semanal, mensual) a una hora en la zona horaria elegida,
 * destinatarios, formato y canal (correo o notificación). El planificador de la plataforma (reports:deliver-scheduled)
 * entrega lo que vence.
 *  - El reporte se ejecuta con los permisos de su dueño y la entrega lo indica.
 *  - Nunca se adjuntan datos: el destinatario recibe un enlace y, al abrirlo, ve solo lo que sus permisos vigentes
 *    permiten (RN-RPT-03). Un destinatario sin acceso recibe solo el aviso, no los datos.
 *  - Si el destinatario cesó o su usuario está inactivo, su entrega se cancela y se avisa al dueño (RN-RPT-04).
 */
final class ReportScheduler
{
    public const READY_EMAIL = 'reports.scheduled_ready';

    public const READY_IN_APP = 'reports.scheduled_ready_in_app';

    public const NO_ACCESS = 'reports.scheduled_no_access';

    public const CANCELLED = 'reports.delivery_cancelled';

    public function __construct(
        private readonly ReportService $reports,
        private readonly ReportEngine $engine,
        private readonly PermissionResolver $resolver,
        private readonly Notifier $notifier,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forReport(string $reportId): array
    {
        return DB::table('report_schedules')->where('report_definition_id', $reportId)->orderBy('created_at')->get()
            ->map(fn (\stdClass $s): array => $this->present($s))->all();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(string $userId, string $reportId, array $input): array
    {
        $this->reports->find($userId, $reportId);
        $data = $this->validate($input, null);

        return DB::transaction(function () use ($userId, $reportId, $data): array {
            $id = (string) DB::table('report_schedules')->insertGetId($data + [
                'tenant_id' => TenancyScope::requireTenant(), 'report_definition_id' => $reportId, 'owner_user_id' => $userId,
            ], 'id');
            $this->audit->record('report.schedule_created', 'report_schedule', $id, null, $this->auditable($data));

            return $this->present($this->row($id));
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $userId, string $reportId, string $scheduleId, array $input): array
    {
        $this->reports->find($userId, $reportId);
        $current = $this->owned($userId, $reportId, $scheduleId);
        $data = $this->validate($input, $current);

        return DB::transaction(function () use ($scheduleId, $current, $data): array {
            DB::table('report_schedules')->where('id', $scheduleId)->update($data + ['updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);
            $this->audit->record('report.schedule_updated', 'report_schedule', $scheduleId, $this->auditable((array) $current), $this->auditable($data));

            return $this->present($this->row($scheduleId));
        });
    }

    public function delete(string $userId, string $reportId, string $scheduleId): void
    {
        $this->reports->find($userId, $reportId);
        $current = $this->owned($userId, $reportId, $scheduleId);
        DB::table('report_schedules')->where('id', $scheduleId)->update(['is_active' => false, 'next_run_at' => null, 'updated_at' => now()]);
        $this->audit->record('report.schedule_deleted', 'report_schedule', $scheduleId, $this->auditable((array) $current), ['is_active' => false]);
    }

    /**
     * Entrega las programaciones vencidas de la organización activa.
     */
    public function deliverDue(): int
    {
        $ids = DB::table('report_schedules')->where('is_active', true)->whereNotNull('next_run_at')->where('next_run_at', '<=', now())
            ->orderBy('next_run_at')->pluck('id')->map(fn ($v): string => (string) $v)->all();
        foreach ($ids as $id) {
            $this->deliver($id);
        }

        return count($ids);
    }

    public function deliver(string $scheduleId): ?string
    {
        // Se toma la programación moviendo su próxima ejecución: una segunda corrida simultánea no la repite.
        $schedule = DB::table('report_schedules')->where('id', $scheduleId)->first();
        if ($schedule === null || ! $schedule->is_active) {
            return null;
        }
        $next = $this->nextRun((array) $schedule, CarbonImmutable::now());
        $taken = DB::table('report_schedules')->where('id', $scheduleId)->where('next_run_at', $schedule->next_run_at)
            ->update(['next_run_at' => $next, 'last_run_at' => now(), 'cron' => $this->cron((array) $schedule)]);
        if ($taken === 0) {
            return null;
        }
        $ownerId = (string) $schedule->owner_user_id;
        $report = DB::table('report_definitions')->where('id', $schedule->report_definition_id)->whereNull('deleted_at')->first();
        $ownerPerms = $this->resolver->for($ownerId);
        if ($report === null || ! $ownerPerms->has('reports.reports.run') || $this->reports->visibleQuery($ownerId)->where('d.id', $report->id)->doesntExist()) {
            DB::table('report_schedules')->where('id', $scheduleId)->update(['is_active' => false]);
            $this->audit->record('report.schedule_suspended', 'report_schedule', $scheduleId, null, ['reason' => 'owner_without_access']);

            return null;
        }

        $previous = app('request');
        $request = Request::create('/', 'GET');
        $request->setUserResolver(fn () => new GenericUser(['id' => $ownerId]));
        app()->instance('request', $request);
        try {
            try {
                $norm = $this->engine->normalize($this->reports->definitionOf($report), $ownerPerms, false);
                $result = $this->engine->execute($norm['definition'], $ownerId, $ownerPerms, max(1, (int) config('security.export_max_rows', 50000)));
            } catch (ValidationException) {
                DB::table('report_schedules')->where('id', $scheduleId)->update(['is_active' => false]);
                $this->audit->record('report.schedule_suspended', 'report_schedule', $scheduleId, null, ['reason' => 'nothing_visible']);

                return null;
            }

            return DB::transaction(function () use ($schedule, $scheduleId, $report, $ownerId, $norm, $result): string {
                $runId = $this->reports->insertRun(['name' => (string) $report->name, 'report_definition_id' => (string) $report->id, 'predefined_code' => null],
                    $ownerId, $ownerId, ['definition' => $norm['definition'], 'format' => $schedule->format], 'completed', $result['row_count'], $scheduleId);
                $this->reports->logSensitive($norm, $result['rows'], $ownerId, 'view', (string) $report->id);
                $owner = (string) DB::table('users')->where('id', $ownerId)->value('display_name');
                $deliveries = [];
                foreach ($this->recipients($schedule) as $userId) {
                    $status = $this->recipientStatus($userId, $ownerId, (string) $report->id);
                    $deliveries[] = ['user_id' => $userId, 'status' => $status];
                    $vars = ['report' => (string) $report->name, 'owner' => $owner, 'run_id' => $runId];
                    match ($status) {
                        'delivered' => $this->notifier->notify($schedule->channel === 'email' ? self::READY_EMAIL : self::READY_IN_APP, [$userId], $vars + ['rows' => $result['row_count']], 'report_run', $runId),
                        'no_access' => $this->notifier->notify(self::NO_ACCESS, [$userId], $vars, 'report_definition', (string) $report->id),
                        default => $this->notifier->notify(self::CANCELLED, [$ownerId], $vars + ['recipient' => (string) DB::table('users')->where('id', $userId)->value('display_name')], 'report_definition', (string) $report->id),
                    };
                }
                DB::table('report_runs')->where('id', $runId)->update([
                    'deliveries' => json_encode($deliveries, JSON_THROW_ON_ERROR),
                    'result' => json_encode(['columns' => $result['columns'], 'rows' => $result['rows'], 'truncated' => $result['truncated'], 'omitted_fields' => $norm['omitted'],
                        'visualization' => $norm['definition']['visualization']], JSON_THROW_ON_ERROR),
                ]);
                $this->audit->record('report.delivered', 'report_schedule', $scheduleId, null, ['run_id' => $runId, 'executed_as_user_id' => $ownerId, 'deliveries' => $deliveries]);

                return $runId;
            });
        } finally {
            app()->instance('request', $previous);
        }
    }

    /**
     * Próxima ejecución en UTC, calculada en la zona horaria de la programación.
     *
     * @param  array<string, mixed>  $s
     */
    public function nextRun(array $s, CarbonImmutable $after): CarbonImmutable
    {
        $tz = is_string($s['timezone'] ?? null) && $s['timezone'] !== '' ? $s['timezone'] : 'UTC';
        [$h, $m] = array_map('intval', explode(':', (string) ($s['run_time'] ?? '07:00')));
        $local = $after->setTimezone($tz);
        $candidate = $local->setTime($h, $m);
        $frequency = (string) ($s['frequency'] ?? 'weekly');
        for ($i = 0; $i < 400; $i++) {
            $ok = match ($frequency) {
                'daily' => true,
                'weekly' => $candidate->dayOfWeekIso === (int) ($s['weekday'] ?? 1),
                default => $candidate->day === (int) ($s['day_of_month'] ?? 1),
            };
            if ($ok && $candidate->greaterThan($local)) {
                return $candidate->utc();
            }
            $candidate = $candidate->addDay()->setTime($h, $m);
        }

        throw new AyniException('invalid_schedule', 422);
    }

    /**
     * @param  array<string, mixed>  $s
     */
    private function cron(array $s): string
    {
        [$h, $m] = array_map('intval', explode(':', (string) ($s['run_time'] ?? '07:00')));

        return match ((string) ($s['frequency'] ?? 'weekly')) {
            'daily' => "{$m} {$h} * * *",
            'weekly' => "{$m} {$h} * * ".((int) ($s['weekday'] ?? 1) % 7),
            default => "{$m} {$h} ".((int) ($s['day_of_month'] ?? 1)).' * *',
        };
    }

    /**
     * delivered · no_access (sin permiso o sin acceso al reporte: solo el aviso) · cancelled (cesó o inactivo, RN-RPT-04).
     */
    private function recipientStatus(string $userId, string $ownerId, string $reportId): string
    {
        $user = DB::table('users')->where('id', $userId)->first(['status', 'person_id']);
        if ($user === null || $user->status !== 'active') {
            return 'cancelled';
        }
        if ($user->person_id !== null) {
            $employments = DB::table('employments')->where('person_id', $user->person_id)->whereNull('deleted_at')->whereNotIn('status', ['cancelled', 'pending'])->pluck('status');
            if ($employments->isNotEmpty() && $employments->intersect(['active', 'suspended', 'terminating'])->isEmpty()) {
                return 'cancelled';
            }
        }
        $perms = $this->resolver->for($userId);
        if (! $perms->has('reports.reports.view') || ($userId !== $ownerId && $this->reports->visibleQuery($userId)->where('d.id', $reportId)->doesntExist())) {
            return 'no_access';
        }

        return 'delivered';
    }

    /**
     * @return array<int, string>
     */
    private function recipients(\stdClass $schedule): array
    {
        $r = json_decode((string) $schedule->recipients, true);

        return is_array($r) && is_array($r['user_ids'] ?? null) ? array_values(array_filter($r['user_ids'], 'is_string')) : [];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validate(array $input, ?\stdClass $current): array
    {
        $c = $current === null ? [] : (array) $current;
        $get = fn (string $k, mixed $default = null): mixed => array_key_exists($k, $input) ? $input[$k] : ($c[$k] ?? $default);
        $errors = [];
        $frequency = $get('frequency', 'weekly');
        if (! in_array($frequency, ['daily', 'weekly', 'monthly'], true)) {
            $errors['frequency'][] = (string) trans('reports.errors.frequency_invalid');
        }
        $time = $get('run_time', '07:00');
        if (! is_string($time) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            $errors['run_time'][] = (string) trans('reports.errors.time_invalid');
        }
        $weekday = $get('weekday');
        if ($frequency === 'weekly' && (! is_int($weekday) || $weekday < 1 || $weekday > 7)) {
            $errors['weekday'][] = (string) trans('reports.errors.weekday_invalid');
        }
        $day = $get('day_of_month');
        if ($frequency === 'monthly' && (! is_int($day) || $day < 1 || $day > 28)) {
            $errors['day_of_month'][] = (string) trans('reports.errors.day_invalid');
        }
        $tz = $get('timezone') ?? DB::table('current_tenant')->value('timezone') ?? 'America/Lima';
        if (! is_string($tz) || ! in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            $errors['timezone'][] = (string) trans('reports.errors.timezone_invalid');
        }
        $format = $get('format', 'xlsx');
        if (! in_array($format, ExportService::FORMATS, true)) {
            $errors['format'][] = (string) trans('reports.errors.format_invalid');
        }
        $channel = $get('channel', 'email');
        if (! in_array($channel, ['email', 'notification'], true)) {
            $errors['channel'][] = (string) trans('reports.errors.channel_invalid');
        }
        $recipients = $get('recipients');
        if (is_string($recipients)) {
            $recipients = json_decode($recipients, true);
        }
        $ids = is_array($recipients) && is_array($recipients['user_ids'] ?? null) ? $recipients['user_ids'] : null;
        if ($ids === null || $ids === [] || count($ids) > 50
            || array_filter($ids, fn ($v): bool => ! is_string($v) || preg_match('/^[0-9a-f-]{36}$/i', $v) !== 1) !== []
            || DB::table('users')->whereIn('id', $ids)->count() !== count(array_unique($ids))) {
            $errors['recipients'][] = (string) trans('reports.errors.recipients_invalid');
        }
        $active = $get('is_active', true);
        if (! is_bool($active)) {
            $errors['is_active'][] = (string) trans('reports.errors.boolean');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        /** @var array<int, string> $ids */
        $data = ['frequency' => $frequency, 'run_time' => $time, 'weekday' => $frequency === 'weekly' ? $weekday : null, 'day_of_month' => $frequency === 'monthly' ? $day : null,
            'timezone' => $tz, 'format' => $format, 'channel' => $channel, 'recipients' => json_encode(['user_ids' => array_values(array_unique($ids))], JSON_THROW_ON_ERROR), 'is_active' => $active];
        $data['cron'] = $this->cron($data);
        $data['next_run_at'] = $active ? $this->nextRun($data, CarbonImmutable::now()) : null;

        return $data;
    }

    private function owned(string $userId, string $reportId, string $scheduleId): \stdClass
    {
        $s = preg_match('/^[0-9a-f-]{36}$/i', $scheduleId) === 1 ? DB::table('report_schedules')->where('id', $scheduleId)->where('report_definition_id', $reportId)->first() : null;
        if ($s === null || (string) $s->owner_user_id !== $userId) {
            throw new AyniException('not_found', 404);
        }

        return $s;
    }

    private function row(string $id): \stdClass
    {
        return DB::table('report_schedules')->where('id', $id)->first() ?? throw new AyniException('not_found', 404);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function auditable(array $data): array
    {
        return array_intersect_key($data, array_flip(['frequency', 'run_time', 'weekday', 'day_of_month', 'timezone', 'format', 'channel', 'recipients', 'is_active']));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $s): array
    {
        $r = json_decode((string) $s->recipients, true);

        return ['id' => (string) $s->id, 'report_definition_id' => (string) $s->report_definition_id, 'owner_user_id' => $s->owner_user_id,
            'frequency' => (string) $s->frequency, 'run_time' => (string) $s->run_time, 'weekday' => $s->weekday === null ? null : (int) $s->weekday,
            'day_of_month' => $s->day_of_month === null ? null : (int) $s->day_of_month, 'timezone' => $s->timezone, 'format' => (string) $s->format,
            'channel' => (string) $s->channel, 'recipients' => ['user_ids' => is_array($r) && is_array($r['user_ids'] ?? null) ? $r['user_ids'] : []],
            'is_active' => (bool) $s->is_active, 'last_run_at' => ReportService::iso($s->last_run_at), 'next_run_at' => ReportService::iso($s->next_run_at)];
    }
}
