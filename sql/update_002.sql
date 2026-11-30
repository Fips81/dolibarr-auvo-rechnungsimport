-- Reminder digest: how often an import was mentioned in a reminder mail and when. The module loader accepts the
-- duplicate-column error on later activations.
ALTER TABLE llx_auvorechnungsimport_importedinvoice ADD COLUMN reminder_count integer DEFAULT 0 NOT NULL;
ALTER TABLE llx_auvorechnungsimport_importedinvoice ADD COLUMN last_reminder datetime NULL;
