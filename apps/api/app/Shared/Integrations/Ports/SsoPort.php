<?php

namespace App\Shared\Integrations\Ports;

/**
 * INT-5 · Proveedor de identidad por SAML u OpenID Connect. El núcleo no valida aserciones ni tokens: el adaptador
 * arma la URL de autorización, valida la respuesta del proveedor (firma, emisor, audiencia y vigencia) y devuelve la
 * identidad; el directorio sirve para dar de baja a quien el proveedor desactivó. En desarrollo y pruebas responde la
 * implementación falsa.
 */
interface SsoPort
{
    /** @param  array<string, mixed>  $connection */
    public function authorizationUrl(array $connection, string $state, string $redirectUri): string;

    /**
     * @param  array<string, mixed>  $connection
     * @param  array<string, mixed>  $response  lo que devolvió el proveedor (code, SAMLResponse…)
     * @return array{subject: string, email: string, name: string|null, groups: list<string>}
     */
    public function identify(array $connection, array $response, string $redirectUri): array;

    /**
     * @param  array<string, mixed>  $connection
     * @return list<array{subject: string, email: string|null, active: bool}>
     */
    public function directory(array $connection): array;

    public function providerName(): string;

    public function isFake(): bool;
}
