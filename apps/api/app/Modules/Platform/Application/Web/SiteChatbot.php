<?php

namespace App\Modules\Platform\Application\Web;

use App\Modules\Platform\Domain\Web\SiteKnowledge;
use App\Shared\Ai\PublicContentAnswerer;
use App\Shared\Exceptions\AyniException;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WEB-10 · Chatbot comercial del sitio. Responde solo con contenido público: el catálogo publicado (productos,
 * planes y complementos con sus precios de la consola) y el contenido del sitio (puerto SiteKnowledge), por el
 * contrato PublicContentAnswerer sobre el puerto de IA (regla 13: la IA asiste; aquí no hay datos de ninguna organización). Cada respuesta cita sus fuentes
 * y explica de dónde sale. Si no hay fuentes o hay intención de compra, ofrece la derivación a ventas, WhatsApp o
 * el formulario. Un monto que no esté en el catálogo publicado nunca sale en la respuesta (se reemplaza por el
 * enlace a Precios). La conversación se guarda con su consumo y una fecha de borrado (retención de la consola).
 *
 * El uso no va a la bitácora de IA de las organizaciones (ai_interactions exige organización): queda en la propia
 * conversación (tokens de entrada y salida y modelo) y la consola lo ve en Sitio web → Chatbot.
 */
final class SiteChatbot
{
    public const USE_CASE = 'site_chatbot';

    public function __construct(
        private readonly PublicContentAnswerer $ai,
        private readonly SiteKnowledge $knowledge,
        private readonly PublicCatalog $catalog,
        private readonly WebSiteSettings $settings,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function reply(array $input): array
    {
        $config = $this->settings->section('chatbot');
        if (! (bool) ($config['enabled'] ?? false)) {
            throw new AyniException('chat_disabled', 409, (string) trans('platform.web.chat_disabled'));
        }
        $locale = in_array($input['locale'] ?? null, ['es', 'en', 'pt'], true) ? (string) $input['locale'] : 'es';
        $question = trim((string) $input['message']);
        $ref = isset($input['session_ref']) && is_string($input['session_ref']) && strlen($input['session_ref']) >= 20 ? $input['session_ref'] : null;
        $session = $ref === null ? null : DB::table('web_chat_sessions')->where('visitor_ref', hash('sha256', $ref))->whereNull('ended_at')->first();
        $max = max(1, (int) ($config['max_messages_per_session'] ?? 30));
        if ($session instanceof \stdClass && (int) $session->message_count >= $max) {
            throw new AyniException('chat_limit', 409, (string) trans('platform.web.chat_limit', [], $locale));
        }

        $catalog = $this->catalog->catalog();
        $sources = [...$this->knowledge->search($question, $locale, 4), ...$this->catalogSources($catalog, $question, $locale)];
        $sources = array_slice($sources, 0, 6);
        $intent = $this->purchaseIntent($question, $locale);
        $whatsapp = isset($config['whatsapp_number']) && is_string($config['whatsapp_number']) && $config['whatsapp_number'] !== '' ? $config['whatsapp_number'] : null;

        if ($sources === []) {
            $text = (string) trans('platform.web.chat.no_answer', [], $locale);
            $explanation = (string) trans('platform.web.chat.no_sources', [], $locale);
            $citations = [];
            $usage = ['in' => 0, 'out' => 0, 'model' => null];
            $handoff = 'lead';
        } else {
            $completion = $this->ai->answer(self::USE_CASE, $question, $locale,
                array_map(fn (array $s): array => ['id' => $s['id'], 'title' => $s['title'], 'body' => $s['body']], $sources));
            $text = $this->guardPrices($completion['text'], $catalog, $locale);
            $explanation = $completion['explanation'];
            $byId = [];
            foreach ($sources as $s) {
                $byId[$s['id']] = $s;
            }
            $citations = array_map(fn (string $id): array => ['id' => $id, 'title' => $byId[$id]['title'] ?? $id, 'url' => $byId[$id]['url'] ?? null],
                array_values(array_filter($completion['citations'], fn (string $id): bool => isset($byId[$id]))));
            $usage = ['in' => $completion['input_tokens'], 'out' => $completion['output_tokens'], 'model' => $completion['model']];
            $handoff = $intent ? ($whatsapp !== null ? 'whatsapp' : 'sales') : 'none';
        }

        $newRef = $ref ?? Str::random(40);
        $now = CarbonImmutable::now();
        $entries = [
            ['role' => 'visitor', 'text' => $question, 'at' => $now->toIso8601String()],
            ['role' => 'bot', 'text' => $text, 'citations' => array_map(fn (array $c): string => $c['id'], $citations), 'handoff' => $handoff, 'at' => $now->toIso8601String()],
        ];
        $deleteAfter = $now->addDays(max(1, (int) ($config['retention_days'] ?? 90)))->toDateString();

        if ($session instanceof \stdClass) {
            $transcript = json_decode((string) ($session->transcript ?? '[]'), true);
            $transcript = is_array($transcript) ? [...$transcript, ...$entries] : $entries;
            DB::table('web_chat_sessions')->where('id', $session->id)->update([
                'transcript' => json_encode($transcript, JSON_THROW_ON_ERROR), 'message_count' => (int) $session->message_count + 1,
                'input_tokens' => (int) $session->input_tokens + $usage['in'], 'output_tokens' => (int) $session->output_tokens + $usage['out'],
                'model' => $usage['model'] ?? $session->model,
                'handoff' => $handoff !== 'none' ? $handoff : $session->handoff, 'delete_after_on' => $deleteAfter,
            ]);
        } else {
            DB::table('web_chat_sessions')->insert([
                'visitor_ref' => hash('sha256', $newRef), 'started_at' => $now, 'transcript' => json_encode($entries, JSON_THROW_ON_ERROR),
                'handoff' => $handoff, 'delete_after_on' => $deleteAfter, 'locale' => $locale,
                'source_page' => isset($input['source_page']) ? mb_substr((string) $input['source_page'], 0, 500) : null,
                'message_count' => 1, 'input_tokens' => $usage['in'], 'output_tokens' => $usage['out'], 'model' => $usage['model'],
            ]);
        }

        return [
            'session_ref' => $newRef,
            'reply' => ['text' => $text, 'explanation' => $explanation, 'citations' => $citations],
            'handoff' => $handoff,
            'quick_replies' => $this->quickReplies($locale, $whatsapp, $handoff),
        ];
    }

    /**
     * Borra las conversaciones vencidas (retención de la consola).
     */
    public function purge(): int
    {
        return DB::table('web_chat_sessions')->whereNotNull('delete_after_on')->where('delete_after_on', '<', LocalDate::string())->delete();
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function list(?string $handoff, int $page, int $perPage): array
    {
        $query = DB::table('web_chat_sessions')->when($handoff !== null && $handoff !== '', fn ($q) => $q->where('handoff', $handoff));
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('started_at')->forPage($page, $perPage)->get();

        return ['data' => array_values($rows->map(fn ($r): array => $this->present($r, false))->all()), 'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total]];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $id): array
    {
        $row = Str::isUuid($id) ? DB::table('web_chat_sessions')->where('id', $id)->first() : null;
        if (! $row instanceof \stdClass) {
            throw new AyniException('not_found', 404);
        }

        return $this->present($row, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $r, bool $withTranscript): array
    {
        $transcript = json_decode((string) ($r->transcript ?? '[]'), true);
        $transcript = is_array($transcript) ? $transcript : [];
        $first = '';
        foreach ($transcript as $entry) {
            if (is_array($entry) && ($entry['role'] ?? null) === 'visitor') {
                $first = mb_substr((string) ($entry['text'] ?? ''), 0, 140);
                break;
            }
        }
        $out = [
            'id' => (string) $r->id, 'started_at' => (string) $r->started_at, 'locale' => $r->locale, 'source_page' => $r->source_page,
            'first_message' => $first, 'message_count' => (int) $r->message_count, 'handoff' => (string) $r->handoff,
            'input_tokens' => (int) $r->input_tokens, 'output_tokens' => (int) $r->output_tokens, 'model' => $r->model,
            'delete_after_on' => $r->delete_after_on === null ? null : substr((string) $r->delete_after_on, 0, 10),
        ];
        if ($withTranscript) {
            $out['transcript'] = $transcript;
        }

        return $out;
    }

    /**
     * Fuentes del catálogo publicado que comparten palabras con la pregunta (o todas las de precios si pregunta
     * por precios o planes).
     *
     * @param  array<string, mixed>  $catalog
     * @return list<array{id: string, title: string, body: string, url: string}>
     */
    private function catalogSources(array $catalog, string $question, string $locale): array
    {
        $words = $this->words($question);
        $pricing = array_intersect($words, $this->words((string) trans('platform.web.chat.pricing_words', [], $locale))) !== [];
        $out = [];
        foreach ((array) ($catalog['products'] ?? []) as $p) {
            $modules = implode(', ', array_map(fn (array $m): string => (string) $m['name'], (array) $p['modules']));
            $body = trim(((string) ($p['tagline'] ?? '')).' '.trans('platform.web.chat.product_modules', ['modules' => $modules], $locale)
                .' '.trans('platform.web.chat.product_status_'.$p['status'], [], $locale));
            $source = ['id' => 'product:'.$p['code'], 'title' => (string) $p['name'], 'body' => $body, 'url' => $this->path($locale, '/'.$p['slug'])];
            if (array_intersect($words, $this->words($source['title'].' '.$source['body'])) !== []) {
                $out[] = $source;
            }
        }
        foreach ((array) ($catalog['plans'] ?? []) as $plan) {
            $price = is_array($plan['price'] ?? null)
                ? (string) trans('platform.web.chat.plan_price', ['amount' => $plan['price']['amount'], 'currency' => $plan['price']['currency'], 'cycle' => trans('platform.web.chat.cycle_'.$plan['billing_cycle'], [], $locale)], $locale)
                : (string) trans('platform.web.chat.plan_price_on_request', [], $locale);
            $source = ['id' => 'plan:'.$plan['code'], 'title' => (string) $plan['name'], 'body' => trim(((string) ($plan['description'] ?? '')).' '.$price), 'url' => $this->path($locale, '/precios')];
            if ($pricing || array_intersect($words, $this->words($source['title'].' '.$source['body'])) !== []) {
                $out[] = $source;
            }
        }

        return $out;
    }

    /**
     * Reemplaza la respuesta si menciona un monto con moneda que no está en el catálogo publicado.
     *
     * @param  array<string, mixed>  $catalog
     */
    private function guardPrices(string $text, array $catalog, string $locale): string
    {
        $allowed = [];
        foreach ([...(array) ($catalog['plans'] ?? []), ...(array) ($catalog['addons'] ?? [])] as $item) {
            if (is_array($item['price'] ?? null)) {
                $allowed[] = $this->normalizeAmount((string) $item['price']['amount']);
            }
        }
        if (preg_match_all('/(?:S\/\.?|US\$|R\$|\$|PEN|USD|BRL)\s*([0-9][0-9.,]*)|([0-9][0-9.,]*)\s*(?:PEN|USD|BRL|soles|d[oó]lares|reais)/iu', $text, $m, PREG_SET_ORDER) === 0) {
            return $text;
        }
        foreach ($m as $match) {
            $amount = $this->normalizeAmount(($match[1] ?? '') !== '' ? (string) $match[1] : ($match[2] ?? ''));
            if (! in_array($amount, $allowed, true)) {
                return (string) trans('platform.web.chat.price_redirect', ['link' => $this->path($locale, '/precios')], $locale);
            }
        }

        return $text;
    }

    private function normalizeAmount(string $raw): string
    {
        $digits = preg_replace('/[^0-9.,]/', '', $raw) ?? '';
        // El último separador con dos decimales es el decimal; los demás son de miles.
        if (preg_match('/^(.*)[.,](\d{1,2})$/', $digits, $p) === 1) {
            $int = preg_replace('/[^0-9]/', '', $p[1]) ?? '';

            return ltrim($int, '0').'.'.str_pad($p[2], 2, '0');
        }

        return ltrim(preg_replace('/[^0-9]/', '', $digits) ?? '', '0').'.00';
    }

    private function purchaseIntent(string $question, string $locale): bool
    {
        return array_intersect($this->words($question), $this->words((string) trans('platform.web.chat.intent_words', [], $locale))) !== [];
    }

    /**
     * @return list<array{label: string, kind: string, href: string|null}>
     */
    private function quickReplies(string $locale, ?string $whatsapp, string $handoff): array
    {
        $out = [
            ['label' => (string) trans('platform.web.chat.quick.pricing', [], $locale), 'kind' => 'link', 'href' => $this->path($locale, '/precios')],
            ['label' => (string) trans('platform.web.chat.quick.demo', [], $locale), 'kind' => 'link', 'href' => $this->path($locale, '/demo')],
        ];
        if ($whatsapp !== null) {
            $out[] = ['label' => (string) trans('platform.web.chat.quick.whatsapp', [], $locale), 'kind' => 'whatsapp', 'href' => 'https://wa.me/'.ltrim($whatsapp, '+')];
        }
        $out[] = ['label' => (string) trans('platform.web.chat.quick.lead', [], $locale), 'kind' => 'lead', 'href' => null];
        if ($handoff === 'lead') {
            // Sin respuesta: primero el formulario.
            $out = [...array_values(array_filter($out, fn (array $q): bool => $q['kind'] === 'lead')), ...array_filter($out, fn (array $q): bool => $q['kind'] !== 'lead')];
        }

        return $out;
    }

    /** Ruta pública del sitio: el español va sin prefijo de idioma. */
    private function path(string $locale, string $path): string
    {
        return ($locale === 'es' ? '' : '/'.$locale).$path;
    }

    /**
     * @return list<string>
     */
    private function words(string $text): array
    {
        $plain = mb_strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text));
        $parts = preg_split('/[^a-z0-9]+/', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($parts, fn (string $w): bool => strlen($w) > 3)));
    }
}
