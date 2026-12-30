<?php

return [
    'title' => 'Cuando el contacto deja de responder',
    'hint' => 'Vale cuando el bot hizo una pregunta y quedó sin respuesta. Usa 0 para desactivar. El aviso llega por correo a ti y a los vendedores activos.',
    'nudge_after' => 'Preguntar si sigue ahí después de (minutos)',
    'alert_after' => 'Avisar al equipo después de (minutos)',
    'nudge' => 'Hola, ¿sigues por ahí? Si prefieres, podemos continuar más tarde.',
    'mail_subject' => ':nome dejó de responder',
    'mail_line' => ':nome no responde hace :minutos minutos.',
    'mail_last' => 'Último mensaje del contacto: :texto',
    'reply_delay_title' => 'Tiempo de espera antes de responder',
    'reply_delay_hint' => 'El bot elige una espera al azar para cada respuesta o contacto automático. Para esperar de 2 a 5 minutos, usa 120 y 300 segundos (máximo de 600). Si el cliente sigue escribiendo o envía nuevos mensajes, el bot espera y responde todo junto.',
    'reply_delay_min' => 'Espera mínima (segundos)',
    'reply_delay_max' => 'Espera máxima (segundos)',
];
