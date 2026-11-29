<?php
/*
 * Read-only objects used by the imported, duplicate and rejected status panels.
 */
class AuvoRechnungsimportInvoiceStatusViewModel
{
	/** @var FactureFournisseur|null */
	public ?FactureFournisseur $invoice = null;

	/** @var CommandeFournisseur|null */
	public ?CommandeFournisseur $order = null;

	/** @var ImportedInvoice|null */
	public ?ImportedInvoice $duplicate = null;

	/** @var bool */
	public $originalAttached = false;

	/**
	 * Load only records needed by the current terminal status panel.
	 *
	 * @param DoliDB $db
	 * @param ImportedInvoice $import
	 * @param bool $supplierOrdersEnabled
	 * @return self
	 */
	public static function build($db, $import, $supplierOrdersEnabled)
	{
		$view = new self();
		if ((int) $import->status === ImportedInvoice::STATUS_IMPORTED && (int) $import->fk_facture_fourn > 0) {
			$invoice = new FactureFournisseur($db);
			if ($invoice->fetch((int) $import->fk_facture_fourn) > 0) {
				$view->invoice = $invoice;
				$view->originalAttached = is_file(auvorechnungsimport_invoice_docdir($invoice).'/'.dol_sanitizeFileName($import->original_filename));
				if ($supplierOrdersEnabled) {
					$orderId = auvorechnungsimport_linked_order_id($db, $invoice);
					if ($orderId > 0) {
						$order = new CommandeFournisseur($db);
						if ($order->fetch($orderId) > 0) $view->order = $order;
					}
				}
			}
		}
		if ((int) $import->status === ImportedInvoice::STATUS_DUPLICATE) {
			$extracted = $import->getExtractedData();
			$duplicateId = (int) ($extracted['duplicate_confirmation']['duplicate_of_import_id'] ?? 0);
			if ($duplicateId > 0) {
				$duplicate = new ImportedInvoice($db);
				if ($duplicate->fetch($duplicateId) > 0) $view->duplicate = $duplicate;
			}
		}
		return $view;
	}
}
