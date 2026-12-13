<?php

namespace App\Shared\Identity;

/**
 * API-1 · Alcances (scopes) de un token de API. Un alcance es un código de permiso del catálogo
 * («people.employees.view») o un prefijo terminado en «.*» que cubre los permisos de un recurso o módulo
 * («people.employees.*», «time.*»). No existe el comodín total: un token nunca recibe «todo».
 */
final class ApiScopes
{
    /**
     * @param  list<string>  $scopes
     */
    public static function allows(array $scopes, string $permission): bool
    {
        foreach ($scopes as $scope) {
            if ($scope === $permission) {
                return true;
            }
            if (str_ends_with($scope, '.*') && str_starts_with($permission, substr($scope, 0, -1))) {
                return true;
            }
        }

        return false;
    }

    /** Forma válida de un alcance: código con puntos o prefijo «modulo[.recurso].*». */
    public static function isWellFormed(string $scope): bool
    {
        return preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*(\.\*)?$/', $scope) === 1 && $scope !== '*' && substr_count($scope, '.') >= 1;
    }
}
