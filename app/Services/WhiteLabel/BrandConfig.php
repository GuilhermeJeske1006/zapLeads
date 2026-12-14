<?php

namespace App\Services\WhiteLabel;

use App\Models\Brand;
use InvalidArgumentException;

/**
 * Strict validation and normalization for white-label Brand configuration.
 * Rejects raw HTML/JS, unsafe URLs, invalid hex colors and path traversal on asset paths.
 */
final class BrandConfig
{
    private const ALLOWED_ASSET_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp', 'ico'];

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    public static function normalize(array $input): array
    {
        $errors = [];

        $slug = strtolower(trim((string) ($input['slug'] ?? '')));
        if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,58}[a-z0-9])?$/', $slug)) {
            $errors[] = 'slug inválido (use apenas letras minúsculas, números e hífen)';
        }

        $nome = self::safeText($input['nome'] ?? '', 100, 'nome', true, $errors);
        $loginTitulo = self::safeText($input['login_titulo'] ?? null, 120, 'login_titulo', false, $errors);
        $loginSubtitulo = self::safeText($input['login_subtitulo'] ?? null, 300, 'login_subtitulo', false, $errors);

        $corPrimaria = self::hexColor($input['cor_primaria'] ?? '#16a34a', 'cor_primaria', $errors);
        $corFundo = self::hexColor($input['cor_fundo'] ?? '#030712', 'cor_fundo', $errors);

        $tema = (string) ($input['tema'] ?? 'dark');
        if (!in_array($tema, Brand::THEMES, true)) {
            $errors[] = 'tema deve ser dark ou light';
        }

        $suporteEmail = self::safeEmail($input['suporte_email'] ?? null, $errors);
        $suporteUrl = self::safeHttpsUrl($input['suporte_url'] ?? null, 'suporte_url', $errors);
        $termosUrl = self::safeHttpsUrl($input['termos_url'] ?? null, 'termos_url', $errors);
        $logoPath = self::safeAssetPath($input['logo_path'] ?? null, 'logo_path', $errors);
        $faviconPath = self::safeAssetPath($input['favicon_path'] ?? null, 'favicon_path', $errors);

        $modulos = null;
        if (array_key_exists('modulos', $input) && $input['modulos'] !== null) {
            if (!is_array($input['modulos'])) {
                $errors[] = 'modulos deve ser uma lista';
            } else {
                try {
                    $modulos = ModuleRegistry::normalize($input['modulos']);
                } catch (InvalidArgumentException $e) {
                    $errors[] = $e->getMessage();
                }
            }
        }

        if ($errors) {
            throw new InvalidArgumentException(implode('; ', $errors));
        }

        return [
            'slug' => $slug,
            'nome' => $nome,
            'logo_path' => $logoPath,
            'favicon_path' => $faviconPath,
            'cor_primaria' => $corPrimaria,
            'cor_fundo' => $corFundo,
            'tema' => $tema,
            'login_titulo' => $loginTitulo,
            'login_subtitulo' => $loginSubtitulo,
            'suporte_email' => $suporteEmail,
            'suporte_url' => $suporteUrl,
            'termos_url' => $termosUrl,
            'modulos' => $modulos,
            'ativo' => (bool) ($input['ativo'] ?? true),
        ];
    }

    /** @param list<string> $errors */
    private static function safeText(mixed $raw, int $max, string $field, bool $required, array &$errors): ?string
    {
        if ($raw === null || $raw === '') {
            if ($required) {
                $errors[] = "{$field} é obrigatório";
            }

            return null;
        }
        if (!is_string($raw)) {
            $errors[] = "{$field} deve ser texto";

            return null;
        }

        $value = trim($raw);
        if ($value === '') {
            if ($required) {
                $errors[] = "{$field} é obrigatório";
            }

            return null;
        }
        if ($value !== strip_tags($value) || preg_match('/[<>]|javascript:|on[a-z]+\s*=/i', $value)) {
            $errors[] = "{$field} não permite HTML ou scripts";
        }
        if (mb_strlen($value) > $max) {
            $errors[] = "{$field} excede {$max} caracteres";
        }

        return $value;
    }

    /** @param list<string> $errors */
    private static function hexColor(mixed $raw, string $field, array &$errors): string
    {
        $color = strtolower(trim((string) $raw));
        if (!preg_match('/^#[0-9a-f]{6}$/', $color)) {
            $errors[] = "{$field} deve ser cor hexadecimal #RRGGBB";

            return '#000000';
        }

        return $color;
    }

    /** @param list<string> $errors */
    private static function safeEmail(mixed $raw, array &$errors): ?string
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }
        $email = trim((string) $raw);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'suporte_email inválido';

            return null;
        }

        return $email;
    }

    /** @param list<string> $errors */
    private static function safeHttpsUrl(mixed $raw, string $field, array &$errors): ?string
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }
        $url = trim((string) $raw);
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            $errors[] = "{$field} deve ser uma URL https:// válida";

            return null;
        }

        return $url;
    }

    /** @param list<string> $errors */
    private static function safeAssetPath(mixed $raw, string $field, array &$errors): ?string
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }
        $path = ltrim(str_replace('\\', '/', trim((string) $raw)), '/');
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (str_contains($path, '..') || str_contains($path, "\0") || !in_array($ext, self::ALLOWED_ASSET_EXTENSIONS, true)) {
            $errors[] = "{$field} inválido (use imagem png, jpg, jpeg, webp ou ico sem path traversal)";

            return null;
        }

        return $path;
    }
}
