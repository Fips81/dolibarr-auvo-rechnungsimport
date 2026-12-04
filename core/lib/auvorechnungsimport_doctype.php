<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

/**
 * Document type of an import (#29): a supplier invoice (everything up to now) or an employee's expense receipt.
 * This part only stores the type; every invoice page, list and service works on invoices only, so nothing changes
 * while expense receipts are not used. The pure helpers need no Dolibarr, so tests can load this file; the database
 * helpers below only run inside Dolibarr.
 */

if (!defined('AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE')) define('AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE', 'invoice');
if (!defined('AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE')) define('AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE', 'expense');

/**
 * A stored or submitted document type, invoice when empty or unknown.
 *
 * @param mixed $docType
 * @return string invoice or expense
 */
function auvorechnungsimport_normalize_doc_type($docType)
{
	return (string) $docType === AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE ? AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE : AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE;
}

/**
 * SQL condition that limits a query on the import table to supplier invoices, for the invoice list, the review queue,
 * reminders and the REST API list. Empty when the column does not exist yet (module not deactivated and activated
 * after the update): then every import is an invoice anyway, and the query must not fail.
 *
 * @param bool $hasColumn Whether the doc_type column exists
 * @param string $alias Table alias with dot, e.g. "t.", or empty
 * @return string Condition without a leading AND, or empty
 */
function auvorechnungsimport_invoice_doc_type_condition($hasColumn, $alias = '')
{
	if (!$hasColumn) return '';
	return '('.$alias."doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE."' OR ".$alias.'doc_type IS NULL)';
}

/**
 * Whether the import table has the doc_type column (#29). Missing until the module is deactivated and activated after
 * the update; checked once per request.
 *
 * @param DoliDB $db
 * @return bool
 */
function auvorechnungsimport_has_doc_type_column($db)
{
	static $hasColumn = null;
	if ($hasColumn === null) {
		$resql = $db->DDLDescTable(MAIN_DB_PREFIX.'auvorechnungsimport_importedinvoice', 'doc_type');
		$hasColumn = $resql && $db->num_rows($resql) > 0;
	}
	return $hasColumn;
}

/**
 * SQL condition (without leading AND) that limits a query on the import table to supplier invoices, or empty.
 *
 * @param DoliDB $db
 * @param string $alias Table alias with dot, e.g. "t.", or empty
 * @return string
 */
function auvorechnungsimport_invoice_doc_type_sql($db, $alias = '')
{
	return auvorechnungsimport_invoice_doc_type_condition(auvorechnungsimport_has_doc_type_column($db), $alias);
}

/**
 * SQL condition (without leading AND) for the expense receipts of one employee ("My receipts"). Matches nothing while
 * the column does not exist yet.
 *
 * @param DoliDB $db
 * @param int    $userId Employee (Dolibarr user)
 * @param string $alias  Table alias with dot, e.g. "t.", or empty
 * @return string
 */
function auvorechnungsimport_own_expense_sql($db, $userId, $alias = '')
{
	return auvorechnungsimport_own_expense_condition(auvorechnungsimport_has_doc_type_column($db), $userId, $alias);
}

/**
 * The condition of auvorechnungsimport_own_expense_sql() without the database (testable).
 *
 * @param bool   $hasColumn Whether the doc_type column exists
 * @param int    $userId    Employee
 * @param string $alias     Table alias with dot, or empty
 * @return string
 */
function auvorechnungsimport_own_expense_condition($hasColumn, $userId, $alias = '')
{
	if (!$hasColumn || (int) $userId <= 0) return '1 = 0';
	return '('.$alias."doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE."' AND ".$alias.'fk_user_expense = '.((int) $userId).')';
}

/**
 * Document type of a stored import: invoice or expense (invoice when the column does not exist yet).
 *
 * @param DoliDB $db
 * @param int $id Import id
 * @return string
 */
function auvorechnungsimport_import_doc_type($db, $id)
{
	if (!auvorechnungsimport_has_doc_type_column($db)) return AUVORECHNUNGSIMPORT_DOC_TYPE_INVOICE;
	$resql = $db->query("SELECT doc_type FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice WHERE rowid = ".((int) $id));
	$obj = $resql ? $db->fetch_object($resql) : null;
	return auvorechnungsimport_normalize_doc_type($obj ? $obj->doc_type : '');
}

/**
 * May the user see this import and its file? Readers of the invoice import may; an employee only their own expense
 * receipt, with expense receipts on and the right for own receipts (#29).
 *
 * @param DoliDB $db
 * @param User   $user
 * @param int    $importId
 * @return bool
 */
function auvorechnungsimport_user_can_view_import($db, $user, $importId)
{
	if ($user->hasRight('auvorechnungsimport', 'imports', 'read')) return true;
	if (!function_exists('auvorechnungsimport_expense_enabled') || !auvorechnungsimport_expense_enabled()) return false;
	if (!$user->hasRight('auvorechnungsimport', 'expense', 'own') || !auvorechnungsimport_has_doc_type_column($db)) return false;
	$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice WHERE rowid = ".((int) $importId);
	$sql .= " AND entity IN (".getEntity('importedinvoice').") AND ".auvorechnungsimport_own_expense_condition(true, (int) $user->id);
	$resql = $db->query($sql);
	return $resql && $db->num_rows($resql) > 0;
}

/**
 * Whether the user may put this project on their receipt: one Dolibarr's project select offers them.
 *
 * @param DoliDB $db
 * @param User   $user
 * @param int    $projectId
 * @return bool
 */
function auvorechnungsimport_receipt_project_allowed($db, $user, $projectId)
{
	if ((int) $projectId <= 0 || !isModEnabled('project')) return false;
	require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
	$project = new Project($db);
	// The same projects as Dolibarr's project select (FormProjets::select_projects()): all with "read all projects",
	// else the public ones and those the user is a contact of.
	if ($user->hasRight('projet', 'all', 'lire')) return $project->fetch((int) $projectId) > 0 && in_array((int) $project->entity, array_map('intval', explode(',', getEntity('project'))), true);
	return in_array((int) $projectId, array_map('intval', explode(',', (string) $project->getProjectsAuthorizedForUser($user, 0, 1))), true);
}

/**
 * The employee an expense receipt belongs to (fk_user_expense), 0 when none or the column does not exist yet.
 *
 * @param DoliDB $db
 * @param int    $importId
 * @return int
 */
function auvorechnungsimport_import_expense_owner($db, $importId)
{
	if (!auvorechnungsimport_has_doc_type_column($db)) return 0;
	$resql = $db->query("SELECT fk_user_expense FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice WHERE rowid = ".((int) $importId)
		." AND entity IN (".getEntity('importedinvoice').")");
	$obj = $resql ? $db->fetch_object($resql) : null;
	return $obj ? (int) $obj->fk_user_expense : 0;
}
