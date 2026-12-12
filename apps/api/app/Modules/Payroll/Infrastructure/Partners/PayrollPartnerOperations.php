<?php

namespace App\Modules\Payroll\Infrastructure\Partners;

use App\Modules\Payroll\Application\Declarations\StatutoryFilings;
use App\Modules\Payroll\Application\PayrollPeriods;
use App\Modules\Payroll\Infrastructure\Models\PayrollGroup;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Shared\Exceptions\AyniException;
use App\Shared\Partners\PartnerPayrollOperations;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * EST-3 · Pasos de planilla que un estudio contable ejecuta en lote sobre una organización cliente. Corre siempre
 * dentro del contexto de esa organización (lo fija quien llama) con la cuenta delegada de la persona del estudio,
 * y usa los mismos casos de uso que la pantalla de planilla: mismas validaciones, auditoría y eventos.
 */
final class PayrollPartnerOperations implements PartnerPayrollOperations
{
    public function __construct(
        private readonly PayrollPeriods $periods,
        private readonly StatutoryFilings $filings,
    ) {}

    public function overview(): array
    {
        TenancyScope::requireTenant();
        $out = [];
        foreach (PayrollGroup::query()->where('status', 'active')->orderBy('name')->get() as $g) {
            /** @var PayrollPeriod|null $p */
            $p = PayrollPeriod::query()->where('payroll_group_id', $g->id)->where('kind', 'regular')
                ->orderByDesc('period_year')->orderByDesc('period_number')->first();
            $out[] = [
                'payroll_group_id' => (string) $g->id, 'group_name' => (string) $g->name, 'legal_entity_id' => (string) $g->legal_entity_id,
                'period_id' => $p?->id, 'period' => $p === null ? null : sprintf('%04d-%02d', $p->period_year, $p->period_number),
                'status' => $p?->status, 'starts_on' => $p?->day('starts_on'), 'ends_on' => $p?->day('ends_on'),
                'payment_date' => $p === null || $p->payment_date === null ? null : $p->day('payment_date'),
            ];
        }

        return $out;
    }

    public function openMonth(string $month, string $userId): array
    {
        [$year, $number] = $this->month($month);
        $result = ['done' => 0, 'skipped' => 0, 'messages' => []];
        foreach (PayrollGroup::query()->where('status', 'active')->where('pay_frequency', 'monthly')->orderBy('name')->get() as $g) {
            if (PayrollPeriod::query()->where('payroll_group_id', $g->id)->where('kind', 'regular')->where('period_year', $year)->where('period_number', $number)->exists()) {
                $result['skipped']++;

                continue;
            }
            $this->step($result, (string) $g->name, fn () => $this->periods->open($g, ['kind' => 'regular', 'period_year' => $year, 'period_number' => $number], $userId, false));
        }

        return $result;
    }

    public function calculateMonth(string $month, string $userId): array
    {
        [$year, $number] = $this->month($month);
        $result = ['done' => 0, 'skipped' => 0, 'messages' => []];
        foreach ($this->monthPeriods($year, $number) as $p) {
            if (! in_array($p->status, ['open', 'incidents_closed', 'calculated'], true)) {
                $result['skipped']++;

                continue;
            }
            $this->step($result, sprintf('%04d-%02d', $year, $number), fn () => $this->periods->calculate($p, $userId));
        }

        return $result;
    }

    public function generateMonthFiles(string $month, string $userId): array
    {
        [$year, $number] = $this->month($month);
        $result = ['done' => 0, 'skipped' => 0, 'messages' => []];
        $kinds = $this->monthlyKinds();
        foreach ($this->monthPeriods($year, $number) as $p) {
            if (! in_array($p->status, ['closed', 'paid', 'accounted'], true)) {
                $result['skipped']++;

                continue;
            }
            $entity = (string) PayrollGroup::query()->whereKey($p->payroll_group_id)->value('legal_entity_id');
            foreach ($kinds as $kind) {
                $exists = DB::table('statutory_filings')->where('legal_entity_id', $entity)->where('kind', $kind)
                    ->where('period_code', sprintf('%04d%02d', $year, $number))->where('status', '<>', 'rectified')->exists();
                if ($exists) {
                    $result['skipped']++;

                    continue;
                }
                $this->step($result, $kind, fn () => $this->filings->create([
                    'legal_entity_id' => $entity, 'kind' => $kind, 'period_code' => sprintf('%04d%02d', $year, $number), 'payroll_period_id' => $p->id,
                ], $userId));
            }
        }

        return $result;
    }

    /**
     * Archivos de declaración mensuales que define el paquete del país de la organización (declaraciones.php).
     *
     * @return list<string>
     */
    private function monthlyKinds(): array
    {
        $country = strtolower((string) (DB::table('current_tenant')->value('country_code') ?? ''));
        $file = base_path('packages/country-'.$country.'/data/declaraciones.php');
        if (preg_match('/^[a-z]{2}$/', $country) !== 1 || ! is_file($file)) {
            return [];
        }
        $data = require $file;
        $kinds = is_array($data) ? (array) ($data['archivos_mensuales'] ?? []) : [];

        return array_values(array_intersect(array_map('strval', $kinds), StatutoryFilings::KINDS));
    }

    /**
     * @return iterable<PayrollPeriod>
     */
    private function monthPeriods(int $year, int $number): iterable
    {
        return PayrollPeriod::query()->where('kind', 'regular')->where('period_year', $year)->where('period_number', $number)
            ->whereIn('payroll_group_id', PayrollGroup::query()->where('status', 'active')->select('id'))->get();
    }

    /**
     * Cada paso corre en su propia transacción anidada: si falla, se anota y sigue con el siguiente (RN-EST-03).
     *
     * @param  array{done: int, skipped: int, messages: list<string>}  $result
     */
    private function step(array &$result, string $label, callable $fn): void
    {
        try {
            DB::transaction(fn () => $fn());
            $result['done']++;
        } catch (AyniException $e) {
            $result['messages'][] = $label.': '.$e->getMessage();
        } catch (Throwable $e) {
            report($e);
            $result['messages'][] = $label.': '.(string) trans('partners.batch.step_failed');
        }
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function month(string $month): array
    {
        $d = CarbonImmutable::createFromFormat('!Y-m', $month);
        if (! $d instanceof CarbonImmutable) {
            throw new AyniException('validation_failed', 422);
        }

        return [(int) $d->format('Y'), (int) $d->format('n')];
    }
}
