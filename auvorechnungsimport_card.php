<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Review one uploaded invoice: check/correct the extracted data and supplier
 * match, then create the actual supplier invoice from it.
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

// Globals created by main.inc.php, declared for static analysis.
/** @var DoliDB $db */
/** @var Translate $langs */
/** @var User $user */
/** @var Conf $conf */
/** @var Societe $mysoc */

$langs->loadLangs(array('auvorechnungsimport@auvorechnungsimport', 'companies', 'bills', 'other', 'errors'));

// Fail clearly if a wrapper or bootstrap did not provide Dolibarr's database API.
if (!($db instanceof DoliDB)) {
	die('Database connection is unavailable');
}

if (!isModEnabled('auvorechnungsimport')) {
	accessforbidden('Module not enabled');
}
$id = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');
// An expense receipt (#29) is shown on this page read only: to its employee and to readers of the invoice import. Its
// fields and lines are saved here (savereceipt); otherwise it can only be forwarded, given back or deleted.
$isReceipt = $id > 0 && auvorechnungsimport_import_doc_type($db, $id) === AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE;
$canEdit = false; // set for a receipt below: its employee may edit it while open
if ($isReceipt) {
	if (!auvorechnungsimport_expense_enabled() || !auvorechnungsimport_user_can_view_import($db, $user, $id)) accessforbidden();
	if (!in_array($action, array('', 'delete', 'confirm_delete', 'forward', 'confirm_forward', 'giveback', 'savereceipt', 'attachreport', 'reprocess'), true)) accessforbidden('Not available for an expense receipt');
} else {
	AuvoRechnungsimportInvoiceCardController::requireReadPermission($user);
}

$form = new Form($db);

// Require POST for every state-changing action so links and prefetches cannot trigger mutations.
AuvoRechnungsimportInvoiceCardController::requirePostForMutation($action);

$object = new ImportedInvoice($db);
if ($object->fetch($id) <= 0) {
	accessforbidden('Not found');
}
$canDeleteImport = !in_array((int) $object->status, auvorechnungsimport_delete_blocked_statuses(), true);
if (in_array($action, array('delete', 'confirm_delete'), true) && !$canDeleteImport) {
	accessforbidden($langs->trans('AuvoRechnungsimportDeleteBlocked'));
}
$extracted = $object->getExtractedData();
AuvoRechnungsimportReviewRequest::normalizePersistedActions($extracted);
// Structured e-invoice: mandatory invoice data comes read-only from the stored XML (re-read here,
// because review saves overwrite extracted_data). Missing mandatory values block saving/creation.
$structuredState = auvorechnungsimport_structured_state($object);
if ($structuredState['locked'] !== null) $extracted = auvorechnungsimport_structured_apply_to_extracted($extracted, $structuredState['locked']);
if ($structuredState['locked'] !== null) {
	// Seller contact (BG-6) of the e-invoice: matched with or added to the supplier's contacts.
	$extracted['supplier_contact'] = $structuredState['contact'];
	// Imports read before the contact was split off carry the contact's e-mail and phone as
	// company data; replace exactly those stale values, keep anything the user entered.
	$sellerContact = $structuredState['contact'];
	if (isset($extracted['supplier']) && is_array($extracted['supplier'])) {
		if (($sellerContact['email'] ?? '') !== '' && ($extracted['supplier']['email'] ?? '') === $sellerContact['email']) $extracted['supplier']['email'] = $structuredState['company_email'];
		if (($sellerContact['phone'] ?? '') !== '' && ($extracted['supplier']['phone'] ?? '') === $sellerContact['phone']) $extracted['supplier']['phone'] = '';
	}
}
$structuredIncomplete = $structuredState['active'] && !empty($structuredState['missing']);
$structuredAllowSave = auvorechnungsimport_einvoice_incomplete_mode() === 'allow_save';
// Structured e-invoice: the supplier is determined by VAT ID / tax number only, not chosen freely.
$structuredSupplierMatch = $structuredState['locked'] !== null
	? auvorechnungsimport_structured_find_suppliers($db, $structuredState['locked']['supplier']['vat'], $structuredState['locked']['supplier']['tax_id'])
	: array('by' => 'none', 'ids' => array());
$duplicateCandidates = array();
$canConfirmDuplicate = $user->hasRight('auvorechnungsimport', 'imports', 'write')
	&& in_array((int) $object->status, array(ImportedInvoice::STATUS_NEEDS_REVIEW, ImportedInvoice::STATUS_MATCHED, ImportedInvoice::STATUS_ERROR), true);
if ($canConfirmDuplicate) {
	$duplicateCandidates = auvorechnungsimport_find_duplicate_imports($db, $object, $extracted);
}
$canUpdateBuyprice = $user->hasRight('produit', 'creer') || $user->hasRight('service', 'creer');
$canCreateOrder = isModEnabled('supplier_order') && $user->hasRight('fournisseur', 'commande', 'creer');
$canCreateSupplierInvoice = $user->hasRight('fournisseur', 'facture', 'creer') || $user->hasRight('supplier_invoice', 'creer');
// Separate invoice creation from direct validation because Dolibarr may grant these rights independently.
$canValidateSupplierInvoice = getDolGlobalString('MAIN_USE_ADVANCED_PERMS')
	? $user->hasRight('fournisseur', 'supplier_invoice_advance', 'validate')
	: $canCreateSupplierInvoice;
$updateBuypriceMode = auvorechnungsimport_update_buyprice_mode();
$createOrderMode = auvorechnungsimport_create_order_mode();
$allowCreateOrder = $canCreateOrder && $createOrderMode !== 'deny';
$allowValidateInvoiceButton = auvorechnungsimport_validate_button_shown();
$canCreateSupplierAndBank = auvorechnungsimport_autocreate_supplier_enabled() && $user->hasRight('societe', 'creer');
// Adding a missing VAT ID / tax number of an e-invoice to the chosen partner only needs Dolibarr's right to edit partners.
$canFillSupplierIds = $user->hasRight('societe', 'creer');
// Our customer number at the supplier (BT-46): into the module's extrafield, the supplier code or nowhere (#24).
$customerNoMode = auvorechnungsimport_customer_no_mode($db);
$checkGermanTaxId = auvorechnungsimport_german_tax_id_checked();
$requireGermanTaxId = auvorechnungsimport_german_tax_id_required();
$canCreateProduct = isModEnabled('variants') && $user->hasRight('produit', 'creer');
// The reference of such a new product is an entry only if the setting says so or Dolibarr's numbering cannot assign one itself.
$newProductRefRequired = auvorechnungsimport_new_product_ref_required_setting() || !auvorechnungsimport_product_ref_is_automatic();
// Purchase accounting account of such a new product: hide, show or required (setting).
$buyAccountMode = auvorechnungsimport_buy_account_setting();
$leftOutReasonMode = AuvoRechnungsimportLeftOutLinesService::reasonMode(auvorechnungsimport_setting_text('AUVORECHNUNGSIMPORT_LEFT_OUT_REASON'));
// A new simple product from a line without match (product or service, depending on the type chosen).
$canCreateNewProduct = (isModEnabled('product') && $user->hasRight('produit', 'creer')) || (isModEnabled('service') && $user->hasRight('service', 'creer'));
if ($isReceipt) {
	// Expense receipt (#29): its employee corrects lines only; no products, prices or orders, and a left-out line with
	// an amount needs a reason (the same rule savereceipt enforces).
	$canCreateNewProduct = $canCreateProduct = $canUpdateBuyprice = $allowCreateOrder = false;
	$leftOutReasonMode = 'required';
	// Each line gets an expense type (Dolibarr dictionary) for the expense report; the product stays for master data.
	$langs->load('trips');
	$receiptFeeTypes = AuvoRechnungsimportExpenseReceiptService::feeTypes($db, $langs);
}

/**
 * Render the user-facing outcome returned by the isolated supplier-order workflow.
 *
 * @param array<string,mixed> $result Outcome of AuvoRechnungsimportSupplierOrderService (order_id, url, warnings, errors)
 * @param Translate $langs
 * @return void
 */
function auvorechnungsimport_card_report_order_result($result, $langs)
{
	if (!empty($result['order_id'])) {
		setEventMessages($langs->trans('AuvoRechnungsimportOrderCreated', $result['url']), $result['warnings'], empty($result['warnings']) ? 'mesgs' : 'warnings');
	} else {
		setEventMessages($langs->trans('AuvoRechnungsimportErrOrder'), $result['errors'], 'errors');
	}
}

if (in_array((int) $object->status, array(ImportedInvoice::STATUS_SPAM_REVIEW, ImportedInvoice::STATUS_DUPLICATE, ImportedInvoice::STATUS_SPAM_CONFIRMED, ImportedInvoice::STATUS_REJECTED), true)
	&& in_array($action, array('createinvoice', 'createinvoice_validate', 'reprocess', 'attachpdf'), true)) {
	accessforbidden('Spam and duplicate imports are not available for invoice processing');
}
// Saving or creating is only possible while the import can still be reviewed: not while it is queued or being
// analysed, and not once it is linked to a supplier invoice (a replayed POST must not create a second invoice).
if (in_array($action, array('savereview', 'createinvoice', 'createinvoice_validate'), true)
	&& (in_array((int) $object->status, array(ImportedInvoice::STATUS_QUEUED, ImportedInvoice::STATUS_PROCESSING), true)
		|| ((int) $object->status === ImportedInvoice::STATUS_IMPORTED && (int) $object->fk_facture_fourn > 0))) {
	accessforbidden('This import is not available for review changes');
}
if ($action === 'createinvoice_validate' && (!$allowValidateInvoiceButton || !$canValidateSupplierInvoice)) {
	accessforbidden(!$allowValidateInvoiceButton ? 'Direct invoice validation is disabled' : 'Supplier invoice validation permission is required');
}
if (in_array($action, array('createinvoice', 'createinvoice_validate'), true) && !$canCreateSupplierInvoice) {
	accessforbidden('Supplier invoice creation permission is required');
}

// Ambiguous seller identifier (several partners share VAT ID / tax number): no creation until the
// duplicates are cleaned up in Dolibarr. Saving the review stays possible.
$structuredSupplierAmbiguous = $structuredState['locked'] !== null && count($structuredSupplierMatch['ids']) > 1;
// No partner has the identifier of the e-invoice: the supplier is chosen freely, its identifiers are guarded below.
$structuredSupplierUnmatched = $structuredState['locked'] !== null && $structuredSupplierMatch['by'] !== 'none' && empty($structuredSupplierMatch['ids']);
if ($structuredSupplierAmbiguous && in_array($action, array('createinvoice', 'createinvoice_validate'), true)) {
	auvorechnungsimport_check_token();
	setEventMessages($langs->trans('AuvoRechnungsimportEinvoiceSupplierAmbiguousBlocked'), null, 'errors');
	$action = '';
}

// E-invoice whose seller is our own company (for example an outgoing invoice uploaded by mistake): the seller is
// fixed in the document and cannot be released, so nothing may be saved or created. Only reject (and delete,
// unless the admin blocked it) remain; both are separate actions with their own checks.
$structuredSelfBlocked = false;
if ($structuredState['locked'] !== null) {
	$lockedSeller = $structuredState['locked']['supplier'];
	$sellerDecision = auvorechnungsimport_structured_supplier_decision($structuredSupplierMatch, 0);
	// The seller of a structured e-invoice is exact: its VAT ID / tax number decide, the name only when it has none.
	$structuredSelfBlocked = (bool) AuvoRechnungsimportSupplierReviewService::selfSupplierGuard($db,
		array('name' => (string) ($lockedSeller['name'] ?? ''), 'vat' => (string) ($lockedSeller['vat'] ?? ''), 'tax_id' => (string) ($lockedSeller['tax_id'] ?? '')),
		$sellerDecision['id'], $sellerDecision['mode'], '', '', true)['blocked'];
}
if ($structuredSelfBlocked && in_array($action, array('savereview', 'createinvoice', 'createinvoice_validate'), true)) {
	auvorechnungsimport_check_token();
	setEventMessages($langs->trans('AuvoRechnungsimportEinvoiceOwnCompanyBlocked'), null, 'errors');
	$action = '';
}

// Incomplete e-invoice: creation is never possible; saving only if the admin setting allows it.
// Reject and delete remain separate actions with their own checks.
if ($structuredIncomplete && (in_array($action, array('createinvoice', 'createinvoice_validate'), true) || ($action === 'savereview' && !$structuredAllowSave))) {
	auvorechnungsimport_check_token();
	setEventMessages($langs->trans('AuvoRechnungsimportEinvoiceIncompleteBlocked'), null, 'errors');
	$action = '';
}

$reviewRequest = null;
if (in_array($action, array('savereview', 'createinvoice', 'createinvoice_validate'), true) && $user->hasRight('auvorechnungsimport', 'imports', 'write')) {
	// Persist the submitted review first so the chosen supplier, bank and line edits survive action errors/reloads.
	auvorechnungsimport_check_token();
	$reviewRequest = AuvoRechnungsimportReviewRequest::fromPost($extracted);
	if ($structuredState['locked'] !== null) $reviewRequest->applyStructuredLock($structuredState['locked'], !empty($extracted['small_business_19_detected']));
	$structuredSupplier = auvorechnungsimport_structured_supplier_decision($structuredSupplierMatch, $reviewRequest->supplierId);
	if ($structuredSupplier['locked']) {
		// Enforce the identifier-based supplier; a posted mode or partner id is ignored.
		$reviewRequest->supplierMode = $structuredSupplier['mode'];
		$reviewRequest->supplierId = $structuredSupplier['id'];
	}
	$saveDetails = auvorechnungsimport_supplier_details_from_fields($extracted);
	foreach (array('name', 'vat', 'tax_id', 'address', 'zip', 'town', 'email', 'phone', 'country') as $field) {
		if (array_key_exists($field, $reviewRequest->supplierValues)) $saveDetails[$field] = $reviewRequest->supplierValues[$field];
		else $saveDetails[$field] = AuvoRechnungsimportReviewRequest::normalizeSupplierValue($field, $saveDetails[$field] ?? '');
		if (array_key_exists($field, $reviewRequest->supplierActions)) {
			if (!isset($extracted['supplier_actions']) || !is_array($extracted['supplier_actions'])) $extracted['supplier_actions'] = array();
			$extracted['supplier_actions'][$field] = $reviewRequest->supplierActions[$field];
		}
	}
	foreach (array('iban', 'account_holder', 'bic', 'bank_name') as $field) $saveDetails[$field] = (string) ($saveDetails[$field] ?? '');
	// Older imports predate separate detected-value fields; capture the original before review edits overwrite them.
	if (!array_key_exists('supplier_name_detected', $extracted)) $extracted['supplier_name_detected'] = (string) ($extracted['supplier_name'] ?? '');
	if (!array_key_exists('supplier_vat_detected', $extracted)) $extracted['supplier_vat_detected'] = (string) ($extracted['supplier_vat'] ?? '');
	// Supplier code of a new supplier (often our customer number at the supplier).
	if (GETPOSTISSET('supplier_code')) $extracted['supplier_code'] = trim((string) GETPOST('supplier_code', 'alphanohtml'));
	// Our customer number at the supplier (extrafield) and whether it goes to an existing supplier.
	if (GETPOSTISSET('supplier_value_customer_no')) $extracted['supplier_customer_no'] = dol_trunc(trim((string) GETPOST('supplier_value_customer_no', 'alphanohtml')), 64, 'right', 'UTF-8', 1);
	if (GETPOSTISSET('supplier_action_customer_no')) {
		$postedCustomerNoAction = GETPOST('supplier_action_customer_no', 'aZ09');
		$extracted['supplier_customer_no_action'] = in_array($postedCustomerNoAction, array('take', 'skip'), true) ? $postedCustomerNoAction : '';
	}
	$extracted['supplier'] = $saveDetails;
	$extracted['supplier_name'] = $saveDetails['name'];
	$extracted['supplier_vat'] = $saveDetails['vat'];
	$extracted['supplier_tax_id'] = $saveDetails['tax_id'];
	$overrideNameSubmitted = $reviewRequest->supplierOverrideName;
	$overrideNameSaved = trim((string) $saveDetails['name']);
	$overrideMode = $reviewRequest->supplierMode === 'new';
	$overrideNameMatches = $overrideNameSubmitted !== '' && $overrideNameSaved !== '' && AuvoRechnungsimportSupplierReviewService::sameSupplierName($overrideNameSubmitted, $overrideNameSaved);
	if ($overrideMode && $overrideNameMatches) {
		$extracted['own_company_override_name'] = $overrideNameSaved;
	} else {
		unset($extracted['own_company_override_name']);
	}
	$extracted['supplier_email'] = $saveDetails['email'];
	$extracted['supplier_phone'] = $saveDetails['phone'];
	$extracted['supplier_country'] = $saveDetails['country'];
	$extracted['supplier_iban'] = $saveDetails['iban'];
	$extracted['iban'] = $saveDetails['iban'];
	$extracted['bic'] = $saveDetails['bic'];
	$extracted['account_name'] = $saveDetails['account_name'];
	$extracted['supplier_bank_details'] = array_merge(is_array($extracted['supplier_bank_details'] ?? null) ? $extracted['supplier_bank_details'] : array(), array('iban' => $saveDetails['iban'], 'bic' => $saveDetails['bic'], 'account_holder' => $saveDetails['account_name'], 'bank_name' => $saveDetails['bank_name']));
	$extracted['supplier_mode'] = $reviewRequest->supplierMode;
	if ($extracted['supplier_mode'] === 'existing') $object->fk_soc = $reviewRequest->supplierId;
	$bankMode = $reviewRequest->bankMode;
	$extracted['bank_mode'] = $bankMode;
	$extracted['existing_bank_id'] = $reviewRequest->bankId;
	$bankInput = array_merge(array(
		'iban' => $extracted['iban'] ?? $extracted['supplier_iban'] ?? '',
		'account_holder' => $extracted['account_name'] ?? '',
		'bic' => $extracted['bic'] ?? '',
		'bank_name' => $extracted['supplier_bank_details']['bank_name'] ?? '',
	), is_array($extracted['bank_details'] ?? null) ? $extracted['bank_details'] : array());
	foreach ($bankInput as $field => $value) $bankInput[$field] = AuvoRechnungsimportReviewRequest::normalizeBankValue($field, $value);
	$bankInput = array_merge($bankInput, $reviewRequest->bankValues);
	$extracted['bank_details'] = $bankInput;
	$extracted['bank_field_actions'] = array();
	foreach (array('iban', 'account_holder', 'bic', 'bank_name') as $bankField) {
		$postedBankAction = $reviewRequest->bankActions[$bankField] ?? '';
		$extracted['bank_field_actions'][$bankField] = in_array($postedBankAction, array('take', 'skip'), true) ? $postedBankAction : '';
	}
	$extracted['iban'] = $bankInput['iban'];
	$extracted['supplier_iban'] = $bankInput['iban'];
	$extracted['bic'] = $bankInput['bic'];
	$extracted['account_name'] = $bankInput['account_holder'];
	$extracted['supplier_account_holder'] = $bankInput['account_holder'];
	$extracted['invoice_ref'] = $reviewRequest->invoiceRef;
	$extracted['invoice_date'] = $reviewRequest->invoiceDate;
	$extracted['due_date'] = $reviewRequest->dueDate;
	$extracted['payment_condition_id'] = $reviewRequest->paymentConditionId;
	$extracted['payment_mode_id'] = $reviewRequest->paymentModeId;
	$extracted['create_bank'] = $extracted['bank_mode'] === 'new' ? 1 : 0;
	$extracted['update_buyprice'] = ($updateBuypriceMode !== 'deny' && $reviewRequest->updateBuyprice) ? 1 : 0;
	$extracted['create_order'] = ($allowCreateOrder && $reviewRequest->createOrder) ? 1 : 0;
	$saveLines = array();
	$saveSmallBusiness19 = !empty($extracted['small_business_19_detected']);
	foreach ($reviewRequest->lines as $i => $line) {
		if (!empty($line['deleted'])) {
			if (AuvoRechnungsimportLeftOutLinesService::deletionAllowed($line, $leftOutReasonMode, $saveSmallBusiness19)) continue;
			// A deletion without the required reason or VAT rate stays on the page as a left-out line to fix it.
			$line['mode'] = 'skip';
		}
		$mode = $line['mode'];
		$line['mode_user_selected'] = 1;
		unset($line['deleted'], $line['qty_input'], $line['price_input'], $line['vat_input'], $line['create_variant'], $line['product_input_id']);
		if ($line['label'] !== '' || $line['ref_supplier'] !== '' || $line['qty'] !== null || $line['price'] !== null || $line['vat_rate'] !== null || $line['fk_product'] > 0 || $mode !== 'book') $saveLines[] = $line;
	}
	$extracted['lines'] = $saveLines;
	// Deleted lines are kept apart with reason and amounts: the note and the totals check still need them after a save.
	$extracted['deleted_lines'] = AuvoRechnungsimportLeftOutLinesService::deletedLinesForSave($reviewRequest->lines, $leftOutReasonMode, $saveSmallBusiness19);
	$object->extracted_data = auvorechnungsimport_encode_extracted($extracted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	if ($object->update($user) > 0) {
		if ($action === 'savereview') {
			setEventMessages($langs->trans('AuvoRechnungsimportReviewSaved'), null, 'mesgs');
			header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id);
			exit;
		}
	} else {
		setEventMessages($langs->trans('AuvoRechnungsimportReviewSaveFailed'), $object->errors, 'errors');
		$reviewSaveFailed = true;
	}
}

if (in_array($action, array('createinvoice', 'createinvoice_validate'), true) && empty($reviewSaveFailed) && $user->hasRight('auvorechnungsimport', 'imports', 'write')) {
	auvorechnungsimport_check_token();
	$invoiceLines = $reviewRequest ? $reviewRequest->lines : (isset($extracted['lines']) && is_array($extracted['lines']) ? $extracted['lines'] : array());
	$smallBusiness19 = !empty($extracted['small_business_19_detected']);
	if (empty($invoiceLines)) {
		$invoiceLines = array(0 => array('label' => '', 'qty' => '', 'price' => null, 'price_base' => $smallBusiness19 ? 'TTC' : 'HT', 'vat_rate' => $smallBusiness19 ? 0 : null, 'total' => 0, 'fk_product' => 0, 'ref_supplier' => '', 'unit_code' => ''));
	}
	$postedLineCount = max(count($invoiceLines), count($reviewRequest ? $reviewRequest->lines : array()));
	for ($i = count($invoiceLines); $i < $postedLineCount; $i++) {
		$invoiceLines[$i] = array('source' => 'manual', 'label' => '', 'qty' => '', 'price' => null, 'price_base' => $invoiceLines[0]['price_base'] ?? 'HT', 'vat_rate' => null, 'total' => 0, 'fk_product' => 0, 'ref_supplier' => '', 'unit_code' => '');
	}
	$lineInputError = '';
	$lineInputErrorMessage = '';
	$totalMismatchDetected = false;
	// Assign the posted modes before any check that depends on them.
	$supplierMode = $reviewRequest->supplierMode;
	$bankMode = $reviewRequest->bankMode;
	$fieldLengthErrors =AuvoRechnungsimportInvoiceValidationService::validateFieldLengths($db, $reviewRequest, $supplierMode, $bankMode);
	if (!empty($fieldLengthErrors)) {
		$lengthMessages = array();
		foreach ($fieldLengthErrors as $lengthError) {
			$fieldLabel = $langs->trans('AuvoRechnungsimportFieldLimit'.$lengthError['field']);
			if (strpos($fieldLabel, 'AuvoRechnungsimportFieldLimit') === 0) $fieldLabel = $lengthError['field'];
			if (isset($lengthError['line'])) $fieldLabel = $langs->trans('AuvoRechnungsimportLineNumber', $lengthError['line']).': '.$fieldLabel;
			$lengthMessages[] = $langs->trans('AuvoRechnungsimportErrFieldTooLong', $fieldLabel, $lengthError['length'], $lengthError['max']);
		}
		$lineInputError = 'AuvoRechnungsimportErrFieldTooLong';
		$lineInputErrorMessage = implode(' ', $lengthMessages);
	}
	$allowDraftTotalMismatch = auvorechnungsimport_draft_total_mismatch_allowed();
	$refSupplier = trim($reviewRequest->invoiceRef);
	$invoiceDate = trim($reviewRequest->invoiceDate);
	$headerInputError = $refSupplier === '' ? 'AuvoRechnungsimportErrSupplierRefRequired' : '';
	if ($headerInputError === '' && ($invoiceDate === '' || dol_stringtotime($invoiceDate) <= 0)) $headerInputError = 'AuvoRechnungsimportErrInvoiceDateRequired';
	$lineValidation = AuvoRechnungsimportInvoiceValidationService::validateLines($reviewRequest, $invoiceLines, $extracted, $smallBusiness19, $canCreateProduct, $canCreateNewProduct, $buyAccountMode, $newProductRefRequired, $leftOutReasonMode);
	if ($lineInputError === '') $lineInputError = $lineValidation['error'];
	$bookableLineCount = $lineValidation['bookable_count'];
	$hasPositiveVat = $lineValidation['has_positive_vat'];
	$reviewNet = $lineValidation['net'];
	$reviewGross = $lineValidation['gross'];
	$skippedNet = $lineValidation['skipped_net'];
	$skippedGross = $lineValidation['skipped_gross'];
	$netMismatch = $lineValidation['net_mismatch'];
	$grossMismatch = $lineValidation['gross_mismatch'];
	$totalMismatchDetected = $netMismatch || $grossMismatch;
	if ($lineInputError === '' && $bookableLineCount > 0) {
		if ($totalMismatchDetected) {
			$totalMismatchDetected = true;
			$numberFormat = array('decimal' => $langs->transnoentitiesnoconv('SeparatorDecimal'), 'thousands' => $langs->transnoentitiesnoconv('SeparatorThousand'));
			$decimalSeparator = $numberFormat['decimal'] === 'SeparatorDecimal' ? ',' : $numberFormat['decimal'];
			$thousandsSeparator = in_array($numberFormat['thousands'], array('SeparatorThousand', 'None'), true) ? '.' : $numberFormat['thousands'];
			$formatReviewAmount = function ($amount) use ($decimalSeparator, $thousandsSeparator) { return number_format((float) $amount, 2, $decimalSeparator, $thousandsSeparator); };
			$details = array();
			if ($grossMismatch) $details[] = $langs->trans('AuvoRechnungsimportMismatchGross', $formatReviewAmount((float) $extracted['amount_ttc'] - $skippedGross), $formatReviewAmount($reviewGross));
			if ($netMismatch) $details[] = $langs->trans('AuvoRechnungsimportMismatchNet', $formatReviewAmount((float) $extracted['amount_ht'] - $skippedNet), $formatReviewAmount($reviewNet));
			if (empty($extracted['lines'])) $details[] = $langs->trans('AuvoRechnungsimportMismatchNoLines');
			$lineInputErrorMessage = implode(' ', $details).' '.$langs->trans('AuvoRechnungsimportMismatchAdvice');
			if ($action === 'createinvoice_validate') {
				$lineInputError = 'AuvoRechnungsimportErrReviewTotalMismatch';
				$lineInputErrorMessage .= ' '.$langs->trans('AuvoRechnungsimportMismatchBlocked');
			} elseif (!$allowDraftTotalMismatch) {
				$lineInputError = 'AuvoRechnungsimportErrReviewTotalMismatch';
				$lineInputErrorMessage .= ' '.$langs->trans('AuvoRechnungsimportMismatchDraftDenied');
			}
		}
	}
	if ($action === 'createinvoice_validate' && $lineInputError === '' && $bookableLineCount === 0) {
		$lineInputError = 'AuvoRechnungsimportErrValidateNoLines';
	}
	$supplierCreateDetails = auvorechnungsimport_supplier_details_from_fields($extracted);
	if (GETPOSTISSET('supplier_code')) $supplierCreateDetails['code'] = trim((string) GETPOST('supplier_code', 'alphanohtml'));
	// Customer number for the extrafield: on a new supplier always, on an existing one only when taken over and allowed.
	// Only with "take" (preselected when the supplier has none yet; "keep" leaves the supplier as it is).
	$customerNoTaken = $customerNoMode === 'extrafield' && GETPOST('supplier_action_customer_no', 'aZ09') === 'take';
	$supplierCreateDetails['customer_no'] = $customerNoTaken ? dol_trunc(trim((string) GETPOST('supplier_value_customer_no', 'alphanohtml')), 64, 'right', 'UTF-8', 1) : '';
	$customerNoTake = $customerNoTaken && ($canCreateSupplierAndBank || $canFillSupplierIds);
	// The numbering module checks the code on creation; checked here first so the review keeps its values (#24).
	$supplierCodeError = $supplierMode === 'new' ? auvorechnungsimport_supplier_code_error(auvorechnungsimport_supplier_code_module($db), $db, $supplierCreateDetails['code'] ?? '', new Societe($db)) : '';
	// German rule: above the small-amount limit the invoice must show a VAT ID or tax number. Blocks only direct validation.
	$taxIdMissing = ($checkGermanTaxId || $requireGermanTaxId) && auvorechnungsimport_german_tax_id_missing(
		$supplierCreateDetails['country'] ?? '',
		$supplierCreateDetails['vat'] ?? '',
		$supplierCreateDetails['tax_id'] ?? '',
		isset($extracted['amount_ttc']) && $extracted['amount_ttc'] !== null ? (float) $extracted['amount_ttc'] : (float) $reviewGross
	);
	// Recheck supplier/bank conflict choices and mandatory values because posted UI state is untrusted.
	$fkSoc = $supplierMode === 'new' ? 0 : $reviewRequest->supplierId;
	$existingSupplierForReview = null;
	if ($supplierMode === 'existing' && $fkSoc > 0) {
		$existingSupplierForReview = new Societe($db);
		if ($existingSupplierForReview->fetch($fkSoc) <= 0) $existingSupplierForReview = null;
	}
	$reviewChoiceError = '';
	$identifierMismatches = array();
	foreach (array('name', 'vat', 'tax_id', 'address', 'zip', 'town', 'email', 'phone', 'country') as $supplierField) {
		if (!array_key_exists($supplierField, $reviewRequest->supplierValues)) continue;
		$supplierValue = $reviewRequest->supplierValues[$supplierField];
		$fieldAction = $reviewRequest->supplierActions[$supplierField] ?? '';
		$currentValue = '';
		if ($existingSupplierForReview) {
			$currentProperties = AuvoRechnungsimportSupplierReviewService::supplierPropertyMap();
			$currentProperty = $currentProperties[$supplierField] ?? '';
			if ($currentProperty !== '') $currentValue = (string) ($existingSupplierForReview->{$currentProperty} ?? '');
		}
		// E-invoice without matching partner: a different VAT ID / tax number of the chosen partner is never overwritten;
		// the invoice gets a note instead.
		if ($structuredSupplierUnmatched && $existingSupplierForReview
			&& auvorechnungsimport_supplier_identifier_rule($supplierField, $currentValue, $supplierValue) === 'conflict') {
			$fieldAction = 'skip';
			$reviewRequest->supplierActions[$supplierField] = 'skip';
			$identifierMismatches[] = $langs->transnoentitiesnoconv('AuvoRechnungsimportNoteIdentifierMismatch',
				$langs->transnoentitiesnoconv($supplierField === 'vat' ? 'VAT' : 'AuvoRechnungsimportSupplierTaxId'), $supplierValue, $currentValue);
		}
		$requiredSupplierField = in_array($supplierField, array('name', 'country', 'address', 'zip', 'town'), true);
		$onlyNonEmptySupplierChoice = AuvoRechnungsimportFieldComparisonService::requiresNonEmptyChoice($currentValue, $supplierValue, $requiredSupplierField);
		$hasConflict = AuvoRechnungsimportFieldComparisonService::isConflict($currentValue, $supplierValue, (bool) $existingSupplierForReview, $requiredSupplierField);
		if ($hasConflict && !in_array($fieldAction, array('take', 'skip'), true)) $reviewChoiceError = 'AuvoRechnungsimportErrResolveDataConflicts';
		if ($fieldAction === 'skip') {
			$supplierValue = $supplierMode === 'existing' ? $currentValue : '';
		}
		$supplierCreateDetails[$supplierField] = $supplierValue;
	}
	$bankDetails = array_merge(array(
		'iban' => $extracted['iban'] ?? $extracted['supplier_iban'] ?? '',
		'account_holder' => $extracted['account_name'] ?? '',
		'bic' => $extracted['bic'] ?? '',
		'bank_name' => $extracted['supplier_bank_details']['bank_name'] ?? '',
	), is_array($extracted['bank_details'] ?? null) ? $extracted['bank_details'] : array());
	$bankDetails = array_merge($bankDetails, $reviewRequest->bankValues);
	$bankActions = array();
	$existingBankForReview = null;
	$postedBankId = $reviewRequest->bankId;
	if ($bankMode === 'existing' && $postedBankId > 0 && $fkSoc > 0) {
		require_once DOL_DOCUMENT_ROOT.'/societe/class/companybankaccount.class.php';
		$existingBankForReview = new CompanyBankAccount($db);
		if ($existingBankForReview->fetch($postedBankId, '', $fkSoc) <= 0) $existingBankForReview = null;
	}
	foreach (array('iban' => 'iban', 'account_holder' => 'owner_name', 'bic' => 'bic', 'bank_name' => 'label') as $bankField => $currentProperty) {
		$bankActionInput = $reviewRequest->bankActions[$bankField] ?? '';
		$bankActions[$bankField] = in_array($bankActionInput, array('take', 'skip'), true) ? $bankActionInput : '';
		$currentValue = $existingBankForReview ? (string) ($existingBankForReview->{$currentProperty} ?? '') : '';
		$recognizedValue = (string) ($bankDetails[$bankField] ?? '');
		$onlyNonEmptyBankChoice = $bankField === 'iban' && $bankMode !== 'skip'
			&& AuvoRechnungsimportFieldComparisonService::requiresNonEmptyChoice($currentValue, $recognizedValue, true);
		$hasConflict = AuvoRechnungsimportFieldComparisonService::isConflict($currentValue, $recognizedValue, $bankMode === 'existing', $bankField === 'iban' && $bankMode !== 'skip');
		if ($bankMode !== 'skip' && $hasConflict && $bankActions[$bankField] === '') $reviewChoiceError = 'AuvoRechnungsimportErrResolveDataConflicts';
		// Take/skip only decides how an existing account is changed; a new account always takes the recognized values.
		if ($bankMode === 'existing' && $bankActions[$bankField] === 'skip') $bankDetails[$bankField] = $currentValue;
	}
	if ($bankMode === 'existing' && $postedBankId <= 0) {
		$reviewChoiceError = 'AuvoRechnungsimportErrBankAccountRequired';
	} elseif ($bankMode !== 'skip' && trim((string) ($bankDetails['iban'] ?? '')) === '') {
		$reviewChoiceError = 'AuvoRechnungsimportErrBankIbanRequired';
	} elseif ($bankMode !== 'skip' && !checkIbanForAccount(null, (string) $bankDetails['iban'])) {
		$reviewChoiceError = 'AuvoRechnungsimportErrBankIbanInvalid';
	} else {
		// "New supplier" reuses a partner found by VAT ID, tax number or name (same match as on creation), so the
		// account may well go to an existing supplier.
		$bankTargetSoc = $fkSoc;
		if ($supplierMode === 'new') {
			list($bankTargetSoc) = auvorechnungsimport_match_supplier($db, $supplierCreateDetails['vat'] ?? '', $supplierCreateDetails['name'] ?? '', $supplierCreateDetails['tax_id'] ?? '');
		}
		// A new account takes the bank name as label (it is not created when the IBAN is already on file); an
		// existing account changes its label only with "take". Dolibarr allows a label once per supplier.
		if ((int) $bankTargetSoc > 0 && (
			($bankMode === 'new' && !auvorechnungsimport_find_supplier_bank($db, $bankTargetSoc, (string) $bankDetails['iban'])
				&& auvorechnungsimport_supplier_bank_label_taken($db, $bankTargetSoc, auvorechnungsimport_supplier_bank_label($bankDetails['bank_name'] ?? '', (string) $bankDetails['iban'])))
			|| ($bankMode === 'existing' && $bankActions['bank_name'] === 'take'
				&& auvorechnungsimport_supplier_bank_label_taken($db, $bankTargetSoc, (string) ($bankDetails['bank_name'] ?? ''), $postedBankId))
		)) {
			$reviewChoiceError = 'AuvoRechnungsimportErrBankLabelTaken';
			// The page cannot see the accounts of a matched "new" supplier; it marks this name until it is changed.
			$bankLabelTakenValue = (string) ($bankDetails['bank_name'] ?? '');
		}
	}
	if ($bankMode !== 'skip' && !$canCreateSupplierAndBank && array_intersect(array_values($bankActions), array('take'))) {
		$reviewChoiceError = 'AuvoRechnungsimportErrSupplierPromotionPermission';
	}
	$extracted['bank_mode'] = $bankMode;
	$extracted['bank_set_default'] = $reviewRequest->bankSetDefault ? 1 : 0;
	$extracted['bank_details'] = $bankDetails;
	$extracted['bank_field_actions'] = $bankActions;
	$extracted['existing_bank_id'] = $reviewRequest->bankId;
	$extracted['iban'] = $bankDetails['iban'];
	$extracted['bic'] = $bankDetails['bic'];
	$extracted['account_name'] = $bankDetails['account_holder'];
	$supplierCreateError = $reviewChoiceError;
	$supplierCountryForTax = strtoupper(trim((string) ($supplierCreateDetails['country'] ?? '')));
	$supplierVatForTax = (string) ($supplierCreateDetails['vat'] ?? '');
	$selectedSupplierLoadFailed = false;
	if ($supplierMode === 'existing' && $fkSoc > 0) {
		$selectedSupplierForTax = new Societe($db);
		if ($selectedSupplierForTax->fetch($fkSoc) > 0) {
			if (!$canCreateSupplierAndBank) {
				$currentProperties = AuvoRechnungsimportSupplierReviewService::supplierPropertyMap();
				foreach (array('name', 'vat', 'tax_id', 'address', 'zip', 'town', 'email', 'phone', 'country') as $supplierField) {
					// A missing VAT ID / tax number of an unmatched e-invoice may be added with the right to edit partners.
					if ($structuredSupplierUnmatched && $canFillSupplierIds && auvorechnungsimport_supplier_identifier_rule($supplierField,
						(string) ($selectedSupplierForTax->{$currentProperties[$supplierField]} ?? ''), (string) ($reviewRequest->supplierValues[$supplierField] ?? '')) === 'fill') {
						continue;
					}
					if (($reviewRequest->supplierActions[$supplierField] ?? '') === 'take') {
						$supplierCreateError = 'AuvoRechnungsimportErrSupplierPromotionPermission';
						break;
					}
				}
			}
		} else {
			$selectedSupplierLoadFailed = true;
		}
	}
	$supplierCountryMissing = ($supplierMode === 'new' || ($supplierMode === 'existing' && $fkSoc > 0 && !$selectedSupplierLoadFailed)) && $supplierCountryForTax === '';
	$supplierNameMissing = ($supplierMode === 'new' || ($supplierMode === 'existing' && $fkSoc > 0 && !$selectedSupplierLoadFailed)) && trim((string) ($supplierCreateDetails['name'] ?? '')) === '';
	$supplierAddressMissing = ($supplierMode === 'new' || ($supplierMode === 'existing' && $fkSoc > 0 && !$selectedSupplierLoadFailed))
		&& (trim((string) ($supplierCreateDetails['address'] ?? '')) === '' || trim((string) ($supplierCreateDetails['zip'] ?? '')) === '' || trim((string) ($supplierCreateDetails['town'] ?? '')) === '');
	$supplierVatIdNeedsValidation = $supplierMode === 'new' || ($reviewRequest->supplierActions['vat'] ?? '') === 'take';
	$supplierVatForFormatCheck = array_key_exists('vat', $reviewRequest->supplierValues)
		? $reviewRequest->supplierValues['vat']
		: (string) ($supplierCreateDetails['vat'] ?? '');
	$supplierVatIdInvalid = $supplierVatIdNeedsValidation && trim($supplierVatForFormatCheck) !== ''
		&& auvorechnungsimport_vat_id_format_is_valid($supplierVatForFormatCheck) === false;
	$tenantCountry = strtoupper(trim((string) ($mysoc->country_code ?? '')));
	$tenantUsesVat = getDolGlobalInt('FACTURE_TVAOPTION', 0) === 1;
	$taxCountryMismatch = auvorechnungsimport_tax_country_mismatch($tenantUsesVat, $tenantCountry, $supplierCountryForTax, $supplierVatForTax, $hasPositiveVat);
	$selfSupplierGuard = AuvoRechnungsimportSupplierReviewService::selfSupplierGuard($db, $supplierCreateDetails, $fkSoc, $supplierMode,
		$extracted['own_company_override_name'] ?? '', $reviewRequest->supplierOverrideName, $structuredState['active']);
	$detectedOwnCompany = $selfSupplierGuard['detected'];
	$selfSupplierBlocked = $selfSupplierGuard['blocked'];
	$overrideNeedsSave = $selfSupplierGuard['override_needs_save'];
	if ($supplierCreateError === '' && $overrideNeedsSave) {
		$supplierCreateError = 'AuvoRechnungsimportOwnCompanyOverrideMustSave';
	} elseif ($supplierCreateError === '' && $selfSupplierBlocked) {
		$supplierCreateError = 'AuvoRechnungsimportErrOwnCompanySupplier';
	} elseif ($supplierCreateError === '' && $selectedSupplierLoadFailed) {
		$supplierCreateError = 'AuvoRechnungsimportErrNoSupplier';
	} elseif ($supplierCreateError === '' && $supplierNameMissing) {
		$supplierCreateError = 'AuvoRechnungsimportErrSupplierNameRequired';
	} elseif ($supplierCreateError === '' && $supplierAddressMissing) {
		$supplierCreateError = 'AuvoRechnungsimportErrSupplierAddressRequired';
	} elseif ($supplierCreateError === '' && $supplierCountryMissing) {
		$supplierCreateError = 'AuvoRechnungsimportErrSupplierCountryRequired';
	} elseif ($supplierCreateError === '' && $supplierVatIdInvalid) {
		$supplierCreateError = 'AuvoRechnungsimportErrVatIdFormat';
	} elseif ($supplierCreateError === '' && $tenantUsesVat && $hasPositiveVat && $tenantCountry === '') {
		$supplierCreateError = 'AuvoRechnungsimportErrTenantCountryMissing';
	} elseif ($supplierCreateError === '' && $taxCountryMismatch) {
		$supplierCreateError = 'AuvoRechnungsimportErrTaxCountryMismatch';
	} elseif ($supplierCreateError === '' && $taxIdMissing && ($requireGermanTaxId || $action === 'createinvoice_validate')) {
		// Strict mode blocks the draft as well; otherwise only the direct validation is blocked.
		$supplierCreateError = $requireGermanTaxId ? 'AuvoRechnungsimportErrTaxIdMissingRequired' : 'AuvoRechnungsimportErrTaxIdMissingValidate';
	} elseif ($supplierCreateError === '' && $supplierMode === 'new' && !$canCreateSupplierAndBank) {
		$supplierCreateError = 'AuvoRechnungsimportErrSupplierCreatePermission';
	} elseif ($supplierCreateError === '' && $supplierMode === 'new' && $supplierCodeError !== '') {
		$supplierCreateError = $supplierCodeError;
	} elseif ($supplierCreateError === '' && $supplierMode === 'new' && $lineInputError === '' && $headerInputError === '') {
		if ($supplierCreateDetails['name'] === '') {
			$supplierCreateError = 'AuvoRechnungsimportErrSupplierNameRequired';
		} else {
			// Save the reviewed seller details with the imported record and reuse
			// the same values for supplier and bank-account creation.
			$extracted['supplier'] = $supplierCreateDetails;
			$extracted['supplier_name'] = $supplierCreateDetails['name'];
			$extracted['supplier_vat'] = $supplierCreateDetails['vat'];
			$extracted['supplier_tax_id'] = $supplierCreateDetails['tax_id'];
			$extracted['supplier_email'] = $supplierCreateDetails['email'];
			$extracted['supplier_phone'] = $supplierCreateDetails['phone'];
			$extracted['supplier_country'] = $supplierCreateDetails['country'];
			// Bank values come from the reviewed bank block, not from the stale supplier_* fields.
			$extracted['supplier_account_holder'] = (string) ($bankDetails['account_holder'] ?? '');
			$extracted['account_name'] = (string) ($bankDetails['account_holder'] ?? '');
			$extracted['supplier_iban'] = (string) ($bankDetails['iban'] ?? '');
			$extracted['iban'] = (string) ($bankDetails['iban'] ?? '');
			$extracted['bic'] = (string) ($bankDetails['bic'] ?? '');
			if (!isset($extracted['supplier_bank_details']) || !is_array($extracted['supplier_bank_details'])) $extracted['supplier_bank_details'] = array();
			$extracted['supplier_bank_details']['bank_name'] = (string) ($bankDetails['bank_name'] ?? '');
			$object->extracted_data = auvorechnungsimport_encode_extracted($extracted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		}
	}
	if ($supplierMode === 'existing' && $fkSoc <= 0 && $lineInputError === '' && $headerInputError === '' && !$selfSupplierBlocked) {
		$supplierCreateError = 'AuvoRechnungsimportErrNoSupplier';
	}

	$existingInvoice = auvorechnungsimport_find_existing_invoice($db, $fkSoc, $refSupplier);
	$isCreditNote = !empty($extracted['is_credit_note']);
	$sourceId = $isCreditNote ? $reviewRequest->sourceInvoiceId : 0;
	$creditNoteError = '';
	if ($isCreditNote) {
		// A credit note corrects an invoice of the same supplier (Dolibarr: fk_facture_source).
		// Its lines are positive; Dolibarr stores them negated. A negative line (an
		// allowance inside a credit note) cannot be represented that way.
		if ($sourceId > 0 && !auvorechnungsimport_is_source_invoice($db, $fkSoc, $sourceId)) {
			$creditNoteError = 'AuvoRechnungsimportErrCreditSource';
		} elseif ($sourceId <= 0 && !getDolGlobalString('INVOICE_CREDIT_NOTE_STANDALONE')) {
			$creditNoteError = 'AuvoRechnungsimportErrCreditNeedsSource';
		} else {
			foreach ($invoiceLines as $i => $l) {
				$submittedLine = $reviewRequest->lines[$i] ?? array();
				if (empty($submittedLine['deleted']) && ($submittedLine['mode'] ?? 'book') !== 'skip' && ((float) ($submittedLine['qty'] ?? 0) * (float) ($submittedLine['price'] ?? 0)) < 0) {
					$creditNoteError = 'AuvoRechnungsimportErrCreditNegativeLine';
					break;
				}
			}
		}
	}
	if ($creditNoteError !== '') {
		setEventMessages($langs->trans($creditNoteError), null, 'errors');
	} elseif ($headerInputError !== '') {
		setEventMessages($langs->trans($headerInputError), null, 'errors');
	} elseif ($lineInputError !== '') {
		setEventMessages($lineInputErrorMessage !== '' ? $lineInputErrorMessage : $langs->trans($lineInputError), null, 'errors');
	} elseif ($supplierCreateError !== '') {
		setEventMessages($langs->trans($supplierCreateError), null, 'errors');
	} elseif ($supplierMode === 'existing' && empty($fkSoc)) {
		setEventMessages($langs->trans('AuvoRechnungsimportErrNoSupplier'), null, 'errors');
	} elseif ($existingInvoice) {
		// Dolibarr allows each supplier invoice number only once per supplier.
		setEventMessages($langs->trans('AuvoRechnungsimportErrDuplicateRef', dol_escape_htmltag($refSupplier), auvorechnungsimport_supplier_invoice_link($existingInvoice)), null, 'errors');
	} else {
		$command = new AuvoRechnungsimportSupplierInvoiceCommand();
		$command->import = $object;
		$command->extracted = $extracted;
		$command->request = $reviewRequest;
		$command->supplierId = $fkSoc;
		$command->supplierMode = $supplierMode;
		$command->supplierDetails = $supplierCreateDetails;
		$command->allowSupplierChanges = $canCreateSupplierAndBank;
		$command->customerNoTake = $customerNoTake;
		$command->bankMode = $bankMode;
		$command->bankId = $postedBankId;
		$command->bankSetDefault = $reviewRequest->bankSetDefault;
		$command->bankActions = $bankActions;
		$command->bankDetails = $bankDetails;
		$command->canUpdateBuyprice = $canUpdateBuyprice;
		$command->updateBuypriceMode = $updateBuypriceMode;
		$command->updateBuyprice = $reviewRequest->updateBuyprice;
		$command->canCreateProduct = $canCreateProduct;
		$command->canCreateNewProduct = $canCreateNewProduct;
		$command->newProductBuyAccountMode = $buyAccountMode;
		$command->isCreditNote = $isCreditNote;
		$command->sourceInvoiceId = $sourceId;
		$command->smallBusiness19 = $smallBusiness19;
		$command->taxIdMissing = $taxIdMissing;
		$command->identifierMismatches = $identifierMismatches;
		$command->totalMismatchDetected = $totalMismatchDetected;
		$command->action = $action;
		$command->lineInputErrorMessage = $lineInputErrorMessage;
		$command->lines = $invoiceLines;
		$command->leftOutReasonMode = $leftOutReasonMode;
		$command->skippedGross = (float) $skippedGross;
		$command->sellerContact = is_array($extracted['supplier_contact'] ?? null) ? $extracted['supplier_contact'] : array();
		$command->syncSellerContact = GETPOSTINT('seller_contact_sync') === 1;
		$createOrder = $reviewRequest->createOrder && $createOrderMode !== 'deny' && $allowCreateOrder && !$isCreditNote;
		$workflow = new AuvoRechnungsimportSupplierInvoiceWorkflowService($db, $user, $langs);
		$invoiceResult = $workflow->create($command, $action === 'createinvoice_validate', $createOrder);
		$invoice = $invoiceResult['invoice'];
		if (!$invoiceResult['success']) {
			setEventMessages($langs->trans('AuvoRechnungsimportErrCreate'), $invoiceResult['errors'], 'errors');
		} else {
			if (!empty($invoiceResult['warnings'])) setEventMessages('', $invoiceResult['warnings'], 'warnings');
			if (!empty($invoiceResult['messages'])) setEventMessages('', $invoiceResult['messages'], 'mesgs');
			if (!empty($invoiceResult['validation_failed'])) {
				setEventMessages($invoiceResult['validation_error'], $invoiceResult['validation_details'], 'errors');
				header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id);
				exit;
			}
			if (!empty($invoiceResult['order_result'])) auvorechnungsimport_card_report_order_result($invoiceResult['order_result'], $langs);
			$nextId = auvorechnungsimport_next_to_review($db, $object->id);
			if ($nextId) setEventMessages($langs->trans('AuvoRechnungsimportNextHint', dol_buildpath('/auvorechnungsimport/auvorechnungsimport_card.php', 1).'?id='.$nextId), null, 'mesgs');
			if ($action === 'createinvoice_validate') {
				header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id);
			} else {
				header('Location: '.dol_buildpath('/fourn/facture/card.php', 1).'?facid='.$invoice->id);
			}
			exit;
		}
	}
}

if (in_array($action, array('createorder', 'releaseorder', 'attachpdf'), true) && $object->status == ImportedInvoice::STATUS_IMPORTED && $object->fk_facture_fourn > 0
	&& $user->hasRight('auvorechnungsimport', 'imports', 'write')) {
	auvorechnungsimport_check_token();
	$invoice = new FactureFournisseur($db);
	if ($invoice->fetch($object->fk_facture_fourn) > 0) {
		if ($action == 'createorder' && $allowCreateOrder && !auvorechnungsimport_linked_order_id($db, $invoice)) {
			auvorechnungsimport_card_report_order_result(AuvoRechnungsimportSupplierOrderService::create($db, $user, $invoice), $langs);
		} elseif ($action === 'releaseorder' && $allowCreateOrder) {
			$orderId = auvorechnungsimport_linked_order_id($db, $invoice);
			if ($orderId > 0) {
				$releaseResult = AuvoRechnungsimportSupplierOrderService::release($db, $user, $langs, $orderId);
				setEventMessages($langs->trans($releaseResult['done'] ? 'AuvoRechnungsimportOrderReleased' : 'AuvoRechnungsimportOrderReleasePending'), $releaseResult['errors'] ? $releaseResult['errors'] : $releaseResult['messages'], $releaseResult['errors'] ? 'errors' : ($releaseResult['done'] ? 'mesgs' : 'warnings'));
			}
		} elseif ($action == 'attachpdf') {
			$res = auvorechnungsimport_attach_original($object, $invoice);
			setEventMessages($langs->trans($res < 0 ? 'AuvoRechnungsimportErrAttach' : 'AuvoRechnungsimportAttached'), null, $res < 0 ? 'errors' : 'mesgs');
		}
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id);
	exit;
}

// Recognize again: the accounting, and the employee on their own open receipt (their entries are replaced).
$canReprocessReceipt = $isReceipt && AuvoRechnungsimportExpenseReceiptService::canEdit(AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE, auvorechnungsimport_import_expense_owner($db, $object->id), (int) $user->id, (int) $object->status);
if ($action == 'reprocess' && ($user->hasRight('auvorechnungsimport', 'imports', 'write') || $canReprocessReceipt) && !in_array((int) $object->status, array(ImportedInvoice::STATUS_IMPORTED, ImportedInvoice::STATUS_DUPLICATE, ImportedInvoice::STATUS_SPAM_REVIEW, ImportedInvoice::STATUS_SPAM_CONFIRMED, ImportedInvoice::STATUS_REJECTED), true)) {
	auvorechnungsimport_check_token();
	$srcfile = DOL_DATA_ROOT.'/auvorechnungsimport/'.$object->filepath;
	if (is_readable($srcfile)) {
		// In the background like an upload: OCR of a long scan can exceed the
		// web request's time limit.
		$object->status = ImportedInvoice::STATUS_QUEUED;
		$object->update($user);
		if (auvorechnungsimport_queue_start() || auvorechnungsimport_queue_cron_active($db)) {
			setEventMessages($langs->trans('AuvoRechnungsimportReprocessed'), null, 'mesgs');
		} else {
			setEventMessages($langs->trans('AuvoRechnungsimportQueueStartFailed'), null, 'errors');
		}
		header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id);
		exit;
	} else {
		setEventMessages($langs->trans('AuvoRechnungsimportErrFileMissing'), null, 'errors');
	}
}

if ($action === 'confirmspam' && $user->hasRight('auvorechnungsimport', 'imports', 'write')) {
	auvorechnungsimport_check_token();
	if ((int) $object->status !== ImportedInvoice::STATUS_SPAM_REVIEW) accessforbidden('Invalid import status');
	$confirmedAt = dol_now();
	$extracted['spam_confirmation'] = array('date' => $confirmedAt, 'user_id' => (int) $user->id);
	$object->extracted_data = auvorechnungsimport_encode_extracted($extracted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$object->status = ImportedInvoice::STATUS_SPAM_CONFIRMED;
	if ($object->update($user) > 0) {
		setEventMessages($langs->trans('AuvoRechnungsimportSpamConfirmed'), null, 'mesgs');
		header('Location: '.dol_buildpath('/auvorechnungsimport/auvorechnungsimport_list.php', 1).'?search_status=6,7');
		exit;
	}
	setEventMessages($langs->trans('AuvoRechnungsimportSpamConfirmFailed'), $object->errors, 'errors');
}

if ($action === 'releasespam' && $user->hasRight('auvorechnungsimport', 'imports', 'write')) {
	auvorechnungsimport_check_token();
	if ((int) $object->status !== ImportedInvoice::STATUS_SPAM_REVIEW) accessforbidden('Invalid import status');
	$object->status = ImportedInvoice::STATUS_QUEUED;
	if ($object->update($user) > 0) {
		if (!auvorechnungsimport_queue_start() && !auvorechnungsimport_queue_cron_active($db)) {
			setEventMessages($langs->trans('AuvoRechnungsimportQueueStartFailed'), null, 'warnings');
		} else {
			setEventMessages($langs->trans('AuvoRechnungsimportSpamReleased'), null, 'mesgs');
		}
		header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id);
		exit;
	}
	setEventMessages($langs->trans('AuvoRechnungsimportSpamReleaseFailed'), $object->errors, 'errors');
}

if ($action === 'reject' && $user->hasRight('auvorechnungsimport', 'imports', 'write')) {
	auvorechnungsimport_check_token();
	$rejectableStatuses = array(ImportedInvoice::STATUS_SPAM_REVIEW, ImportedInvoice::STATUS_NEEDS_REVIEW, ImportedInvoice::STATUS_MATCHED, ImportedInvoice::STATUS_ERROR);
	if (!in_array((int) $object->status, $rejectableStatuses, true)) accessforbidden('Invalid import status');
	$extracted['rejection'] = array('source_status' => (int) $object->status, 'date' => dol_now(), 'user_id' => (int) $user->id);
	$object->extracted_data = auvorechnungsimport_encode_extracted($extracted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$object->status = ImportedInvoice::STATUS_REJECTED;
	if ($object->update($user) > 0) {
		setEventMessages($langs->trans('AuvoRechnungsimportRejected'), null, 'mesgs');
		header('Location: '.dol_buildpath('/auvorechnungsimport/auvorechnungsimport_list.php', 1).'?search_status=8');
		exit;
	}
	setEventMessages($langs->trans('AuvoRechnungsimportRejectFailed'), $object->errors, 'errors');
}

if ($action === 'confirmduplicate' && $user->hasRight('auvorechnungsimport', 'imports', 'write')) {
	auvorechnungsimport_check_token();
	if (!in_array((int) $object->status, array(ImportedInvoice::STATUS_NEEDS_REVIEW, ImportedInvoice::STATUS_MATCHED, ImportedInvoice::STATUS_ERROR), true)) accessforbidden('Invalid import status');
	$duplicateId = GETPOSTINT('duplicate_id');
	$duplicate = null;
	foreach (auvorechnungsimport_find_duplicate_imports($db, $object, $extracted) as $candidate) {
		if ((int) $candidate['id'] === $duplicateId) {
			$duplicate = $candidate;
			break;
		}
	}
	if (!$duplicate) {
		setEventMessages($langs->trans('AuvoRechnungsimportDuplicateConfirmFailed'), null, 'errors');
		header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id);
		exit;
	}
	$confirmedAt = dol_now();
	$extracted['duplicate_confirmation'] = array(
		'reason' => 'invoice_number_and_amount',
		'duplicate_of_import_id' => (int) $duplicate['id'],
		'duplicate_of_import_ref' => (string) $duplicate['ref'],
		'date' => $confirmedAt,
		'user_id' => (int) $user->id,
	);
	$object->extracted_data = auvorechnungsimport_encode_extracted($extracted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$object->status = ImportedInvoice::STATUS_DUPLICATE;
	if ($object->update($user) > 0) {
		setEventMessages($langs->trans('AuvoRechnungsimportDuplicateConfirmed'), null, 'mesgs');
		header('Location: '.dol_buildpath('/auvorechnungsimport/auvorechnungsimport_list.php', 1).'?search_status=6,7');
		exit;
	}
	setEventMessages($langs->trans('AuvoRechnungsimportDuplicateConfirmFailed'), $object->errors, 'errors');
}

if ($action == 'confirm_delete' && GETPOST('confirm') == 'yes' && $user->hasRight('auvorechnungsimport', 'imports', 'write')) {
	auvorechnungsimport_check_token();
	$filetoremove = DOL_DATA_ROOT.'/auvorechnungsimport/'.$object->filepath;
	$result = $object->delete($user);
	if ($result > 0) {
		if (is_file($filetoremove)) dol_delete_file($filetoremove, 1);
		dol_delete_dir(dirname($filetoremove), 1);
		header('Location: '.dol_buildpath('/auvorechnungsimport/auvorechnungsimport_list.php', 1));
		exit;
	}
	setEventMessages($langs->trans('AuvoRechnungsimportErrDelete'), $object->errors, 'errors');
}

// Forward to an employee (#29): the document becomes their expense receipt and leaves the invoice pages.
if ($action == 'confirm_forward' && GETPOST('confirm') == 'yes') {
	auvorechnungsimport_check_token();
	$forwardRefusal = AuvoRechnungsimportExpenseForwardService::forward($db, $object, GETPOSTINT('fk_user_expense'), $user);
	if ($forwardRefusal === '') {
		setEventMessages($langs->trans('AuvoRechnungsimportForwarded', $object->ref), null, 'mesgs');
		header('Location: '.dol_buildpath('/auvorechnungsimport/auvorechnungsimport_list.php', 1));
		exit;
	}
	setEventMessages($langs->trans($forwardRefusal), null, 'errors');
}
// Give a receipt back to the invoice review (#29): by an import writer, or by its employee.
$receiptOwnerId = $isReceipt ? auvorechnungsimport_import_expense_owner($db, $object->id) : 0;
$receiptReportId = $isReceipt ? auvorechnungsimport_import_expense_report($db, $object->id) : 0;
// Save a receipt (#29): its employee's fields and line corrections only. The lines are read with the review parser;
// applyLines() takes only the line fields an employee may change (product and mapping stay as stored).
// attachreport saves the same way, then takes the receipt into an expense report (AuvoRechnungsimportExpenseReportService).
if (in_array($action, array('savereceipt', 'attachreport'), true) && $isReceipt) {
	if (!AuvoRechnungsimportExpenseReceiptService::canEdit(AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE, $receiptOwnerId, (int) $user->id, (int) $object->status)) accessforbidden();
	auvorechnungsimport_check_token();
	$receiptResult = AuvoRechnungsimportExpenseReceiptService::apply($extracted, array(
		'date' => GETPOST('invoice_date', 'alpha'),
		'purpose' => GETPOST('purpose', 'restricthtml'),
		'hospitality' => GETPOSTINT('hospitality'),
		'participants' => GETPOST('participants', 'restricthtml'),
		'merge' => GETPOSTINT('merge_lines'),
		'merge_fee' => GETPOSTINT('merge_fee'),
		'report' => array('report_id' => GETPOSTINT('report_id'), 'kind' => GETPOST('report_kind', 'aZ09'), 'trip_start' => GETPOST('report_trip_start', 'alpha'), 'trip_end' => GETPOST('report_trip_end', 'alpha'),
			'soc_id' => GETPOSTINT('report_socid'), 'project_id' => GETPOSTINT('report_projectid'),
			'contact_id' => GETPOSTINT('report_contactid'), 'destination' => GETPOST('report_destination', 'alphanohtml')),
	), auvorechnungsimport_db_keeps_four_byte_chars(), array_keys($receiptFeeTypes['types']));
	$receiptRequestLines = AuvoRechnungsimportReviewRequest::fromPost($extracted)->lines;
	foreach (array_keys($receiptRequestLines) as $i) {
		if (GETPOSTISSET('line_fee_type_'.$i)) $receiptRequestLines[$i]['fk_c_type_fees'] = GETPOSTINT('line_fee_type_'.$i);
	}
	$receiptLines = $receiptResult['error'] === '' ? AuvoRechnungsimportExpenseReceiptService::applyLines($extracted, $receiptRequestLines, array_keys($receiptFeeTypes['types']), $receiptFeeTypes['default']) : array('error' => $receiptResult['error']);
	if ($receiptLines['error'] === '') {
		$receiptResult['data']['lines'] = $receiptLines['lines'];
		$object->extracted_data = auvorechnungsimport_encode_extracted($receiptResult['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($object->update($user) > 0) {
			if ($action === 'attachreport') {
				$reportChoice = $receiptResult['data']['expense_report_choice'];
				$attached = AuvoRechnungsimportExpenseReportService::attach($db, $user, $langs, $object, $receiptResult['data'], $reportChoice['report_id'], $reportChoice);
				// The receipt is saved either way; a refused report says why.
				if ($attached['error'] !== '') {
					setEventMessages($langs->trans('RecordSaved'), null, 'mesgs');
					setEventMessages($langs->trans($attached['error']), null, 'errors');
				} else {
					setEventMessages($langs->trans('AuvoRechnungsimportReportAttached'), null, 'mesgs');
				}
			} else {
				setEventMessages($langs->trans('RecordSaved'), null, 'mesgs');
			}
			header('Location: '.$_SERVER['PHP_SELF'].'?id='.(int) $object->id);
			exit;
		}
		setEventMessages($langs->trans('ErrorRecordNotSaved'), $object->errors, 'errors');
	} else {
		setEventMessages($langs->trans($receiptLines['error']), null, 'errors');
	}
}
if ($action === 'giveback' && $isReceipt) {
	auvorechnungsimport_check_token();
	$giveBackRefusal = AuvoRechnungsimportExpenseForwardService::giveBack($db, $object, $user);
	if ($giveBackRefusal === '') {
		setEventMessages($langs->trans('AuvoRechnungsimportGivenBack', $object->ref), null, 'mesgs');
		// A writer stays on the import, now an invoice again; the employee no longer sees it.
		header('Location: '.($user->hasRight('auvorechnungsimport', 'imports', 'write') ? $_SERVER['PHP_SELF'].'?id='.(int) $object->id : dol_buildpath('/auvorechnungsimport/auvorechnungsimport_list.php', 1).'?mode=expense'));
		exit;
	}
	setEventMessages($langs->trans($giveBackRefusal), null, 'errors');
}
$canForward = auvorechnungsimport_expense_enabled() && $user->hasRight('auvorechnungsimport', 'imports', 'write')
	&& (int) $object->fk_facture_fourn <= 0 && in_array((int) $object->status, AuvoRechnungsimportExpenseForwardService::FORWARDABLE_STATUSES, true);
$canGiveBack = $isReceipt && AuvoRechnungsimportExpenseForwardService::giveBackRefusal(auvorechnungsimport_expense_enabled(), $user->hasRight('auvorechnungsimport', 'imports', 'write'),
	$receiptOwnerId > 0 && $receiptOwnerId === (int) $user->id, AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE, (int) $object->status, (int) $object->fk_facture_fourn) === '';

$viewSupplier = auvorechnungsimport_supplier_details_from_fields($extracted);
// Our customer number is only offered as supplier code where the numbering module takes it (#24). A code the user
// entered and saved stays as it is.
$supplierCodeModule = auvorechnungsimport_supplier_code_module($db);
$supplierCodeAuto = auvorechnungsimport_supplier_code_is_auto($supplierCodeModule);
$customerNumberAtSupplier = trim((string) ($extracted['customer_number'] ?? ''));
if (!isset($extracted['supplier_code']) || trim((string) $extracted['supplier_code']) === $customerNumberAtSupplier) {
	$viewSupplier['code'] = $customerNoMode === 'supplier_code' ? auvorechnungsimport_supplier_code_prefill($supplierCodeModule, $db, $customerNumberAtSupplier, new Societe($db)) : '';
}
// After a refused create the posted values are shown again, else the saved ones, else the recognized number.
$viewSupplier['customer_no'] = $customerNoMode !== 'extrafield' ? '' : (GETPOSTISSET('supplier_value_customer_no') ? trim((string) GETPOST('supplier_value_customer_no', 'alphanohtml'))
	: (isset($extracted['supplier_customer_no']) ? (string) $extracted['supplier_customer_no'] : $customerNumberAtSupplier));
$viewCustomerNoAction = GETPOSTISSET('supplier_action_customer_no') ? (string) GETPOST('supplier_action_customer_no', 'aZ09') : (string) ($extracted['supplier_customer_no_action'] ?? '');
if (!in_array($viewCustomerNoAction, array('take', 'skip'), true)) $viewCustomerNoAction = '';
$viewSupplierMode = $reviewRequest ? $reviewRequest->supplierMode : (isset($_POST['supplier_mode']) ? GETPOST('supplier_mode', 'alpha') : (string) ($extracted['supplier_mode'] ?? ''));
if (!in_array($viewSupplierMode, array('existing', 'new'), true)) {
	$viewSupplierMode = $object->fk_soc > 0 ? 'existing' : (trim((string) ($viewSupplier['name'] ?? '')) !== '' ? 'new' : 'existing');
}
// A receipt shows the recognized supplier read only (its block is frozen, nothing is created from it), whatever the rights.
if (!$canCreateSupplierAndBank && !$isReceipt) $viewSupplierMode = 'existing';
$viewSupplierId = $reviewRequest ? $reviewRequest->supplierId : (isset($_POST['fk_soc']) ? GETPOSTINT('fk_soc') : (int) $object->fk_soc);
// Structured e-invoice: show the identifier-based supplier (one match fixed, several restricted, none = new).
$viewStructuredSupplier = auvorechnungsimport_structured_supplier_decision($structuredSupplierMatch, $viewSupplierId);
if ($viewStructuredSupplier['locked']) {
	$viewSupplierMode = $viewStructuredSupplier['mode'];
	$viewSupplierId = $viewStructuredSupplier['id'];
}
$hasStatusPanel = ((int) $object->status === ImportedInvoice::STATUS_IMPORTED && ((int) $object->fk_facture_fourn > 0 || $receiptReportId > 0))
	|| in_array((int) $object->status, array(ImportedInvoice::STATUS_QUEUED, ImportedInvoice::STATUS_PROCESSING, ImportedInvoice::STATUS_SPAM_REVIEW,
		ImportedInvoice::STATUS_SPAM_CONFIRMED, ImportedInvoice::STATUS_DUPLICATE, ImportedInvoice::STATUS_REJECTED), true);
$showReviewEditor = !$hasStatusPanel && ($isReceipt || $user->hasRight('auvorechnungsimport', 'imports', 'write'));
$reviewPaymentInput = array(
	'invoice_date' => $reviewRequest ? $reviewRequest->invoiceDate : (isset($_POST['invoice_date']) ? GETPOST('invoice_date', 'alpha') : null),
	'due_date' => $reviewRequest ? $reviewRequest->dueDate : (isset($_POST['due_date']) ? GETPOST('due_date', 'alpha') : null),
	'due_date_submitted' => $reviewRequest ? $reviewRequest->dueDateSubmitted : isset($_POST['due_date']),
	'condition_id' => $reviewRequest ? $reviewRequest->paymentConditionId : (isset($_POST['cond_reglement_id']) ? GETPOSTINT('cond_reglement_id') : null),
	'mode_id' => $reviewRequest ? $reviewRequest->paymentModeId : (isset($_POST['mode_reglement_id']) ? GETPOSTINT('mode_reglement_id') : null),
);
$reviewView = AuvoRechnungsimportReviewViewModel::build($db, $object, $extracted, array(
	'supplier_mode' => $viewSupplierMode,
	'supplier_id' => $viewSupplierId,
	'editor_enabled' => $showReviewEditor,
	'payment' => $reviewPaymentInput,
	'langs' => $langs,
	'duplicate_candidates' => $duplicateCandidates,
	'request' => $reviewRequest,
	'structured' => array('active' => $structuredState['active'], 'missing' => $structuredState['missing'], 'allow_save' => $structuredAllowSave, 'supplier' => $viewStructuredSupplier,
		'supplier_vat' => (string) ($structuredState['locked']['supplier']['vat'] ?? ''), 'supplier_tax_id' => (string) ($structuredState['locked']['supplier']['tax_id'] ?? '')),
	// Display only: a receipt shows the recognized supplier like the accounting sees it (frozen; its actions are refused).
	'can_create_supplier_bank' => $canCreateSupplierAndBank || $isReceipt,
	'can_fill_supplier_ids' => $canFillSupplierIds,
	// Why new suppliers/bank accounts cannot be created: the module setting is off, or the user lacks the right.
	'create_disabled_reason' => $canCreateSupplierAndBank || $isReceipt ? '' : (auvorechnungsimport_autocreate_supplier_enabled() ? 'right' : 'setting'),
	'tenant_country' => (string) ($mysoc->country_code ?? ''),
	'tenant_uses_vat' => getDolGlobalInt('FACTURE_TVAOPTION', 0) === 1,
	'tax_country_mismatch' => $langs->transnoentitiesnoconv('AuvoRechnungsimportErrTaxCountryMismatch'),
	'tenant_country_missing' => $langs->transnoentitiesnoconv('AuvoRechnungsimportErrTenantCountryMissing'),
	'supplier_name' => $viewSupplier['name'] ?? '',
));
$statusView = AuvoRechnungsimportInvoiceStatusViewModel::build($db, $object, isModEnabled('supplier_order'));

llxHeader('', $object->ref);

if ($action == 'forward' && $canForward) {
	$forwardQuestion = array(array(
		'type' => 'other',
		'name' => 'fk_user_expense',
		'label' => $langs->trans('AuvoRechnungsimportForwardEmployee'),
		'value' => $form->select_dolusers('', 'fk_user_expense', 1, null, 0, '', '', '0', 0, 0, '', 0, '', 'minwidth200'),
	));
	print $form->formconfirm($_SERVER['PHP_SELF'].'?id='.$object->id, $langs->trans('AuvoRechnungsimportForwardTitle'), $langs->trans('AuvoRechnungsimportForwardConfirm'), 'confirm_forward', $forwardQuestion, '', 0, 250, 500);
}
	if ($action == 'delete' && $canDeleteImport) {
	print $form->formconfirm($_SERVER['PHP_SELF'].'?id='.$object->id, $langs->trans('AuvoRechnungsimportDeleteTitle'), $langs->trans('AuvoRechnungsimportDeleteConfirm'), 'confirm_delete', '', '', 0);
}

// Back to the list this record belongs to (to review / imported / ...)
$backStatus = array(
	ImportedInvoice::STATUS_NEEDS_REVIEW => '1,3', ImportedInvoice::STATUS_MATCHED => '1,3',
	ImportedInvoice::STATUS_QUEUED => '4,0', ImportedInvoice::STATUS_PROCESSING => '4,0',
	ImportedInvoice::STATUS_SPAM_REVIEW => '5',
	ImportedInvoice::STATUS_DUPLICATE => '6,7', ImportedInvoice::STATUS_SPAM_CONFIRMED => '6,7', ImportedInvoice::STATUS_REJECTED => '8',
	ImportedInvoice::STATUS_ERROR => '9', ImportedInvoice::STATUS_IMPORTED => '2',
);
$backUrl = dol_buildpath('/auvorechnungsimport/auvorechnungsimport_list.php', 1).(isset($backStatus[(int) $object->status]) ? '?search_status='.$backStatus[(int) $object->status] : '');
$backLink = '<a href="'.dol_escape_htmltag($backUrl).'">'.img_picto('', 'back', 'class="paddingrightonly"').$langs->trans('BackToList').'</a>';
if ($isReceipt) $backLink = '<a href="'.dol_buildpath('/auvorechnungsimport/auvorechnungsimport_list.php', 1).'?mode=expense">'.img_picto('', 'back', 'class="paddingrightonly"').$langs->trans('AuvoRechnungsimportMenuMyReceipts').'</a>';


$morehtmlright = '';
if ($canReprocessReceipt) $morehtmlright .= auvorechnungsimport_post_action_button($_SERVER['PHP_SELF'].'?id='.(int) $object->id, 'reprocess', $langs->trans('AuvoRechnungsimportReprocessBtn'), 'butAction', array(), $langs->trans('AuvoRechnungsimportReceiptReprocessPrompt'));
if ($user->hasRight('auvorechnungsimport', 'imports', 'write') && !$isReceipt) {
	if ((int) $object->status === ImportedInvoice::STATUS_SPAM_REVIEW) {
		$morehtmlright .= auvorechnungsimport_post_action_button($_SERVER['PHP_SELF'].'?id='.(int) $object->id, 'confirmspam', $langs->trans('AuvoRechnungsimportConfirmSpam'), 'butAction', array(), $langs->trans('AuvoRechnungsimportConfirmSpamPrompt'));
		$morehtmlright .= auvorechnungsimport_post_action_button($_SERVER['PHP_SELF'].'?id='.(int) $object->id, 'releasespam', $langs->trans('AuvoRechnungsimportSpamRelease'), 'butAction', array(), $langs->trans('AuvoRechnungsimportSpamReleaseConfirm'));
	} elseif (!in_array((int) $object->status, array(ImportedInvoice::STATUS_IMPORTED, ImportedInvoice::STATUS_DUPLICATE, ImportedInvoice::STATUS_SPAM_CONFIRMED, ImportedInvoice::STATUS_REJECTED), true)) {
		$morehtmlright .= auvorechnungsimport_post_action_button($_SERVER['PHP_SELF'].'?id='.(int) $object->id, 'reprocess', $langs->trans('AuvoRechnungsimportReprocessBtn'), 'butAction');
	}
	foreach ($duplicateCandidates as $duplicateCandidate) {
		$duplicateRef = dol_escape_htmltag($duplicateCandidate['ref']);
		$duplicateLabel = $langs->trans('AuvoRechnungsimportConfirmDuplicate').' ('.$duplicateRef.')';
		$duplicatePrompt = $langs->trans('AuvoRechnungsimportConfirmDuplicatePrompt', $duplicateRef);
		$morehtmlright .= auvorechnungsimport_post_action_button($_SERVER['PHP_SELF'].'?id='.(int) $object->id, 'confirmduplicate', $duplicateLabel, 'butAction', array('duplicate_id' => (int) $duplicateCandidate['id']), $duplicatePrompt);
	}
	if (in_array((int) $object->status, array(ImportedInvoice::STATUS_SPAM_REVIEW, ImportedInvoice::STATUS_NEEDS_REVIEW, ImportedInvoice::STATUS_MATCHED, ImportedInvoice::STATUS_ERROR), true)) {
		$morehtmlright .= auvorechnungsimport_post_action_button($_SERVER['PHP_SELF'].'?id='.(int) $object->id, 'reject', $langs->trans('AuvoRechnungsimportReject'), 'butAction', array(), $langs->trans('AuvoRechnungsimportRejectPrompt'));
	}
	if ($canForward) $morehtmlright .= dolGetButtonAction('', $langs->trans('AuvoRechnungsimportForwardBtn'), 'default', $_SERVER['PHP_SELF'].'?id='.$object->id.'&action=forward&token='.newToken(), '', 1);
	if ($canDeleteImport) $morehtmlright .= dolGetButtonAction('', $langs->trans('Delete'), 'delete', $_SERVER['PHP_SELF'].'?id='.$object->id.'&action=delete', '', 1);
}
// A receipt: forward on to another employee and delete for import writers, give back also for its employee.
if ($isReceipt && $canForward) $morehtmlright .= dolGetButtonAction('', $langs->trans('AuvoRechnungsimportForwardBtn'), 'default', $_SERVER['PHP_SELF'].'?id='.$object->id.'&action=forward&token='.newToken(), '', 1);
if ($canGiveBack) $morehtmlright .= auvorechnungsimport_post_action_button($_SERVER['PHP_SELF'].'?id='.(int) $object->id, 'giveback', $langs->trans('AuvoRechnungsimportGiveBackBtn'), 'butAction', array(), $langs->trans('AuvoRechnungsimportGiveBackConfirm'));
if ($isReceipt && $canDeleteImport && $user->hasRight('auvorechnungsimport', 'imports', 'write')) $morehtmlright .= dolGetButtonAction('', $langs->trans('Delete'), 'delete', $_SERVER['PHP_SELF'].'?id='.$object->id.'&action=delete', '', 1);
$isSpamReview = (int) $object->status === ImportedInvoice::STATUS_SPAM_REVIEW;
$nextId = ($isReceipt || (int) $object->status === ImportedInvoice::STATUS_REJECTED) ? 0 : auvorechnungsimport_next_to_review($db, $object->id, $isSpamReview);
if ($nextId) {
	$morehtmlright .= dolGetButtonAction('', $langs->trans('AuvoRechnungsimportNextBtn'), 'default', $_SERVER['PHP_SELF'].'?id='.$nextId, '', 1);
}

// Keep repeated review UI panels in templates so the card entry point stays navigable.
require __DIR__.'/tpl/card.toolbar.php';
require __DIR__.'/tpl/card.banner.php';
require __DIR__.'/tpl/card.viewer.php';
print '<div class="div-table-responsive-no-min">';
require __DIR__.'/tpl/card.status.php';
if ($isReceipt) {
	// The employee's fields of the receipt, on top of the review form; saved with the lines by savereceipt.
	$changedFields = AuvoRechnungsimportExpenseReceiptService::changedFields($extracted);
	$canEdit = AuvoRechnungsimportExpenseReceiptService::canEdit(AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE, auvorechnungsimport_import_expense_owner($db, $object->id), (int) $user->id, (int) $object->status);
	// Without the review form (queued, imported, ...) the fields are shown on their own, read only.
	if (empty($showReviewEditor)) {
		$canEdit = false;
		require __DIR__.'/tpl/receipt.fields.php';
	}
}
if (!empty($showReviewEditor)) {
	// A receipt shows its title below its own blocks (expense report, receipt fields), inside the form.
	if (!$isReceipt) print load_fiche_titre($langs->trans('AuvoRechnungsimportReviewTitle'), '', 'supplier_invoice');
	if (!empty($extracted['is_credit_note'])) {
		print '<div class="info">'.$langs->trans('AuvoRechnungsimportCreditNoteInfo').'</div>';
	}
	require __DIR__.'/tpl/card.hints.php';
	$previewSupplier = $reviewView->supplierPreview;
	$previewSupplierGuard = $reviewView->selfSupplierGuard;
	$detectedOwnCompany = !empty($previewSupplierGuard['detected']);
	$previewOverrideMatches = !empty($previewSupplierGuard['override_matches']);
	$previewOverridePending = !empty($previewSupplierGuard['override_pending']);
	$selfSupplierBlocked = !empty($previewSupplierGuard['blocked']);
	$ownCompanyNames = array((string) getDolGlobalString('MAIN_INFO_SOCIETE_NOM'));
	if (is_object($mysoc) && !empty($mysoc->name)) $ownCompanyNames[] = (string) $mysoc->name;
	foreach (auvorechnungsimport_own_company_aliases() as $ownAlias) $ownCompanyNames[] = $ownAlias;
	$ownCompanyNames = array_values(array_unique(array_filter($ownCompanyNames, 'strlen')));
	$ownCompanyNamesJson = json_encode($ownCompanyNames, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
	$ownCompanyGuardClass = $selfSupplierBlocked ? 'error' : 'warning';
	$ownCompanyGuardMessage = $selfSupplierBlocked ? $langs->trans('AuvoRechnungsimportOwnCompanyGuardBlocked') : $langs->trans('AuvoRechnungsimportOwnCompanySupplierOverrideWarning');
	if ($selfSupplierBlocked && $structuredState['active']) {
		// A structured e-invoice cannot be changed in the form, so the whole message is built here (the script leaves it alone).
		$guardCauses = $previewSupplierGuard['causes'] ?? array();
		$causeTexts = array();
		if (!empty($guardCauses['name'])) $causeTexts[] = $langs->trans('AuvoRechnungsimportOwnCompanyCauseName');
		if (!empty($guardCauses['vat'])) $causeTexts[] = $langs->trans('AuvoRechnungsimportOwnCompanyCauseVat');
		if (!empty($guardCauses['tax_id'])) $causeTexts[] = $langs->trans('AuvoRechnungsimportOwnCompanyCauseTaxId');
		if (!$causeTexts && !empty($guardCauses['selected'])) $causeTexts[] = $langs->trans('AuvoRechnungsimportOwnCompanyCauseSelectedStructured');
		$causeTexts[] = $langs->trans($canDeleteImport ? 'AuvoRechnungsimportOwnCompanyCauseStructuredDelete' : 'AuvoRechnungsimportOwnCompanyCauseStructured');
		$ownCompanyGuardMessage .= ' '.implode(' ', $causeTexts);
	}
	$ownCompanyGuardVisible = $selfSupplierBlocked || $detectedOwnCompany;
	print '<span id="auvorechnungsimport-own-company-guard-config" class="hideobject" data-own-names="'.dol_escape_htmltag($ownCompanyNamesJson).'" data-own-vat="'.dol_escape_htmltag(auvorechnungsimport_normalize_vat(getDolGlobalString('MAIN_INFO_TVAINTRA'))).'" data-own-tax-id="'.dol_escape_htmltag(auvorechnungsimport_normalize_vat(str_replace('/', '', getDolGlobalString('MAIN_INFO_SIREN') !== '' ? getDolGlobalString('MAIN_INFO_SIREN') : (is_object($mysoc) ? (string) ($mysoc->idprof1 ?? '') : '')))).'" data-selected-own="'.(!empty($previewSupplierGuard['selected']) ? '1' : '0').'" data-saved-override="'.dol_escape_htmltag((string) ($extracted['own_company_override_name'] ?? '')).'" data-cause-selected="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportOwnCompanyCauseSelected')).'" data-cause-name="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportOwnCompanyCauseName')).'" data-cause-vat="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportOwnCompanyCauseVat')).'" data-cause-tax-id="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportOwnCompanyCauseTaxId')).'" data-structured="'.($structuredState['active'] ? '1' : '0').'" data-cause-structured="'.dol_escape_htmltag($langs->transnoentitiesnoconv($canDeleteImport ? 'AuvoRechnungsimportOwnCompanyCauseStructuredDelete' : 'AuvoRechnungsimportOwnCompanyCauseStructured')).'" data-blocked-text="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportOwnCompanyGuardBlocked')).'" data-warning-text="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportOwnCompanySupplierOverrideWarning')).'"></span>';
	print '<div id="auvorechnungsimport-own-company-guard" class="'.$ownCompanyGuardClass.'"'.($ownCompanyGuardVisible ? '' : ' style="display:none"').'><span id="auvorechnungsimport-own-company-error-icon"'.($selfSupplierBlocked ? '' : ' style="display:none"').'>'.img_error().' </span><span id="auvorechnungsimport-own-company-warning-icon"'.($selfSupplierBlocked ? ' style="display:none"' : '').'>'.img_warning().' </span><span id="auvorechnungsimport-own-company-guard-message">'.dol_escape_htmltag($ownCompanyGuardMessage).'</span>';
	print ' <a href="#" id="auvorechnungsimport-own-company-override-link"'.($selfSupplierBlocked && !$structuredState['active'] ? '' : ' hidden')
			.' data-title="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportOwnCompanyOverrideTitle')).'"'
			.' data-instructions="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportOwnCompanyOverrideInstructions')).'"'
			.' data-detected-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportOwnCompanyOverrideDetectedName')).'"'
			.' data-detected-name="'.dol_escape_htmltag((string) ($extracted['supplier_name_detected'] ?? $extracted['supplier_name'] ?? $previewSupplier['name'])).'"'
			.' data-placeholder="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportOwnCompanyOverridePlaceholder')).'"'
			.' data-name-required="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportOwnCompanyOverrideNameRequired')).'"'
			.' data-save-unavailable="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportOwnCompanyOverrideSaveUnavailable')).'"'
			.' data-cancel="'.dol_escape_htmltag($langs->transnoentitiesnoconv('Cancel')).'"'
			.' data-confirm="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportOwnCompanyOverrideConfirm')).'">'
			.$langs->trans('AuvoRechnungsimportOwnCompanyOverrideLink').'</a></div>';
	if ($previewOverrideMatches) {
		print '<div class="warning">'.img_warning().' '.$langs->trans('AuvoRechnungsimportOwnCompanyOverrideSaved').'</div>';
	}
	// Structured e-invoice: say why fields are read-only, and list missing mandatory values with their EN 16931 term.
	if (!empty($reviewView->structured['incomplete'])) {
		$missingTexts = array();
		foreach ($reviewView->structured['missing'] as $entry) {
			$text = $langs->transnoentitiesnoconv('AuvoRechnungsimportEinvoiceField_'.$entry['key']);
			if (isset($entry['line'])) $text = $langs->transnoentitiesnoconv('AuvoRechnungsimportLineNumber', (int) $entry['line'] + 1).': '.$text;
			if ($entry['bt'] !== '') $text .= ' ('.$entry['bt'].')';
			$missingTexts[] = dol_escape_htmltag($text);
		}
		print '<div class="error">'.img_error().' '.$langs->trans('AuvoRechnungsimportEinvoiceIncomplete')
			.'<ul class="auvorechnungsimport-einvoice-missing"><li>'.implode('</li><li>', $missingTexts).'</li></ul>'
			.$langs->trans(!empty($reviewView->structured['allow_save']) ? 'AuvoRechnungsimportEinvoiceIncompleteSaveAllowed' : 'AuvoRechnungsimportEinvoiceIncompleteRejectOnly').'</div>';
	} elseif (!empty($reviewView->structured['active']) && !$structuredSelfBlocked) {
		print '<div class="info small">'.$langs->trans('AuvoRechnungsimportEinvoiceLocked').'</div>';
	}
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.$object->id.'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	// Expense report of the receipt (#29), in the receipt block: an open draft of the employee or a new one; taken with "attachreport".
	// Enter in a field saves (the first submit button of a form is its default), it does not take the receipt.
	if ($isReceipt && $canEdit) print '<button type="submit" name="action" value="savereceipt" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px"></button>';
	$receiptReportShown = $isReceipt && $canEdit && AuvoRechnungsimportExpenseReportService::refusal($user) === '';
	if ($isReceipt) {
		require __DIR__.'/tpl/receipt.fields.php';
		print load_fiche_titre($langs->trans('AuvoRechnungsimportReceiptReviewTitle'), '', 'supplier_invoice');
	}
	// Own-company e-invoice: every field is shown read-only (disabled fieldset), nothing can be submitted.
	// A receipt: header, supplier and bank read only; its lines only for the employee who may edit it.
	if ($structuredSelfBlocked || $isReceipt) print '<fieldset disabled class="auvorechnungsimport-frozen">';
	$overrideFieldValue = (string) ($previewSupplierGuard['override_field_value'] ?? '');
	print '<input type="hidden" id="supplier_self_guard_override_name" name="supplier_self_guard_override_name" value="'.dol_escape_htmltag($overrideFieldValue).'">';
	$overridePendingStyle = $previewOverridePending ? '' : 'display:none';
	$overridePendingText = $previewOverridePending ? $langs->trans('AuvoRechnungsimportOwnCompanyOverridePendingSave') : '';
	print '<div id="auvorechnungsimport-own-company-override-status" class="warning small" style="'.$overridePendingStyle.'">'.dol_escape_htmltag($overridePendingText).'</div>';
	print '<input type="hidden" name="line_count" id="auvorechnungsimport-line-count" value="'.max(1, count($extracted['lines'] ?? array())).'">';
	print '<table class="border centpercent">';
	// A receipt starts with the supplier data: the invoice header (supplier mode, reference, payment) is not the
	// employee's; rendered hidden, as the review script reads its fields.
	if ($isReceipt) print '<tbody hidden>';
	require __DIR__.'/tpl/card.invoice.php';
	if ($isReceipt) print '</tbody>';
	require __DIR__.'/tpl/card.supplier.php';

	if (!empty($extracted['is_credit_note'])) {
		require __DIR__.'/tpl/card.creditnote.php';
	}

	print '</table>';
	if ($isReceipt && $canEdit && !$structuredSelfBlocked) print '</fieldset>';

	// A receipt is entered in gross prices, as printed on it.
	if ($isReceipt) $reviewView->lines = AuvoRechnungsimportExpenseReceiptService::grossLines($reviewView->lines);
	require __DIR__.'/tpl/card.lines.php';
	// Supplier invoice checks (tax country, supplier and bank fields) do not apply to a receipt: no blocks for them.
	if (!$isReceipt) {
		print '<div id="auvorechnungsimport-tax-country-error" class="error small" style="display:none"></div>';
		print '<div id="auvorechnungsimport-required-fields" class="warning small" style="display:none"></div>';
	}
	print '<div class="center marginbottomonly">';
	// Incomplete e-invoice: no creation; saving only if the admin setting allows it (enforced server-side as well).
	$structuredBlocksCreate = !empty($reviewView->structured['incomplete']) || !empty($reviewView->structured['supplier']['ambiguous']) || $structuredSelfBlocked || $isReceipt;
	$structuredBlocksSave = $structuredSelfBlocked || $isReceipt || ($structuredBlocksCreate && empty($reviewView->structured['allow_save']));
	if ($isReceipt && $canEdit) print '<button type="submit" name="action" value="savereceipt" class="button button-save">'.$langs->trans('Save').'</button>';
	// Saves the receipt first, then takes it into the expense report chosen on top (only where that section is shown).
	if (!empty($receiptReportShown)) print '<button type="submit" name="action" value="attachreport" class="button">'.$langs->trans('AuvoRechnungsimportReportAttachBtn').'</button>';
	if (!$structuredBlocksSave) print '<button type="submit" name="action" value="savereview" class="button auvorechnungsimport-save-review">'.$langs->trans('AuvoRechnungsimportSaveReview').'</button>';
	if ($canCreateSupplierInvoice && !$structuredBlocksCreate) {
		// Keep the dialog's translated labels together as one safely encoded payload (shared by the draft and the validate button).
		$releaseConfirm = array(
			'confirmTitle' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmTitle'),
			'confirmCurrency' => $extracted['currency'] ?? 'EUR',
			'confirmIntro' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmIntro'),
			'confirmSupplier' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmSupplier'),
			'confirmReference' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmReference'),
			'confirmDate' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmDate'),
			'confirmDueDate' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmDueDate'),
			'confirmIban' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmIban'),
			'confirmDetected' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmDetected'),
			'confirmLinesTotal' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmLinesTotal'),
			'confirmLinesCount' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmLinesCount'),
			'confirmEffects' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmEffects'),
			'confirmSupplierCreate' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmSupplierCreate'),
			'confirmSupplierUpdate' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmSupplierUpdate'),
			'confirmSupplierPromotion' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmSupplierPromotion', '%s'),
			'confirmBankCreate' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmBankCreate'),
			'confirmBankCreateDefault' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmBankCreateDefault'),
			'confirmBankUpdate' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmBankUpdate'),
			'confirmPriceUpdate' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmPriceUpdate'),
			'confirmOrder' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmOrder'),
			'confirmInvoiceValidate' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmInvoiceValidate'),
			'confirmTitleDraft' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmTitleDraft'),
			'confirmInvoiceDraft' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmInvoiceDraft'),
			'confirmProductCreate' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmProductCreate', '%s'),
			'confirmProductAutoRef' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmProductAutoRef'),
			'confirmWarnings' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmWarnings'),
			'confirmCancel' => $langs->transnoentitiesnoconv('Cancel'),
			'confirmColumnField' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmColumnField'),
			'confirmColumnOld' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmColumnOld'),
			'confirmColumnNew' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmColumnNew'),
			'confirmContinue' => $langs->transnoentitiesnoconv('AuvoRechnungsimportReleaseConfirmContinue'),
		);
		$releaseConfirmJson = json_encode($releaseConfirm, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
	}
	if ($canCreateSupplierInvoice && !$structuredBlocksCreate) print '<button type="submit" name="action" id="auvorechnungsimport-create-invoice" value="createinvoice" class="button auvorechnungsimport-create-invoice" data-confirm="'.dol_escape_htmltag($releaseConfirmJson).'">'.$langs->trans('AuvoRechnungsimportCreateInvoiceBtn').'</button>';
	if ($allowValidateInvoiceButton && $canValidateSupplierInvoice && empty($extracted['is_credit_note']) && !$structuredBlocksCreate) {
		print ' <button type="submit" name="action" id="auvorechnungsimport-create-invoice-validate" value="createinvoice_validate" class="butAction button auvorechnungsimport-validate-invoice"'
			.' data-confirm="'.dol_escape_htmltag($releaseConfirmJson).'">'
			.$langs->trans('AuvoRechnungsimportCreateInvoiceAndValidateBtn').'</button>';
	}
	print '</div>';
	if ($structuredSelfBlocked || ($isReceipt && !$canEdit)) print '</fieldset>';
	print '</form>';
}
print '</div></main></div></div>';
$reviewJsPath = __DIR__.'/js/auvorechnungsimport_review.js';
$reviewJsVersion = is_file($reviewJsPath) ? filemtime($reviewJsPath) : 1;
	print '<script src="'.dol_buildpath('/auvorechnungsimport/js/auvorechnungsimport_review.js', 1).'?v='.(int) $reviewJsVersion.'"></script>';

llxFooter();
