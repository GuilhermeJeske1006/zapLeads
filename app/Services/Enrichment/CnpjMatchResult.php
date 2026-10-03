<?php

namespace App\Services\Enrichment;

/** What CnpjMatcher concluded about a lead; stored on the lead as cnpj_match_*. */
final class CnpjMatchResult
{
    public const ENCONTRADO = 'encontrado';
    public const AMBIGUO = 'ambiguo';
    public const NAO_ENCONTRADO = 'nao_encontrado';

    /**
     * @param string|null $metodo telefone | site | nome
     * @param list<array{cnpj: string, nome_fantasia: ?string, razao_social: ?string, endereco: ?string, municipio: ?string, uf: ?string, score: int, evidencias: list<string>}> $candidatos
     *        the companies it could be, best first (only when it couldn't pick one)
     */
    private function __construct(
        public readonly string $status,
        public readonly ?string $cnpj = null,
        public readonly ?string $metodo = null,
        public readonly ?int $score = null,
        public readonly array $candidatos = [],
    ) {}

    public static function found(string $cnpj, string $metodo, int $score): self
    {
        return new self(self::ENCONTRADO, $cnpj, $metodo, $score);
    }

    public static function ambiguous(array $candidatos): self
    {
        return new self(self::AMBIGUO, score: $candidatos[0]['score'] ?? null, candidatos: $candidatos);
    }

    public static function notFound(): self
    {
        return new self(self::NAO_ENCONTRADO);
    }
}
