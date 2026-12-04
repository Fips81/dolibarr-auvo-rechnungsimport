<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_doctype.php';
require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_settings.php';
require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_text.php';
require_once __DIR__.'/expensereceipt.service.php';

/**
 * Forward an import to an employee (#29): a document in the invoice import that the employee paid personally becomes
 * their expense receipt (doc_type expense, fk_user_expense). It then leaves the invoice pages and shows under
 * "My receipts". A receipt can be forwarded on to another employee, or given back to the invoice review (as recognized,
 * without the employee's changes). No supplier invoice is touched.
 */
class AuvoRechnungsimportExpenseForwardService
{
	/** Statuses from which an import can be forwarded or given back: still open, nothing created from it yet. */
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
	 * @param int    $currentOwnerId   Employee the receipt belongs to now (0: an invoice import)
	 * @return string Translation key of the reason, or ''
	 */
	public static function refusal($enabled, $canWrite, $docType, $status, $supplierInvoiceId, $employeeId, $employeeActive, $currentOwnerId = 0)
	{
		if (!$enabled) return 'AuvoRechnungsimportExpenseDisabled';
		if (!$canWrite) return 'NotEnoughPermissions';
		if ((int) $supplierInvoiceId > 0 || !in_array((int) $status, self::FORWARDABLE_STATUSES, true)) return 'AuvoRechnungsimportForwardWrongStatus';
		if ((int) $employeeId <= 0 || !$employeeActive) return 'AuvoRechnungsimportForwardNoEmployee';
		if (auvorechnungsimport_normalize_doc_type($docType) === AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE && (int) $employeeId === (int) $currentOwnerId) return 'AuvoRechnungsimportForwardSameEmployee';
		return '';
	}

	/**
	 * Why a receipt cannot be given back to the invoice review, or '' when it can. Import writers may, and the employee
	 * it belongs to (when it is not their expense). Pure.
	 *
	 * @param bool   $enabled           Setting AUVORECHNUNGSIMPORT_EXPENSE_ENABLED
	 * @param bool   $canWrite          The current user may edit invoice imports
	 * @param bool   $isOwner           The current user is the receipt's employee
	 * @param string $docType           Stored document type
	 * @param int    $status            Status of the import
	 * @param int    $supplierInvoiceId Supplier invoice created from it (0: none)
	 * @return string Translation key of the reason, or ''
	 */
	public static function giveBackRefusal($enabled, $canWrite, $isOwner, $docType, $status, $supplierInvoiceId)
	{
		if (!$enabled) return 'AuvoRechnungsimportExpenseDisabled';
		if (!$canWrite && !$isOwner) return 'NotEnoughPermissions';
		if (auvorechnungsimport_normalize_doc_type($docType) !== AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE) return 'AuvoRechnungsimportGiveBackNotReceipt';
		if ((int) $supplierInvoiceId > 0 || !in_array((int) $status, self::FORWARDABLE_STATUSES, true)) return 'AuvoRechnungsimportForwardWrongStatus';
		return '';
	}

	/**
	 * Forward the import (or receipt) to the employee.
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
		$docType = auvorechnungsimport_import_doc_type($db, $import->id);
		$reason = self::refusal(
			auvorechnungsimport_expense_enabled(),
			$user->hasRight('auvorechnungsimport', 'imports', 'write'),
			$docType,
			(int) $import->status,
			(int) $import->fk_facture_fourn,
			$employeeId,
			$employeeActive,
			auvorechnungsimport_import_expense_owner($db, $import->id)
		);
		if ($reason !== '') return $reason;
		// Only to someone who can open the receipt: right "own expense receipts" (or reading the imports).
		$employee = new User($db);
		if ($employee->fetch($employeeId) <= 0) return 'AuvoRechnungsimportForwardNoEmployee';
		$employee->loadRights();
		if (!$employee->hasRight('auvorechnungsimport', 'expense', 'own') && !$employee->hasRight('auvorechnungsimport', 'imports', 'read')) return 'AuvoRechnungsimportForwardNoRight';
		if (!auvorechnungsimport_has_doc_type_column($db)) return 'AuvoRechnungsimportForwardNeedsReactivation';

		return self::guardedUpdate($db, $import, $user, "doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE."', fk_user_expense = ".$employeeId,
			$docType === AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE
				? "doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE."' AND fk_user_expense <> ".$employeeId
				: "(doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE."' OR doc_type IS NULL)");
	}

	/**
	 * Give a receipt back to the invoice review: it becomes an invoice import again, without employee.
	 *
	 * @param DoliDB          $db
	 * @param ImportedInvoice $import Loaded import
	 * @param User            $user   Current user
	 * @return string '' on success, else the translation key of the reason
	 */
	public static function giveBack($db, $import, $user)
	{
		$ownerId = auvorechnungsimport_import_expense_owner($db, $import->id);
		$reason = self::giveBackRefusal(
			auvorechnungsimport_expense_enabled(),
			$user->hasRight('auvorechnungsimport', 'imports', 'write'),
			$ownerId > 0 && $ownerId === (int) $user->id,
			auvorechnungsimport_import_doc_type($db, $import->id),
			(int) $import->status,
			(int) $import->fk_facture_fourn
		);
		if ($reason !== '') return $reason;

		// Back as recognized: the employee's corrections and fields do not go to the invoice review.
		$extracted = json_decode((string) ($import->extracted_data ?? ''), true);
		$restored = auvorechnungsimport_encode_extracted(AuvoRechnungsimportExpenseReceiptService::restoreRecognized(is_array($extracted) ? $extracted : array()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		return self::guardedUpdate($db, $import, $user, "doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE."', fk_user_expense = NULL, extracted_data = '".$db->escape($restored)."'",
			"doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE."' AND fk_user_expense = ".((int) $ownerId));
	}

	/**
	 * Change doc type and employee of the import, only while it is still open and as it was read (a second request in
	 * between changes nothing).
	 *
	 * @param DoliDB          $db
	 * @param ImportedInvoice $import
	 * @param User            $user  Current user
	 * @param string          $set   SET part (constants, integers and escaped values only)
	 * @param string          $guard Condition on the state that was read (constants and integers only)
	 * @return string '' on success, else the translation key of the reason
	 */
	private static function guardedUpdate($db, $import, $user, $set, $guard)
	{
		$sql = "UPDATE ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice SET ".$set.", fk_user_modif = ".((int) $user->id);
		$sql .= " WHERE rowid = ".((int) $import->id)." AND entity IN (".getEntity('importedinvoice').") AND ".$guard;
		$sql .= " AND status IN (".implode(',', self::FORWARDABLE_STATUSES).") AND (fk_facture_fourn IS NULL OR fk_facture_fourn <= 0)";
		$resql = $db->query($sql);
		if (!$resql) return 'ErrorRecordNotSaved';
		return $db->affected_rows($resql) < 1 ? 'AuvoRechnungsimportForwardWrongStatus' : '';
	}
}
