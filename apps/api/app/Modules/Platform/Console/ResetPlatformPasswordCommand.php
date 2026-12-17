<?php

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Application\Console\ConsoleAuth;
use App\Modules\Platform\Infrastructure\Models\PlatformUser;
use Illuminate\Console\Command;

/**
 * SAS-1 · Cambia la clave de un usuario de la consola. Solo desde la terminal del servidor: la clave se escribe
 * oculta dos veces (o llega por PLATFORM_ADMIN_PASSWORD), nunca como argumento, para que no quede en el historial.
 */
final class ResetPlatformPasswordCommand extends Command
{
    protected $signature = 'platform:reset-password {email : Correo del usuario de la consola}';

    protected $description = 'Cambia la clave de un usuario de la consola SaaS y cierra sus sesiones';

    public function handle(ConsoleAuth $auth): int
    {
        /** @var PlatformUser|null $user */
        $user = PlatformUser::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim((string) $this->argument('email')))])->first();
        if ($user === null) {
            $this->error('No existe un usuario de la consola con ese correo.');

            return self::FAILURE;
        }

        $fromEnv = getenv('PLATFORM_ADMIN_PASSWORD');
        if (is_string($fromEnv) && $fromEnv !== '') {
            $password = $fromEnv;
        } else {
            $password = (string) $this->secret('Clave nueva');
            if ($password !== (string) $this->secret('Repita la clave nueva')) {
                $this->error('Las claves no coinciden.');

                return self::FAILURE;
            }
        }
        $min = (int) config('platform.password_min_length');
        if (mb_strlen($password) < $min) {
            $this->error("La clave debe tener al menos {$min} caracteres.");

            return self::FAILURE;
        }

        $auth->resetPassword($user, $password);
        $this->info('Clave cambiada; se cerraron sus sesiones.');

        return self::SUCCESS;
    }
}
