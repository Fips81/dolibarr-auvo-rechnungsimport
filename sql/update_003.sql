-- Document type of an import (#29): invoice (supplier invoice, everything up to now) or expense (expense receipt of an
-- employee, fk_user_expense). Existing imports become invoices. The module loader accepts the duplicate-column error
-- on later activations.
ALTER TABLE llx_auvorechnungsimport_importedinvoice ADD COLUMN doc_type varchar(16) DEFAULT 'invoice' NOT NULL;
ALTER TABLE llx_auvorechnungsimport_importedinvoice ADD COLUMN fk_user_expense integer NULL;
