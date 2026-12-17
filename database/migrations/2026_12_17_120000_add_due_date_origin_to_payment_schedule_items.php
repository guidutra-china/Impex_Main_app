<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Origem do vencimento de cada parcela:
     *
     * - due_date_is_estimated: calculado a partir de prazos médios, porque a
     *   data real (ETD/ETA) ainda não existe. Nunca conta como vencido.
     * - due_date_locked_*: definido à mão; o cálculo automático não mexe.
     *
     * Só adiciona colunas. As de trava têm o mesmo nome e significado das
     * previstas na branch do cronograma automático, por isso o hasColumn.
     */
    public function up(): void
    {
        Schema::table('payment_schedule_items', function (Blueprint $table) {
            $table->boolean('due_date_is_estimated')->default(false)->after('due_date');
        });

        if (! Schema::hasColumn('payment_schedule_items', 'due_date_locked_at')) {
            Schema::table('payment_schedule_items', function (Blueprint $table) {
                $table->timestamp('due_date_locked_at')->nullable()->after('due_date_is_estimated');
                $table->foreignId('due_date_locked_by')
                    ->nullable()
                    ->after('due_date_locked_at')
                    ->constrained('users')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('payment_schedule_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('due_date_locked_by');
            $table->dropColumn(['due_date_is_estimated', 'due_date_locked_at']);
        });
    }
};
