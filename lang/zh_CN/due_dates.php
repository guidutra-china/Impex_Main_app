<?php

return [
    'origin' => [
        'confirmed' => '已确认',
        'estimated' => '预计',
        'manual' => '手动',
    ],
    'estimated_suffix' => '（预计）',

    'unlock' => '恢复自动',
    'unlock_confirm' => '日期将重新跟随单据和发货日期。',
    'unlocked' => '到期日已重新计算',
    'locked' => '到期日已保存，不会自动更改。',
    'lock_helper' => '即使发货变更或重新生成付款计划，该日期也会保留。',
    'settings_title' => '到期日',
    'settings_description' => '在单据没有发货或发货没有 ETD/ETA 时使用。这些日期标记为预计，绝不计为逾期。',
    'days_to_departure' => '从开具到离港的天数',
    'transit_sea' => '运输天数：海运',
    'transit_air' => '运输天数：空运',
    'transit_land' => '运输天数：陆运和铁路',
    'debit_note_days' => '借记单付款天数',
    'nightly' => '每晚检查',
    'nightly_helper' => '每天 02:30 重新计算未结款项。ETD、ETA 或单据日期的更改始终立即生效。',
];
