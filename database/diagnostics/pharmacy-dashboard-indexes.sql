-- Optional DBA review only. No DDL is executed by this script.
-- Compare leading keys, included columns and filters before creating indexes.
-- Schedule builds during maintenance after resolving memory pressure.
SELECT OBJECT_NAME(i.object_id) AS table_name, i.name, i.filter_definition,
       c.name AS column_name, ic.key_ordinal, ic.is_included_column
FROM sys.indexes i
JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
WHERE i.object_id IN (OBJECT_ID('dbo.hrxo'), OBJECT_ID('dbo.pharm_drug_stock_cards'))
ORDER BY i.object_id, i.index_id, ic.index_column_id;

/*
CREATE NONCLUSTERED INDEX IX_hrxo_dashboard_date
ON dbo.hrxo (dodate, loc_code)
INCLUDE (estatus, pcchrgcod, dmdcomb, dmdctr, enccode, qtyissued)
WITH (MAXDOP = 1);

CREATE NONCLUSTERED INDEX IX_stock_cards_dashboard_issues
ON dbo.pharm_drug_stock_cards (stock_date, loc_code)
INCLUDE (dmdcomb, dmdctr, iss)
WHERE iss > 0
WITH (MAXDOP = 1);
*/
