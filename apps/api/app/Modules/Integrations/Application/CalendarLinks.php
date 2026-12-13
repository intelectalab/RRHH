<?php

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Infrastructure\Models\CalendarLink;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Security\FieldCipher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * INT-6 · Calendario corporativo propio. La sincronización es opcional por organización (debe haber una integración de
 * calendario activa) y por usuario (cada uno conecta el suyo y elige si recibe reuniones y si sus ausencias aprobadas
 * bloquean su calendario).
 */
final class CalendarLinks
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{links: list<array<string, mixed>>, available: list<array<string, mixed>>} */
    public function mine(string $userId): array
    {
        $links = array_values(CalendarLink::query()->where('user_id', $userId)->orderBy('created_at')->get()->map(fn (CalendarLink $l): array => $this->present($l))->all());
        $available = array_values(DB::table('integrations AS i')->join('integration_connectors AS c', 'c.code', '=', 'i.connector_code')
            ->where('c.category', 'calendar')->where('i.status', 'active')->whereNull('i.deleted_at')->orderBy('i.name')
            ->get(['i.id', 'i.name', 'i.connector_code', 'c.name AS connector_name'])
            ->map(fn (\stdClass $r): array => ['id' => (string) $r->id, 'name' => (string) $r->name, 'connector_code' => (string) $r->connector_code, 'connector_name' => (string) $r->connector_name])
            ->all());

        return ['links' => $links, 'available' => $available];
    }

    /** @param  array<string, mixed>  $input */
    public function connect(string $userId, array $input): CalendarLink
    {
        $integration = is_string($input['integration_id'] ?? null) ? $input['integration_id'] : '';
        $ok = preg_match('/^[0-9a-f-]{36}$/i', $integration) === 1 && DB::table('integrations AS i')->join('integration_connectors AS c', 'c.code', '=', 'i.connector_code')
            ->where('i.id', $integration)->where('c.category', 'calendar')->where('i.status', 'active')->whereNull('i.deleted_at')->exists();
        if (! $ok) {
            throw $this->invalid('integration_id', (string) trans('integrations.calendar.integration_unavailable'));
        }
        $email = $input['account_email'] ?? null;
        if ($email !== null && (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw $this->invalid('account_email', (string) trans('integrations.calendar.email_invalid'));
        }
        foreach (['block_absences', 'sync_meetings'] as $flag) {
            if (array_key_exists($flag, $input) && ! is_bool($input[$flag])) {
                throw $this->invalid($flag, (string) trans('integrations.calendar.flag_invalid'));
            }
        }

        return DB::transaction(function () use ($userId, $integration, $email, $input): CalendarLink {
            $link = CalendarLink::query()->where('user_id', $userId)->where('integration_id', $integration)->first() ?? new CalendarLink;
            $link->fill(['user_id' => $userId, 'integration_id' => $integration, 'status' => 'active', 'revoked_at' => null,
                'account_email_enc' => is_string($email) ? FieldCipher::encrypt(mb_strtolower($email)) : $link->account_email_enc,
                'block_absences' => (bool) ($input['block_absences'] ?? ($link->exists ? $link->block_absences : true)),
                'sync_meetings' => (bool) ($input['sync_meetings'] ?? ($link->exists ? $link->sync_meetings : true))])->save();
            $this->audit->record('calendar_link.connected', 'calendar_link', (string) $link->id, null, ['integration_id' => $integration, 'block_absences' => $link->block_absences, 'sync_meetings' => $link->sync_meetings]);

            return $link->refresh();
        });
    }

    public function revoke(string $userId, string $id): CalendarLink
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $link = CalendarLink::query()->whereKey($id)->where('user_id', $userId)->first();
        abort_unless($link instanceof CalendarLink, 404);
        if ($link->status !== 'active') {
            throw new InvalidTransitionException($link->status);
        }
        $link->fill(['status' => 'revoked', 'revoked_at' => CarbonImmutable::now()])->save();
        $this->audit->record('calendar_link.revoked', 'calendar_link', (string) $link->id, ['status' => 'active'], ['status' => 'revoked']);

        return $link->refresh();
    }

    /** @return array<string, mixed> */
    public function present(CalendarLink $l): array
    {
        $integration = DB::table('integrations')->where('id', $l->integration_id)->first(['name', 'connector_code']);

        return ['id' => (string) $l->id, 'integration_id' => (string) $l->integration_id, 'integration_name' => $integration?->name, 'connector_code' => $integration?->connector_code,
            'account_email' => $l->account_email_enc === null ? null : FieldCipher::decrypt($l->account_email_enc), 'block_absences' => (bool) $l->block_absences,
            'sync_meetings' => (bool) $l->sync_meetings, 'status' => $l->status, 'revoked_at' => $l->revoked_at === null ? null : CarbonImmutable::parse($l->revoked_at)->toIso8601String(),
            'created_at' => CarbonImmutable::parse($l->created_at)->toIso8601String()];
    }

    private function invalid(string $field, string $message): AyniException
    {
        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => 'invalid', 'message' => $message]]);
    }
}
