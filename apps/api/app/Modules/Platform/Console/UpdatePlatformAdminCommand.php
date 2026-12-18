<?php

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Application\Console\ConsoleAudit;
use App\Modules\Platform\Infrastructure\Models\PlatformUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * SAS-1 · Corrige el nombre o el rol de un usuario de la consola desde la terminal del servidor, con auditoría.
 */
final class UpdatePlatformAdminCommand extends Command
{
    protected $signature = 'platform:update-admin
        {email : Correo del usuario de la consola}
        {--name= : Nombre completo nuevo}
        {--role= : superadmin, support, billing o readonly}';

    protected $description = 'Cambia el nombre o el rol de un usuario de la consola SaaS';

    public function handle(ConsoleAudit $audit): int
    {
        /** @var PlatformUser|null $user */
        $user = PlatformUser::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim((string) $this->argument('email')))])->first();
        if ($user === null) {
            $this->error('No existe un usuario de la consola con ese correo.');

            return self::FAILURE;
        }
        $changes = [];
        $name = $this->option('name');
        if (is_string($name) && trim($name) !== '') {
            $changes['full_name'] = trim($name);
        }
        $role = $this->option('role');
        if (is_string($role) && $role !== '') {
            if (! in_array($role, PlatformUser::ROLES, true)) {
                $this->error('Rol no válido. Use: '.implode(', ', PlatformUser::ROLES).'.');

                return self::FAILURE;
            }
            $changes['role'] = $role;
        }
        if ($changes === []) {
            $this->error('Indique --name o --role.');

            return self::FAILURE;
        }

        $before = array_intersect_key(['full_name' => $user->full_name, 'role' => $user->role], $changes);
        DB::transaction(function () use ($user, $changes, $before, $audit): void {
            $user->forceFill($changes)->save();
            $audit->record('console.user_updated', null, 'platform_user', $user->id, $before, $changes + ['source' => 'cli']);
        });
        $this->info('Usuario de la consola actualizado: '.$user->email.'.');

        return self::SUCCESS;
    }
}
