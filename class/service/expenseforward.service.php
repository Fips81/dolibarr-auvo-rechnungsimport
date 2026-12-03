<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_doctype.php';
require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_settings.php';

/**
 * Forward an import to an employee (#29): a document in the invoice import that the employee paid personally becomes
 * their expense receipt (doc_type expense, fk_user_expense). It then leaves the invoice pages and shows under
 * "My receipts". No supplier invoice is touched; the recognized data stays as it is.
 */
class AuvoRechnungsimportExpenseForwardService
{
	/** Statuses from which an import can be forwarded: still open, nothing created from it yet. */
	const FORWARDABLE_STATUSES = array(1, 3, 9); // NEEDS_REVIEW, MATCHED, ERROR

	/**
	 * Why an import cannot be forwarded, or '' when it can. Pure, so it can be tested without Dolibarr.
	 *
	 * @param bool   $enabled          Setting AUVORECHNUNGSIMPORT_EXPENSE_ENABLED
	 * @param bool   $canWrite         The current user may edit invoice imports
	 * @param string $docType          Stored document type of the import
	 * @param int    $status           Status of the import
	 * @param int    $supplierInvoiceId Supplier invoice already created from it (0: none)
	 * @param int    $employeeId       Chosen employee
	 * @param bool   $employeeActive   The chosen employee exists in this entity and is active
	 * @return string Translation key of the reason, or ''
	 */
	public static function refusal($enabled, $canWrite, $docType, $status, $supplierInvoiceId, $employeeId, $employeeActive)
	{
		if (!$enabled) return 'AuvoRechnungsimportExpenseDisabled';
		if (!$canWrite) return 'NotEnoughPermissions';
		if (auvorechnungsimport_normalize_doc_type($docType) !== AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE) return 'AuvoRechnungsimportForwardNotInvoice';
		if ((int) $supplierInvoiceId > 0 || !in_array((int) $status, self::FORWARDABLE_STATUSES, true)) return 'AuvoRechnungsimportForwardWrongStatus';
		if ((int) $employeeId <= 0 || !$employeeActive) return 'AuvoRechnungsimportForwardNoEmployee';
		return '';
	}

	/**
	 * Forward the import to the employee.
	 *
	 * @param DoliDB          $db
	 * @param ImportedInvoice $import     Loaded import
	 * @param int             $employeeId Dolibarr user who paid the document
	 * @param User            $user       Current user
	 * @return string '' on success, else the translation key of the reason
	 */
	public static function forward($db, $import, $employeeId, $user)
	{
		$employeeId = (int) $employeeId;
		$employeeActive = false;
		if ($employeeId > 0) {
			$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."user WHERE rowid = ".$employeeId." AND statut = 1 AND entity IN (0, ".getEntity('user').")");
			$employeeActive = $resql && $db->num_rows($resql) > 0;
		}
		$reason = self::refusal(
			auvorechnungsimport_expense_enabled(),
			$user->hasRight('auvorechnungsimport', 'imports', 'write'),
			auvorechnungsimport_import_doc_type($db, $import->id),
			(int) $import->status,
			(int) $import->fk_facture_fourn,
			$employeeId,
			$employeeActive
		);
		if ($reason !== '') return $reason;
		if (!auvorechnungsimport_has_doc_type_column($db)) return 'AuvoRechnungsimportForwardNeedsReactivation';

		$sql = "UPDATE ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice";
		$sql .= " SET doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE."', fk_user_expense = ".$employeeId.", fk_user_modif = ".((int) $user->id);
		$sql .= " WHERE rowid = ".((int) $import->id)." AND entity IN (".getEntity('importedinvoice').")";
		// Only while it is still an open invoice import (a second request in between changes nothing).
		$sql .= " AND (doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE."' OR doc_type IS NULL) AND (fk_facture_fourn IS NULL OR fk_facture_fourn <= 0)";
		$resql = $db->query($sql);
		if (!$resql) return 'ErrorRecordNotSaved';
		if ($db->affected_rows($resql) < 1) return 'AuvoRechnungsimportForwardWrongStatus';
		return '';
	}
}
