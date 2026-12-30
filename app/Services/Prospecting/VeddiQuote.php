<?php

namespace App\Services\Prospecting;

use App\Models\Empresa;
use Illuminate\Support\Str;

/** Only quote the published per-branch structure when all quantities are unambiguous. */
final class VeddiQuote
{
    public function estimate(Empresa $company, string $input): ?string
    {
        $terms = Str::lower(Str::ascii($company->contexto_comercial['condicoes_comerciais'] ?? ''));
        if (substr_count($terms, 'plano veddi:') !== 1
            || preg_match('/\b(?:sem|nao|ou|uma|duas delas|metade|exceto)\b|[-+]\s*\d/', $input)
            || preg_match_all('/\d+|\b(?:duas|tres)\b/', $input) !== 1
            || !preg_match('/\b(\d{1,3}|duas|tres) (?:lojas|filiais|unidades)\b/', $input, $m)
            || !preg_match('/quanto|valor|mensal|preco|orcamento/', $input)
            || !preg_match('/\b(?:em |nas |para )?todas\b/', $input)
            || preg_match('/desconto|garcom|totem|maquininha|estoque|apenas|somente|exceto|menos|parcial|so em|\d+ (?:pdv|fiscal)/', $input)) {
            return null;
        }
        // A current price sheet takes precedence over the profile estimate.
        if (app(\App\Services\Knowledge\KnowledgeService::class)->validPrices($company)->isNotEmpty()) {
            return null;
        }
        $count = match ($m[1]) { 'duas' => 2, 'tres' => 3, default => (int) $m[1] };
        if ($count < 2 || !preg_match('/plano veddi: r\$(\d+)\/mes com 1 filial; r\$(\d+)\/mes por filial adicional\. ativacao unica de r\$(\d+) /', $terms, $base)) {
            return null;
        }
        $monthly = (int) $base[1] + ($count - 1) * (int) $base[2];
        $items = ["plano base para {$count} filiais"];
        foreach (['PDV', 'Fiscal', 'Financeiro'] as $name) {
            $key = strtolower($name);
            if (!preg_match("/\\b{$key}\\b/", $input)) {
                continue;
            }
            if (substr_count($terms, $key.' r$') !== 1 || !preg_match('/(?:; |adicionais por filial\/mes: )'.$key.' r\$(\d+)(?:;| )/', $terms, $price)) {
                return null;
            }
            $monthly += $count * (int) $price[1];
            $items[] = "{$name} em cada filial";
        }
        $total = number_format($monthly, 0, ',', '.');

        return 'Estimativa para '.implode(', ', $items).": R\$ {$total}/mês e R\$ {$base[3]} de ativação única após o teste. Confirme as condições vigentes antes de contratar.";
    }
}
