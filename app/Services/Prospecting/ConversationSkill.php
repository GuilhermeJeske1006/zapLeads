<?php

namespace App\Services\Prospecting;

use RuntimeException;

/**
 * The SKILL.md that teaches the AI how to talk with a prospect until a meeting is agreed
 * (resources/ai/skills/conversa-ate-reuniao). Editing the file changes how it talks.
 */
final class ConversationSkill
{
    public const PATH = 'ai/skills/conversa-ate-reuniao/SKILL.md';

    /** Stages of the skill; "automatica" is another company's auto-reply, which gets no answer. */
    public const STAGES = ['abertura', 'diagnostico', 'convite', 'agendada', 'retorno', 'humano', 'encerrada', 'automatica'];

    /** The instructions, without the front matter. */
    public static function instructions(): string
    {
        $content = file_get_contents(resource_path(self::PATH));
        if ($content === false) {
            throw new RuntimeException('Conversation skill not found: ' . self::PATH);
        }

        return trim(preg_replace('/\A---\R.*?\R---\R/s', '', $content));
    }
}
