<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Supporting access path for prescription/refill issuance totals. */
    public function up(): void
    {
        // Existing first-key indexes already support item-scoped lookups. Do not
        // duplicate a hospital-managed index or change existing index definitions.
        DB::connection('webapp')->unprepared(<<<'SQL'
IF OBJECT_ID('dbo.prescription_data_issued', 'U') IS NOT NULL
AND NOT EXISTS (
    SELECT 1
    FROM sys.indexes i
    JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
    JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
    WHERE i.object_id = OBJECT_ID('dbo.prescription_data_issued')
      AND i.type IN (1, 2) AND i.is_disabled = 0 AND i.is_hypothetical = 0
      AND i.has_filter = 0 AND ic.key_ordinal = 1 AND c.name = 'presc_data_id'
)
AND NOT EXISTS (
    SELECT 1 FROM sys.indexes
    WHERE object_id = OBJECT_ID('dbo.prescription_data_issued')
      AND name = 'IX_pdims_issued_presc_data_qty'
)
BEGIN
    CREATE NONCLUSTERED INDEX IX_pdims_issued_presc_data_qty
    ON dbo.prescription_data_issued (presc_data_id) INCLUDE (qtyissued);
END
SQL);
    }

    public function down(): void
    {
        // Hospital-owned indexes are forward-managed; never drop an index on rollback.
    }
};
