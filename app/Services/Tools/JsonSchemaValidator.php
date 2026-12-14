<?php

namespace App\Services\Tools;

/**
 * Validates tool input payloads against a strict JSON Schema object specification.
 * Defaults to additionalProperties=false so unexpected or injected parameters are always refused.
 */
final class JsonSchemaValidator
{
    /** @return list<string> validation errors (empty when valid) */
    public static function validate(array $input, array $schema): array
    {
        $errors = [];

        if (($schema['type'] ?? 'object') !== 'object') {
            return ['schema raiz deve ser type=object'];
        }

        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $allowAdditional = ($schema['additionalProperties'] ?? false) === true;

        foreach ($required as $field) {
            if (!array_key_exists($field, $input) || $input[$field] === null) {
                $errors[] = "campo obrigatório ausente: {$field}";
            }
        }

        if (!$allowAdditional) {
            $extra = array_diff(array_keys($input), array_keys($properties));
            if ($extra !== []) {
                $errors[] = 'campos não permitidos: ' . implode(', ', $extra);
            }
        }

        foreach ($properties as $field => $rules) {
            if (!array_key_exists($field, $input) || !is_array($rules)) {
                continue;
            }
            $value = $input[$field];
            if ($value === null && !in_array($field, $required, true)) {
                continue;
            }

            self::validateField($field, $value, $rules, $errors);
        }

        return $errors;
    }

    /** @param list<string> $errors */
    private static function validateField(string $field, mixed $value, array $rules, array &$errors): void
    {
        $type = $rules['type'] ?? null;
        $typeOk = match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value),
            null => true,
            default => false,
        };

        if (!$typeOk) {
            $errors[] = "{$field} deve ser do tipo {$type}";

            return;
        }

        if (isset($rules['enum']) && is_array($rules['enum']) && !in_array($value, $rules['enum'], true)) {
            $errors[] = "{$field} fora dos valores permitidos";
        }

        if (is_string($value)) {
            if (str_contains($value, "\0")) {
                $errors[] = "{$field} contém byte nulo";
            }
            if (isset($rules['minLength']) && mb_strlen($value) < (int) $rules['minLength']) {
                $errors[] = "{$field} menor que {$rules['minLength']} caracteres";
            }
            if (isset($rules['maxLength']) && mb_strlen($value) > (int) $rules['maxLength']) {
                $errors[] = "{$field} maior que {$rules['maxLength']} caracteres";
            }
            if (isset($rules['pattern']) && is_string($rules['pattern']) && @preg_match('/' . str_replace('/', '\/', $rules['pattern']) . '/', $value) !== 1) {
                $errors[] = "{$field} não corresponde ao padrão esperado";
            }
        }

        if (is_int($value) || is_float($value)) {
            if (isset($rules['minimum']) && $value < $rules['minimum']) {
                $errors[] = "{$field} menor que mínimo {$rules['minimum']}";
            }
            if (isset($rules['maximum']) && $value > $rules['maximum']) {
                $errors[] = "{$field} maior que máximo {$rules['maximum']}";
            }
        }
    }
}
