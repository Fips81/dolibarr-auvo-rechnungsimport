<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Orchestrates draft creation, optional Core validation, and post-commit ordering.
 */
class AuvoRechnungsimportSupplierInvoiceWorkflowService
{
	/** @var DoliDB */ private $db;
	/** @var User */ private $user;
	/** @var Translate */ private $langs;

	public function __construct($db, $user, $langs)
	{
		$this->db = $db;
		$this->user = $user;
		$this->langs = $langs;
	}

	/**
	 * Keep invoice persistence, Core validation, and optional order creation in their established order.
	 *
	 * @param AuvoRechnungsimportSupplierInvoiceCommand $command
	 * @param bool $validateInvoice
	 * @param bool $createOrder
	 * @return array<string,mixed>
	 */
	public function create(AuvoRechnungsimportSupplierInvoiceCommand $command, $validateInvoice, $createOrder)
	{
		$result = (new AuvoRechnungsimportSupplierInvoiceService($this->db, $this->user, $this->langs))->create($command);
		$result['validation_failed'] = false;
		$result['order_result'] = null;
		if (empty($result['success'])) return $result;

		$invoice = $result['invoice'];
		if ($validateInvoice) {
			$invoiceToValidate = new FactureFournisseur($this->db);
			if ($invoiceToValidate->fetch($invoice->id) <= 0 || $invoiceToValidate->validate($this->user) <= 0) {
				$validationError = trim((string) $invoiceToValidate->error);
				if ($validationError === '') $validationError = $this->langs->trans('AuvoRechnungsimportErrInvoiceValidationUnknown');
				$result['validation_failed'] = true;
				$result['validation_error'] = $this->langs->trans('AuvoRechnungsimportErrInvoiceValidation', $validationError);
				$result['validation_details'] = $invoiceToValidate->errors;
				return $result;
			}
			$invoice = $invoiceToValidate;
		}

		if ($createOrder && $invoice->fetch($invoice->id) > 0) {
			$result['order_result'] = AuvoRechnungsimportSupplierOrderService::create($this->db, $this->user, $invoice);
		}
		$result['invoice'] = $invoice;
		return $result;
	}
}
