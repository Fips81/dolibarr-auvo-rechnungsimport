<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Saves the fields an employee fills in on their expense receipt (#29). The receipt itself is shown on the review page
 * (auvorechnungsimport_card.php), read only; a GET here goes there.
 */

$res = 0;
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die('main.inc.php not found');
}

require_once __DIR__.'/core/lib/bootstrap.inc.php';
require_once __DIR__.'/class/service/expensereceipt.service.php';

// Globals created by main.inc.php, declared for static analysis.
/** @var DoliDB $db */
/** @var Translate $langs */
/** @var User $user */
/** @var Conf $conf */
/** @var Societe $mysoc */

$langs->loadLangs(array('auvorechnungsimport@auvorechnungsimport', 'companies', 'bills', 'other', 'projects', 'trips'));

if (!isModEnabled('auvorechnungsimport') || !auvorechnungsimport_expense_enabled()) accessforbidden();
$id = GETPOSTINT('id');
// The employee's own receipt, or any for readers of the invoice import (view only).
if ($id <= 0 || !auvorechnungsimport_user_can_view_import($db, $user, $id)) accessforbidden();
if (auvorechnungsimport_import_doc_type($db, $id) !== AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE) accessforbidden();
$object = new ImportedInvoice($db);
if ($object->fetch($id) <= 0) accessforbidden('Not found');
// The receipt is shown on the review page (read only there); this page only saves the employee's fields.
$cardUrl = dol_buildpath('/auvorechnungsimport/auvorechnungsimport_card.php', 1).'?id='.(int) $object->id;
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || GETPOST('action', 'aZ09') !== 'save') {
	header('Location: '.$cardUrl);
	exit;
}
$ownerId = auvorechnungsimport_import_expense_owner($db, $object->id);
if (!AuvoRechnungsimportExpenseReceiptService::canEdit(AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE, $ownerId, (int) $user->id, (int) $object->status)) accessforbidden();
auvorechnungsimport_check_token();
$result = AuvoRechnungsimportExpenseReceiptService::apply($object->getExtractedData(), array(
	'issuer' => GETPOST('issuer', 'restricthtml'),
	'date' => GETPOST('invoice_date', 'alpha'),
	'amount' => GETPOST('amount', 'alpha'),
	'purpose' => GETPOST('purpose', 'restricthtml'),
	'hospitality' => GETPOSTINT('hospitality'),
	'participants' => GETPOST('participants', 'restricthtml'),
	'project_id' => GETPOSTINT('project_id'),
), auvorechnungsimport_db_keeps_four_byte_chars());
if ($result['error'] !== '') {
	setEventMessages($langs->trans($result['error']), null, 'errors');
} else {
	$object->extracted_data = auvorechnungsimport_encode_extracted($result['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	if ($object->update($user) > 0) setEventMessages($langs->trans('RecordSaved'), null, 'mesgs');
	else setEventMessages($langs->trans('ErrorRecordNotSaved'), $object->errors, 'errors');
}
header('Location: '.$cardUrl);
exit;
