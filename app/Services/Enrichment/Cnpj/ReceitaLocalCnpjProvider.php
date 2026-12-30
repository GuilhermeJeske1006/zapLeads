<?php

namespace App\Services\Enrichment\Cnpj;

use App\Services\Receita\RegistryName;
use Illuminate\Support\Facades\DB;

/**
 * Our copy of the registry (receita:import): free and instant, but it only holds active
 * establishments of the imported states. Anything else returns null, so the next provider tells
 * whether the company is closed or outside the copy.
 */
class ReceitaLocalCnpjProvider implements CnpjProviderInterface
{
    private const PORTES = ['01' => 'ME', '03' => 'EPP', '05' => 'DEMAIS'];

    public function lookup(string $cnpj): ?array
    {
        $db = DB::connection('receita');

        $row = $db->table('atual.estabelecimentos as e')
            ->leftJoin('atual.empresas as em', 'em.cnpj_basico', '=', 'e.cnpj_basico')
            ->leftJoin('atual.simples as s', 's.cnpj_basico', '=', 'e.cnpj_basico')
            ->where('e.cnpj', $cnpj)
            ->first(['e.*', 'em.razao_social', 'em.porte', 'em.natureza_juridica', 's.opcao_mei']);

        if ($row === null) {
            return null;
        }

        $socios = $db->table('atual.socios as so')
            ->leftJoin('atual.qualificacoes as q', 'q.codigo', '=', 'so.qualificacao')
            ->where('so.cnpj_basico', $row->cnpj_basico)
            ->orderBy('so.data_entrada')
            ->get(['so.nome', 'so.qualificacao', 'q.descricao', 'so.identificador', 'so.faixa_etaria', 'so.data_entrada']);

        return [
            'razao_social'  => RegistryName::clean($row->razao_social),
            'nome_fantasia' => RegistryName::clean($row->nome_fantasia),
            'porte'         => $row->opcao_mei ? 'MEI' : (self::PORTES[$row->porte] ?? null),
            'data_abertura' => $row->data_inicio,
            'situacao'      => 'ATIVA',
            'cnae'          => self::cnae($row->cnae),
            'telefones'     => array_values(array_filter([$row->telefone1, $row->telefone2])),
            'email'         => $row->email,
            'socios'        => $socios->map(fn (object $socio) => [
                'nome'                => $socio->nome,
                'qualificacao_codigo' => (int) $socio->qualificacao,
                'qualificacao'        => (string) $socio->descricao,
                'identificador'       => $socio->identificador !== null ? (int) $socio->identificador : null,
                'faixa_etaria'        => $socio->faixa_etaria ? (int) $socio->faixa_etaria : null,
                'data_entrada'        => $socio->data_entrada,
            ])->all(),
            'uf'                => $row->uf,
            'municipio'         => $row->municipio,
            'natureza_juridica' => $row->natureza_juridica,
        ];
    }

    /** "9602501" → "9602-5/01" (the registry copy has the code only). */
    private static function cnae(?string $code): ?string
    {
        return $code !== null && preg_match('/^(\d{4})(\d)(\d{2})$/', $code, $m) ? "{$m[1]}-{$m[2]}/{$m[3]}" : $code;
    }
}
