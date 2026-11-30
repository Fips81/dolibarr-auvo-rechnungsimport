<?php
/* Invoice header fields and supplier selection, rendered within the review form table. */
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/* $viewSupplier comes from the card entry point. */
/** @var array<string,mixed> $extracted */
/** @var Form $form */
/** @var Translate $langs */
/** @var AuvoRechnungsimportReviewViewModel $reviewView */
/** @var User $user */
/** @var array<string,string> $viewSupplier */
	$newSupplier = $viewSupplier;
	$supplierModeForForm = $reviewView->supplierMode;
	$companyForForm = $reviewView->supplierId;
	$hasSupplierForReview = ($companyForForm > 0 || trim((string) ($newSupplier['name'] ?? '')) !== '');
	// Structured e-invoice: the supplier follows from VAT ID / tax number (enforced server-side too).
	// Radios stay visible but disabled so the scripts still see the checked mode; a hidden field posts it.
	$structuredSupplier = $reviewView->structured['supplier'] ?? array('locked' => false);
	$supplierLocked = !empty($structuredSupplier['locked']);
	$radioLock = $supplierLocked ? ' disabled' : '';
	print '<tr><td class="titlefield fieldrequired">'.$langs->trans('AuvoRechnungsimportSupplier').'</td><td>';
	print '<label class="marginrightonly"><input type="radio" name="supplier_mode" value="existing"'.($supplierModeForForm === 'existing' ? ' checked' : '').$radioLock.'> '.$langs->trans('AuvoRechnungsimportExistingSupplier').'</label>';
	if ($reviewView->canCreateSupplierBank || ($supplierLocked && $supplierModeForForm === 'new')) {
		print '<label><input type="radio" name="supplier_mode" value="new"'.($supplierModeForForm === 'new' ? ' checked' : '').$radioLock.'> '.$langs->trans('AuvoRechnungsimportNewSupplier').'</label>';
	} elseif (!$supplierLocked) {
		// Not allowed: shown disabled with the reason, so the option is not just missing.
		print '<label class="opacitymedium"><input type="radio" value="new" disabled> '.$langs->trans('AuvoRechnungsimportNewSupplier').'</label>';
		print '<div class="opacitymedium small">'.$reviewView->createDisabledHint($langs, $user).'</div>';
	}
	if ($supplierLocked) {
		print '<input type="hidden" name="supplier_mode" value="'.dol_escape_htmltag($supplierModeForForm).'">';
		$identifierText = $structuredSupplier['by'] === 'tax_id'
			? $langs->transnoentitiesnoconv('AuvoRechnungsimportEinvoiceSupplierByTaxId', $structuredSupplier['tax_id'])
			: $langs->transnoentitiesnoconv('AuvoRechnungsimportEinvoiceSupplierByVat', $structuredSupplier['vat']);
		$noteKey = $structuredSupplier['mode'] === 'new' ? ($reviewView->canCreateSupplierBank ? 'AuvoRechnungsimportEinvoiceSupplierNew' : 'AuvoRechnungsimportEinvoiceSupplierNewNoPermission')
			: (count($structuredSupplier['choices']) > 1 ? 'AuvoRechnungsimportEinvoiceSupplierAmbiguous' : 'AuvoRechnungsimportEinvoiceSupplierFound');
		print '<div class="auvorechnungsimport-field-note'.($noteKey === 'AuvoRechnungsimportEinvoiceSupplierNewNoPermission' || $noteKey === 'AuvoRechnungsimportEinvoiceSupplierAmbiguous' ? ' is-warning' : '').'">'
			.dol_escape_htmltag($langs->transnoentitiesnoconv($noteKey, $identifierText)).'</div>';
	}
	if (!$supplierLocked && !empty($structuredSupplier['unmatched'])) {
		// No partner has the identifier of the e-invoice: choose one (or create, if allowed); identifiers are checked below.
		$identifierText = $structuredSupplier['by'] === 'tax_id'
			? $langs->transnoentitiesnoconv('AuvoRechnungsimportEinvoiceSupplierByTaxId', $structuredSupplier['tax_id'])
			: $langs->transnoentitiesnoconv('AuvoRechnungsimportEinvoiceSupplierByVat', $structuredSupplier['vat']);
		print '<div class="auvorechnungsimport-field-note is-warning">'.dol_escape_htmltag($langs->transnoentitiesnoconv($reviewView->canCreateSupplierBank ? 'AuvoRechnungsimportEinvoiceSupplierUnmatchedCreate' : 'AuvoRechnungsimportEinvoiceSupplierUnmatched', $identifierText)).'</div>';
	}
	print '</td></tr>';
	print '<tr id="auvorechnungsimport-existing-supplier-row"'.(!empty($reviewView->structured['active']) && !empty($reviewView->selfSupplierGuard['causes']['selected']) ? ' class="auvorechnungsimport-own-company-cause"' : '').'><td class="titlefield">'.$langs->trans('AuvoRechnungsimportSupplier').'</td><td>';
	if ($supplierLocked && count($structuredSupplier['choices']) > 1) {
		// Several partners share the identifier: nothing can be chosen, creation is blocked until only one
		// remains. List the duplicates as links so they can be cleaned up in Dolibarr right away.
		print '<input type="hidden" id="fk_soc" name="fk_soc" value="0">';
		print '<ul class="auvorechnungsimport-duplicate-partners">';
		foreach ($structuredSupplier['names'] as $partnerId => $partnerName) {
			print '<li><a href="'.dol_escape_htmltag(DOL_URL_ROOT.'/societe/card.php?socid='.((int) $partnerId)).'" target="_blank" rel="noopener">'.img_picto('', 'company', 'class="pictofixedwidth"').dol_escape_htmltag($partnerName).'</a> <span class="opacitymedium small">(ID '.((int) $partnerId).')</span></li>';
		}
		print '</ul>';
	} elseif ($supplierLocked) {
		// One partner (or a new one): fixed. The id travels in a hidden field with the id the scripts expect.
		$partnerName = (int) $companyForForm > 0 ? (string) ($structuredSupplier['names'][(int) $companyForForm] ?? '') : '';
		// data-name: the release summary shows the supplier; a hidden field has no option text to read.
		print '<input type="hidden" id="fk_soc" name="fk_soc" value="'.((int) $companyForForm).'" data-name="'.dol_escape_htmltag($partnerName).'">';
		if ((int) $companyForForm > 0) {
			print '<a href="'.dol_escape_htmltag(DOL_URL_ROOT.'/societe/card.php?socid='.((int) $companyForForm)).'">'.img_picto('', 'company', 'class="pictofixedwidth"').dol_escape_htmltag($partnerName).'</a>';
		}
	} else {
		// Existing third parties that are not suppliers yet can be selected by an exact
		// VAT match. They are promoted only when the user creates the invoice.
		print $form->select_company($companyForForm, 'fk_soc', '', 1, 0, 0, array(), 0, 'minwidth300');
	}
	print '</td></tr>';
	$refValueForForm = (string) ($reviewView->form['invoice_ref'] ?? '');
	// Supplier-invoice duplicate (resolved in the view model); shown by the reference field where the user can fix it.
	$existingInvoice = $reviewView->form['existing_invoice'] ?? null;
	$dateValueForForm = $reviewView->payment['invoice_date'];
	$dueValueForForm = $reviewView->payment['due_date'];
	// Structured e-invoice: values come read-only from the XML; a missing mandatory value is marked red.
	$structuredLocked = !empty($reviewView->structured['active']);
	$lockAttr = $structuredLocked ? ' readonly aria-readonly="true"' : '';
	$missingFields = $reviewView->structured['missing_fields'] ?? array();
	$cellClass = function ($key) use ($structuredLocked, $missingFields) {
		return $structuredLocked ? ' class="auvorechnungsimport-locked'.(isset($missingFields[$key]) ? ' auvorechnungsimport-structured-missing' : '').'"' : '';
	};
	print '<tr><td>'.$langs->trans('RefSupplier').'</td><td'.$cellClass('invoice_ref').'><input type="text" name="ref_supplier" class="minwidth200" value="'.dol_escape_htmltag($refValueForForm).'"'.AuvoRechnungsimportFieldLimits::maxlengthAttribute($reviewView->fieldLimits, 'invoice_ref').$lockAttr.'>';
	// Field note directly under the reference it concerns, in the input column.
	// Always rendered so the live check (js: ref_supplier listener) can fill or clear it; %s marks the link position.
	print '<div id="auvorechnungsimport-ref-duplicate" class="auvorechnungsimport-field-note is-warning" aria-live="polite"'
		.' data-template="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportWarnDuplicateRef', '%s')).'"'
		.' data-warning-icon="'.dol_escape_htmltag(img_warning()).'"'.($existingInvoice ? '' : ' hidden').'>';
	// Plain link (same markup as the live check): getNomUrl()'s ajax tooltip carries JSON in data-params,
	// which trans() parameter handling corrupts and Dolibarr's tooltip script then fails to parse on hover.
	if ($existingInvoice) {
		$existingInvoiceLink = '<a href="'.dol_escape_htmltag(DOL_URL_ROOT.'/fourn/facture/card.php?facid='.((int) $existingInvoice->id)).'">'.dol_escape_htmltag($existingInvoice->ref).'</a>';
		print img_warning().' '.str_replace('%s', $existingInvoiceLink, dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportWarnDuplicateRef', '%s')));
	}
	print '</div>';
	print '</td></tr>';
	print '<tr><td>'.$langs->trans('Date').'</td><td'.$cellClass('invoice_date').'><input type="date" id="auvorechnungsimport-invoice-date" name="invoice_date" value="'.dol_escape_htmltag($dateValueForForm).'"'.$lockAttr.'></td></tr>';
	// Use prepared payment values so the template does not repeat supplier/default resolution.
	$conditionId = $reviewView->payment['condition_id'];
	$modeId = $reviewView->payment['mode_id'];
	print '<tr><td>'.$langs->trans('PaymentConditionsShort');
	if ($user->admin) print ' '.info_admin($langs->trans('YouCanChangeValuesForThisListFromDictionarySetup'), 1);
	print '</td><td>';
	print $form->getSelectConditionsPaiements($conditionId, 'cond_reglement_id', -1, 1, 1);
	if (!empty($extracted['payment_terms'])) print ' <span class="opacitymedium small">'.auvorechnungsimport_render_terms($extracted['payment_terms']).'</span>';
	print '</td></tr>';
	print '<tr><td>'.$langs->trans('DateDue').'</td><td><div class="auvorechnungsimport-date-row"><input type="date" id="auvorechnungsimport-due-date" name="due_date" value="'.dol_escape_htmltag($dueValueForForm).'">';
	// One-click payment terms from the Dolibarr dictionary; selecting one sets the payment condition,
	// and the existing due-date request computes the date with Dolibarr's own rules.
	$quickTerms = $reviewView->payment['quick_terms'] ?? array();
	if ($quickTerms) {
		print '<span class="auvorechnungsimport-quick-terms" role="group" aria-label="'.dol_escape_htmltag($langs->trans('PaymentConditionsShort')).'">';
		foreach ($quickTerms as $term) {
			$termKey = 'PaymentConditionShort'.$term['code'];
			$termLabel = $langs->trans($termKey) !== $termKey ? $langs->trans($termKey) : $term['label'];
			print '<button type="button" class="auvorechnungsimport-quick-term'.((int) $term['id'] === (int) $conditionId ? ' is-active' : '').'" data-condition-id="'.((int) $term['id']).'" aria-pressed="'.((int) $term['id'] === (int) $conditionId ? 'true' : 'false').'">'
				.'<span class="far fa-calendar-alt" aria-hidden="true"></span> '.dol_escape_htmltag($termLabel).'</button>';
		}
		print '</span>';
	}
	print '</div></td></tr>';
	// The document names both transfer and direct debit: nothing is preselected and the row is marked until one is chosen.
	$modeAmbiguous = !empty($reviewView->payment['mode_ambiguous']) && (int) $modeId <= 0;
	print '<tr id="auvorechnungsimport-payment-mode-row"'.($modeAmbiguous ? ' class="auvorechnungsimport-row-warning"' : '').'><td>'.$langs->trans('PaymentMode');
	if ($user->admin) print ' '.info_admin($langs->trans('YouCanChangeValuesForThisListFromDictionarySetup'), 1);
	print '</td><td>';
	$form->select_types_paiements($modeId, 'mode_reglement_id', 'DBIT', 0, 1, 1);
	print '<div id="auvorechnungsimport-payment-mode-note" class="auvorechnungsimport-field-note is-warning"'.($modeAmbiguous ? '' : ' hidden').'>'.img_warning().' '.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportPaymentModeAmbiguous')).'</div>';
	print '</td></tr>';
	$headerNote = auvorechnungsimport_header_note($extracted, auvorechnungsimport_header_labels($langs));
	if ($headerNote !== '') {
		print '<tr><td class="titlefield">'.$langs->trans('AuvoRechnungsimportInvoiceHeaderDetails').'</td><td class="opacitymedium small">'.dol_nl2br(dol_escape_htmltag($headerNote)).'</td></tr>';
	}
