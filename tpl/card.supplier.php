<?php
/* Supplier and bank review controls; variables are prepared by the card controller. */
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/* $newSupplier and $supplierModeForForm are set by card.invoice.php, which is included first. */
/** @var Form $form */
/** @var Translate $langs */
/** @var array<string,string> $newSupplier */
/** @var AuvoRechnungsimportReviewViewModel $reviewView */
/** @var string $supplierModeForForm */
	$supplierCurrentValues = $reviewView->supplier;
	print '<tr id="auvorechnungsimport-new-supplier-row"><td colspan="2"><div class="marginbottomonly">';
	print load_fiche_titre($langs->trans('AuvoRechnungsimportSupplierCreateDetails'), '', 'company');
	if ($supplierModeForForm === 'new') {
		print '<div class="warning">'.$langs->trans('AuvoRechnungsimportNewSupplierWillCreate', $newSupplier['name'], $newSupplier['vat'] !== '' ? ' ('.$langs->trans('VAT').' '.$newSupplier['vat'].')' : '').'</div>';
	} elseif ($supplierModeForForm === 'existing') {
		print '<div class="opacitymedium small">'.$langs->trans('AuvoRechnungsimportExistingSupplierDetailsNote').'</div>';
	}
	print '<table class="border centpercent auvorechnungsimport-review-data-table"><colgroup><col class="auvorechnungsimport-col-field"><col class="auvorechnungsimport-col-current"><col class="auvorechnungsimport-col-recognized"><col class="auvorechnungsimport-col-action"></colgroup><tr class="liste_titre"><td>'.$langs->trans('AuvoRechnungsimportField').'</td><td>'.$langs->trans('AuvoRechnungsimportCurrentValue').'</td><td>'.$langs->trans('AuvoRechnungsimportRecognizedValue').'</td><td>'.$langs->trans('Action').'</td></tr>';
		$supplierCreateRows = array(
			'Name' => 'name',
			'VAT' => 'vat',
			'AuvoRechnungsimportSupplierTaxId' => 'tax_id',
			'Address' => 'address',
			'Zip' => 'zip',
			'Town' => 'town',
			'Email' => 'email',
			'Phone' => 'phone',
			'Country' => 'country',
		);
		foreach ($supplierCreateRows as $labelKey => $field) {
			$postName = 'supplier_value_'.$field;
			$postedSupplierValues = $reviewView->form['supplier_values'] ?? array();
			$value = array_key_exists($field, $postedSupplierValues) ? (string) $postedSupplierValues[$field] : (string) ($newSupplier[$field] ?? '');
			$actionName = 'supplier_action_'.$field;
			$currentValue = (string) ($supplierCurrentValues[$field] ?? '');
			$normalizedCurrent = AuvoRechnungsimportFieldComparisonService::normalize($currentValue);
			$normalizedRecognized = AuvoRechnungsimportFieldComparisonService::normalize($value);
		$requiredSupplierField = in_array($field, array('name', 'country', 'address', 'zip', 'town'), true);
			$onlyNonEmptyChoice = AuvoRechnungsimportFieldComparisonService::requiresNonEmptyChoice($currentValue, $value, $requiredSupplierField);
			$hasConflict = AuvoRechnungsimportFieldComparisonService::isConflict($currentValue, $value, $supplierModeForForm === 'existing', $requiredSupplierField);
			$postedAction = (string) ($reviewView->form['supplier_actions'][$field] ?? '');
			$hasExplicitAction = in_array($postedAction, array('take', 'skip'), true);
		$fieldAction = in_array($postedAction, array('take', 'skip'), true) ? $postedAction : ($hasConflict ? '' : ($requiredSupplierField && $normalizedCurrent === '' ? 'take' : ($normalizedCurrent === '' && $normalizedRecognized !== '' ? 'take' : 'skip')));
		if ($onlyNonEmptyChoice) $fieldAction = $normalizedCurrent === '' ? 'take' : 'skip';
		$hideAction = $onlyNonEmptyChoice || ($supplierModeForForm === 'existing' && $normalizedCurrent === $normalizedRecognized);
		// E-invoice without matching partner: its VAT ID / tax number may fill an empty field of the chosen partner, but never
		// replaces a different value (the invoice gets a note instead). Without the right to change partners nothing is taken over.
		$identifierGuard = !empty($reviewView->structured['supplier']['unmatched']) && in_array($field, array('vat', 'tax_id'), true);
		$takeAllowed = $reviewView->canCreateSupplierBank || ($identifierGuard && $reviewView->canFillSupplierIds);
		$identifierConflict = $identifierGuard && $supplierModeForForm === 'existing' && auvorechnungsimport_supplier_identifier_rule($field, $currentValue, $value) === 'conflict';
		if ($supplierModeForForm === 'existing' && (!$takeAllowed || $identifierConflict)) {
			$fieldAction = 'skip';
			$hideAction = true;
			$hasConflict = false;
			$hasExplicitAction = false;
		}
		$ownCauseClass = !empty($reviewView->structured['active']) && !empty($reviewView->selfSupplierGuard['causes'][$field]) ? ' class="auvorechnungsimport-own-company-cause"' : '';
		print '<tr'.$ownCauseClass.' data-take-allowed="'.($takeAllowed ? '1' : '0').'"'.($identifierGuard ? ' data-identifier-guard="'.dol_escape_htmltag($field).'"' : '').' data-compare-row data-compare-field="supplier:'.dol_escape_htmltag($field).'"><td class="titlefield">'.$langs->trans($labelKey).(in_array($field, array('name', 'country', 'address', 'zip', 'town'), true) ? ' *' : '').'</td><td class="opacitymedium" data-supplier-current-field="'.dol_escape_htmltag($field).'">'.dol_escape_htmltag($currentValue).'</td>';
			// Structured e-invoice: recognized seller values are read-only (take/skip stays selectable); missing ones are red.
			$structuredLockedField = !empty($reviewView->structured['active']) && in_array($field, AUVORECHNUNGSIMPORT_STRUCTURED_SUPPLIER_FIELDS, true);
			$structuredMissingField = $structuredLockedField && isset($reviewView->structured['missing_fields']['supplier_'.$field]);
			print '<td'.($structuredLockedField ? ' class="auvorechnungsimport-locked'.($structuredMissingField ? ' auvorechnungsimport-structured-missing' : '').'"' : '').'>';
			$lockAttr = $structuredLockedField ? ' readonly aria-readonly="true"' : '';
			if ($field === 'country' && $structuredLockedField) {
				// A select cannot be readonly: show the ISO code as a readonly input with the same name.
				print '<input type="text" name="'.dol_escape_htmltag($postName).'" value="'.dol_escape_htmltag($value).'" class="minwidth200"'.$lockAttr.'>';
			} elseif ($field === 'country') {
				$countryRequired = 'required="required"';
				print $form->select_country($value, $postName, $countryRequired, 0, 'minwidth200', 'code2', 1, 0, 0, array(), 1);
			} else {
				$limitKey = array('name' => 'supplier_name', 'vat' => 'supplier_vat', 'tax_id' => 'supplier_tax_id', 'address' => 'supplier_address', 'zip' => 'supplier_zip', 'town' => 'supplier_town', 'email' => 'supplier_email', 'phone' => 'supplier_phone');
				$inputHtml = '<input type="text" name="'.dol_escape_htmltag($postName).'" value="'.dol_escape_htmltag($value).'" class="minwidth200"'.AuvoRechnungsimportFieldLimits::maxlengthAttribute($reviewView->fieldLimits, $limitKey[$field]).($field === 'name' ? ' id="auvorechnungsimport-supplier-name"' : '').$lockAttr.'>';
				if ($field === 'vat') print $inputHtml.'<span id="auvorechnungsimport-vat-id-live-status" class="auvorechnungsimport-live-validation" aria-live="polite"></span>';
				else print $inputHtml;
			}
			print '</td><td><select name="'.dol_escape_htmltag($actionName).'" data-compare-action'.($hideAction ? ' hidden' : '').($hasExplicitAction ? ' data-user-selected="1"' : '').($hasConflict ? ' data-requires-choice="1"' : '').'><option value=""'.($fieldAction === '' ? ' selected' : '').'>'.$langs->trans('AuvoRechnungsimportChooseAction').'</option><option value="take"'.($fieldAction === 'take' ? ' selected' : '').'>'.$langs->trans('AuvoRechnungsimportTakeOnCreate').'</option><option value="skip"'.($fieldAction === 'skip' ? ' selected' : '').'>'.$langs->trans('AuvoRechnungsimportKeepBlank').'</option></select>';
			if ($identifierGuard) print '<div class="auvorechnungsimport-identifier-conflict warning small"'.($identifierConflict ? '' : ' hidden').'>'.$langs->trans('AuvoRechnungsimportIdentifierConflict').'</div>';
			print '</td></tr>';
		}
		// Our customer number at the supplier (BT-46) for the module's extrafield (#24): set on a new supplier, offered to an
		// existing one that has none yet; a different stored number is kept unless the user chooses to take the new one.
		if (($customerNoMode ?? '') === 'extrafield') {
			$customerNoCurrent = (string) ($supplierCurrentValues['customer_no'] ?? '');
			$customerNoValue = (string) ($newSupplier['customer_no'] ?? '');
			$customerNoTakeAllowed = $reviewView->canCreateSupplierBank || $reviewView->canFillSupplierIds;
			$customerNoAction = in_array($viewCustomerNoAction ?? '', array('take', 'skip'), true) ? $viewCustomerNoAction : auvorechnungsimport_customer_no_default_action($customerNoCurrent, $customerNoValue);
			$customerNoSame = AuvoRechnungsimportFieldComparisonService::normalize($customerNoCurrent) === AuvoRechnungsimportFieldComparisonService::normalize($customerNoValue);
			$customerNoConflict = $supplierModeForForm === 'existing' && !$customerNoSame && trim($customerNoCurrent) !== '' && $customerNoTakeAllowed;
			$customerNoHideAction = ($supplierModeForForm === 'existing' && ($customerNoSame || !$customerNoTakeAllowed)) || ($supplierModeForForm !== 'existing' && trim($customerNoValue) === '');
			if ($supplierModeForForm === 'existing' && !$customerNoTakeAllowed) $customerNoAction = 'skip';
			if ($customerNoConflict && !in_array($viewCustomerNoAction ?? '', array('take', 'skip'), true)) $customerNoAction = '';
			print '<tr data-take-allowed="'.($customerNoTakeAllowed ? '1' : '0').'" data-compare-row data-compare-field="supplier:customer_no"><td class="titlefield">'.$langs->trans('AuvoRechnungsimportEfCustomerNo').'</td>';
			print '<td class="opacitymedium" data-supplier-current-field="customer_no">'.dol_escape_htmltag($customerNoCurrent).'</td>';
			print '<td><input type="text" name="supplier_value_customer_no" value="'.dol_escape_htmltag($customerNoValue).'" class="minwidth200" maxlength="64"></td>';
			print '<td><select name="supplier_action_customer_no" data-compare-action'.($customerNoHideAction ? ' hidden' : '').(isset($viewCustomerNoAction) && $viewCustomerNoAction !== '' ? ' data-user-selected="1"' : '').($customerNoConflict ? ' data-requires-choice="1"' : '').'><option value=""'.($customerNoAction === '' ? ' selected' : '').'>'.$langs->trans('AuvoRechnungsimportChooseAction').'</option><option value="take"'.($customerNoAction === 'take' ? ' selected' : '').'>'.$langs->trans('AuvoRechnungsimportTakeOnCreate').'</option><option value="skip"'.($customerNoAction === 'skip' ? ' selected' : '').'>'.$langs->trans('AuvoRechnungsimportKeepBlank').'</option></select></td></tr>';
		}
		// Supplier code (Lieferantennummer) for a new supplier: prefilled with our customer number
		// at the supplier (BT-46 or "Kunden-Nr." in the text); required when the numbering
		// module does not generate codes and MAIN_COMPANY_CODE_ALWAYS_REQUIRED is set.
		// The row is always there and shown or hidden with the supplier mode radio (it used to be missing after switching to "new").
		{
			$codeValue = isset($_POST['supplier_code']) ? (string) GETPOST('supplier_code', 'alphanohtml') : (string) ($newSupplier['code'] ?? '');
			print '<tr id="auvorechnungsimport-supplier-code-row"'.($supplierModeForForm === 'existing' ? ' style="display:none"' : '').'><td class="titlefield">'.$langs->trans('SupplierCode').(getDolGlobalString('MAIN_COMPANY_CODE_ALWAYS_REQUIRED') ? ' *' : '').'</td><td class="opacitymedium small">'.$langs->trans(!empty($supplierCodeAuto) ? 'AuvoRechnungsimportSupplierCodeAuto' : (($customerNoMode ?? '') === 'supplier_code' ? 'AuvoRechnungsimportSupplierCodeHelp' : 'AuvoRechnungsimportSupplierCodeHelpPlain')).'</td>';
			print '<td><input type="text" name="supplier_code" value="'.dol_escape_htmltag($codeValue).'" class="minwidth200" maxlength="24"></td><td></td></tr>';
		}
		print '</table></div></td></tr>';
	// Seller contact of the e-invoice (BG-6): the person who wrote it, kept as a contact
	// of the supplier instead of overwriting the company's e-mail and phone.
	$sellerContact = is_array($extracted['supplier_contact'] ?? null) ? $extracted['supplier_contact'] : array();
	if (($sellerContact['name'] ?? '') !== '' || ($sellerContact['email'] ?? '') !== '') {
		$contactParts = array_filter(array(dol_escape_htmltag($sellerContact['name'] ?? ''), dol_escape_htmltag($sellerContact['email'] ?? ''), dol_escape_htmltag($sellerContact['phone'] ?? '')), 'strlen');
		$existingContactId = ($supplierModeForForm === 'existing' && $reviewView->supplierObject) ? auvorechnungsimport_find_supplier_contact($db, (int) $reviewView->supplierObject->id, $sellerContact) : 0;
		$canCreateContact = $user->hasRight('societe', 'contact', 'creer');
		print '<tr id="auvorechnungsimport-seller-contact-row"><td class="titlefield">'.$langs->trans('AuvoRechnungsimportSellerContact').'</td><td>';
		print img_picto('', 'contact', 'class="pictofixedwidth"').implode(' · ', $contactParts).'<br>';
		if ($existingContactId > 0) {
			require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
			$existingContact = new Contact($db);
			$existingContact->fetch($existingContactId);
			$note = $langs->trans('AuvoRechnungsimportSellerContactExists', $existingContact->getNomUrl(1));
		} else {
			$note = $langs->trans('AuvoRechnungsimportSellerContactNew');
		}
		if ($canCreateContact) {
			print '<label><input type="checkbox" name="seller_contact_sync" value="1" checked> '.$note.'</label>';
		} else {
			print '<span class="opacitymedium">'.$langs->trans('AuvoRechnungsimportSellerContactNoRight').'</span>';
		}
		print '</td></tr>';
	}
	require __DIR__.'/card.bank.php';
