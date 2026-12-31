<?php

namespace App\Modules\PublicApi\Http\Controllers;

use App\Modules\PublicApi\Application\WebhookDeliveries;
use App\Modules\PublicApi\Application\WebhookService;
use App\Modules\PublicApi\Domain\PublicEvents;
use App\Modules\PublicApi\Domain\WebhookEndpointStateMachine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * API-4 · Suscripciones de webhook, sus acciones, el registro de entregas con reenvío y el catálogo de eventos.
 */
final class WebhookController
{
    public function __construct(private readonly WebhookService $webhooks, private readonly WebhookDeliveries $deliveries) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->webhooks->list(['page' => (int) $request->query('page', '1'), 'per_page' => (int) $request->query('per_page', '25'),
            'status' => $this->filter($request, 'status')]));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'url' => ['required', 'string', 'max:500'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string'],
        ]);
        $user = $request->user();
        abort_if($user === null, 401);

        /** @var array{name?: string|null, url: string, events: list<string>} $data */
        return response()->json(['data' => $this->webhooks->create($data, (string) $user->getAuthIdentifier())], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->webhooks->show($id)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        // El estado no se edita (regla 3): se ignora si llega; va por las acciones pause/resume.
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'url' => ['nullable', 'string', 'max:500'],
            'events' => ['nullable', 'array', 'min:1'],
            'events.*' => ['string'],
        ]);

        return response()->json(['data' => $this->webhooks->update($id, $data)]);
    }

    public function destroy(string $id): Response
    {
        $this->webhooks->delete($id);

        return response()->noContent();
    }

    public function pause(string $id): JsonResponse
    {
        return response()->json(['data' => $this->webhooks->transition($id, WebhookEndpointStateMachine::PAUSE)]);
    }

    public function resume(string $id): JsonResponse
    {
        return response()->json(['data' => $this->webhooks->transition($id, WebhookEndpointStateMachine::RESUME)]);
    }

    public function rotateSecret(string $id): JsonResponse
    {
        return response()->json(['data' => $this->webhooks->rotateSecret($id)]);
    }

    public function test(string $id): JsonResponse
    {
        return response()->json(['data' => $this->webhooks->test($id)]);
    }

    public function deliveries(Request $request): JsonResponse
    {
        return response()->json($this->deliveries->list(['page' => (int) $request->query('page', '1'), 'per_page' => (int) $request->query('per_page', '25'),
            'status' => $this->filter($request, 'status'), 'endpoint_id' => $this->filter($request, 'endpoint_id'), 'event' => $this->filter($request, 'event')]));
    }

    public function delivery(string $id): JsonResponse
    {
        return response()->json(['data' => $this->deliveries->show($id)]);
    }

    public function retry(string $id): JsonResponse
    {
        return response()->json(['data' => $this->deliveries->retry($id)]);
    }

    public function events(): JsonResponse
    {
        $rows = [];
        foreach (PublicEvents::CATALOG as $name => $def) {
            $rows[] = ['name' => $name, 'description' => (string) trans("public_api.events.{$name}"), 'resource' => $def['resource'], 'fields' => $def['fields'],
                'detail_permission' => $def['permission'], 'api_version' => WebhookService::API_VERSION];
        }

        return response()->json(['data' => $rows, 'meta' => ['total' => count($rows), 'page' => 1, 'per_page' => count($rows), 'next_cursor' => null,
            'signature_header' => 'X-Gestia-Signature', 'event_id_header' => 'X-Gestia-Event-Id']]);
    }

    private function filter(Request $request, string $key): ?string
    {
        $filter = $request->query('filter');
        $value = is_array($filter) && array_key_exists($key, $filter) ? $filter[$key] : $request->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
