-- The module loader accepts the duplicate-column error on later activations.
ALTER TABLE llx_auvorechnungsimport_importedinvoice ADD COLUMN source varchar(24) DEFAULT 'unknown' NOT NULL;
-- SHA-256 of the uploaded file, for the duplicate check. NULL for imports received before it existed.
ALTER TABLE llx_auvorechnungsimport_importedinvoice ADD COLUMN file_hash varchar(64) NULL;
ALTER TABLE llx_auvorechnungsimport_importedinvoice ADD INDEX idx_auvorechnungsimport_importedinvoice_file_hash (file_hash);
