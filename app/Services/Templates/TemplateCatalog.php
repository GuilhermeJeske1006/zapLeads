<?php

namespace App\Services\Templates;

use App\Models\SolutionTemplate;

/** Built-in commercial solution templates synced into solution_templates. */
class TemplateCatalog
{
    /** Ensures all 4 built-in templates exist in the database without overwriting custom versions. */
    public function syncDefaults(): void
    {
        foreach (self::definitions() as $slug => $data) {
            SolutionTemplate::firstOrCreate(
                ['slug' => $slug],
                [
                    'nome' => $data['nome'],
                    'descricao' => $data['descricao'],
                    'versao' => 1,
                    'config' => $data['config'],
                    'ativo' => true,
                ],
            );
        }
    }

    /** @return array<string, array{nome: string, descricao: string, config: array<string, mixed>}> */
    public static function definitions(): array
    {
        return [
            'prospeccao' => [
                'nome' => 'Prospecção Ativa',
                'descricao' => 'Prospecção local, enriquecimento, abordagem com revisão, cadência e agenda.',
                'config' => [
                    'modulos' => ['dashboard', 'leads', 'chat', 'agenda', 'prospeccao', 'piloto', 'empresa'],
                    'brand' => ['cor_primaria' => '#16a34a', 'tema' => 'dark'],
                    'agent' => null,
                    'workflow' => null,
                    'custom_fields' => [],
                ],
            ],
            'atendimento' => [
                'nome' => 'Atendimento Inteligente',
                'descricao' => 'Agente de atendimento configurável com base de conhecimento e handoff humano.',
                'config' => [
                    'modulos' => ['dashboard', 'leads', 'chat', 'agenda', 'empresa'],
                    'brand' => ['cor_primaria' => '#2563eb', 'tema' => 'dark'],
                    'agent' => [
                        'nome' => 'Atendente Digital',
                        'config' => [
                            'objetivo' => 'Responder dúvidas de clientes e encaminhar casos complexos para a equipe.',
                            'instrucoes' => 'Atenda com clareza, objetividade e educação. Use apenas informações confirmadas pela empresa.',
                            'tom' => 'cordial e prestativo',
                            'max_caracteres' => 300,
                            'catalogo' => false,
                            'handoff' => true,
                        ],
                    ],
                    'workflow' => null,
                    'custom_fields' => [
                        ['entity_type' => 'lead', 'key' => 'assunto_principal', 'label' => 'Assunto principal', 'field_type' => 'string'],
                    ],
                ],
            ],
            'qualificacao_imobiliaria' => [
                'nome' => 'Qualificação Imobiliária',
                'descricao' => 'Qualificação de interessados em imóveis com condições determinísticas, espera e handoff para corretor.',
                'config' => [
                    'modulos' => ['dashboard', 'leads', 'chat', 'agenda', 'empresa'],
                    'brand' => ['cor_primaria' => '#0ea5e9', 'tema' => 'dark'],
                    'agent' => [
                        'nome' => 'Consultor Imobiliário',
                        'config' => [
                            'objetivo' => 'Entender perfil do imóvel desejado, região e orçamento antes de encaminhar ao corretor.',
                            'instrucoes' => 'Faça perguntas curtas sobre compra ou locação, bairro desejado e faixa de valor. Nunca invente disponibilidade ou preço de imóvel.',
                            'tom' => 'consultivo e educado',
                            'max_caracteres' => 300,
                            'catalogo' => false,
                            'handoff' => true,
                        ],
                    ],
                    'workflow' => [
                        'nome' => 'Qualificação Imobiliária',
                        'slug' => 'qualificacao-imobiliaria',
                        'trigger_type' => 'message.received',
                        'definition' => [
                            'entry_step' => 'checar_orcamento',
                            'max_steps' => 10,
                            'max_duration_minutes' => 4320,
                            'steps' => [
                                'checar_orcamento' => [
                                    'type' => 'condition',
                                    'field' => 'orcamento',
                                    'op' => 'gte',
                                    'value' => 300000,
                                    'then' => 'salvar_perfil',
                                    'else' => 'aguardar_detalhes',
                                ],
                                'salvar_perfil' => [
                                    'type' => 'action',
                                    'action' => 'set_state',
                                    'params' => ['prioridade' => 'alta'],
                                    'next' => 'aguardar_confirmacao',
                                ],
                                'aguardar_confirmacao' => [
                                    'type' => 'wait',
                                    'minutes' => 30,
                                    'next' => 'encaminhar_corretor',
                                ],
                                'encaminhar_corretor' => [
                                    'type' => 'handoff',
                                    'motivo' => 'Lead imobiliário qualificado pronto para corretor.',
                                ],
                                'aguardar_detalhes' => [
                                    'type' => 'action',
                                    'action' => 'set_state',
                                    'params' => ['prioridade' => 'padrao'],
                                    'next' => 'fim',
                                ],
                                'fim' => ['type' => 'end'],
                            ],
                        ],
                    ],
                    'custom_fields' => [
                        ['entity_type' => 'lead', 'key' => 'tipo_imovel', 'label' => 'Tipo de imóvel', 'field_type' => 'enum', 'options' => ['apartamento', 'casa', 'terreno', 'comercial']],
                        ['entity_type' => 'lead', 'key' => 'orcamento', 'label' => 'Orçamento estimado', 'field_type' => 'number'],
                        ['entity_type' => 'lead', 'key' => 'regiao_interesse', 'label' => 'Região de interesse', 'field_type' => 'string'],
                    ],
                ],
            ],
            'comercial_integrado' => [
                'nome' => 'Comercial Integrado',
                'descricao' => 'Combina prospecção, catálogo de produtos, atendimento digital e agenda comercial.',
                'config' => [
                    'modulos' => ['dashboard', 'leads', 'chat', 'agenda', 'prospeccao', 'piloto', 'produtos', 'empresa'],
                    'brand' => ['cor_primaria' => '#7c3aed', 'tema' => 'dark'],
                    'agent' => [
                        'nome' => 'Consultor Comercial',
                        'config' => [
                            'objetivo' => 'Qualificar oportunidades comerciais e apresentar produtos do catálogo.',
                            'instrucoes' => 'Entenda a necessidade do cliente e sugira itens do catálogo apenas quando fizer sentido.',
                            'tom' => 'profissional e direto',
                            'max_caracteres' => 300,
                            'catalogo' => true,
                            'handoff' => true,
                        ],
                    ],
                    'workflow' => null,
                    'custom_fields' => [
                        ['entity_type' => 'lead', 'key' => 'origem_campanha', 'label' => 'Origem da campanha', 'field_type' => 'string'],
                    ],
                ],
            ],
        ];
    }
}
