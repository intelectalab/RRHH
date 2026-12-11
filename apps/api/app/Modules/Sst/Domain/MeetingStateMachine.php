<?php

namespace App\Modules\Sst\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-47 · Sesión del comité de SST: Programada → Convocada → Realizada (o Sin quórum) → Acta redactada → Acta firmada;
 * se cancela con motivo antes de sesionar. El acta firmada ya no se edita (RN-SST-18).
 */
final class MeetingStateMachine extends StateMachine
{
    public const CALL = 'call';

    public const RECORD_SESSION = 'record_session';

    public const RECORD_NO_QUORUM = 'record_no_quorum';

    public const DRAFT_MINUTES = 'draft_minutes';

    public const SIGN_MINUTES = 'sign_minutes';

    public const CANCEL = 'cancel';

    public function transitions(): array
    {
        return [
            'scheduled' => [self::CALL => 'called', self::CANCEL => 'cancelled'],
            'called' => [self::RECORD_SESSION => 'held', self::RECORD_NO_QUORUM => 'no_quorum', self::CANCEL => 'cancelled'],
            'held' => [self::DRAFT_MINUTES => 'minutes_drafted'],
            'minutes_drafted' => [self::DRAFT_MINUTES => 'minutes_drafted', self::SIGN_MINUTES => 'minutes_signed'],
        ];
    }
}
