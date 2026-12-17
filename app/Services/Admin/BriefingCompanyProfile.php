<?php

namespace App\Services\Admin;

use App\Services\Prospecting\ApproachProfile;
use App\Services\Prospecting\CommercialContext;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

final class BriefingCompanyProfile
{
    public const TEXT_LIMITS = [
        'endereco' => 255,
        'nome_vendedor' => 80,
        'tipo_cliente_alvo' => 818,
        'oferta_principal' => 255,
        'problema_que_resolve' => 1000,
        'diferencial' => 1000,
        'oferta_de_entrada' => 255,
        'segmentos_excluidos' => 500,
        'ai_persona' => 2000,
    ];

    public const AGENDA_RULES = [
        'agenda_dias' => 'nullable|array|list|max:7',
        'agenda_dias.*' => 'integer|between:1,7',
        'agenda_inicio' => 'nullable|date_format:H:i',
        'agenda_fim' => 'nullable|date_format:H:i',
        'agenda_duracao' => 'nullable|integer|between:10,240',
        'agenda_antecedencia_horas' => 'nullable|integer|between:0,168',
        'agenda_horizonte_dias' => 'nullable|integer|between:1,60',
    ];

    public static function normalize(array $profile): array
    {
        $fields = [];
        foreach (self::TEXT_LIMITS as $field => $limit) {
            $value = $profile[$field] ?? null;
            $fields[$field] = is_string($value) ? mb_substr(trim($value), 0, $limit) : '';
        }

        $proofs = $profile['provas_sociais'] ?? [];
        if (is_string($proofs)) {
            $proofs = preg_split('/\R/', $proofs);
        }
        $proofs = array_filter((array) $proofs, 'is_string');
        $proofs = array_map(fn (string $proof) => mb_substr(trim($proof), 0, 300), $proofs);
        $context = $profile['contexto_comercial'] ?? null;
        $approaches = array_filter((array) ($profile['abordagens_segmento'] ?? []), function ($row) {
            return is_array($row) && array_filter($row, fn ($value) => $value !== null && !is_string($value)) === [];
        });

        $fields['provas_sociais'] = implode("\n", array_slice(array_values(array_filter($proofs, fn ($proof) => $proof !== '')), 0, 10));
        $fields['contexto_comercial'] = array_replace(
            array_fill_keys(array_keys(CommercialContext::FIELDS), ''),
            CommercialContext::normalize(is_array($context) ? $context : []),
        );
        $fields['abordagens_segmento'] = array_map(
            fn (array $row) => $row + ['foco' => '', 'exemplos' => ''],
            ApproachProfile::normalize($approaches),
        );
        $fields['agenda'] = array_replace(
            ['agenda_dias' => []],
            array_intersect_key((array) ($profile['agenda'] ?? []), array_diff_key(self::AGENDA_RULES, ['agenda_dias.*' => true])),
        );
        $fields['agenda']['agenda_dias'] = array_values(array_map('strval', array_filter(
            (array) $fields['agenda']['agenda_dias'],
            fn ($day) => is_int($day) || is_string($day),
        )));

        return $fields;
    }

    public static function attributes(array $profile): array
    {
        $fields = self::normalize($profile);
        $fields['provas_sociais'] = $fields['provas_sociais'] === '' ? [] : explode("\n", $fields['provas_sociais']);
        $fields['contexto_comercial'] = CommercialContext::normalize($fields['contexto_comercial']);
        $fields['abordagens_segmento'] = ApproachProfile::normalize($fields['abordagens_segmento']);
        $agenda = $fields['agenda'];
        unset($fields['agenda']);
        $agenda = array_filter($agenda, fn ($value) => $value !== null && $value !== '' && $value !== []);
        $validation = Validator::make($agenda, self::AGENDA_RULES);
        if ($validation->fails() || ($agenda['agenda_inicio'] ?? '09:00') >= ($agenda['agenda_fim'] ?? '18:00')) {
            throw new InvalidArgumentException('Revise os dias e horários da agenda. O fim deve ser posterior ao início.');
        }
        if (isset($agenda['agenda_dias'])) {
            $agenda['agenda_dias'] = array_values(array_unique(array_map('intval', $agenda['agenda_dias'])));
            sort($agenda['agenda_dias']);
        }

        return array_filter($fields, fn ($value) => $value !== '' && $value !== []) + $agenda;
    }
}
