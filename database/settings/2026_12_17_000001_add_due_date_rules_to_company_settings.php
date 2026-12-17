<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('company.due_date_days_to_departure', 40);
        $this->migrator->add('company.due_date_transit_days_sea', 40);
        $this->migrator->add('company.due_date_transit_days_air', 3);
        $this->migrator->add('company.due_date_transit_days_land', 5);
        $this->migrator->add('company.due_date_debit_note_days', 30);
        // Ligada só depois da primeira revisão (financial:sync-due-dates).
        $this->migrator->add('company.due_date_nightly_sync', false);
    }
};
