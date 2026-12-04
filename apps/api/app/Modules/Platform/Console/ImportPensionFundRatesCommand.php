<?php

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Application\Console\ConsoleAudit;
use App\Shared\LegalParameters\PensionFundRates;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * PAR-2 · QA-17 · Carga desde el servidor las tablas de las AFP (aporte, comisiones, prima de seguro y remuneración
 * máxima asegurable) con el mismo formato y validaciones que POST /platform/pension-fund-rates/import. Las filas con
 * verified=0 quedan «por validar»: el cálculo las usa con aviso y el periodo no cierra hasta confirmarlas.
 */
final class ImportPensionFundRatesCommand extends Command
{
    protected $signature = 'gestia:pension-rates:import {file : Ruta del CSV} {--source= : Fuente para las filas que no la traen}';

    protected $description = 'Carga las tablas de las AFP desde un CSV (todo o nada)';

    public function handle(PensionFundRates $rates, ConsoleAudit $audit): int
    {
        try {
            $loaded = $rates->importCsv((string) $this->argument('file'), $this->option('source') === null ? null : (string) $this->option('source'));
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->error($field.': '.implode(' ', $messages));
            }

            return self::FAILURE;
        }
        $audit->record('pension_fund_rate.imported', null, 'pension_fund_rate', null, null, ['rows' => count($loaded), 'via' => 'console_command']);
        foreach ($loaded as $rate) {
            $this->line(sprintf('%s desde %s · aporte %s %% · flujo %s %% · prima %s %% · RMA %s%s',
                $rate['fund_code'], $rate['valid_from'], $rate['contribution_rate'] ?? '-', $rate['commission_flow_rate'] ?? '-',
                $rate['insurance_premium_rate'] ?? '-', $rate['max_insurable_remuneration'] ?? '-', $rate['verified'] ? '' : ' · por validar'));
        }
        $this->info(count($loaded).' tablas de AFP cargadas.');

        return self::SUCCESS;
    }
}
