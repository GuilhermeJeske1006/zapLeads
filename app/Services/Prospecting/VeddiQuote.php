<?php

namespace App\Services\Prospecting;

use App\Models\Empresa;
use Illuminate\Support\Str;

/**
 * The monthly total of a per-branch quote, added up in code: only when all quantities are
 * unambiguous and every price used is also in the current price sheet, when there is one.
 */
final class VeddiQuote
{
    public function estimate(Empresa $company, string $input): ?string
    {
        $input = $this->allBranches($input);
        $terms = Str::lower(Str::ascii($company->contexto_comercial['condicoes_comerciais'] ?? ''));
        if (substr_count($terms, 'plano veddi:') !== 1
            || preg_match('/\b(?:sem|nao|ou|uma|duas delas|metade|exceto)\b|[-+]\s*\d/', $input)
            || preg_match_all('/\d+|\b(?:duas|tres)\b/', $input) !== 1
            || !preg_match('/\b(\d{1,3}|duas|tres) (?:lojas|filiais|unidades)\b/', $input, $m)
            || !preg_match('/quanto|valor|mensal|preco|orcamento/', $input)
            || !preg_match('/\b(?:em |nas |para )?todas\b/', $input)
            || preg_match('/desconto|totem|maquininha|estoque|apenas|somente|exceto|menos|parcial|\bso (?:em|na|no|pra|para|a|o)\b|matriz|principal|\bsede\b|\d+ (?:pdv|fiscal)/', $input)
            // The waiter module only runs with the till: asked alone, the AI explains it.
            || (preg_match('/\bgarcom\b/', $input) && !preg_match('/\bpdv\b/', $input))) {
            return null;
        }
        $count = match ($m[1]) { 'duas' => 2, 'tres' => 3, default => (int) $m[1] };
        if ($count < 2 || !preg_match('/plano veddi: r\$(\d+)\/mes com 1 filial; r\$(\d+)\/mes por filial adicional\. ativacao unica de r\$(\d+) /', $terms, $base)) {
            return null;
        }
        $monthly = (int) $base[1] + ($count - 1) * (int) $base[2];
        $items = ['o plano base'];
        $used = [];
        foreach (['PDV' => 'pdv', 'Garçom' => 'garcom', 'Fiscal' => 'fiscal', 'Financeiro' => 'financeiro'] as $name => $key) {
            if (!preg_match("/\\b{$key}\\b/", $input)) {
                continue;
            }
            if (substr_count($terms, $key.' r$') !== 1 || !preg_match('/(?:; |adicionais por filial\/mes: )'.$key.' r\$(\d+)(?:;| )/', $terms, $price)) {
                return null;
            }
            $monthly += $count * (int) $price[1];
            $used[$name] = (int) $price[1];
            $items[] = $name;
        }
        if (!$this->matchesPriceSheet($company, (int) $base[1], (int) $base[2], $used)) {
            return null;
        }
        $total = number_format($monthly, 0, ',', '.');
        $what = count($items) === 1 ? $items[0]
            : implode(', ', array_slice($items, 0, -1)).' e '.end($items);

        return "Para as {$count} lojas, com ".($used === [] ? $what : "{$what} em todas")
            .", fica R\$ {$total} por mês. A ativação é R\$ {$base[3]}, cobrada uma vez só, depois do teste.";
    }

    /** "3 lojas, ... nas três" is all of them; a different number there stays and is left to the AI. */
    private function allBranches(string $input): string
    {
        if (!preg_match('/\b(\d{1,3}|duas|tres) (?:lojas|filiais|unidades)\b/', $input, $m, PREG_OFFSET_CAPTURE)) {
            return $input;
        }
        $end = $m[0][1] + strlen($m[0][0]);
        $same = match ($m[1][0]) { '2', 'duas' => '(?:2|duas)', '3', 'tres' => '(?:3|tres)', default => $m[1][0] };

        return substr($input, 0, $end) . preg_replace(
            '/\b(?:em|nas|pras|para as) (?:as )?' . $same . '\b(?: (?:lojas|filiais|unidades)\b)?/', 'em todas', substr($input, $end));
    }

    /** A current price sheet rules: a total with a price it doesn't show is left to the AI. */
    private function matchesPriceSheet(Empresa $company, int $first, int $extra, array $addOns): bool
    {
        $docs = app(\App\Services\Knowledge\KnowledgeService::class)->validPrices($company);
        if ($docs->isEmpty()) {
            return true;
        }
        $sheet = Str::lower(Str::ascii($docs->pluck('content')->implode("\n")));
        $price = fn (int $value) => 'r\$\s?'.$value.'(?![\d.,]\d)';
        if (!preg_match('/'.$price($first).' por mes com 1 filial/', $sheet)
            || !preg_match('/filial a mais: '.$price($extra).'/', $sheet)) {
            return false;
        }
        foreach ($addOns as $name => $value) {
            // The add-on's own item: from its bullet to the next one (a sheet may be saved as one line).
            $item = '(?:^|[-*]\s)(?:modulo )?'.preg_quote(Str::lower(Str::ascii($name)), '/').'\b(?:(?!\s[-*]\s)[^\n])*?';
            if (!preg_match('/'.$item.$price($value).'/m', $sheet)) {
                return false;
            }
        }

        return true;
    }
}
