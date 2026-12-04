<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (['boms', 'bom_items'] as $table) {
            DB::statement("
                DO \$\$
                DECLARE
                    seq_name text := pg_get_serial_sequence('{$table}', 'id');
                    max_id bigint;
                    cur_val bigint;
                    called boolean;
                BEGIN
                    IF seq_name IS NOT NULL THEN
                        SELECT COALESCE(MAX(id), 0) INTO max_id FROM {$table};
                        EXECUTE format('SELECT last_value, is_called FROM %s', seq_name) INTO cur_val, called;
                        IF max_id > cur_val OR (max_id = cur_val AND NOT called AND max_id > 0) THEN
                            PERFORM setval(seq_name, max_id, true);
                        END IF;
                    END IF;
                END
                \$\$;
            ");
        }
    }

    public function down(): void
    {
        // Sinkronisasi nilai serial sequence PostgreSQL tidak perlu dibalikkan.
    }
};
