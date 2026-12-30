<?php

namespace App\Modules\Payroll\Infrastructure\Setup;

use App\Modules\Payroll\Application\LegalParameterCatalog;
use App\Modules\Payroll\Application\PayrollLegalTables;
use App\Modules\Payroll\Infrastructure\Country\DataPayrollCountryPack;
use App\Shared\Setup\SetupStep;
use App\Shared\Time\LocalDate;

/**
 * IMP-3 · P-22 · Paso de la puesta en marcha: los valores legales que exige el régimen por defecto y las tablas de las
 * administradoras de pensiones tienen valor vigente hoy y están validados. Un valor «por validar» permite probar el
 * cálculo, pero no pagar una planilla real, así que la puesta en marcha no se anuncia completa.
 */
final class LegalValuesSetupStep implements SetupStep
{
    public function __construct(private readonly PayrollLegalTables $tables) {}

    public function code(): string
    {
        return 'payroll_parameters';
    }

    public function order(): int
    {
        return 85;
    }

    public function moduleCode(): string
    {
        return 'payroll';
    }

    public function link(): string
    {
        return '/nomina/parametros';
    }

    public function isDone(): bool
    {
        $today = LocalDate::string();
        $regime = (new DataPayrollCountryPack(LegalParameterCatalog::country()))->defaultRegime();
        if ($regime === null) {
            return false;
        }
        foreach ($this->tables->regimeParameters($regime, $today)['parameters'] as $parameter) {
            if ($parameter['required'] && ($parameter['missing'] || $parameter['pending_validation'])) {
                return false;
            }
        }
        foreach ($this->tables->pensionFundRates($today)['funds'] as $fund) {
            if ($fund['missing'] || ! $fund['verified']) {
                return false;
            }
        }

        return true;
    }
}
