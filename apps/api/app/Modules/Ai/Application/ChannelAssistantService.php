<?php

namespace App\Modules\Ai\Application;

use App\Modules\Ai\Domain\Ports\AiProvider;
use App\Shared\Exceptions\AyniException;
use App\Shared\Help\ChannelAssistant;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;

/**
 * WHA-2 · IAR-9 · Ayudante del colaborador en WhatsApp. Usa la misma activación, roles y límite que el asistente de
 * ayuda; cada uso queda en la bitácora de IA.
 */
final class ChannelAssistantService implements ChannelAssistant
{
    public const LOG_USE_CASE = 'ayuda_canal';

    public function __construct(
        private readonly HelpAssistant $assistant,
        private readonly AiProvider $provider,
        private readonly AiUsageLog $log,
        private readonly PermissionResolver $permissions,
        private readonly ModuleGate $modules,
    ) {}

    public function option(string $text, array $options, string $userId, string $locale): ?string
    {
        if (! $this->enabled($userId) || $options === []) {
            return null;
        }
        $tools = [];
        foreach ($options as $key => $description) {
            $tools[] = ['name' => 'opcion_'.$key, 'description' => $description, 'keywords' => []];
        }
        try {
            $call = $this->provider->selectTool($text, $tools, $locale);
        } catch (AyniException) {
            return null;
        }
        $choice = $call === null ? null : substr($call->tool, strlen('opcion_'));
        $choice = $choice !== null && isset($options[$choice]) ? $choice : null;
        $this->log->record(useCase: self::LOG_USE_CASE, userId: $userId, question: $text, response: $choice, dataScopes: ['channel_menu'], permissions: ['ai.help_assistant.use'],
            citations: [], provider: $this->provider->name(), model: null, inputTokens: 0, outputTokens: 0, blockReason: $choice === null ? 'no_tool' : null,
            references: ['channel_option' => $choice]);

        return $choice;
    }

    public function answer(string $text, string $userId, string $locale): ?string
    {
        if (! $this->enabled($userId)) {
            return null;
        }
        try {
            $r = $this->assistant->ask(mb_substr($text, 0, 500), null, $userId, $this->permissions->for($userId), $this->modules->activeModules(), $locale);
        } catch (AyniException) {
            return null;
        }
        if (! $r['answered'] || ! is_string($r['answer'])) {
            return null;
        }
        $titles = array_unique(array_column($r['citations'], 'title'));

        return $r['answer']."\n\n".trans('ai.channel.sources', ['titles' => implode(', ', $titles)], $locale);
    }

    private function enabled(string $userId): bool
    {
        if (! $this->permissions->for($userId)->has('ai.help_assistant.use')) {
            return false;
        }
        $a = $this->assistant->availability($userId);

        return $a['available'] && $a['remaining'] !== 0;
    }
}
