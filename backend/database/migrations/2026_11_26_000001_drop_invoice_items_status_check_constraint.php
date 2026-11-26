<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE invoice_items DROP CONSTRAINT IF EXISTS invoice_items_status_check');
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE invoice_items ADD CONSTRAINT invoice_items_status_check CHECK (status::text = ANY (ARRAY['Lunas'::text, 'Belum Lunas'::text]))");
        }
    }
};
