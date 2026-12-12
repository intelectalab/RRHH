<?php

namespace App\Modules\Privacy\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * PRI-4 · Incidente de seguridad de datos personales: detectado → contenido y notificado (en cualquier orden) →
 * cerrado. La contención y la notificación a la autoridad son hechos independientes; cerrar exige la contención y,
 * salvo en un incidente de severidad baja, la notificación.
 */
final class PrivacyIncidentStateMachine extends StateMachine
{
    public const UPDATE = 'update';

    public const CONTAIN = 'contain';

    public const MARK_NOTIFIED = 'mark_notified';

    public const ATTACH_RECEIPT = 'attach_receipt';

    public const CLOSE = 'close';

    public function transitions(): array
    {
        $open = [self::UPDATE => null, self::CONTAIN => 'contained', self::MARK_NOTIFIED => 'notified', self::ATTACH_RECEIPT => null];

        return [
            'detected' => self::same('detected', $open),
            'assessing' => self::same('assessing', $open),
            'contained' => [self::UPDATE => 'contained', self::MARK_NOTIFIED => 'notified', self::ATTACH_RECEIPT => 'contained', self::CLOSE => 'closed'],
            'notified' => [self::UPDATE => 'notified', self::CONTAIN => 'notified', self::ATTACH_RECEIPT => 'notified', self::CLOSE => 'closed'],
        ];
    }

    /**
     * @param  array<string, string|null>  $map
     * @return array<string, string>
     */
    private static function same(string $state, array $map): array
    {
        return array_map(fn (?string $to): string => $to ?? $state, $map);
    }
}
