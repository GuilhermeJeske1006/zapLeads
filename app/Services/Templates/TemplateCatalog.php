<?php

namespace App\Services\Templates;

use App\Models\SolutionTemplate;

/** Built-in commercial solution templates synced into solution_templates. */
class TemplateCatalog
{
    /** Ensures all built-in templates exist in the database without overwriting custom versions. */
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

    public static function testCases(?string $slug): array
    {
        $handoff = ['label' => 'Solicitar atendimento humano', 'question' => 'Quero falar com uma pessoa.', 'text' => '', 'handoff' => true];

        return match ($slug) {
            'qualificacao_imobiliaria' => [
                ['label' => 'Descobrir região', 'question' => 'Quero comprar um apartamento. Pergunte qual bairro prefiro.', 'text' => 'bairro', 'handoff' => false],
                $handoff,
            ],
            'distribuidora' => [
                ['label' => 'Coletar quantidade', 'question' => 'Quero cotar o item CA123. Pergunte a quantidade.', 'text' => 'quantidade', 'handoff' => false],
                ['label' => 'Encaminhar cotação formal', 'question' => 'Preciso de um orçamento formal. Pode me transferir ao comercial?', 'text' => '', 'handoff' => true],
            ],
            default => [$handoff],
        };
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
            'distribuidora' => [
                'nome' => 'Distribuidora e Atacado',
                'descricao' => 'Triagem de pedidos por produto, quantidade e região de entrega, com encaminhamento comercial para cotação.',
                'config' => [
                    'modulos' => ['dashboard', 'leads', 'chat', 'produtos', 'empresa'],
                    'brand' => ['cor_primaria' => '#0369a1', 'tema' => 'dark'],
                    'agent' => [
                        'nome' => 'Atendimento Atacado',
                        'config' => [
                            'objetivo' => 'Coletar os dados para orçamento de produtos e encaminhar ao comercial quando necessário.',
                            'instrucoes' => 'Peça o SKU ou nome do produto, quantidade e CEP. Use o catálogo para identificar o item. Só confirme estoque, preço e frete com dados validados. Quando o cliente pedir orçamento formal, transfira ao comercial.',
                            'tom' => 'objetivo e cordial',
                            'max_caracteres' => 300,
                            'catalogo' => true,
                            'handoff' => true,
                        ],
                    ],
                    'workflow' => [
                        'nome' => 'Encaminhar orçamento formal',
                        'slug' => 'encaminhar-orcamento-formal',
                        'trigger_type' => 'message.received',
                        'definition' => [
                            'entry_step' => 'cotacao',
                            'steps' => [
                                'cotacao' => [
                                    'type' => 'condition', 'field' => 'message', 'op' => 'contains',
                                    'value' => 'orçamento formal', 'then' => 'comercial', 'else' => 'fim',
                                ],
                                'comercial' => [
                                    'type' => 'handoff', 'motivo' => 'Cliente pediu um orçamento formal',
                                    'mensagem' => 'Vou encaminhar seu pedido de orçamento para o comercial.',
                                ],
                                'fim' => ['type' => 'end'],
                            ],
                        ],
                    ],
                    'custom_fields' => [
                        ['entity_type' => 'lead', 'key' => 'sku_interesse', 'label' => 'SKU', 'field_type' => 'string'],
                        ['entity_type' => 'lead', 'key' => 'quantidade_solicitada', 'label' => 'Quantidade solicitada', 'field_type' => 'integer'],
                        ['entity_type' => 'lead', 'key' => 'cep_entrega', 'label' => 'CEP de entrega', 'field_type' => 'string'],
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
