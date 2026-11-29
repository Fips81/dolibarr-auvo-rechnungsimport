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
		$ownCauseClass = !empty($reviewView->structured['active']) && !empty($reviewView->selfSupplierGuard['causes'][$field]) ? ' class="auvorechnungsimport-own-company-cause"' : '';
		print '<tr'.$ownCauseClass.' data-compare-row data-compare-field="supplier:'.dol_escape_htmltag($field).'"><td class="titlefield">'.$langs->trans($labelKey).(in_array($field, array('name', 'country', 'address', 'zip', 'town'), true) ? ' *' : '').'</td><td class="opacitymedium" data-supplier-current-field="'.dol_escape_htmltag($field).'">'.dol_escape_htmltag($currentValue).'</td>';
			// Structured e-invoice: recognized seller values are read-only (take/skip stays selectable); missing ones are red.
			$structuredLockedField = !empty($reviewView->structured['active']) && in_array($field, AUVORECHNUNGSIMPORT_STRUCTURED_SUPPLIER_FIELDS, true);
			$structuredMissingField = $structuredLockedField && (isset($reviewView->structured['missing_fields']['supplier_'.$field])
				|| (in_array($field, array('vat', 'tax_id'), true) && isset($reviewView->structured['missing_fields']['supplier_vat_or_tax_id'])));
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
			print '</td></tr>';
		}
		print '</table></div></td></tr>';
	require __DIR__.'/card.bank.php';
