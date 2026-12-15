<?php

/**
 * How the approach changes with who the lead is (Services/Prospecting/ApproachProfile).
 * Texts are guidance for the AI, in Portuguese; they carry no figures and no facts about the lead.
 */
return [

    // By company size (Receita's porte): who reads the message and how they talk.
    'porte' => [
        'MEI' => ['tipo' => 'autonomo', 'como' => 'Dono que atende, produz e vende sozinho ou com poucas pessoas. Frases curtas, informais, sem jargão. Não fale de equipe, processos ou setores. O benefício é tempo e clientes que deixam de se perder. Pode propor falar direto, sem intermediário.'],
        'ME' => ['tipo' => 'pequena', 'como' => 'Negócio pequeno, em geral com o dono perto da operação e uma ou duas pessoas de apoio. Tom próximo e profissional. Fale de rotina do dia a dia e organização; quem atende pode não ser quem decide.'],
        'EPP' => ['tipo' => 'pequena', 'como' => 'Negócio pequeno, em geral com o dono perto da operação e uma ou duas pessoas de apoio. Tom próximo e profissional. Fale de rotina do dia a dia e organização; quem atende pode não ser quem decide.'],
        'DEMAIS' => ['tipo' => 'media_grande', 'como' => 'Empresa estruturada, com responsáveis por área. Tom mais formal e objetivo, sem intimidade. Quem lê pode ser só um ponto de passagem: peça o responsável pelo tema. Fale em controle, padronização e resultado, não em "facilitar a vida".'],
    ],

    // Who the lead sells to.
    'cliente' => [
        'consumidor_final' => 'O cliente do lead é o consumidor final: atendimento rápido, agenda, retorno de quem pergunta, avaliações e boca a boca pesam. Fale do cliente dele chegando pelo WhatsApp.',
        'empresas' => 'O cliente do lead é outra empresa: ciclo mais longo, propostas, prazos, recorrência e relacionamento com a carteira pesam. Fale de retorno a propostas e de não perder oportunidade, sem tom de varejo.',
        'misto' => 'O lead atende consumidor final e empresas. Não presuma qual pesa mais: a pergunta pode descobrir quem é o cliente principal dele.',
    ],

    // Ramos: keywords (Portuguese and the English category slugs of the places data) matched against
    // the lead's segment, categories, name and CNAE. First match wins: specific ramos come first.
    'ramos' => [
        'beleza' => [
            'rotulo' => 'beleza e estética', 'cliente' => 'consumidor_final',
            'palavras' => ['barbearia', 'barbeiro', 'barber', 'salao', 'salon', 'cabeleireiro', 'hair', 'manicure', 'nail', 'estetica', 'beauty', 'spa', 'depilacao', 'sobrancelha', 'tatuagem', 'tattoo', 'maquiagem'],
            'temas' => 'agenda cheia ou com buracos, faltas e remarcações, clientes que somem depois do primeiro atendimento, pedido de horário fora do expediente',
        ],
        'alimentacao' => [
            'rotulo' => 'alimentação', 'cliente' => 'consumidor_final',
            'palavras' => ['pizzaria', 'pizza', 'restaurante', 'restaurant', 'lanchonete', 'hamburgueria', 'hamburguer', 'burger', 'padaria', 'bakery', 'confeitaria', 'doceria', 'cafe', 'cafeteria', 'marmitaria', 'sorveteria', 'acaiteria', 'acai', 'churrascaria', 'churrasco', 'bar', 'pub', 'food', 'delivery', 'pastelaria', 'sushi', 'japones', 'temakeria', 'esfiharia', 'rotisserie', 'creperia', 'tapiocaria', 'galeteria', 'bistro', 'gelateria', 'sucos', 'espetinho'],
            'temas' => 'pedidos que chegam pelo WhatsApp em horário de pico, cardápio e preços repetidos a cada cliente, pedido anotado errado, conferência manual de comprovante PIX, cliente que pergunta e não volta',
            'evitar_horarios' => [['11:00', '14:00']],
        ],
        'saude' => [
            'rotulo' => 'saúde e bem-estar', 'cliente' => 'consumidor_final',
            'palavras' => ['clinica', 'clinic', 'dentista', 'dentist', 'odonto', 'fisioterapia', 'psicolog', 'medico', 'doctor', 'veterinari', 'vet', 'nutricionista', 'laboratorio', 'fonoaudiolog', 'quiropraxia', 'saude', 'health'],
            'temas' => 'confirmação de consultas, faltas, pacientes que não retornam, perguntas repetidas sobre horário e convênio',
        ],
        'fitness' => [
            'rotulo' => 'academia e esporte', 'cliente' => 'consumidor_final',
            'palavras' => ['academia', 'gym', 'fitness', 'pilates', 'crossfit', 'personal', 'yoga', 'danca', 'natacao', 'luta', 'esporte'],
            'temas' => 'interessados que pedem valor e não fecham, aula experimental, renovação e alunos que somem',
        ],
        'educacao' => [
            'rotulo' => 'educação e cursos', 'cliente' => 'consumidor_final',
            'palavras' => ['escola', 'school', 'colegio', 'curso', 'idiomas', 'ingles', 'creche', 'educacao', 'ensino', 'reforco', 'autoescola'],
            'temas' => 'contato com interessados, matrículas, perguntas repetidas de pais e alunos',
        ],
        'automotivo' => [
            'rotulo' => 'automotivo', 'cliente' => 'misto',
            'palavras' => ['oficina', 'mecanica', 'auto', 'car', 'lavajato', 'funilaria', 'pneu', 'borracharia', 'eletrica', 'estetica automotiva', 'motos'],
            'temas' => 'orçamentos pedidos pelo WhatsApp, aviso de revisão, cliente que cobra andamento do serviço',
        ],
        'servicos_empresas' => [
            'rotulo' => 'serviços para empresas', 'cliente' => 'empresas',
            'palavras' => ['contabilidade', 'contador', 'accounting', 'advocacia', 'advogado', 'law', 'consultoria', 'consulting', 'agencia', 'marketing', 'engenharia', 'seguros', 'despachante', 'assessoria', 'tecnologia', 'software', 'grafica'],
            'temas' => 'retorno a propostas e pedidos de orçamento, acompanhamento de clientes da carteira, oportunidade que esfria sem resposta',
        ],
        'industria_atacado' => [
            'rotulo' => 'indústria, atacado e logística', 'cliente' => 'empresas',
            'palavras' => ['industria', 'fabrica', 'atacado', 'wholesale', 'distribuidora', 'transportadora', 'logistica', 'representante', 'importadora', 'metalurgica', 'fornecedor'],
            'temas' => 'cotações e pedidos recorrentes, prazo de resposta a clientes, equipe comercial dividida entre canais',
        ],
        'construcao_imoveis' => [
            'rotulo' => 'construção, imóveis e casa', 'cliente' => 'misto',
            'palavras' => ['construtora', 'construcao', 'imobiliaria', 'real estate', 'arquitetura', 'marmoraria', 'marcenaria', 'moveis', 'furniture', 'decoracao', 'materiais de construcao', 'vidracaria', 'pintura', 'reformas'],
            'temas' => 'orçamentos e visitas a agendar, interessados que pedem informação e somem, acompanhamento de obra ou entrega',
        ],
        'varejo' => [
            'rotulo' => 'varejo', 'cliente' => 'consumidor_final',
            'palavras' => ['loja', 'store', 'shop', 'boutique', 'moda', 'fashion', 'roupa', 'calcados', 'otica', 'farmacia', 'pharmacy', 'papelaria', 'presentes', 'joalheria', 'floricultura', 'pet shop', 'petshop', 'mercado', 'supermercado', 'mercearia'],
            'temas' => 'cliente que pergunta preço e disponibilidade pelo WhatsApp, catálogo e fotos repetidos, retorno de quem demonstrou interesse',
        ],
    ],
];
