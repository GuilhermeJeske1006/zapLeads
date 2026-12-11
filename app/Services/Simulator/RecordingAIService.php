<?php

namespace App\Services\Simulator;

use App\Models\Conversation;
use App\Services\AIService;

/** The real AIService, remembering the conversation stage of each reply so the screen can show it. */
class RecordingAIService extends AIService
{
    public function conduzirProspeccao(Conversation $conversation, array $playbook, string $contexto = ''): ?array
    {
        $reply = parent::conduzirProspeccao($conversation, $playbook, $contexto);

        app(SimulatorLog::class)->add(
            $reply === null ? 'ai_failed' : 'stage',
            $reply === null ? [] : ['etapa' => $reply['etapa'], 'leitura' => $reply['leitura']],
        );

        return $reply;
    }
}
