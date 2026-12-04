<?php

namespace App\Modules\Platform\Application\Web;

use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WEB-8 · Boletín con doble confirmación: al suscribirse se envía un enlace de confirmación y la suscripción queda
 * pendiente; solo los confirmados reciben el boletín. Cada correo lleva el enlace de baja en un clic. En base solo
 * quedan los hashes de los enlaces; la finalidad del consentimiento y su fecha se guardan con la suscripción.
 */
final class Newsletter
{
    public function __construct(
        private readonly PublicFormGuard $guard,
        private readonly WebMessages $messages,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: string}
     */
    public function subscribe(array $input, ?string $ip): array
    {
        $this->guard->check($input, $ip);
        $email = mb_strtolower(trim((string) $input['email']));
        $locale = in_array($input['locale'] ?? null, ['es', 'en', 'pt'], true) ? (string) $input['locale'] : 'es';
        $existing = DB::table('web_newsletter_subscriptions')->where('email', $email)->first();
        if ($existing instanceof \stdClass && $existing->status === 'confirmed') {
            // Ya confirmado: no se envía otro correo ni se revela más que el estado genérico.
            return ['status' => 'pending'];
        }
        $confirm = Str::random(48);
        $unsubscribe = Str::random(48);

        DB::transaction(function () use ($existing, $email, $locale, $input, $confirm, $unsubscribe): void {
            $values = [
                'locale' => $locale, 'status' => 'pending',
                'confirm_token_hash' => hash('sha256', $confirm), 'unsubscribe_token_hash' => hash('sha256', $unsubscribe),
                'confirmed_at' => null, 'unsubscribed_at' => null,
                'source_page' => $input['source_page'] ?? null,
                'utm' => isset($input['utm']) ? json_encode($input['utm'], JSON_THROW_ON_ERROR) : null,
                'consent_purpose' => (string) $input['consent_purpose'], 'consent_at' => now(),
            ];
            if ($existing instanceof \stdClass) {
                DB::table('web_newsletter_subscriptions')->where('id', $existing->id)->update($values);
                $id = (string) $existing->id;
            } else {
                $id = (string) Str::uuid();
                DB::table('web_newsletter_subscriptions')->insert(['id' => $id, 'email' => $email] + $values);
            }
            // El español va sin prefijo en el sitio (gestiahr.com/boletin); los demás idiomas con el suyo.
            $base = rtrim((string) config('platform.site_url'), '/').($locale === 'es' ? '' : '/'.$locale).'/boletin';
            $this->messages->queue('newsletter_confirm', $email, $locale, 'platform.web.mail.newsletter_subject', 'platform.web.mail.newsletter_body',
                ['link' => $base.'/confirmar?token='.$confirm, 'unsubscribe' => $base.'/baja?token='.$unsubscribe], 'web_newsletter_subscription', $id);
        });

        return ['status' => 'pending'];
    }

    /**
     * @return array{status: string}
     */
    public function confirm(string $token): array
    {
        $row = $this->byToken('confirm_token_hash', $token);
        if ($row->status === 'unsubscribed') {
            throw new InvalidTransitionException('unsubscribed', [], (string) trans('platform.web.newsletter_unsubscribed'));
        }
        if ($row->status === 'pending') {
            DB::table('web_newsletter_subscriptions')->where('id', $row->id)->update(['status' => 'confirmed', 'confirmed_at' => now()]);
        }

        return ['status' => 'confirmed'];
    }

    /**
     * Baja en un clic; repetirla no falla.
     *
     * @return array{status: string}
     */
    public function unsubscribe(string $token): array
    {
        $row = $this->byToken('unsubscribe_token_hash', $token);
        if ($row->status !== 'unsubscribed') {
            DB::table('web_newsletter_subscriptions')->where('id', $row->id)->update(['status' => 'unsubscribed', 'unsubscribed_at' => now()]);
        }

        return ['status' => 'unsubscribed'];
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function list(?string $status, int $page, int $perPage): array
    {
        $query = DB::table('web_newsletter_subscriptions')->when($status !== null && $status !== '', fn ($q) => $q->where('status', $status));
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('created_at')->forPage($page, $perPage)->get();

        return ['data' => array_values($rows->map(fn ($r): array => [
            'id' => (string) $r->id, 'email' => (string) $r->email, 'locale' => $r->locale, 'status' => (string) $r->status,
            'source_page' => $r->source_page, 'consent_purpose' => (string) $r->consent_purpose, 'consent_at' => (string) $r->consent_at,
            'confirmed_at' => $r->confirmed_at, 'unsubscribed_at' => $r->unsubscribed_at, 'created_at' => (string) $r->created_at,
        ])->all()), 'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total]];
    }

    private function byToken(string $column, string $token): \stdClass
    {
        $row = strlen($token) >= 20 && strlen($token) <= 200 ? DB::table('web_newsletter_subscriptions')->where($column, hash('sha256', $token))->first() : null;
        if (! $row instanceof \stdClass) {
            throw new AyniException('not_found', 404, (string) trans('platform.web.newsletter_not_found'));
        }

        return $row;
    }
}
