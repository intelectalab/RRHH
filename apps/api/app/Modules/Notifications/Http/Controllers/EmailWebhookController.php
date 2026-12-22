<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Modules\Notifications\Application\Email\EmailFeedback;
use App\Shared\Exceptions\AyniException;
use App\Shared\Integrations\Email\EmailFeedbackEvent;
use App\Shared\Integrations\Email\EmailReferences;
use App\Shared\Integrations\Email\InvalidWebhookSignature;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * NOT-3 · El proveedor de correo avisa rebotes, quejas y entregas. La organización sale del dominio
 * (como el resto de la API); sin la firma del proveedor se responde 401 sin leer el contenido.
 */
final class EmailWebhookController
{
    public function __construct(
        private readonly IntegrationManager $integrations,
        private readonly EmailFeedback $feedback,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = (string) ($values[0] ?? '');
        }
        // La firma de algunos proveedores cubre el método y la ruta de la petición.
        $headers[':method'] = $request->getMethod();
        $headers[':path'] = $request->getRequestUri();
        try {
            $events = $this->integrations->email()->parseFeedback((string) $request->getContent(), $headers);
        } catch (InvalidWebhookSignature) {
            throw new AyniException('invalid_signature', 401, (string) trans('notifications.bounce.invalid_signature'));
        }

        return response()->json(['data' => ['received' => count($events), 'applied' => $this->apply($events)]]);
    }

    /**
     * El proveedor avisa a una sola dirección para toda la cuenta: cada aviso se aplica en la organización que envió el correo.
     *
     * @param  list<EmailFeedbackEvent>  $events
     */
    private function apply(array $events): int
    {
        $byTenant = [];
        foreach ($events as $event) {
            $tenant = EmailReferences::tenantOf($event->providerMessageId) ?? TenancyScope::current();
            if ($tenant !== null) {
                $byTenant[$tenant][] = $event;
            }
        }
        $applied = 0;
        foreach ($byTenant as $tenant => $items) {
            $applied += TenancyScope::runAs((string) $tenant, fn (): int => $this->feedback->apply($items));
        }

        return $applied;
    }
}
