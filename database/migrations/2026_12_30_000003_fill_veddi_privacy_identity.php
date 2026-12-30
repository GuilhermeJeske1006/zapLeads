<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Veddi's identity as published on veddi.com.br; a field already filled in /empresa is kept. */
return new class extends Migration
{
    private const VALUES = [
        'razao_social'      => 'VEDDI TECH LTDA',
        'cnpj'              => '66.539.173/0001-90',
        'email_privacidade' => 'contato@veddi.com.br',
        'url_privacidade'   => 'https://veddi.com.br/politica-privacidade.html',
    ];

    public function up(): void
    {
        foreach (self::VALUES as $column => $value) {
            DB::table('empresas')->where('slug', 'veddi-dQ4w')
                ->where(fn ($q) => $q->whereNull($column)->orWhere($column, ''))
                ->update([$column => $value]);
        }
    }

    public function down(): void {}
};
