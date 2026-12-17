<?php

return [
    'origin' => [
        'confirmed' => 'Confirmada',
        'estimated' => 'Estimada',
        'manual' => 'Manual',
    ],
    'estimated_suffix' => '(est.)',

    'unlock' => 'Voltar ao automático',
    'unlock_confirm' => 'A data volta a acompanhar as datas do documento e do embarque.',
    'unlocked' => 'Vencimento recalculado',
    'locked' => 'Vencimento salvo. Ele não muda mais sozinho.',
    'lock_helper' => 'A data é mantida mesmo que o embarque mude ou o cronograma seja regenerado.',
    'settings_title' => 'Vencimentos',
    'settings_description' => 'Usados enquanto o documento não tem embarque, ou o embarque não tem ETD/ETA. Essas datas aparecem como estimadas e nunca contam como atraso.',
    'days_to_departure' => 'Dias da emissão até a saída',
    'transit_sea' => 'Dias de trânsito: marítimo',
    'transit_air' => 'Dias de trânsito: aéreo',
    'transit_land' => 'Dias de trânsito: terrestre e ferroviário',
    'debit_note_days' => 'Prazo da Debit Note (dias)',
    'nightly' => 'Conferir toda noite',
    'nightly_helper' => 'Recalcula as parcelas em aberto às 02:30. Mudanças de ETD, ETA ou data do documento são aplicadas na hora de qualquer forma.',
];
