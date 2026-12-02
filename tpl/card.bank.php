<?php
/* Bank-account controls are split out to keep supplier and bank review concerns readable. */
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var Translate $langs */
/** @var AuvoRechnungsimportReviewViewModel $reviewView */
	print '<!-- supplier bank account review -->';
	$taxCountryConfig = $reviewView->taxCountryConfig;
	print '<span id="auvorechnungsimport-conflict-choice-text" class="hideobject">'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportErrResolveDataConflicts')).'</span>';
	print '<span id="auvorechnungsimport-tax-country-config" class="hideobject" data-tenant-country="'.dol_escape_htmltag($taxCountryConfig['tenant_country']).'" data-tenant-uses-vat="'.(!empty($taxCountryConfig['tenant_uses_vat']) ? '1' : '0').'" data-mismatch="'.dol_escape_htmltag($taxCountryConfig['mismatch']).'" data-tenant-missing="'.dol_escape_htmltag($taxCountryConfig['tenant_missing']).'"></span>';
	print '<span id="auvorechnungsimport-bank-iban-required-text" class="hideobject">'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportErrBankIbanRequired')).'</span>';
	print '<span id="auvorechnungsimport-bank-account-required-text" class="hideobject">'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportErrBankAccountRequired')).'</span>';
	print '<span id="auvorechnungsimport-bank-label-taken-text" class="hideobject">'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportErrBankLabelTaken')).'</span>';
	print '<span id="auvorechnungsimport-identifier-validation-text" class="hideobject" data-iban-valid="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportIbanFormatValid')).'" data-iban-invalid="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportIbanFormatInvalid')).'" data-vat-valid="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportVatIdFormatValid')).'" data-vat-invalid="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportErrVatIdFormat')).'" data-vat-note="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportVatIdFormatNote')).'" data-vat-unavailable="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportVatIdFormatUnavailable')).'"></span>';
	$bankDetailsForForm = $reviewView->bank['details'];
	$bankAccounts = $reviewView->bank['accounts'];
	$bankModeForForm = $reviewView->bank['mode'];
	$selectedExistingBank = (int) $reviewView->bank['selected_id'];
	$selectedBank = $reviewView->bank['selected'];
	$bankCurrent = $reviewView->bank['current'];
	$bankActionsForForm = $reviewView->bank['actions'];
	print '<tr><td colspan="2"><div class="div-table-responsive-no-min">';
	print load_fiche_titre($langs->trans('AuvoRechnungsimportBankReviewTitle'), '', 'bank_account');
	print '<table class="border centpercent auvorechnungsimport-review-data-table"><colgroup><col class="auvorechnungsimport-col-field"><col class="auvorechnungsimport-col-current"><col class="auvorechnungsimport-col-recognized"><col class="auvorechnungsimport-col-action"></colgroup>';
	print '<tr><td class="titlefield">'.$langs->trans('AuvoRechnungsimportBankMode').'</td><td colspan="3">';
	print '<label class="marginrightonly"><input type="radio" name="bank_mode" value="existing"'.($bankModeForForm === 'existing' ? ' checked' : '').(empty($bankAccounts) ? ' disabled' : '').'> '.$langs->trans('AuvoRechnungsimportBankUseExisting').'</label>';
	$bankCreateDisabledHint = '';
	if (!$reviewView->canCreateSupplierBank) {
		// Not allowed: shown disabled with the reason; mention when the invoice's IBAN is not on file for the supplier.
		print '<label class="marginrightonly opacitymedium"><input type="radio" value="new" disabled> '.$langs->trans('AuvoRechnungsimportBankCreateNew').'</label>';
		$invoiceIban = preg_replace('/\\s+/', '', strtoupper((string) ($bankDetailsForForm['iban'] ?? '')));
		$ibanOnFile = false;
		foreach ($bankAccounts as $bankAccount) {
			if (preg_replace('/\\s+/', '', strtoupper((string) ($bankAccount->iban ?? ''))) === $invoiceIban) $ibanOnFile = true;
		}
		if ($invoiceIban !== '' && !$ibanOnFile) $bankCreateDisabledHint .= dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportBankIbanNotOnFile', $invoiceIban)).' ';
		$bankCreateDisabledHint .= $reviewView->createDisabledHint($langs, $user);
	}
	if ($reviewView->canCreateSupplierBank) print '<label class="marginrightonly"><input type="radio" name="bank_mode" value="new"'.($bankModeForForm === 'new' ? ' checked' : '').'> '.$langs->trans('AuvoRechnungsimportBankCreateNew').'</label>';
	print '<label><input type="radio" name="bank_mode" value="skip"'.($bankModeForForm === 'skip' ? ' checked' : '').'> '.$langs->trans('AuvoRechnungsimportBankSkip').'</label>';
	if ($bankCreateDisabledHint !== '') print '<div class="opacitymedium small">'.$bankCreateDisabledHint.'</div>';
	print '</td></tr>';
	print '<tr id="auvorechnungsimport-existing-bank-row"><td class="titlefield">'.$langs->trans('AuvoRechnungsimportBankExistingAccount').'</td><td colspan="3"><select name="existing_bank_id" class="minwidth300">';
	// No empty option: "skip" is a separate radio. Only without any account keep a placeholder (row is not offered then).
	if (empty($bankAccounts)) print '<option value="0"></option>';
	foreach ($bankAccounts as $bankAccount) {
		$accountIban = preg_replace('/\\s+/', '', strtoupper((string) ($bankAccount->iban ?? '')));
		$accountLabel = trim((string) ($bankAccount->label ?? ''));
		if ($accountLabel === '') $accountLabel = $langs->trans('AuvoRechnungsimportBankAccount');
		$display = $accountLabel.($accountIban !== '' ? ' — '.$accountIban : '');
		print '<option value="'.((int) $bankAccount->id).'" data-iban="'.dol_escape_htmltag((string) ($bankAccount->iban ?? '')).'" data-account-holder="'.dol_escape_htmltag((string) ($bankAccount->owner_name ?? '')).'" data-bic="'.dol_escape_htmltag((string) ($bankAccount->bic ?? '')).'" data-bank-name="'.dol_escape_htmltag($accountLabel).'" data-label="'.dol_escape_htmltag(trim((string) ($bankAccount->label ?? ''))).'"'.(((int) $bankAccount->id === $selectedExistingBank) ? ' selected' : '').'>'.dol_escape_htmltag($display).'</option>';
	}
	print '</select></td></tr>';
	print '<tr id="auvorechnungsimport-bank-preview"><td colspan="4"><div class="warning">'.$langs->trans('AuvoRechnungsimportBankWillCreate', '<span id="auvorechnungsimport-bank-preview-iban">'.dol_escape_htmltag($bankDetailsForForm['iban']).'</span>').'</div></td></tr>';
	// Shown by the review script when the bank name is already used by another account of the supplier.
	print '<tr id="auvorechnungsimport-bank-label-error-row" style="display:none"><td colspan="4"><div id="auvorechnungsimport-bank-label-error" class="error small" role="alert"></div></td></tr>';
	// New account: offer to make it the supplier's default account (ticked by default); existing accounts stay unchanged.
	$bankSetDefault = !empty($reviewView->form['bank_set_default']);
	print '<tr id="auvorechnungsimport-bank-default-row"'.($bankModeForForm === 'new' && !empty($bankAccounts) ? '' : ' style="display:none"').'><td colspan="4">'
		.'<input type="hidden" name="bank_set_default" value="0"><label><input type="checkbox" name="bank_set_default" value="1"'.($bankSetDefault ? ' checked' : '').'> '.$langs->trans('AuvoRechnungsimportBankSetDefault').'</label></td></tr>';
	foreach (array('IBAN' => array('iban', 'bank_iban'), 'AuvoRechnungsimportAccountHolder' => array('account_holder', 'bank_account_holder'), 'BIC' => array('bic', 'bank_bic'), 'AuvoRechnungsimportBankName' => array('bank_name', 'bank_name')) as $labelKey => $bankField) {
		list($key, $postName) = $bankField;
		$value = (string) ($bankDetailsForForm[$key] ?? '');
		$currentValue = (string) ($bankCurrent[$key] ?? '');
		$normalizedCurrent = AuvoRechnungsimportFieldComparisonService::normalize($currentValue);
		$normalizedRecognized = AuvoRechnungsimportFieldComparisonService::normalize($value);
		$requiredBankIban = $key === 'iban' && $bankModeForForm !== 'skip';
		$onlyNonEmptyChoice = AuvoRechnungsimportFieldComparisonService::requiresNonEmptyChoice($currentValue, $value, $requiredBankIban);
		$hasConflict = AuvoRechnungsimportFieldComparisonService::isConflict($currentValue, $value, $bankModeForForm === 'existing', $requiredBankIban);
		$bankLimitKey = array('iban' => 'bank_iban', 'account_holder' => 'bank_account_holder', 'bic' => 'bank_bic', 'bank_name' => 'bank_name');
		$bankInputHtml = '<input type="text" name="'.dol_escape_htmltag($postName).'" value="'.dol_escape_htmltag($value).'" class="minwidth200"'.AuvoRechnungsimportFieldLimits::maxlengthAttribute($reviewView->fieldLimits, $bankLimitKey[$key]).' data-bank-recognized-field="'.dol_escape_htmltag($key).'"'
			// Set by the card when the server refused this bank name (the label is taken at the supplier).
			.($key === 'bank_name' && isset($bankLabelTakenValue) ? ' data-label-taken="'.dol_escape_htmltag((string) $bankLabelTakenValue).'"' : '').'>';
		if ($key === 'iban') $bankInputHtml .= '<span id="auvorechnungsimport-iban-live-status" class="auvorechnungsimport-live-validation" aria-live="polite"></span>';
		// Manual trigger of the optional online bank-name lookup; only offered when the admin enabled it.
		if ($key === 'bank_name' && getDolGlobalInt('AUVORECHNUNGSIMPORT_BANK_LOOKUP')) {
			$bankInputHtml .= ' <button type="button" class="auvorechnungsimport-bank-lookup" data-none="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportBankLookupNone')).'" title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportBankLookupButton')).'" aria-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportBankLookupButton')).'">'.img_picto('', 'search').'</button>'
				.'<span id="auvorechnungsimport-bank-lookup-status" class="auvorechnungsimport-live-validation" aria-live="polite"></span>';
		}
		print '<tr class="auvorechnungsimport-bank-review-row" data-compare-row data-compare-field="bank:'.dol_escape_htmltag($key).'"><td class="titlefield">'.$langs->trans($labelKey).'</td><td class="opacitymedium" data-bank-current-field="'.dol_escape_htmltag($key).'">'.dol_escape_htmltag($currentValue).'</td><td>'.$bankInputHtml;
		$postedBankActions = $reviewView->form['bank_actions'] ?? array();
		$postedBankAction = array_key_exists($key, $postedBankActions) ? (string) $postedBankActions[$key] : (string) ($bankActionsForForm[$key] ?? '');
		$hasExplicitBankAction = in_array($postedBankAction, array('take', 'skip'), true);
		$bankAction = in_array($postedBankAction, array('take', 'skip'), true) ? $postedBankAction : ($hasConflict ? '' : ($normalizedCurrent === '' && $normalizedRecognized !== '' ? 'take' : 'skip'));
		if ($onlyNonEmptyChoice) $bankAction = $normalizedRecognized !== '' ? 'take' : 'skip';
		// Take/skip only exists for changing an existing account; a new account needs no decision.
		$hideBankAction = $onlyNonEmptyChoice || $bankModeForForm !== 'existing' || $normalizedCurrent === $normalizedRecognized;
		print '</td><td><select name="bank_action_'.dol_escape_htmltag($key).'" data-compare-action'.($hideBankAction ? ' hidden' : '').($hasExplicitBankAction ? ' data-user-selected="1"' : '').($hasConflict ? ' data-requires-choice="1"' : '').'><option value=""'.($bankAction === '' ? ' selected' : '').'>'.$langs->trans('AuvoRechnungsimportChooseAction').'</option><option value="take"'.($bankAction === 'take' ? ' selected' : '').'>'.$langs->trans('AuvoRechnungsimportTakeValue').'</option><option value="skip"'.($bankAction === 'skip' ? ' selected' : '').'>'.$langs->trans('AuvoRechnungsimportLeaveValueBlank').'</option></select></td></tr>';
	}
	print '</table></div></td></tr>';
