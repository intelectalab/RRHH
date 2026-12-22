<?php

namespace App\Shared\Integrations\WhatsApp;

use App\Shared\Security\FieldCipher;
use Illuminate\Support\Facades\DB;

/**
 * WHA-1 · Credenciales de la organización en la API oficial de Meta. El número y la cuenta de WhatsApp son de cada
 * organización; la clave secreta de la app y, si se usa, el token de sistema son de la plataforma (proveedor de Meta).
 */
final readonly class MetaCredentials
{
    public const PROVIDER = 'meta_cloud';

    public function __construct(
        public string $phoneNumberId,
        public string $businessAccountId,
        public string $accessToken,
    ) {}

    /** Credenciales guardadas de la organización actual; null si falta alguna. */
    public static function current(): ?self
    {
        $encrypted = DB::table('message_channels')->where('channel', 'whatsapp')->where('provider', self::PROVIDER)->value('config_enc');
        $config = is_string($encrypted) && $encrypted !== '' ? json_decode(FieldCipher::decrypt($encrypted), true) : [];
        $config = is_array($config) ? $config : [];
        $token = (string) ($config['access_token'] ?? '');
        $token = $token !== '' ? $token : (string) config('integrations.meta.system_token', '');
        $phone = (string) ($config['phone_number_id'] ?? '');
        $account = (string) ($config['business_account_id'] ?? '');

        return $phone === '' || $account === '' || $token === '' ? null : new self($phone, $account, $token);
    }
}
