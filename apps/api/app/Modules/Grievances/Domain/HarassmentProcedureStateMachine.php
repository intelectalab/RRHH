<?php

namespace App\Modules\Grievances\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-48 · Procedimiento de hostigamiento sexual (Ley 27942 y DS 014-2019-MIMP): recibida → trasladada al comité →
 * en investigación → informe emitido → decidida → cerrada. Se guarda en complaints.procedure_stage y convive con el
 * estado general de la denuncia (ME-37); la atención, las medidas y las comunicaciones son hitos con plazo, no estados.
 */
final class HarassmentProcedureStateMachine extends StateMachine
{
    public const REFER = 'refer_to_committee';

    public const START = 'start_investigation';

    public const REPORT = 'issue_report';

    public const DECIDE = 'decide';

    public const CLOSE = 'close';

    public function transitions(): array
    {
        return [
            'received' => [self::REFER => 'referred_to_committee'],
            'referred_to_committee' => [self::START => 'investigating'],
            'investigating' => [self::REPORT => 'report_issued'],
            'report_issued' => [self::DECIDE => 'decided'],
            'decided' => [self::CLOSE => 'closed'],
            'closed' => [],
        ];
    }
}
