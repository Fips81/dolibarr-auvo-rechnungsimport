<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_newproduct.php';

/**
 * Validates submitted line fields and calculates server-side review totals.
 */
class AuvoRechnungsimportInvoiceValidationService
{
	/**
	 * Validate review values against the current destination schema without truncating invoice data.
	 *
	 * @param DoliDB $db
	 * @param AuvoRechnungsimportReviewRequest $request Parsed, untrusted form input
	 * @param string $supplierMode existing or new
	 * @param string $bankMode existing, new or skip
	 * @return array<int,array{field:string,length:int,max:int,line?:int}> Values that exceed their column limit
	 */
	public static function validateFieldLengths($db, $request, $supplierMode, $bankMode)
	{
		return AuvoRechnungsimportFieldLimits::validate($db, $request, $supplierMode, $bankMode);
	}

	/**
	 * Validate line inputs and recalculate net/gross amounts before invoice creation.
	 *
	 * @param AuvoRechnungsimportReviewRequest $request Parsed, untrusted form input
	 * @param array<int,array<string,mixed>> $invoiceLines Persisted lines padded for manual entry
	 * @param array<string,mixed> $extracted Extracted invoice totals
	 * @param bool $smallBusiness19 Force gross pricing and zero VAT
	 * @param bool $canCreateProduct Whether a product variant may be created
	 * @param bool $canCreateNewProduct Whether a new simple product may be created from a line
 * @param string $buyAccountMode hide, show or required: whether a new product needs its purchase accounting account
 * @param string $leftOutReasonMode required, optional or off: whether leaving out or deleting a line needs a reason
 * @param bool $newProductRefRequired Whether a new product needs a reference entered (else Dolibarr numbers it)
	 * @return array<string,mixed>
	 */
	public static function validateLines($request, array $invoiceLines, array $extracted, $smallBusiness19, $canCreateProduct, $canCreateNewProduct = false, $buyAccountMode = 'hide', $newProductRefRequired = true, $leftOutReasonMode = 'optional')
	{
		$result = array(
			'error' => '',
			'bookable_count' => 0,
			'has_positive_vat' => false,
			'net' => 0.0,
			'gross' => 0.0,
			'skipped_net' => 0.0,
			'skipped_gross' => 0.0,
			'net_mismatch' => false,
			'gross_mismatch' => false,
		);

		foreach ($invoiceLines as $i => $line) {
			$posted = $request->lines[$i] ?? array();
			if (!empty($posted['deleted'])) {
				// A deleted line is taken off the expected totals like an omitted one (its form fields are not sent any more,
				// so the amount comes from the recognized line). Without a VAT rate the gross amount cannot be taken off;
				// an info line without an amount (quantity 0 or price 0) needs none.
				// Same rules as AuvoRechnungsimportLeftOutLinesService::deletionAllowed(): a deletion that fails them is saved
				// as a left-out line, so it is back on the page with fields to add the reason or VAT rate.
				$deletedHasAmount = AuvoRechnungsimportLeftOutLinesService::hasAmount($line);
				if (!$smallBusiness19 && ($line['vat_rate'] ?? null) === null && $deletedHasAmount) {
					$result['error'] = 'AuvoRechnungsimportErrLeftOutVat';
					break;
				}
				if ($leftOutReasonMode === 'required' && $deletedHasAmount && trim((string) ($posted['left_out_reason'] ?? '')) === '') {
					$result['error'] = 'AuvoRechnungsimportErrLeftOutReason';
					break;
				}
				$deletedPriceBase = $smallBusiness19 || (($line['price_base'] ?? 'HT') === 'TTC') ? 'TTC' : 'HT';
				$deletedTotals = auvorechnungsimport_calculate_review_line_totals((float) ($line['qty'] ?? 0), (float) ($line['price'] ?? 0), $smallBusiness19 ? 0.0 : (float) ($line['vat_rate'] ?? 0), $deletedPriceBase);
				$result['skipped_net'] += $deletedTotals['net'];
				$result['skipped_gross'] += $deletedTotals['gross'];
				continue;
			}
			$mode = $posted['mode'] ?? 'book';
			$qtyInput = trim((string) ($posted['qty_input'] ?? ''));
			$priceInput = trim((string) ($posted['price_input'] ?? ''));
			$vatInput = trim((string) ($posted['vat_input'] ?? ''));
			$refInput = trim((string) ($posted['ref_supplier'] ?? ''));
			$productInput = (int) ($posted['product_input_id'] ?? 0);
			$createVariant = !empty($posted['create_variant']);
			$createProduct = !empty($posted['create_product']) && $canCreateNewProduct;
			$labelInput = trim((string) ($posted['label'] ?? ''));
			$hasInput = $labelInput !== '' || $refInput !== '' || $qtyInput !== '' || $priceInput !== '' || $vatInput !== '' || $productInput > 0 || $createVariant;
			if (!$hasInput) continue;

			// Only a left-out line with an amount needs its VAT rate and (when required) a reason; an info line
			// (quantity 0 or price 0) needs neither.
			$hasAmount = AuvoRechnungsimportLeftOutLinesService::hasAmount(array('qty' => price2num($qtyInput), 'price' => price2num($priceInput, 'MU')));
			if ($mode === 'skip' && $vatInput === '' && !$smallBusiness19 && $hasAmount) {
				$result['error'] = 'AuvoRechnungsimportErrLeftOutVat';
				break;
			}
			if ($mode === 'skip' && $leftOutReasonMode === 'required' && $hasAmount && trim((string) ($posted['left_out_reason'] ?? '')) === '') {
				$result['error'] = 'AuvoRechnungsimportErrLeftOutReason';
				break;
			}
			if ($mode !== 'skip' && ($labelInput === '' || $qtyInput === '' || (float) price2num($qtyInput) == 0 || $priceInput === '' || $vatInput === '')) {
				$result['error'] = 'AuvoRechnungsimportErrManualLine';
				break;
			}
			$vatNormalized = price2num($vatInput);
			$priceNormalized = price2num($priceInput, 'MU');
			if ($mode !== 'skip' && (!is_numeric($vatNormalized) || (float) $vatNormalized < 0 || (float) $vatNormalized > 100)) {
				$result['error'] = 'AuvoRechnungsimportErrVatRate';
				break;
			}
			if ($mode !== 'skip' && !is_numeric($priceNormalized)) {
				$result['error'] = 'AuvoRechnungsimportErrManualLine';
				break;
			}
			if ($mode === 'book' && $productInput <= 0 && auvorechnungsimport_new_product_ref_missing($newProductRefRequired, $createProduct, (string) ($posted['new_product_ref'] ?? ''))) {
				$result['error'] = 'AuvoRechnungsimportErrNewProductRef';
				break;
			}
			if ($mode === 'book' && $productInput <= 0 && auvorechnungsimport_new_product_label_missing($createProduct, (string) ($posted['new_product_label'] ?? ''))) {
				$result['error'] = 'AuvoRechnungsimportErrNewProductLabel';
				break;
			}
			if ($mode === 'book' && $productInput <= 0 && auvorechnungsimport_buy_account_missing($buyAccountMode, $createProduct, (string) ($posted['new_product_account'] ?? ''))) {
				$result['error'] = 'AuvoRechnungsimportErrNewProductAccount';
				break;
			}
			if ($mode === 'book' && $productInput <= 0 && !($createVariant && $canCreateProduct) && !$createProduct) {
				$result['error'] = 'AuvoRechnungsimportErrProductRequired';
				break;
			}

			$qty = (float) price2num($qtyInput);
			$unitPrice = (float) price2num($priceInput, 'MU');
			$vat = (float) price2num($vatInput);
			$priceBase = $posted['price_base'] ?? 'HT';
			$priceBase = $smallBusiness19 ? 'TTC' : (in_array($priceBase, array('HT', 'TTC'), true) ? $priceBase : (($line['price_base'] ?? 'HT') === 'TTC' ? 'TTC' : 'HT'));
			if ($smallBusiness19) $vat = 0.0;
			if ($mode !== 'skip' && $vat > 0) $result['has_positive_vat'] = true;
			$totals = auvorechnungsimport_calculate_review_line_totals($qty, $unitPrice, $vat, $priceBase);
			if ($mode === 'skip') {
				$result['skipped_net'] += $totals['net'];
				$result['skipped_gross'] += $totals['gross'];
			} else {
				$result['bookable_count']++;
				$result['net'] += $totals['net'];
				$result['gross'] += $totals['gross'];
			}
		}

		if ($result['error'] === '' && $result['bookable_count'] > 0) {
			$tolerance = max(0.02, 0.01 * $result['bookable_count']);
			$result['net_mismatch'] = isset($extracted['amount_ht']) && $extracted['amount_ht'] !== null
				&& abs($result['net'] - ((float) $extracted['amount_ht'] - $result['skipped_net'])) > $tolerance;
			$result['gross_mismatch'] = isset($extracted['amount_ttc']) && $extracted['amount_ttc'] !== null
				&& abs($result['gross'] - ((float) $extracted['amount_ttc'] - $result['skipped_gross'])) > $tolerance;
		}
		return $result;
	}
}
