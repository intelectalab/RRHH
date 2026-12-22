<?php

/** IAR-1 · Proveedores reales de IA (Anthropic y compatibles con OpenAI) contra respuestas simuladas. */

use App\Modules\Ai\Application\AiAccess;
use App\Modules\Ai\Domain\AiPrompt;
use App\Modules\Ai\Domain\Ports\AiProvider;
use App\Modules\Ai\Infrastructure\AiRedactor;
use App\Shared\Exceptions\AyniException;
use App\Shared\Integrations\Logging\IntegrationCallRecorder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function aipUse(string $provider, array $extra = []): AiProvider
{
    config(['integrations.ai' => $extra + ['provider' => $provider, 'model' => 'modelo-x', 'key' => 'clave-secreta', 'url' => '', 'timeout' => 10, 'max_tokens' => 800]]);
    app()->forgetInstance(AiProvider::class);

    return app(AiProvider::class);
}

function aipPrompt(string $question = '¿Cómo pido vacaciones?', string $body = 'Entra a Vacaciones y elige las fechas.'): AiPrompt
{
    return new AiPrompt('ayuda', $question, 'es', [['id' => 'a1', 'title' => 'Vacaciones', 'body' => $body]]);
}

function aipClaude(string $text): array
{
    return ['content' => [['type' => 'text', 'text' => $text]], 'usage' => ['input_tokens' => 12, 'output_tokens' => 7]];
}

test('IAR-1 · Anthropic: envía la clave en el encabezado, lee la respuesta y solo acepta fuentes que se le dieron', function (): void {
    Http::fake(['api.anthropic.com/*' => Http::response(aipClaude("```json\n{\"text\": \"Desde Vacaciones.\", \"sources\": [\"a1\", \"inventada\"]}\n```"))]);
    $r = aipUse('anthropic')->answer(aipPrompt());
    expect($r->text)->toBe('Desde Vacaciones.')->and($r->citations)->toBe(['a1'])->and($r->inputTokens)->toBe(12)->and($r->model)->toBe('modelo-x');
    Http::assertSent(fn (Request $q): bool => $q->url() === 'https://api.anthropic.com/v1/messages' && $q->hasHeader('x-api-key', 'clave-secreta')
        && $q->hasHeader('anthropic-version', '2023-06-01') && ! isset($q['tool_choice']) && ! str_contains($q->body(), 'clave-secreta'));
});

test('IAR-1 · compatible con OpenAI: usa la dirección configurada', function (): void {
    Http::fake(['ia.empresa.test/*' => Http::response(['choices' => [['message' => ['content' => '{"text":"Listo","sources":["a1"]}']]], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2]])]);
    expect(aipUse('openai', ['url' => 'https://ia.empresa.test/v1/'])->answer(aipPrompt())->text)->toBe('Listo');
    Http::assertSent(fn (Request $q): bool => $q->url() === 'https://ia.empresa.test/v1/chat/completions' && $q->hasHeader('Authorization', 'Bearer clave-secreta'));
});

test('IAR-3 · correos, documentos, teléfonos y cuentas no salen; las fechas y los montos con decimales sí', function (): void {
    expect(AiRedactor::clean('Soy juan@acme.pe, DNI 45678912, cel 987 654 321, cuenta 191-1234567-0-12, desde 2026-12-22 en 2026.'))
        ->toBe('Soy [correo], DNI [número], cel [número], cuenta [número], desde 2026-12-22 en 2026.');
    Http::fake(['*' => Http::response(aipClaude('{"text":"ok","sources":["a1"]}'))]);
    aipUse('anthropic')->answer(aipPrompt('Mi DNI es 45678912', 'Escribe a rrhh@acme.pe'));
    Http::assertSent(fn (Request $q): bool => ! str_contains($q->body(), '45678912') && ! str_contains($q->body(), 'rrhh@acme.pe'));
});

test('IAR-6 · la elección de herramienta fuera de la lista se descarta', function (string $json, ?string $tool, ?string $period): void {
    Http::fake(['*' => Http::response(aipClaude($json))]);
    $call = aipUse('anthropic')->selectTool('¿Cuántos ingresaron este mes?', [['name' => 'joiners', 'description' => 'Ingresos', 'keywords' => []]], 'es');
    expect($call?->tool)->toBe($tool)->and($call?->arguments['period'] ?? null)->toBe($period);
})->with([
    'elige una ofrecida' => ['{"tool":"joiners","period":"month"}', 'joiners', 'month'],
    'inventa una acción' => ['{"tool":"change_salary","period":"month"}', null, null],
    'ninguna' => ['{"tool":null}', null, null],
    'no es JSON' => ['No puedo ayudarte', null, null],
]);

test('IAR-1 · si el proveedor falla, 503 ai_unavailable y el registro no guarda la pregunta ni la clave', function (): void {
    Http::fake(['*' => Http::response(['error' => ['message' => 'pregunta: ¿Cómo pido vacaciones?']], 529)]);
    try {
        aipUse('anthropic')->answer(aipPrompt());
        $this->fail('Debió fallar.');
    } catch (AyniException $e) {
        expect($e->getStatusCode())->toBe(503);
    }
    $log = (string) json_encode(app(IntegrationCallRecorder::class)->getRecentCalls());
    expect($log)->toContain('anthropic_http_529')->not->toContain('vacaciones')->not->toContain('clave-secreta');
});

test('IAR-1 · sin clave o modelo responde el adaptador de prueba, que en producción deja la IA apagada', function (): void {
    expect(aipUse('anthropic', ['key' => ''])->isFake())->toBeTrue()->and(aipUse('', [])->isFake())->toBeTrue()->and(aipUse('anthropic')->isFake())->toBeFalse();
    aipUse('');
    app()['env'] = 'production';
    app()->forgetInstance(AiAccess::class);
    expect(app(AiAccess::class)->availability('help_assistant', '00000000-0000-4000-8000-000000000001')['available'])->toBeFalse();
    app()['env'] = 'testing';
});
