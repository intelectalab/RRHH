<?php

namespace App\Modules\Grievances\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-37 · Denuncia: recibida → admitida → en investigación → con informe → resuelta → cerrada, o no admitida. Las
 * denuncias de hostigamiento sexual (ME-48) se deciden en lugar de resolverse: la decisión deja la denuncia resuelta.
 */
final class ComplaintStateMachine extends StateMachine
{
    public const ADMIT = 'admit';

    public const DISMISS = 'dismiss';

    public const ASSIGN = 'assign';

    public const ISSUE_REPORT = 'issue_report';

    public const RESOLVE = 'resolve';

    public const CLOSE = 'close';

    public function transitions(): array
    {
        return [
            'received' => [self::ADMIT => 'admitted', self::DISMISS => 'dismissed'],
            'admitted' => [self::ASSIGN => 'under_investigation'],
            'under_investigation' => [self::ASSIGN => 'under_investigation', self::ISSUE_REPORT => 'report_issued'],
            'report_issued' => [self::RESOLVE => 'resolved'],
            'resolved' => [self::CLOSE => 'closed'],
            'closed' => [],
            'dismissed' => [],
        ];
    }
}
