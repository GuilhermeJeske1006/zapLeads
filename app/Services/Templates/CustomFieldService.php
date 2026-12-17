<?php

namespace App\Services\Templates;

use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Models\Empresa;
use InvalidArgumentException;

/**
 * Typed custom fields per tenant so client-specific attributes (e.g. tipo_imovel, faixa_orcamento)
 * never require per-client database migrations.
 */
class CustomFieldService
{
    public function define(
        Empresa $empresa,
        string $entityType,
        string $key,
        string $label,
        string $fieldType,
        ?array $options = null,
        bool $required = false,
        bool $createOnly = false,
    ): CustomFieldDefinition {
        if (!in_array($entityType, CustomFieldDefinition::ENTITIES, true)) {
            throw new InvalidArgumentException("entity_type inválido: {$entityType}");
        }
        if (!preg_match('/^[a-z][a-z0-9_]{1,63}$/', $key)) {
            throw new InvalidArgumentException("key de campo personalizado inválida: {$key}");
        }
        if (!in_array($fieldType, CustomFieldDefinition::TYPES, true)) {
            throw new InvalidArgumentException("field_type inválido: {$fieldType}");
        }
        if ($fieldType === 'enum' && (!is_array($options) || $options === [])) {
            throw new InvalidArgumentException('Campo enum exige lista não vazia em options.');
        }

        $identity = ['empresa_id' => $empresa->id, 'entity_type' => $entityType, 'key' => $key];
        $attributes = [
            'label' => mb_substr(trim($label), 0, 100),
            'field_type' => $fieldType,
            'options' => $fieldType === 'enum' ? array_values($options) : null,
            'required' => $required,
            'ativo' => true,
        ];
        if (!$createOnly) {
            return CustomFieldDefinition::updateOrCreate($identity, $attributes);
        }

        $field = CustomFieldDefinition::firstOrCreate($identity, $attributes);
        if (!$field->wasRecentlyCreated) {
            throw new InvalidArgumentException("Já existe o campo {$field->label}. Use Editar para revisar a definição.");
        }

        return $field;
    }

    public function set(Empresa $empresa, string $entityType, int $entityId, string $key, mixed $value): CustomFieldValue
    {
        $def = CustomFieldDefinition::where('empresa_id', $empresa->id)
            ->where('entity_type', $entityType)
            ->where('key', $key)
            ->where('ativo', true)
            ->first();

        if (!$def) {
            throw new InvalidArgumentException("Campo personalizado não definido para esta empresa: {$entityType}.{$key}");
        }

        $typed = $this->validateValue($def, $value);

        return CustomFieldValue::updateOrCreate(
            [
                'empresa_id' => $empresa->id,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'field_key' => $key,
            ],
            ['value_json' => ['v' => $typed]],
        );
    }

    /** @return array<string, mixed> */
    public function allFor(Empresa $empresa, string $entityType, int $entityId): array
    {
        return CustomFieldValue::where('empresa_id', $empresa->id)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->get()
            ->mapWithKeys(fn (CustomFieldValue $row) => [$row->field_key => $row->value_json['v'] ?? null])
            ->all();
    }

    private function validateValue(CustomFieldDefinition $def, mixed $value): mixed
    {
        if ($value === null) {
            if ($def->required) {
                throw new InvalidArgumentException("Campo obrigatório {$def->key} não pode ser nulo.");
            }

            return null;
        }

        return match ($def->field_type) {
            'string' => is_string($value) ? mb_substr(trim($value), 0, 1000) : throw new InvalidArgumentException("{$def->key} exige string."),
            'integer' => is_int($value) ? $value : throw new InvalidArgumentException("{$def->key} exige integer."),
            'number' => (is_int($value) || is_float($value)) ? (float) $value : throw new InvalidArgumentException("{$def->key} exige number."),
            'boolean' => is_bool($value) ? $value : throw new InvalidArgumentException("{$def->key} exige boolean."),
            'enum' => in_array($value, (array) $def->options, true) ? $value : throw new InvalidArgumentException("{$def->key} fora das opções permitidas."),
            'date' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : throw new InvalidArgumentException("{$def->key} exige data AAAA-MM-DD."),
            default => throw new InvalidArgumentException("Tipo não suportado: {$def->field_type}"),
        };
    }
}
