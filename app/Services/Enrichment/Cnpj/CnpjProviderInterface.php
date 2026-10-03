<?php

namespace App\Services\Enrichment\Cnpj;

interface CnpjProviderInterface
{
    /**
     * The company as the Federal Revenue registers it, or null when the provider doesn't know it.
     * Partners: identificador 1 = company, 2 = person, 3 = foreigner; faixa_etaria is the registry
     * code (1 = up to 12 years ... 9 = over 80). Never the CPF.
     *
     * @return array{
     *   razao_social: ?string, nome_fantasia: ?string, porte: ?string, data_abertura: ?string,
     *   situacao: ?string, cnae: ?string, telefones: list<string>, email: ?string,
     *   socios: list<array{nome: string, qualificacao_codigo: int, qualificacao: string, identificador: ?int, faixa_etaria: ?int, data_entrada: ?string}>,
     *   uf: ?string, municipio: ?string, natureza_juridica: ?string,
     * }|null
     *
     * @throws \Throwable when the provider is unavailable, so the next one is tried
     */
    public function lookup(string $cnpj): ?array;
}
