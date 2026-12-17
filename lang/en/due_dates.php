<?php

return [
    'origin' => [
        'confirmed' => 'Confirmed',
        'estimated' => 'Estimated',
        'manual' => 'Manual',
    ],
    'estimated_suffix' => '(est.)',

    'unlock' => 'Back to automatic',
    'unlock_confirm' => 'The date goes back to following the document and shipment dates.',
    'unlocked' => 'Due date recalculated',
    'locked' => 'Due date saved. It will not change automatically.',
    'lock_helper' => 'The date is kept even if the shipment changes or the schedule is regenerated.',
    'settings_title' => 'Due dates',
    'settings_description' => 'Used while a document has no shipment or the shipment has no ETD/ETA. These dates are marked as estimated and never count as overdue.',
    'days_to_departure' => 'Days from issue to departure',
    'transit_sea' => 'Transit days: sea',
    'transit_air' => 'Transit days: air',
    'transit_land' => 'Transit days: land and rail',
    'debit_note_days' => 'Debit Note payment days',
    'nightly' => 'Check every night',
    'nightly_helper' => 'Recalculates open installments at 02:30. Changes to ETD, ETA or document dates are applied immediately either way.',
];
