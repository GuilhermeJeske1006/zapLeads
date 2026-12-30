<?php

return [
    'title' => 'Quando o contato para de responder',
    'hint' => 'Vale quando o bot fez uma pergunta e ficou sem resposta. Use 0 para desligar. O aviso vai por e-mail para você e para os vendedores ativos.',
    'nudge_after' => 'Perguntar se ainda está aí após (minutos)',
    'alert_after' => 'Avisar a equipe após (minutos)',
    'nudge' => 'Oi, ainda está por aí? Se preferir, podemos continuar depois.',
    'mail_subject' => ':nome parou de responder',
    'mail_line' => ':nome não responde há :minutos minutos.',
    'mail_last' => 'Última mensagem do contato: :texto',
    'reply_delay_title' => 'Tempo de espera antes de responder',
    'reply_delay_hint' => 'O robô sorteia a espera a cada resposta ou abordagem automática. Para esperar de 2 a 5 minutos, use 120 e 300 segundos (máximo de 600). Se o cliente continuar digitando ou mandar novas mensagens, o robô espera e responde tudo junto.',
    'reply_delay_min' => 'Espera mínima (segundos)',
    'reply_delay_max' => 'Espera máxima (segundos)',
];
