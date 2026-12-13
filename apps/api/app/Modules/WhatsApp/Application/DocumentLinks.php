<?php

namespace App\Modules\WhatsApp\Application;

use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppContact;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppDocumentLink;
use App\Shared\Audit\AuditLogger;
use App\Shared\Documents\CertificateRequestChannel;
use App\Shared\Exceptions\AyniException;
use App\Shared\Payroll\PayslipDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WHA-3 · RN-WHA-03 · Enlaces de un solo uso a boletas y constancias.
 *  - El token es aleatorio (48 caracteres) y en base solo queda su hash; caduca a los whatsapp.enlace_minutos.
 *  - Abrirlo consume el enlace en una sola sentencia (dos aperturas a la vez: solo una gana) y entrega el PDF por el
 *    servicio del módulo dueño, que registra la entrega como acceso del trabajador.
 *  - Un enlace usado, vencido, de un número ya desvinculado o de un usuario inactivo responde 404, sin decir por qué.
 */
final class DocumentLinks
{
    public function __construct(
        private readonly ChannelSettings $settings,
        private readonly PayslipDelivery $payslips,
        private readonly CertificateRequestChannel $certificates,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{url: string, minutes: int, id: string}
     */
    public function create(WhatsAppContact $contact, string $userId, string $kind, string $refId): array
    {
        $token = Str::random(48);
        $minutes = $this->settings->integer(ChannelSettings::LINK, 30);
        $link = WhatsAppDocumentLink::create([
            'whatsapp_contact_id' => $contact->id, 'user_id' => $userId, 'kind' => $kind, 'ref_id' => $refId,
            'token_hash' => self::hash($token), 'expires_at' => now()->addMinutes($minutes),
        ]);
        $this->audit->record('whatsapp.document_link_created', 'whatsapp_document_link', $link->id, null, ['kind' => $kind, 'ref_id' => $refId, 'expires_at' => $link->expires_at->toIso8601String()]);

        return ['url' => $this->settings->baseUrl().'/api/v1/public/whatsapp-links/'.$token.'/file', 'minutes' => $minutes, 'id' => $link->id];
    }

    /**
     * @return array{contents: string, name: string, mime: string}
     */
    public function open(string $token, ?string $ip): array
    {
        if (preg_match('/^[A-Za-z0-9]{48}$/', $token) !== 1) {
            throw new AyniException('not_found', 404);
        }

        return DB::transaction(function () use ($token, $ip): array {
            /** @var WhatsAppDocumentLink|null $link */
            $link = WhatsAppDocumentLink::query()->where('token_hash', self::hash($token))->whereNull('used_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            if ($link === null) {
                throw new AyniException('not_found', 404);
            }
            $valid = WhatsAppContact::query()->whereKey($link->whatsapp_contact_id)->where('status', WhatsAppContact::LINKED)->where('user_id', $link->user_id)->exists()
                && DB::table('users')->where('id', $link->user_id)->where('status', 'active')->whereNull('deleted_at')->exists();
            if (! $valid) {
                throw new AyniException('not_found', 404);
            }
            $link->forceFill(['used_at' => now(), 'used_ip' => $ip])->save();
            $file = $link->kind === 'payslip'
                ? $this->payslips->openFor($link->ref_id, $link->user_id, 'whatsapp', $ip)
                : $this->certificates->openFor($link->ref_id, $link->user_id);
            $this->audit->record('whatsapp.document_link_used', 'whatsapp_document_link', $link->id, null, ['kind' => $link->kind, 'ref_id' => $link->ref_id, 'ip' => $ip]);

            return $file;
        });
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
