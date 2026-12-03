-- Expense report (Dolibarr expensereport) a receipt was taken into (#29); the receipt then has status 2 (imported).
-- The module loader accepts the duplicate-column error on later activations.
ALTER TABLE llx_auvorechnungsimport_importedinvoice ADD COLUMN fk_expensereport integer NULL;
