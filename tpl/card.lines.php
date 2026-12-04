<?php
/* Variables provided by the including page (auvorechnungsimport_card.php); declared here for static analysis. */
/** @var bool $allowCreateOrder */
/** @var bool $canCreateProduct */
/** @var bool $canUpdateBuyprice */
/** @var bool $isReceipt */
/** @var array{types:array<int,string>,default:int} $receiptFeeTypes */
/** @var Conf $conf */
/** @var string $createOrderMode */
/** @var array<string,mixed> $extracted */
/** @var Form $form */
/** @var Translate $langs */
/** @var AuvoRechnungsimportReviewViewModel $reviewView */
/** @var string $updateBuypriceMode */
	$lines = $reviewView->lines;
	$manualLine = $reviewView->manualLine;
	if ($manualLine) {
		// Keep the same editable table available even if text/OCR/XML found no
		// positions. The user must explicitly enter the VAT rate (including 0).
		$smallBusiness19 = !empty($extracted['small_business_19_detected']);
		// A receipt is entered in gross prices, as printed on it.
		$lines = array(0 => array('source' => 'manual', 'ref_supplier' => '', 'gtin' => '', 'label' => '', 'qty' => '', 'price' => null, 'price_base' => $smallBusiness19 || !empty($isReceipt) ? 'TTC' : 'HT', 'vat_rate' => $smallBusiness19 ? 0 : null, 'total' => 0, 'fk_product' => 0));
	}
	$smallBusiness19 = !empty($extracted['small_business_19_detected']);
	if (!empty($lines)) {
		// Matching has already been prepared in the review view model above.
		$sourceLabels = array(
			'supplier_price' => array('AuvoRechnungsimportMatchSupplierPrice', 'status4'),
			'learned_ref' => array('AuvoRechnungsimportMatchLearned', 'status4'),
			'learned_label' => array('AuvoRechnungsimportMatchLearned', 'status4'),
			'barcode' => array('AuvoRechnungsimportMatchBarcode', 'status4'),
			'buyer_ref' => array('AuvoRechnungsimportMatchBuyerRef', 'status4'),
			'variant' => array('AuvoRechnungsimportMatchVariant', 'status4'),
			'suggest_ref' => array('AuvoRechnungsimportMatchSuggest', 'status1'),
			'suggest_label' => array('AuvoRechnungsimportMatchSuggest', 'status1'),
		);

		// All lines of one invoice share the detected price base. E-invoice lines
		// are net by default; a detected German § 19 note can override that.
		$gross = $smallBusiness19 || (($lines[0]['price_base'] ?? 'HT') === 'TTC');
		$reviewNumberFormat = array('decimal' => $langs->transnoentitiesnoconv('SeparatorDecimal'), 'thousands' => $langs->transnoentitiesnoconv('SeparatorThousand'));
		$reviewThousands = in_array($reviewNumberFormat['thousands'], array('SeparatorThousand', 'None'), true) ? '.' : $reviewNumberFormat['thousands'];
		$reviewExpectedNet = isset($extracted['amount_ht']) && $extracted['amount_ht'] !== null ? (string) (float) $extracted['amount_ht'] : '';
		$reviewExpectedGross = isset($extracted['amount_ttc']) && $extracted['amount_ttc'] !== null ? (string) (float) $extracted['amount_ttc'] : '';
		$reviewDeletedTotals = AuvoRechnungsimportLeftOutLinesService::deletedLinesTotals(AuvoRechnungsimportLeftOutLinesService::storedDeletedLines($extracted), $smallBusiness19);

		print '<div id="auvorechnungsimport-lines-section">';
		print '<div id="auvorechnungsimport-lines-heading">'.load_fiche_titre($langs->trans('AuvoRechnungsimportLinesTitle'), '', 'product').'</div>';
		print '<div id="auvorechnungsimport-lines-notices"><div id="auvorechnungsimport-lines-notice-content">';
		if (($lines[0]['source'] ?? '') === 'text' && !$smallBusiness19) {
			if (($extracted['lines_check'] ?? '') === 'mismatch') {
				print '<div class="warning">'.$langs->trans('AuvoRechnungsimportLinesFromTextCheck').'</div>';
			}
			print '<div class="info">'.$langs->trans($gross ? 'AuvoRechnungsimportLinesGross' : 'AuvoRechnungsimportLinesNet').'</div>';
		}
		if ($smallBusiness19) print '<div class="info">'.$langs->trans('AuvoRechnungsimportSmallBusiness19Detected').'</div>';
		print '<div id="auvorechnungsimport-lines-total-feedback" class="error small" style="display:none" data-decimal="'.dol_escape_htmltag($reviewNumberFormat['decimal'] === 'SeparatorDecimal' ? ',' : $reviewNumberFormat['decimal']).'" data-thousands="'.dol_escape_htmltag($reviewThousands).'" data-expected-net="'.dol_escape_htmltag($reviewExpectedNet).'" data-expected-gross="'.dol_escape_htmltag($reviewExpectedGross).'" data-total-mismatch="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportErrReviewTotalMismatch')).'" data-mismatch-gross="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportMismatchGross', '__EXPECTED__', '__ACTUAL__')).'" data-mismatch-net="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportMismatchNet', '__EXPECTED__', '__ACTUAL__')).'" data-mismatch-no-lines="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportMismatchNoLines')).'" data-mismatch-advice="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportMismatchAdvice')).'" data-no-detected-lines="'.(empty($extracted['lines']) ? '1' : '0').'" data-deleted-net="'.dol_escape_htmltag((string) $reviewDeletedTotals['net']).'" data-deleted-gross="'.dol_escape_htmltag((string) $reviewDeletedTotals['gross']).'" data-reason-mode="'.dol_escape_htmltag($leftOutReasonMode).'" data-field-reason="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportLeftOutReasonLabel')).'" data-allow-draft-mismatch="'.(auvorechnungsimport_draft_total_mismatch_allowed() ? '1' : '0').'" data-mismatch-draft-denied="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportMismatchDraftDenied')).'" data-mismatch-draft-allowed="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportMismatchDraftCanCreate')).'" data-skip-warning="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportSkipWarning', '__AMOUNT__')).'" data-missing-fields="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportMissingFields', '__FIELDS__')).'" data-field-description="'.dol_escape_htmltag($langs->transnoentitiesnoconv('Description')).'" data-field-quantity="'.dol_escape_htmltag($langs->transnoentitiesnoconv('Qty')).'" data-field-price="'.dol_escape_htmltag($langs->transnoentitiesnoconv($gross ? 'PriceUTTC' : 'PriceUHT')).'" data-field-vat="'.dol_escape_htmltag($langs->transnoentitiesnoconv('VAT')).'" data-account-required="'.($buyAccountMode === 'required' ? '1' : '0').'" data-ref-required="'.(!empty($newProductRefRequired) ? '1' : '0').'" data-field-label="'.dol_escape_htmltag($langs->transnoentitiesnoconv('Label')).'" data-field-ref="'.dol_escape_htmltag($langs->transnoentitiesnoconv('Ref')).'" data-field-account="'.dol_escape_htmltag($langs->transnoentitiesnoconv('ProductAccountancyBuyCode')).'" data-field-product="'.dol_escape_htmltag($langs->transnoentitiesnoconv('Product')).'" data-field-supplier="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportSupplier')).'" data-field-name="'.dol_escape_htmltag($langs->transnoentitiesnoconv('Name')).'" data-field-address="'.dol_escape_htmltag($langs->transnoentitiesnoconv('Address')).'" data-field-zip="'.dol_escape_htmltag($langs->transnoentitiesnoconv('Zip')).'" data-field-town="'.dol_escape_htmltag($langs->transnoentitiesnoconv('Town')).'" data-field-country="'.dol_escape_htmltag($langs->transnoentitiesnoconv('Country')).'" data-field-line="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportLinesCol')).'" data-field-reference="'.dol_escape_htmltag($langs->transnoentitiesnoconv('RefSupplier')).'" data-field-date="'.dol_escape_htmltag($langs->transnoentitiesnoconv('Date')).'" data-german-tax-id-required="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportWarnGermanSupplierTaxId')).'" data-german-tax-check="'.(auvorechnungsimport_german_tax_id_checked() ? '1' : '0').'" data-field-tax-id="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportTaxIdFieldLabel')).'" data-german-tax-require="'.(auvorechnungsimport_german_tax_id_required() ? '1' : '0').'" data-german-tax-draft-blocked="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportErrTaxIdMissingRequired')).'" data-german-tax-validate-blocked="'.dol_escape_htmltag($langs->transnoentitiesnoconv('AuvoRechnungsimportErrTaxIdMissingValidate')).'"></div>';
		// Omitted lines lower the invoice below the imported one: a yellow notice here, next to the other total notices.
		print '<div id="auvorechnungsimport-skipwarn" class="warning small" style="display:none"></div>';
		// Structured e-invoice: the XML defines the lines, so no manual lines can be added.
		if (!empty($reviewView->structured['active'])) print '</div>';
		else print '</div><button type="button" id="auvorechnungsimport-add-line" class="button-info" title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportAddLine')).'" aria-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportAddLine')).'"><span class="fa fa-plus-circle" aria-hidden="true"></span></button></div>';
		print '<div class="div-table-responsive">';
		print '<table id="auvorechnungsimport-lines-table" class="noborder centpercent">';
		print '<tr class="liste_titre">';
		print '<td class="center" title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportLineMode')).'" aria-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportLineMode')).'">🔧</td>';
		print '<td class="center" title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportSupplierItemRefHelp')).'" aria-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportSupplierItemRefHelp')).'">🆔</td>';
		print '<td>'.$langs->trans('Description').'</td>';
		print '<td class="right">'.$langs->trans('Qty').'</td>';
		print '<td class="right" id="auvorechnungsimport-price-header">'.$langs->trans($gross ? 'AuvoRechnungsimportPriceGrossShort' : 'PriceUHT').'</td>';
		print '<td class="right">'.$langs->trans('VAT').' %</td>';
		print '<td class="right" id="auvorechnungsimport-total-header">'.$langs->trans($gross ? 'AuvoRechnungsimportTotalGrossShort' : 'AuvoRechnungsimportTotalNetShort').'</td>';
		print '<td>'.$langs->trans('Product').'</td>';
		print '</tr>';

		// Respect Dolibarr's product-search preference (Setup > Products). Only if it is unset, use the
		// AJAX search so the page does not render the whole catalogue for every line. A value of 0 means
		// "show a list", which is what the user chose, so it must not be overridden.
		$savedSearchToSelect = getDolGlobalString('PRODUIT_USE_SEARCH_TO_SELECT');
		$searchToSelectWasSet = isset($conf->global->PRODUIT_USE_SEARCH_TO_SELECT);
		$conf->global->PRODUIT_USE_SEARCH_TO_SELECT = ($savedSearchToSelect === '') ? '2' : $savedSearchToSelect;
		// Dolibarr takes the only hit of a product search at once (PRODUCT_SEARCH_AUTO_SELECT_IF_ONLY_ONE, default on), so
		// typing "Te" picked "Telefon" before the user finished. On this review page the user chooses; set back below.
		$savedAutoSelectOne = getDolGlobalString('PRODUCT_SEARCH_AUTO_SELECT_IF_ONLY_ONE');
		$autoSelectOneWasSet = isset($conf->global->PRODUCT_SEARCH_AUTO_SELECT_IF_ONLY_ONE);
		$conf->global->PRODUCT_SEARCH_AUTO_SELECT_IF_ONLY_ONE = '0';

		$sumReviewNet = 0;
		$sumReviewGross = 0;
		$lineCount = count($lines);
		$renderLines = $lines;
		$extraRows = 10;
		for ($extra = 0; $extra < $extraRows; $extra++) {
			$renderLines[$lineCount + $extra] = array('source' => 'manual', 'mode' => 'book', 'ref_supplier' => '', 'gtin' => '', 'label' => '', 'qty' => '', 'price' => null, 'price_base' => $gross ? 'TTC' : ($lines[0]['price_base'] ?? 'HT'), 'vat_rate' => $smallBusiness19 ? 0 : null, 'total' => 0, 'fk_product' => 0, 'unit_code' => '');
		}
		foreach ($renderLines as $i => $line) {
			$isTemplateRow = $i >= $lineCount;
			$disabledAttr = $isTemplateRow ? ' disabled' : '';
			// Structured e-invoice: document values are read-only; a missing mandatory value is flagged for red marking.
			$structuredLines = !empty($reviewView->structured['active']);
			$lineMissing = $structuredLines && !$isTemplateRow ? ($reviewView->structured['missing_lines'][$i] ?? array()) : array();
			$lineLock = function ($key) use ($structuredLines, $isTemplateRow, $lineMissing) {
				return ($structuredLines && !$isTemplateRow ? ' readonly aria-readonly="true"' : '').(in_array($key, $lineMissing, true) ? ' data-structured-missing="1"' : '');
			};
			$total = $line['total'] ?? ((float) $line['qty'] * (float) $line['price']);
			$mode = $line['mode'] ?? 'book';
			$priceBase = $smallBusiness19 || (($line['price_base'] ?? 'HT') === 'TTC') ? 'TTC' : 'HT';
			$vatRate = $smallBusiness19 ? 0 : $line['vat_rate'];
			$qtyForSum = (float) ($line['qty'] ?? 0);
			$priceForSum = (float) ($line['price'] ?? 0);
			$vatForSum = (float) ($vatRate ?? 0);
			$lineTotals = auvorechnungsimport_calculate_review_line_totals($qtyForSum, $priceForSum, $vatForSum, $priceBase);
			if (!$isTemplateRow && $mode !== 'skip') {
				$sumReviewNet += $lineTotals['net'];
				$sumReviewGross += $lineTotals['gross'];
			}
			$modeCodes = array('book' => '➕', 'cost' => '➖', 'skip' => '✖️');
			if (!isset($modeCodes[$mode])) $mode = 'book';
			print '<tr class="oddeven'.($isTemplateRow ? ' auvorechnungsimport-line-template' : ' auvorechnungsimport-line'.($mode === 'skip' ? ' opacitymedium' : '')).'" data-manual="'.($manualLine ? '1' : '0').'" data-price-base="'.$priceBase.'" data-total="'.price2num($total).'">';
			print '<td class="nowraponall">';
			print '<span class="auvorechnungsimport-mode-picker"><button type="button" class="auvorechnungsimport-mode-code" aria-hidden="true"'.$disabledAttr.'>'.$modeCodes[$mode].'</button>';
			print '<select name="line_mode_'.$i.'" class="flat auvorechnungsimport-mode" aria-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportLineMode')).'" title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportMode'.ucfirst($mode))).'" data-delete-confirm="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportDeleteLineConfirm')).'" data-need-vat="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportNeedVatToLeaveOut')).'" data-reason-prompt="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportLeftOutReasonPrompt')).'" data-delete-label="'.dol_escape_htmltag($langs->trans('Delete')).'" data-cancel-label="'.dol_escape_htmltag($langs->trans('Cancel')).'"'.$disabledAttr.'>';
			foreach (AUVORECHNUNGSIMPORT_LINE_MODES as $m) {
				print '<option value="'.$m.'"'.($m === $mode ? ' selected' : '').'>'.$modeCodes[$m].' '.$langs->trans('AuvoRechnungsimportMode'.ucfirst($m)).'</option>';
			}
			if (empty($reviewView->structured['active']) && empty($isReceipt)) print '<option value="delete">🗑️ '.$langs->trans('AuvoRechnungsimportDeleteLine').'</option>';
			print '</select></span>';
			if (in_array($line['mode_source'] ?? '', array('learned', 'keyword', 'info'), true)) {
				$modeSourceLabels = array('learned' => 'AuvoRechnungsimportMatchLearned', 'keyword' => 'AuvoRechnungsimportModeKeyword', 'info' => 'AuvoRechnungsimportModeInfoLine');
				print '<br><span class="badge status4 small">'.$langs->trans($modeSourceLabels[$line['mode_source']]).'</span>';
			}
			print '</td>';
			print '<td class="nowraponall"><input type="text" name="line_ref_supplier_'.$i.'" value="'.dol_escape_htmltag($line['ref_supplier'] ?? '').'" title="'.dol_escape_htmltag($langs->trans('RefSupplier')).'"'.AuvoRechnungsimportFieldLimits::maxlengthAttribute($reviewView->fieldLimits, 'line_ref_supplier').$disabledAttr.$lineLock('line_ref').'>';
			if (!empty($line['gtin'])) {
				print '<br><span class="opacitymedium small">EAN '.dol_escape_htmltag($line['gtin']).'</span>';
			}
			print '</td>';
			$reasonField = $leftOutReasonMode === 'off' ? '' : '<span class="auvorechnungsimport-line-reason-wrap"'.($mode === 'skip' ? '' : ' style="display:none"').'><input type="text" name="line_reason_'.$i.'" class="auvorechnungsimport-line-reason small" maxlength="200" value="'.dol_escape_htmltag($line['left_out_reason'] ?? '').'" placeholder="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportLeftOutReasonPlaceholder').($leftOutReasonMode === 'required' ? ' *' : '')).'"'.$disabledAttr.'></span>';
			// Expense receipt (#29): the expense type of the line for the expense report, under label and reason.
			if (!empty($isReceipt) && !empty($receiptFeeTypes['types'])) {
				$feeType = (int) ($line['fk_c_type_fees'] ?? 0);
				if (!isset($receiptFeeTypes['types'][$feeType])) $feeType = (int) $receiptFeeTypes['default'];
				$reasonField .= '<div class="small">'.$langs->trans('AuvoRechnungsimportReceiptFeeType').' <select name="line_fee_type_'.$i.'" class="flat"'.$disabledAttr.'>';
				foreach ($receiptFeeTypes['types'] as $feeTypeId => $feeTypeLabel) $reasonField .= '<option value="'.(int) $feeTypeId.'"'.($feeTypeId === $feeType ? ' selected' : '').'>'.dol_escape_htmltag($feeTypeLabel).'</option>';
				$reasonField .= '</select></div>';
			}
			print '<td><input type="text" name="line_label_'.$i.'" value="'.dol_escape_htmltag($line['label'] ?? '').'"'.AuvoRechnungsimportFieldLimits::maxlengthAttribute($reviewView->fieldLimits, 'line_label').$disabledAttr.$lineLock('line_label').'>'.$reasonField.'</td>';
			// Quantity and VAT rate in the user's number format like the price: the review script
			// reads the fields with the locale's separators, so "31.5" would become 315 in German.
			$quantityValue = $manualLine ? '' : price((float) price2num($line['qty'] ?? 1), 0, '', 0, -1, -1);
			print '<td class="right"><input type="text" name="line_qty_'.$i.'" class="right auvorechnungsimport-line-qty" value="'.dol_escape_htmltag($isTemplateRow ? '' : $quantityValue).'"'.$disabledAttr.$lineLock('line_qty').'>'.(!empty($line['unit_code']) && $line['unit_code'] !== 'C62' ? '<br><span class="opacitymedium small">'.dol_escape_htmltag($line['unit_code']).'</span>' : '').'</td>';
			print '<td class="right nowraponall"><input type="text" name="line_price_'.$i.'" class="right auvorechnungsimport-line-price" value="'.dol_escape_htmltag($line['price'] !== null ? price($line['price'], 0, '', 0, -1, -1) : '').'"'.$disabledAttr.$lineLock('line_price').'><input type="hidden" name="line_price_base_'.$i.'" value="'.$priceBase.'"'.$disabledAttr.'></td>';
			print '<td class="right"><input type="text" name="line_vat_'.$i.'" class="right auvorechnungsimport-line-vat" value="'.dol_escape_htmltag($vatRate !== null ? price((float) price2num($vatRate), 0, '', 0, -1, -1) : '').'"'.$disabledAttr.$lineLock('line_vat').'></td>';
			$displayLineTotal = $gross ? $lineTotals['gross'] : $lineTotals['net'];
			print '<td class="right nowraponall auvorechnungsimport-line-total">'.price($displayLineTotal).'</td>';
			print '<td class="nowraponall">';
			// Expense receipt (#29): the product is shown, not changed (the save takes it from the stored line anyway).
			if (!empty($isReceipt)) print '<fieldset disabled class="auvorechnungsimport-frozen">';
			$selectedProduct = null;
			$selectedProductNotBuyable = false;
			if (!empty($line['fk_product'])) {
				$selectedProduct = $reviewView->products[(int) $line['fk_product']] ?? null;
				if ($selectedProduct && empty($selectedProduct->status_buy)) $selectedProductNotBuyable = true;
			}
			$productPreview = $selectedProduct ? trim($selectedProduct->ref.' - '.$selectedProduct->label."\n".$selectedProduct->description) : '';
			print '<span class="auvorechnungsimport-product-picker'.($selectedProduct ? ' is-selected' : '').'">';
			print '<button type="button" class="auvorechnungsimport-product-search" data-select="lineprod_'.$i.'" title="'.dol_escape_htmltag($langs->trans('Search')).'" aria-label="'.dol_escape_htmltag($langs->trans('Search')).'"'.$disabledAttr.'><span class="fas fa-search" aria-hidden="true"></span></button>';
			print '<span class="auvorechnungsimport-product-actions"><a class="auvorechnungsimport-product-preview" href="'.($selectedProduct ? dol_buildpath('/product/card.php', 1).'?id='.(int) $selectedProduct->id : '#').'" data-product-card-base="'.dol_escape_htmltag(dol_buildpath('/product/card.php', 1).'?id=').'" title="'.dol_escape_htmltag($productPreview).'" aria-label="'.dol_escape_htmltag($selectedProduct ? $selectedProduct->label : $langs->trans('Product')).'" target="_blank" rel="noopener noreferrer"><span class="far fa-sticky-note" aria-hidden="true"></span></a><button type="button" class="auvorechnungsimport-product-clear" title="'.dol_escape_htmltag($langs->trans('Delete')).'" aria-label="'.dol_escape_htmltag($langs->trans('Delete')).'"'.$disabledAttr.'>×</button></span>';
			print '<input type="hidden" class="auvorechnungsimport-product-id" name="line_product_id_'.$i.'" value="'.(int) ($line['fk_product'] ?? 0).'"'.$disabledAttr.'>';
			print '<input type="hidden" name="line_product_touched_'.$i.'" value="0"'.$disabledAttr.'>';
			print $form->select_produits($line['fk_product'], 'lineprod_'.$i, '', 0, 0, -1, 2, '', 1, array(), 0, '1', 0, 'width30', 1, '', null, 1, 1).'</span>';
			if (!empty($line['match_source']) && isset($sourceLabels[$line['match_source']])) {
				list($labelKey, $badge) = $sourceLabels[$line['match_source']];
				// Compact match-source marker: how the product was found (e.g. supplier article number in Dolibarr's supplier prices).
				// A weak suggestion gets a distinct icon, because the user should confirm it.
				$matchTitle = $langs->transnoentitiesnoconv('AuvoRechnungsimportMatchSourceTitle', $langs->transnoentitiesnoconv($labelKey));
				print ' <span class="auvorechnungsimport-match-source'.($badge === 'status1' ? ' is-suggestion' : '').' classfortooltip" title="'.dol_escape_htmltag($matchTitle).'" aria-label="'.dol_escape_htmltag($matchTitle).'"><span class="fas '.($badge === 'status1' ? 'fa-question-circle' : 'fa-link').'" aria-hidden="true"></span></span>';
			}
			if ($selectedProductNotBuyable) {
				print '<br><span class="warning small">'.img_warning().' '.$langs->trans('AuvoRechnungsimportProductNotBuyable').'</span>';
			}
			if (!empty($line['variant_parent'])) {
				$parent = $reviewView->products[(int) $line['variant_parent']] ?? null;
				if ($parent) {
					if (!empty($line['variant_plan'])) {
						$plan = $line['variant_plan'];
						$newValues = array();
						foreach ($plan['attrs'] as $fkAttr => $v) {
							if (!empty($v['new'])) {
								$newValues[] = dol_escape_htmltag($v['ref'].' = '.$v['value']);
							}
						}
						print '<br><span class="small">'.$langs->trans('AuvoRechnungsimportVariantMissing', $parent->getNomUrl(0)).'</span>';
						if ($canCreateProduct) {
							print '<br><label class="small"><input type="checkbox" name="create_variant_'.$i.'" value="1"> '.$langs->trans('AuvoRechnungsimportCreateVariant', '<strong>'.dol_escape_htmltag($plan['ref']).'</strong>', dol_escape_htmltag($plan['label'])).'</label>';
							if ($newValues) {
								print '<br><span class="opacitymedium small">'.$langs->trans('AuvoRechnungsimportCreateVariantNewValue', implode(', ', $newValues)).'</span>';
							}
						}
					} else {
						print '<br><span class="opacitymedium small">'.$langs->trans('AuvoRechnungsimportVariantUnclear', $parent->getNomUrl(0)).'</span>';
					}
				}
			}
			// No product found: offer to create one (shown when "take over" is chosen and nothing is selected).
			if (!$isTemplateRow && !empty($canCreateNewProduct) && empty($line['fk_product']) && empty($line['variant_plan'])) {
				$posted = isset($_POST['new_product_ref_'.$i]);
				$newRef = $posted ? (string) GETPOST('new_product_ref_'.$i, 'alphanohtml') : (string) ($line['new_product_ref'] ?? ($line['ref_supplier'] ?? ''));
				$newLabel = $posted ? (string) GETPOST('new_product_label_'.$i, 'restricthtml') : (string) ($line['new_product_label'] ?? ($line['label'] ?? ''));
				$serviceUnit = in_array((string) ($line['unit_code'] ?? ''), array('HUR', 'DAY', 'MIN', 'WEE', 'MON', 'ANN'), true);
				$newType = $posted ? GETPOSTINT('new_product_type_'.$i) : (int) ($line['new_product_type'] ?? auvorechnungsimport_new_product_default_type(auvorechnungsimport_new_product_type_setting(), $serviceUnit));
				$checked = $posted ? GETPOSTINT('create_product_'.$i) === 1 : !empty($line['create_product']);
				print '<div class="auvorechnungsimport-new-product">';
				print '<input type="checkbox" id="create_product_'.$i.'" name="create_product_'.$i.'" value="1" class="auvorechnungsimport-create-product"'.($checked ? ' checked' : '').'>';
				print ' <label for="create_product_'.$i.'" class="small">'.$langs->trans('AuvoRechnungsimportCreateProduct').'</label>';
				print '<div class="auvorechnungsimport-new-product-fields">';
				print '<input type="text" name="new_product_ref_'.$i.'" value="'.dol_escape_htmltag($newRef).'" maxlength="128" class="minwidth100" placeholder="'.dol_escape_htmltag($langs->trans('Ref')).'" title="'.dol_escape_htmltag($langs->trans('Ref')).'">';
				print '<input type="text" name="new_product_label_'.$i.'" value="'.dol_escape_htmltag($newLabel).'" maxlength="255" class="minwidth150" placeholder="'.dol_escape_htmltag($langs->trans('Label').' *').'" title="'.dol_escape_htmltag($langs->trans('Label').' *').'">';
				print '<select name="new_product_type_'.$i.'" class="flat" title="'.dol_escape_htmltag($langs->trans('Type')).'"><option value="0"'.($newType !== 1 ? ' selected' : '').'>'.$langs->trans('Product').'</option><option value="1"'.($newType === 1 ? ' selected' : '').'>'.$langs->trans('Service').'</option></select>';
				if ($buyAccountMode !== 'hide') {
					// Purchase accounting account (Dolibarr's own list when the Accounting module is on, else free text).
					$newAccount = $posted ? (string) GETPOST('new_product_account_'.$i, 'alphanohtml') : (string) ($line['new_product_account'] ?? '');
					$accountTitle = $langs->trans('ProductAccountancyBuyCode').($buyAccountMode === 'required' ? ' *' : '');
					if (isModEnabled('accounting')) {
						if (!isset($formAccounting)) {
							require_once DOL_DOCUMENT_ROOT.'/core/class/html.formaccounting.class.php';
							$formAccounting = new FormAccounting($db);
						}
						print '<span class="auvorechnungsimport-new-product-account" title="'.dol_escape_htmltag($accountTitle).'">'.$formAccounting->select_account($newAccount, 'new_product_account_'.$i, 1, array(), 1, 1, 'minwidth150 maxwidth300', 'accountancy_account_purchase', '1').'</span>';
					} else {
						print '<input type="text" name="new_product_account_'.$i.'" value="'.dol_escape_htmltag($newAccount).'" maxlength="32" class="auvorechnungsimport-new-product-account" placeholder="'.dol_escape_htmltag($accountTitle).'" title="'.dol_escape_htmltag($accountTitle).'">';
					}
				}
				print '</div></div>';
			}
			if (!empty($isReceipt)) print '</fieldset>';
			print '</td>';
			print '</tr>';
		}

		if ($searchToSelectWasSet) $conf->global->PRODUIT_USE_SEARCH_TO_SELECT = $savedSearchToSelect;
		else unset($conf->global->PRODUIT_USE_SEARCH_TO_SELECT);
		if ($autoSelectOneWasSet) $conf->global->PRODUCT_SEARCH_AUTO_SELECT_IF_ONLY_ONE = $savedAutoSelectOne;
		else unset($conf->global->PRODUCT_SEARCH_AUTO_SELECT_IF_ONLY_ONE);

		print '<tr class="liste_total">';
		print '<td colspan="6" class="right">'.$langs->trans('AuvoRechnungsimportReviewNetSum').'</td>';
		print '<td class="right nowraponall" id="auvorechnungsimport-sum-net">'.price($sumReviewNet).'</td>';
		print '<td></td>';
		print '</tr>';
		print '<tr class="liste_total">';
		print '<td colspan="6" class="right">'.$langs->trans('AuvoRechnungsimportReviewGrossSum').'</td>';
		print '<td class="right nowraponall" id="auvorechnungsimport-sum-gross">'.price($sumReviewGross).'</td>';
		print '<td></td>';
		print '</tr>';
		// What will actually be booked: without skipped lines (updated live)
		print '<tr class="liste_total">';
		print '<td colspan="6" class="right">'.$langs->trans('AuvoRechnungsimportToBook').'</td>';
		print '<td class="right nowraponall" id="auvorechnungsimport-tobook"></td>';
		print '<td></td>';
		print '</tr>';
		print '</table>';
		print '</div>';
		print '</div>';

		if ($canUpdateBuyprice && $updateBuypriceMode !== 'deny' && empty($extracted['is_credit_note'])) {
			$defaultUpdateBuyprice = $updateBuypriceMode === 'auto';
			$updateBuypriceChecked = ($reviewView->form['update_buyprice'] ?? null) !== null ? (bool) $reviewView->form['update_buyprice'] : (array_key_exists('update_buyprice', $extracted) ? !empty($extracted['update_buyprice']) : $defaultUpdateBuyprice);
			print '<div class="marginbottomonly"><label><input type="checkbox" name="update_buyprice" value="1"'.($updateBuypriceChecked ? ' checked' : '').'> '.$langs->trans('AuvoRechnungsimportUpdateBuyprice').'</label> <span class="classfortooltip" title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportUpdateBuypriceHelp')).'" aria-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportUpdateBuypriceHelp')).'"><span class="fas fa-info-circle" aria-hidden="true"></span></span></div>';
		}
		if ($allowCreateOrder && $createOrderMode !== 'deny' && empty($extracted['is_credit_note'])) {
			// Pre-ticked when stock is managed and the invoice has stockable products.
			$hasStockable = $reviewView->hasStockableProduct;
			// Stock booked on validating the supplier invoice itself: the order is
			// only needed if someone wants one anyway, so not pre-ticked then.
			$stockOnBill = isModEnabled('stock') && getDolGlobalString('STOCK_CALCULATE_ON_SUPPLIER_BILL');
			$defaultCreateOrder = $createOrderMode === 'auto' && isModEnabled('stock') && $hasStockable && !$stockOnBill;
			$checked = ($reviewView->form['create_order'] ?? null) !== null ? (bool) $reviewView->form['create_order'] : (array_key_exists('create_order', $extracted) ? !empty($extracted['create_order']) : $defaultCreateOrder);
			print '<div class="marginbottomonly"><label><input type="checkbox" name="create_order" value="1"'.($checked ? ' checked' : '').'> '.$langs->trans('AuvoRechnungsimportCreateOrder').'</label> <span class="classfortooltip" title="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportCreateOrderHelp')).'" aria-label="'.dol_escape_htmltag($langs->trans('AuvoRechnungsimportCreateOrderHelp')).'"><span class="fas fa-info-circle" aria-hidden="true"></span></span>';
			if ($stockOnBill && $hasStockable) {
				print ' <span class="opacitymedium small">'.$langs->trans('AuvoRechnungsimportStockOnBillHint').'</span>';
			}
			print '</div>';
		}
	}

