<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Infrastructure\Models\AttendancePin;
use App\Shared\Audit\AuditLogger;
use App\Shared\Cache\TenantCache;
use App\Shared\Exceptions\AyniException;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * ASI-4 · Credenciales personales para el kiosko.
 *
 * QR rotativo: token firmado (HMAC con la clave de la aplicación) con organización, relación, vencimiento
 * (asistencia.qr_vigencia_segundos) y un nonce de un solo uso; una captura de pantalla ya usada o vencida no
 * sirve. PIN: solo su hash; tras asistencia.pin_intentos_maximos fallos seguidos queda bloqueado
 * asistencia.pin_bloqueo_minutos.
 */
final class KioskCredentials
{
    public function __construct(private readonly ParameterResolver $parameters, private readonly AuditLogger $audit, private readonly TenantCache $cache) {}

    /**
     * @return array{token: string, expires_at: string, ttl_seconds: int}
     */
    public function issueQr(string $employmentId): array
    {
        $ttl = max(5, (int) $this->parameters->value('asistencia.qr_vigencia_segundos'));
        $expires = CarbonImmutable::now()->addSeconds($ttl);
        $payload = $this->b64(json_encode(['t' => TenancyScope::requireTenant(), 'e' => $employmentId, 'x' => $expires->getTimestamp(), 'n' => Str::random(16)], JSON_THROW_ON_ERROR));

        return ['token' => $payload.'.'.$this->sign($payload), 'expires_at' => $expires->toIso8601String(), 'ttl_seconds' => $ttl];
    }

    /**
     * Relación del QR, si es válido, vigente, de esta organización y no se usó antes. Lo consume.
     */
    public function consumeQr(string $token): string
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || ! hash_equals($this->sign($parts[0]), $parts[1])) {
            throw new AyniException('invalid_credential', 422, (string) trans('attendance.kiosk.qr_invalid'));
        }
        $data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        if (! is_array($data) || ($data['t'] ?? null) !== TenancyScope::requireTenant() || ! is_string($data['e'] ?? null) || ! is_string($data['n'] ?? null)) {
            throw new AyniException('invalid_credential', 422, (string) trans('attendance.kiosk.qr_invalid'));
        }
        $remaining = (int) ($data['x'] ?? 0) - CarbonImmutable::now()->getTimestamp();
        if ($remaining < 0) {
            throw new AyniException('credential_expired', 422, (string) trans('attendance.kiosk.qr_expired'));
        }
        if (! $this->cache->add('attendance:qr:'.$data['n'], 1, $remaining + 60)) {
            throw new AyniException('credential_used', 422, (string) trans('attendance.kiosk.qr_used'));
        }

        return $data['e'];
    }

    public function setPin(string $employmentId, string $pin): void
    {
        $existing = AttendancePin::query()->where('employment_id', $employmentId)->first();
        $values = ['pin_hash' => Hash::make($pin), 'failed_attempts' => 0, 'locked_until' => null, 'set_at' => CarbonImmutable::now()];
        if ($existing instanceof AttendancePin) {
            $existing->fill($values)->save();
        } else {
            (new AttendancePin)->fill($values + ['employment_id' => $employmentId])->save();
        }
        $this->audit->record('attendance.pin.set', 'employment', $employmentId, null, ['pin_set' => true]);
    }

    public function hasPin(string $employmentId): bool
    {
        return AttendancePin::query()->where('employment_id', $employmentId)->exists();
    }

    /**
     * Verifica el PIN; al fallar suma un intento y, al llegar al máximo, bloquea. Bloqueado → 409 pin_locked.
     */
    public function verifyPin(string $employmentId, string $pin): void
    {
        $record = AttendancePin::query()->where('employment_id', $employmentId)->first();
        if (! $record instanceof AttendancePin) {
            throw new AyniException('invalid_credential', 422, (string) trans('attendance.kiosk.pin_invalid'));
        }
        if ($record->locked_until !== null && CarbonImmutable::parse($record->locked_until)->isFuture()) {
            throw new AyniException('pin_locked', 409, (string) trans('attendance.kiosk.pin_locked'));
        }
        if (Hash::check($pin, (string) $record->pin_hash)) {
            if ((int) $record->failed_attempts !== 0 || $record->locked_until !== null) {
                $record->fill(['failed_attempts' => 0, 'locked_until' => null])->save();
            }

            return;
        }
        $attempts = (int) $record->failed_attempts + 1;
        $max = max(1, (int) $this->parameters->value('asistencia.pin_intentos_maximos'));
        $locked = $attempts >= $max;
        $record->fill([
            'failed_attempts' => $locked ? 0 : $attempts,
            'locked_until' => $locked ? CarbonImmutable::now()->addMinutes(max(1, (int) $this->parameters->value('asistencia.pin_bloqueo_minutos'))) : null,
        ])->save();
        if ($locked) {
            $this->audit->record('attendance.pin.locked', 'employment', $employmentId, null, ['locked_until' => $record->locked_until]);

            throw new AyniException('pin_locked', 409, (string) trans('attendance.kiosk.pin_locked'));
        }

        throw new AyniException('invalid_credential', 422, (string) trans('attendance.kiosk.pin_invalid'));
    }

    private function sign(string $payload): string
    {
        return $this->b64(hash_hmac('sha256', 'attendance-qr|'.$payload, (string) config('app.key'), true));
    }

    private function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
