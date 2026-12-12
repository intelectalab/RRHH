<?php

namespace App\Modules\Grievances\Application;

use App\Shared\Security\FieldCipher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * DEN-5 · RN-DEN-03 · RN-DEN-04 · Quién puede saber que un caso existe. Solo dos figuras lo ven: el receptor del canal
 * (tiene grievances.cases.admit y figura entre los receptores del canal, o el canal no los restringe) y el investigador
 * asignado sin revocar. Nadie mencionado en la denuncia lo ve, aunque tenga el rol, y los demás (también el
 * administrador de la empresa y el soporte) reciben el mismo 404 que un caso inexistente.
 */
final class GrievanceAccess
{
    /** @var array<string, list<string>> */
    private array $employmentsOf = [];

    /**
     * Ids de los casos que el usuario puede ver.
     *
     * @return list<string>
     */
    public function visibleIds(string $userId, bool $isReceiver): array
    {
        $employments = $this->employments($userId);
        $q = DB::table('complaints as c')->join('complaint_channels as ch', 'ch.id', '=', 'c.complaint_channel_id')
            ->where(function ($w) use ($userId, $isReceiver): void {
                $w->whereExists(fn ($s) => $s->from('complaint_assignments as a')->whereColumn('a.complaint_id', 'c.id')->where('a.user_id', $userId)->whereNull('a.revoked_at'));
                if ($isReceiver) {
                    $w->orWhere(fn ($r) => $r->whereNull('ch.receiver_user_ids')->orWhereRaw('jsonb_array_length(ch.receiver_user_ids) = 0')->orWhereRaw('jsonb_exists(ch.receiver_user_ids, ?)', [$userId]));
                }
            });
        if ($employments !== []) {
            $q->whereNotExists(fn ($s) => $s->from('complaint_involved_people as ip')->whereColumn('ip.complaint_id', 'c.id')->whereIn('ip.employment_id', $employments));
        }

        /** @var list<string> */
        return array_values($q->pluck('c.id')->map(fn ($id) => (string) $id)->all());
    }

    public function canSee(string $complaintId, string $userId, bool $isReceiver): bool
    {
        return in_array($complaintId, $this->visibleIds($userId, $isReceiver), true);
    }

    public function isReceiverOf(string $complaintId, string $userId, bool $hasAdmit): bool
    {
        if (! $hasAdmit || $this->isInvolved($complaintId, $userId)) {
            return false;
        }
        $list = DB::table('complaints as c')->join('complaint_channels as ch', 'ch.id', '=', 'c.complaint_channel_id')->where('c.id', $complaintId)->value('ch.receiver_user_ids');
        $ids = is_string($list) ? json_decode($list, true) : null;

        return ! is_array($ids) || $ids === [] || in_array($userId, $ids, true);
    }

    public function isAssigned(string $complaintId, string $userId): bool
    {
        return DB::table('complaint_assignments')->where('complaint_id', $complaintId)->where('user_id', $userId)->whereNull('revoked_at')->exists();
    }

    /** RN-DEN-04 · El usuario es alguna de las personas mencionadas en el caso. */
    public function isInvolved(string $complaintId, string $userId): bool
    {
        $employments = $this->employments($userId);

        return $employments !== [] && DB::table('complaint_involved_people')->where('complaint_id', $complaintId)->whereIn('employment_id', $employments)->exists();
    }

    /**
     * RN-DEN-03 · Cada lectura del caso deja su rastro en el propio caso (no en la auditoría general): quién y qué día.
     */
    public function logAccess(string $complaintId, string $userId, string $what, string $today): void
    {
        DB::table('complaint_events')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => DB::table('complaints')->where('id', $complaintId)->value('tenant_id'),
            'complaint_id' => $complaintId, 'seq' => CaseSequence::next('complaint_events', $complaintId), 'event' => 'accessed', 'actor_user_id' => $userId,
            'detail_enc' => FieldCipher::encrypt($what), 'occurred_on' => $today,
        ]);
    }

    /**
     * @return list<string>
     */
    public function employments(string $userId): array
    {
        if (! isset($this->employmentsOf[$userId])) {
            $person = DB::table('users')->where('id', $userId)->value('person_id');
            $this->employmentsOf[$userId] = array_values($person === null ? [] : DB::table('employments')->where('person_id', $person)->pluck('id')->map(fn ($id) => (string) $id)->all());
        }

        return $this->employmentsOf[$userId];
    }

    /**
     * Usuarios asignados a un caso (para avisos), sin los mencionados.
     *
     * @return list<string>
     */
    public function audience(string $complaintId): array
    {
        $users = DB::table('complaint_assignments')->where('complaint_id', $complaintId)->whereNull('revoked_at')->pluck('user_id')->map(fn ($id) => (string) $id)->all();

        return array_values(array_filter(array_unique($users), fn (string $u): bool => ! $this->isInvolved($complaintId, $u)));
    }
}
