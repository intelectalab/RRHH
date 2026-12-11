<?php

namespace App\Modules\Assets\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Security\BlindIndex;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ACT-4 · Matriz de EPP por puesto · ACT-5 · Entrega con firma y vencimientos · ACT-6 · Uniformes y tallas.
 *
 *  - ppe_items: catálogo de EPP y uniformes con escala de tallas y vida útil por tipo de equipo.
 *  - ppe_requirements: kit por puesto (y opcionalmente sede o peligro de la matriz IPERC), con cantidad y periodo de
 *    reposición propio; sin periodo propio rige la vida útil del equipo.
 *  - Entrega: se registra con sus equipos y queda «entregada» hasta que el trabajador firma desde su portal (web o
 *    móvil) o en el kiosko con su documento; al firmar pasa a «firmada». El vencimiento de cada equipo sale de su
 *    periodo de reposición o de su vida útil.
 *  - RN-ACT-06 · Antes del vencimiento (parámetro activos.aviso_reposicion_epp_dias) se crea la tarea de reposición.
 *  - RN-ACT-07 · Al ingresar a un puesto con kit (alta o cambio de puesto) se crea la tarea de entrega.
 *  - ACT-6 · Tallas por escala desde el portal; el pedido de uniformes se arma con las tallas registradas y la
 *    siguiente entrega se programa con el periodo de la política (requisito del puesto).
 */
final class Ppe
{
    public function __construct(
        private readonly AssetsAccess $access,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly Notifier $notifier,
        private readonly ParameterResolver $parameters,
    ) {}

    // ---------------------------------------------------------------- catálogo

    /** @return list<array<string, mixed>> */
    public function items(?string $kind): array
    {
        return array_values(DB::table('ppe_items')->whereNull('deleted_at')->when($kind !== null, fn ($q) => $q->where('kind', $kind))->orderBy('name')->get()
            ->map(fn (\stdClass $i): array => $this->presentItem($i))->all());
    }

    /** @return array<string, mixed> */
    public function item(string $id): array
    {
        return $this->presentItem($this->findItem($id));
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function saveItem(?string $id, array $in): array
    {
        $before = $id === null ? null : $this->findItem($id);
        $data = [];
        foreach (['code', 'name'] as $f) {
            if (array_key_exists($f, $in) || $id === null) {
                $v = is_string($in[$f] ?? null) ? trim($in[$f]) : '';
                if ($v === '') {
                    throw AssetsAccess::invalid($f, (string) trans('assets.validation.required', ['field' => $f]));
                }
                $data[$f] = mb_substr($f === 'code' ? strtoupper($v) : $v, 0, 120);
            }
        }
        if (array_key_exists('kind', $in) || $id === null) {
            if (! in_array($in['kind'] ?? null, ['ppe', 'uniform'], true)) {
                throw AssetsAccess::invalid('kind', (string) trans('assets.validation.kind'));
            }
            $data['kind'] = $in['kind'];
        }
        foreach (['size_scale', 'standard_reference'] as $f) {
            if (array_key_exists($f, $in)) {
                $data[$f] = is_string($in[$f]) && trim($in[$f]) !== '' ? mb_substr(trim($in[$f]), 0, 120) : null;
            }
        }
        if (array_key_exists('useful_life_days', $in)) {
            $v = $in['useful_life_days'];
            if ($v !== null && (! is_int($v) || $v < 1 || $v > 3650)) {
                throw AssetsAccess::invalid('useful_life_days', (string) trans('assets.ppe.useful_life_invalid'));
            }
            $data['useful_life_days'] = $v;
        }
        if (array_key_exists('stock_tracking', $in)) {
            $data['stock_tracking'] = (bool) $in['stock_tracking'];
        }
        if (isset($data['code']) && DB::table('ppe_items')->where('code', $data['code'])->whereNull('deleted_at')->when($id !== null, fn ($q) => $q->where('id', '<>', $id))->exists()) {
            throw AssetsAccess::conflict('duplicate_code', (string) trans('assets.validation.duplicate_code'));
        }

        return DB::transaction(function () use ($id, $data, $before): array {
            if ($id === null) {
                $id = (string) DB::table('ppe_items')->insertGetId(['tenant_id' => TenancyScope::requireTenant()] + $data);
            } elseif ($data !== []) {
                DB::table('ppe_items')->where('id', $id)->update($data + ['updated_at' => now()]);
            }
            $this->audit->record($before === null ? 'ppe_item.created' : 'ppe_item.updated', 'ppe_item', $id, $before === null ? null : (array) $before, $data);

            return $this->item($id);
        });
    }

    // ---------------------------------------------------------------- kit por puesto (ACT-4)

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function requirements(array $filters): array
    {
        $q = DB::table('ppe_requirements as r')->join('ppe_items as i', 'i.id', '=', 'r.ppe_item_id')->select('r.*');
        foreach (['job_profile_id', 'site_id', 'ppe_item_id'] as $f) {
            if (isset($filters[$f])) {
                $q->where('r.'.$f, $filters[$f]);
            }
        }
        if (isset($filters['kind'])) {
            $q->where('i.kind', $filters['kind']);
        }

        return array_values($q->orderBy('i.name')->get()->map(fn (\stdClass $r): array => $this->presentRequirement($r))->all());
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function saveRequirement(?string $id, array $in): array
    {
        $before = null;
        if ($id !== null) {
            $before = DB::table('ppe_requirements')->where('id', $id)->first();
            if ($before === null) {
                throw AssetsAccess::notFound();
            }
        }
        $data = [];
        if (array_key_exists('ppe_item_id', $in) || $id === null) {
            $this->findItem(is_string($in['ppe_item_id'] ?? null) ? $in['ppe_item_id'] : '', 'ppe_item_id');
            $data['ppe_item_id'] = $in['ppe_item_id'];
        }
        foreach (['job_profile_id' => 'job_profiles', 'site_id' => 'sites', 'risk_matrix_item_id' => 'risk_matrix_items'] as $f => $table) {
            if (array_key_exists($f, $in)) {
                $v = is_string($in[$f]) && $in[$f] !== '' ? $in[$f] : null;
                if ($v !== null && ! DB::table($table)->where('id', $v)->exists()) {
                    throw AssetsAccess::invalid($f, (string) trans('assets.validation.reference', ['field' => $f]));
                }
                $data[$f] = $v;
            }
        }
        if ($id === null && ($data['job_profile_id'] ?? null) === null && ($data['site_id'] ?? null) === null && ($data['risk_matrix_item_id'] ?? null) === null) {
            throw AssetsAccess::invalid('job_profile_id', (string) trans('assets.ppe.requirement_target'));
        }
        if (array_key_exists('quantity', $in)) {
            if (! is_int($in['quantity']) || $in['quantity'] < 1 || $in['quantity'] > 50) {
                throw AssetsAccess::invalid('quantity', (string) trans('assets.ppe.quantity_invalid'));
            }
            $data['quantity'] = $in['quantity'];
        }
        if (array_key_exists('renewal_days', $in)) {
            $v = $in['renewal_days'];
            if ($v !== null && (! is_int($v) || $v < 1 || $v > 3650)) {
                throw AssetsAccess::invalid('renewal_days', (string) trans('assets.ppe.useful_life_invalid'));
            }
            $data['renewal_days'] = $v;
        }

        return DB::transaction(function () use ($id, $data, $before): array {
            if ($id === null) {
                $id = (string) DB::table('ppe_requirements')->insertGetId(['tenant_id' => TenancyScope::requireTenant()] + $data);
            } elseif ($data !== []) {
                DB::table('ppe_requirements')->where('id', $id)->update($data + ['updated_at' => now()]);
            }
            $this->audit->record($before === null ? 'ppe_requirement.created' : 'ppe_requirement.updated', 'ppe_requirement', $id, $before === null ? null : (array) $before, $data);

            return $this->presentRequirement(DB::table('ppe_requirements')->where('id', $id)->first() ?? (object) []);
        });
    }

    public function deleteRequirement(string $id): void
    {
        $r = DB::table('ppe_requirements')->where('id', $id)->first();
        if ($r === null) {
            throw AssetsAccess::notFound();
        }
        DB::transaction(function () use ($r): void {
            DB::table('ppe_requirements')->where('id', $r->id)->delete();
            $this->audit->record('ppe_requirement.deleted', 'ppe_requirement', (string) $r->id, (array) $r, null);
        });
    }

    /**
     * Kit vigente de una relación laboral: requisitos de su puesto y su sede a la fecha.
     *
     * @return list<\stdClass>
     */
    public function kitOf(string $employmentId, ?string $asOf = null): array
    {
        $a = $this->assignment($employmentId, $asOf ?? CarbonImmutable::now()->toDateString());
        if ($a === null) {
            return [];
        }

        return array_values(DB::table('ppe_requirements as r')->join('ppe_items as i', 'i.id', '=', 'r.ppe_item_id')->whereNull('i.deleted_at')
            ->where(function ($q) use ($a): void {
                $q->where(fn ($w) => $w->where('r.job_profile_id', $a->job_profile_id)->where(fn ($s) => $s->whereNull('r.site_id')->orWhere('r.site_id', $a->site_id)))
                    ->orWhere(fn ($w) => $w->whereNull('r.job_profile_id')->whereNull('r.risk_matrix_item_id')->where('r.site_id', $a->site_id));
            })->get(['r.*', 'i.name as item_name', 'i.kind as item_kind', 'i.size_scale', 'i.useful_life_days'])->all());
    }

    // ---------------------------------------------------------------- entregas (ACT-5)

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function deliveries(array $filters, string $userId): array
    {
        $q = DB::table('ppe_deliveries as d')->select('d.*');
        foreach (['employment_id', 'status', 'site_id'] as $f) {
            if (isset($filters[$f])) {
                $q->where('d.'.$f, $filters[$f]);
            }
        }
        $this->access->applyScope($q, $userId, 'assets.ppe_deliveries.view', 'd.employment_id', true);

        return array_values($q->orderByDesc('d.delivered_on')->orderByDesc('d.created_at')->limit(500)->get()->map(fn (\stdClass $d): array => $this->presentDelivery($d))->all());
    }

    /** @return array<string, mixed> */
    public function delivery(string $id, string $userId): array
    {
        return $this->presentDelivery($this->visibleDelivery($id, $userId));
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function deliver(array $in, string $userId): array
    {
        $employment = is_string($in['employment_id'] ?? null) ? $in['employment_id'] : '';
        if ($employment === '' || ! $this->access->reaches($userId, 'assets.ppe_deliveries.create', $employment)) {
            throw AssetsAccess::invalid('employment_id', (string) trans('assets.assignments.employment_invalid'));
        }
        $on = $this->date($in['delivered_on'] ?? null) ?? CarbonImmutable::now()->toDateString();
        $items = $in['items'] ?? null;
        if (! is_array($items) || $items === []) {
            throw AssetsAccess::invalid('items', (string) trans('assets.ppe.items_required'));
        }
        $kit = [];
        foreach ($this->kitOf($employment, $on) as $r) {
            $kit[(string) $r->ppe_item_id] = $r;
        }
        $rows = [];
        foreach (array_values($items) as $n => $it) {
            if (! is_array($it)) {
                throw AssetsAccess::invalid("items.{$n}", (string) trans('assets.ppe.items_required'));
            }
            $item = $this->findItem(is_string($it['ppe_item_id'] ?? null) ? $it['ppe_item_id'] : '', "items.{$n}.ppe_item_id");
            $qty = $it['quantity'] ?? 1;
            if (! is_int($qty) || $qty < 1 || $qty > 50) {
                throw AssetsAccess::invalid("items.{$n}.quantity", (string) trans('assets.ppe.quantity_invalid'));
            }
            $reason = $it['replacement_reason'] ?? 'initial';
            if (! in_array($reason, ['initial', 'renewal', 'damage', 'loss'], true)) {
                throw AssetsAccess::invalid("items.{$n}.replacement_reason", (string) trans('assets.ppe.reason_invalid'));
            }
            $size = is_string($it['size_value'] ?? null) && trim($it['size_value']) !== '' ? mb_substr(trim($it['size_value']), 0, 20) : null;
            if ($size === null && $item->size_scale !== null) {
                $size = DB::table('employment_sizes')->where('employment_id', $employment)->where('size_scale', $item->size_scale)->value('size_value');
            }
            $days = isset($kit[(string) $item->id]) && $kit[(string) $item->id]->renewal_days !== null ? (int) $kit[(string) $item->id]->renewal_days : ($item->useful_life_days === null ? null : (int) $item->useful_life_days);
            $rows[] = ['ppe_item_id' => (string) $item->id, 'quantity' => $qty, 'size_value' => $size, 'replacement_reason' => $reason,
                'expires_on' => $days === null ? null : CarbonImmutable::parse($on)->addDays($days)->toDateString()];
        }
        $site = is_string($in['site_id'] ?? null) && $in['site_id'] !== '' ? $in['site_id'] : $this->assignment($employment, $on)?->site_id;
        $notes = is_string($in['notes'] ?? null) ? mb_substr(trim($in['notes']), 0, 2000) : null;

        return DB::transaction(function () use ($employment, $on, $rows, $site, $notes, $userId): array {
            $tenant = TenancyScope::requireTenant();
            $id = (string) DB::table('ppe_deliveries')->insertGetId(['tenant_id' => $tenant, 'employment_id' => $employment, 'delivered_on' => $on,
                'delivered_by_user_id' => $userId, 'status' => 'delivered', 'site_id' => $site, 'notes' => $notes]);
            foreach ($rows as $r) {
                // Lo que se repone reemplaza a lo entregado antes del mismo equipo.
                if ($r['replacement_reason'] !== 'initial') {
                    DB::table('ppe_delivery_items as x')->join('ppe_deliveries as d', 'd.id', '=', 'x.ppe_delivery_id')->where('d.employment_id', $employment)
                        ->where('x.ppe_item_id', $r['ppe_item_id'])->whereNull('x.replaced_on')->whereNull('x.returned_on')->update(['replaced_on' => $on]);
                }
                DB::table('ppe_delivery_items')->insert(['tenant_id' => $tenant, 'ppe_delivery_id' => $id] + $r);
            }
            $this->audit->record('ppe_delivery.created', 'ppe_delivery', $id, null, ['employment_id' => $employment, 'delivered_on' => $on, 'items' => count($rows)]);
            $this->outbox->record(DomainEventTypes::PPE_DELIVERED, 'ppe_delivery', $id, ['delivery_id' => $id, 'employment_id' => $employment, 'delivered_on' => $on,
                'items' => array_map(fn (array $r): array => ['ppe_item_id' => $r['ppe_item_id'], 'quantity' => $r['quantity'], 'expires_on' => $r['expires_on']], $rows)]);
            $this->notifier->notify('ppe.delivery_to_sign', $this->access->usersOf($employment), ['date' => $on], 'ppe_delivery', $id);
            // RN-ACT-07 · La tarea de entrega del kit queda hecha.
            DB::table('hr_tasks')->where('subject_type', 'ppe_kit')->where('related_employment_id', $employment)->whereIn('status', ['pending', 'in_progress'])
                ->update(['status' => 'done', 'completed_at' => now(), 'updated_at' => now()]);

            return $this->presentDelivery(DB::table('ppe_deliveries')->where('id', $id)->first() ?? (object) []);
        });
    }

    /**
     * Firma del trabajador: desde su portal (web o móvil) o en el kiosko con su documento de identidad.
     *
     * @return array<string, mixed>
     */
    public function sign(string $id, string $userId, string $channel, string $fullName, ?string $documentNumber, ?string $ip, ?string $userAgent): array
    {
        if (! in_array($channel, ['web', 'mobile', 'kiosk'], true)) {
            throw AssetsAccess::invalid('channel', (string) trans('assets.ppe.channel_invalid'));
        }
        if (trim($fullName) === '') {
            throw AssetsAccess::invalid('full_name', (string) trans('assets.assignments.full_name_required'));
        }
        $d = DB::table('ppe_deliveries')->where('id', $id)->first();
        if ($d === null) {
            throw AssetsAccess::notFound();
        }
        $own = in_array((string) $d->employment_id, $this->access->ownEmployments($userId), true);
        if ($channel === 'kiosk') {
            // En el kiosko firma la persona frente al encargado: se valida con su documento.
            if (! $this->access->reaches($userId, 'assets.ppe_deliveries.create', (string) $d->employment_id)) {
                throw AssetsAccess::notFound();
            }
            $person = (string) DB::table('employments')->where('id', $d->employment_id)->value('person_id');
            $doc = is_string($documentNumber) ? preg_replace('/\s+/', '', $documentNumber) : '';
            $hashes = DB::table('person_documents')->where('person_id', $person)->pluck('number_hash')->map(fn ($h): string => (string) $h)->all();
            $match = false;
            foreach (['dni', 'ce', 'passport', 'ptp', 'cpp', 'other'] as $type) {
                if ($doc !== '' && in_array(BlindIndex::for('national_id', $type.':'.$doc), $hashes, true)) {
                    $match = true;
                }
            }
            if (! $match) {
                throw AssetsAccess::invalid('document_number', (string) trans('assets.ppe.document_mismatch'));
            }
        } elseif (! $own) {
            throw AssetsAccess::notFound();
        }
        if ($d->status === 'signed') {
            throw new AyniException('invalid_transition', 409, (string) trans('assets.assignments.already_signed'));
        }
        $at = CarbonImmutable::now();
        $items = DB::table('ppe_delivery_items as x')->join('ppe_items as i', 'i.id', '=', 'x.ppe_item_id')->where('x.ppe_delivery_id', $id)
            ->get(['i.name', 'x.quantity', 'x.size_value'])->map(fn (\stdClass $x): string => $x->quantity.' × '.$x->name.($x->size_value === null ? '' : ' ('.$x->size_value.')'))->implode('; ');
        $text = (string) trans('assets.ppe.act_text', ['items' => $items, 'date' => substr((string) $d->delivered_on, 0, 10)]);
        $evidence = ['full_name' => mb_substr(trim($fullName), 0, 200), 'channel' => $channel, 'ip' => $ip, 'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 500),
            'signed_at' => $at->toIso8601String(), 'text' => $text, 'hash' => hash('sha256', implode('|', [$id, $text, trim($fullName), $channel, $at->toIso8601String()]))];

        return DB::transaction(function () use ($d, $at, $channel, $evidence): array {
            DB::table('ppe_deliveries')->where('id', $d->id)->update(['status' => 'signed', 'signed_at' => $at, 'signature_channel' => $channel,
                'signature_evidence' => json_encode($evidence), 'updated_at' => now()]);
            $this->audit->record('ppe_delivery.signed', 'ppe_delivery', (string) $d->id, ['status' => (string) $d->status], ['status' => 'signed', 'channel' => $channel, 'hash' => $evidence['hash']]);

            return $this->presentDelivery(DB::table('ppe_deliveries')->where('id', $d->id)->first() ?? $d);
        });
    }

    /**
     * EPP por vencer (o vencido) por trabajador y sede, sin reponer.
     *
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    public function expiring(array $filters, string $userId): array
    {
        $within = isset($filters['within_days']) && ctype_digit($filters['within_days']) ? min(365, (int) $filters['within_days']) : 30;
        $limit = CarbonImmutable::now()->addDays($within)->toDateString();
        $q = DB::table('ppe_delivery_items as x')->join('ppe_deliveries as d', 'd.id', '=', 'x.ppe_delivery_id')->join('ppe_items as i', 'i.id', '=', 'x.ppe_item_id')
            ->join('employments as e', 'e.id', '=', 'd.employment_id')->join('people as p', 'p.id', '=', 'e.person_id')->leftJoin('sites as s', 's.id', '=', 'd.site_id')
            ->whereNotNull('x.expires_on')->where('x.expires_on', '<=', $limit)->whereNull('x.replaced_on')->whereNull('x.returned_on')
            ->whereIn('e.status', ['active', 'suspended', 'terminating']);
        if (isset($filters['site_id'])) {
            $q->where('d.site_id', $filters['site_id']);
        }
        if (isset($filters['employment_id'])) {
            $q->where('d.employment_id', $filters['employment_id']);
        }
        $this->access->applyScope($q, $userId, 'assets.ppe_deliveries.view', 'd.employment_id', true);
        $today = CarbonImmutable::now()->toDateString();

        return array_values($q->orderBy('x.expires_on')->limit(1000)->get(['x.id', 'x.ppe_item_id', 'x.quantity', 'x.size_value', 'x.expires_on', 'd.employment_id', 'd.site_id',
            'i.name as item_name', 'i.kind', 's.name as site_name', 'p.first_names', 'p.paternal_surname', 'e.employee_code'])
            ->map(fn (\stdClass $r): array => ['delivery_item_id' => (string) $r->id, 'ppe_item_id' => (string) $r->ppe_item_id, 'item_name' => (string) $r->item_name, 'kind' => (string) $r->kind,
                'quantity' => (int) $r->quantity, 'size_value' => $r->size_value, 'expires_on' => substr((string) $r->expires_on, 0, 10), 'expired' => substr((string) $r->expires_on, 0, 10) < $today,
                'employment_id' => (string) $r->employment_id, 'person_name' => trim($r->first_names.' '.$r->paternal_surname), 'employee_code' => $r->employee_code,
                'site_id' => $r->site_id === null ? null : (string) $r->site_id, 'site_name' => $r->site_name])->all());
    }

    /**
     * RN-ACT-06 · Tareas de reposición de lo que vence dentro del aviso. Idempotente: una tarea por equipo entregado.
     */
    public function sweepExpiring(): int
    {
        $created = 0;
        $today = CarbonImmutable::now();
        $rows = DB::table('ppe_delivery_items as x')->join('ppe_deliveries as d', 'd.id', '=', 'x.ppe_delivery_id')->join('ppe_items as i', 'i.id', '=', 'x.ppe_item_id')
            ->join('employments as e', 'e.id', '=', 'd.employment_id')->whereNotNull('x.expires_on')->whereNull('x.replaced_on')->whereNull('x.returned_on')->whereNull('x.reminder_sent_on')
            ->whereIn('e.status', ['active', 'suspended'])->get(['x.id', 'x.expires_on', 'd.employment_id', 'e.legal_entity_id', 'i.name']);
        foreach ($rows as $r) {
            $days = $this->parameters->value('activos.aviso_reposicion_epp_dias', (string) $r->legal_entity_id);
            $notice = is_numeric($days) ? (int) $days : 15;
            if (substr((string) $r->expires_on, 0, 10) > $today->addDays($notice)->toDateString()) {
                continue;
            }
            DB::transaction(function () use ($r, $today, &$created): void {
                $locked = DB::table('ppe_delivery_items')->where('id', $r->id)->lockForUpdate()->first(['reminder_sent_on']);
                if ($locked === null || $locked->reminder_sent_on !== null) {
                    return;
                }
                DB::table('ppe_delivery_items')->where('id', $r->id)->update(['reminder_sent_on' => $today->toDateString()]);
                DB::table('hr_tasks')->insert(['tenant_id' => TenancyScope::requireTenant(), 'title' => (string) trans('assets.ppe.renewal_task', ['item' => $r->name]),
                    'subject_type' => 'ppe_delivery_item', 'subject_id' => $r->id, 'related_employment_id' => $r->employment_id,
                    'due_on' => substr((string) $r->expires_on, 0, 10), 'priority' => 'normal', 'status' => 'pending']);
                $this->outbox->record(DomainEventTypes::PPE_EXPIRING, 'ppe_delivery_item', (string) $r->id, ['delivery_item_id' => (string) $r->id,
                    'employment_id' => (string) $r->employment_id, 'expires_on' => substr((string) $r->expires_on, 0, 10)]);
                $created++;
            });
        }

        return $created;
    }

    /**
     * RN-ACT-07 · Tarea de entrega del kit al ingresar a un puesto con EPP. Una sola por relación y puesto.
     */
    public function kitTaskFor(string $employmentId, string $asOf): void
    {
        $kit = $this->kitOf($employmentId, $asOf);
        if ($kit === []) {
            return;
        }
        $profile = (string) ($this->assignment($employmentId, $asOf)->job_profile_id ?? '');
        if (DB::table('hr_tasks')->where('subject_type', 'ppe_kit')->where('related_employment_id', $employmentId)->where('subject_id', $profile === '' ? null : $profile)->exists()) {
            return;
        }
        DB::table('hr_tasks')->insert(['tenant_id' => TenancyScope::requireTenant(), 'title' => (string) trans('assets.ppe.kit_task', ['items' => collect($kit)->pluck('item_name')->implode(', ')]),
            'subject_type' => 'ppe_kit', 'subject_id' => $profile === '' ? null : $profile, 'related_employment_id' => $employmentId, 'due_on' => $asOf, 'priority' => 'high', 'status' => 'pending']);
    }

    // ---------------------------------------------------------------- tallas y uniformes (ACT-6)

    /** @return list<array<string, mixed>> */
    public function sizes(string $employmentId): array
    {
        return array_values(DB::table('employment_sizes')->where('employment_id', $employmentId)->orderBy('size_scale')->get()
            ->map(fn (\stdClass $s): array => ['size_scale' => (string) $s->size_scale, 'size_value' => (string) $s->size_value,
                'updated_at' => CarbonImmutable::parse((string) ($s->updated_at ?? $s->created_at))->toIso8601String()])->all());
    }

    /**
     * @param  mixed  $sizes  lista de {size_scale, size_value}
     * @return list<array<string, mixed>>
     */
    public function saveSizes(string $employmentId, mixed $sizes): array
    {
        if (! is_array($sizes)) {
            throw AssetsAccess::invalid('sizes', (string) trans('assets.sizes.invalid'));
        }
        $scales = DB::table('ppe_items')->whereNull('deleted_at')->whereNotNull('size_scale')->distinct()->pluck('size_scale')->map(fn ($s): string => (string) $s)->all();
        $clean = [];
        foreach (array_values($sizes) as $n => $s) {
            $scale = is_array($s) && is_string($s['size_scale'] ?? null) ? trim($s['size_scale']) : '';
            $value = is_array($s) && is_string($s['size_value'] ?? null) ? trim($s['size_value']) : '';
            if ($scale === '' || $value === '' || mb_strlen($value) > 20) {
                throw AssetsAccess::invalid("sizes.{$n}", (string) trans('assets.sizes.invalid'));
            }
            if ($scales !== [] && ! in_array($scale, $scales, true)) {
                throw AssetsAccess::invalid("sizes.{$n}.size_scale", (string) trans('assets.sizes.unknown_scale'));
            }
            $clean[$scale] = $value;
        }

        DB::transaction(function () use ($employmentId, $clean): void {
            $before = DB::table('employment_sizes')->where('employment_id', $employmentId)->pluck('size_value', 'size_scale')->all();
            foreach ($clean as $scale => $value) {
                DB::table('employment_sizes')->updateOrInsert(['tenant_id' => TenancyScope::requireTenant(), 'employment_id' => $employmentId, 'size_scale' => $scale],
                    ['size_value' => $value, 'updated_at' => now()]);
            }
            $this->audit->record('employment_sizes.updated', 'employment', $employmentId, $before, $clean);
        });

        return $this->sizes($employmentId);
    }

    /**
     * Pedido de uniformes: por cada persona con uniformes en su kit, la talla registrada, la última entrega y la
     * siguiente según el periodo de la política; con el resumen por prenda y talla para el proveedor.
     *
     * @param  array<string, string>  $filters
     * @return array<string, mixed>
     */
    public function uniformOrder(array $filters, string $userId): array
    {
        $asOf = $this->date($filters['as_of'] ?? null) ?? CarbonImmutable::now()->toDateString();
        $horizon = $this->date($filters['due_by'] ?? null) ?? CarbonImmutable::parse($asOf)->addDays(30)->toDateString();
        $q = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->whereIn('e.status', ['active', 'suspended'])->whereNull('e.deleted_at');
        if (isset($filters['legal_entity_id'])) {
            $q->where('e.legal_entity_id', $filters['legal_entity_id']);
        }
        $this->access->applyScope($q, $userId, 'assets.ppe_deliveries.view', 'e.id');
        $lines = [];
        $summary = [];
        foreach ($q->orderBy('p.paternal_surname')->limit(2000)->get(['e.id', 'e.employee_code', 'p.first_names', 'p.paternal_surname']) as $e) {
            $a = $this->assignment((string) $e->id, $asOf);
            if ($a === null || (isset($filters['site_id']) && (string) $a->site_id !== $filters['site_id'])) {
                continue;
            }
            foreach ($this->kitOf((string) $e->id, $asOf) as $r) {
                if ($r->item_kind !== 'uniform') {
                    continue;
                }
                $last = DB::table('ppe_delivery_items as x')->join('ppe_deliveries as d', 'd.id', '=', 'x.ppe_delivery_id')->where('d.employment_id', $e->id)
                    ->where('x.ppe_item_id', $r->ppe_item_id)->max('d.delivered_on');
                $period = $r->renewal_days !== null ? (int) $r->renewal_days : ($r->useful_life_days === null ? null : (int) $r->useful_life_days);
                $next = $last === null ? $asOf : ($period === null ? null : CarbonImmutable::parse((string) $last)->addDays($period)->toDateString());
                $size = $r->size_scale === null ? null : DB::table('employment_sizes')->where('employment_id', $e->id)->where('size_scale', $r->size_scale)->value('size_value');
                $due = $next !== null && $next <= $horizon;
                $lines[] = ['employment_id' => (string) $e->id, 'person_name' => trim($e->first_names.' '.$e->paternal_surname), 'employee_code' => $e->employee_code,
                    'site_id' => $a->site_id === null ? null : (string) $a->site_id, 'ppe_item_id' => (string) $r->ppe_item_id, 'item_name' => (string) $r->item_name,
                    'size_scale' => $r->size_scale, 'size_value' => $size, 'quantity' => (int) $r->quantity,
                    'last_delivered_on' => $last === null ? null : substr((string) $last, 0, 10), 'next_due_on' => $next, 'due' => $due, 'missing_size' => $r->size_scale !== null && $size === null];
                if ($due) {
                    $key = $r->ppe_item_id.'|'.($size ?? '');
                    $summary[$key] ??= ['ppe_item_id' => (string) $r->ppe_item_id, 'item_name' => (string) $r->item_name, 'size_value' => $size, 'quantity' => 0];
                    $summary[$key]['quantity'] += (int) $r->quantity;
                }
            }
        }

        return ['as_of' => $asOf, 'due_by' => $horizon, 'lines' => $lines, 'summary' => array_values($summary)];
    }

    // ---------------------------------------------------------------- apoyo

    public function findItem(string $id, string $field = 'id'): \stdClass
    {
        $i = $id === '' ? null : DB::table('ppe_items')->where('id', $id)->whereNull('deleted_at')->first();
        if ($i === null) {
            if ($field === 'id') {
                throw AssetsAccess::notFound();
            }
            throw AssetsAccess::invalid($field, (string) trans('assets.validation.reference', ['field' => $field]));
        }

        return $i;
    }

    private function visibleDelivery(string $id, string $userId): \stdClass
    {
        $q = DB::table('ppe_deliveries as d')->where('d.id', $id)->select('d.*');
        $this->access->applyScope($q, $userId, 'assets.ppe_deliveries.view', 'd.employment_id', true);
        $d = $q->first();
        if ($d === null) {
            throw AssetsAccess::notFound();
        }

        return $d;
    }

    private function assignment(string $employmentId, string $asOf): ?\stdClass
    {
        return DB::table('employment_assignments')->where('employment_id', $employmentId)->where('valid_from', '<=', $asOf)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $asOf))->orderByDesc('valid_from')->first(['job_profile_id', 'site_id', 'org_unit_id']);
    }

    private function date(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : null;
    }

    /** @return array<string, mixed> */
    private function presentItem(\stdClass $i): array
    {
        return ['id' => (string) $i->id, 'code' => (string) $i->code, 'name' => (string) $i->name, 'kind' => (string) $i->kind, 'size_scale' => $i->size_scale,
            'useful_life_days' => $i->useful_life_days === null ? null : (int) $i->useful_life_days, 'standard_reference' => $i->standard_reference, 'stock_tracking' => (bool) $i->stock_tracking];
    }

    /** @return array<string, mixed> */
    private function presentRequirement(\stdClass $r): array
    {
        $item = DB::table('ppe_items')->where('id', $r->ppe_item_id)->first(['name', 'kind', 'useful_life_days']);

        return ['id' => (string) $r->id, 'ppe_item_id' => (string) $r->ppe_item_id, 'item_name' => $item?->name, 'item_kind' => $item?->kind,
            'job_profile_id' => $r->job_profile_id === null ? null : (string) $r->job_profile_id,
            'job_profile_name' => $r->job_profile_id === null ? null : DB::table('job_profiles')->where('id', $r->job_profile_id)->value('name'),
            'site_id' => $r->site_id === null ? null : (string) $r->site_id, 'risk_matrix_item_id' => $r->risk_matrix_item_id === null ? null : (string) $r->risk_matrix_item_id,
            'quantity' => (int) $r->quantity, 'renewal_days' => $r->renewal_days === null ? null : (int) $r->renewal_days,
            'effective_renewal_days' => $r->renewal_days !== null ? (int) $r->renewal_days : ($item?->useful_life_days === null ? null : (int) $item->useful_life_days)];
    }

    /** @return array<string, mixed> */
    private function presentDelivery(\stdClass $d): array
    {
        $person = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $d->employment_id)->first(['p.first_names', 'p.paternal_surname', 'e.employee_code']);
        $items = DB::table('ppe_delivery_items as x')->join('ppe_items as i', 'i.id', '=', 'x.ppe_item_id')->where('x.ppe_delivery_id', $d->id)->orderBy('i.name')
            ->get(['x.id', 'x.ppe_item_id', 'i.name', 'i.kind', 'x.quantity', 'x.size_value', 'x.expires_on', 'x.replacement_reason', 'x.replaced_on']);

        return array_filter([
            'id' => (string) $d->id, 'employment_id' => (string) $d->employment_id, 'person_name' => $person === null ? null : trim($person->first_names.' '.$person->paternal_surname),
            'employee_code' => $person?->employee_code, 'delivered_on' => substr((string) $d->delivered_on, 0, 10), 'site_id' => $d->site_id === null ? null : (string) $d->site_id,
            'status' => (string) $d->status, 'signed_at' => $d->signed_at === null ? null : CarbonImmutable::parse((string) $d->signed_at)->toIso8601String(),
            'signature_channel' => $d->signature_channel, 'notes' => $d->notes,
            'items' => array_values($items->map(fn (\stdClass $x): array => ['id' => (string) $x->id, 'ppe_item_id' => (string) $x->ppe_item_id, 'item_name' => (string) $x->name,
                'kind' => (string) $x->kind, 'quantity' => (int) $x->quantity, 'size_value' => $x->size_value, 'expires_on' => $x->expires_on === null ? null : substr((string) $x->expires_on, 0, 10),
                'replacement_reason' => $x->replacement_reason, 'replaced_on' => $x->replaced_on === null ? null : substr((string) $x->replaced_on, 0, 10)])->all()),
        ], fn ($v) => $v !== null);
    }
}
