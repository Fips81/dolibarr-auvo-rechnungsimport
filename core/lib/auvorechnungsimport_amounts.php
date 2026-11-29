<?php

/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Kept separate from the larger module helper library so the review's amount
 * calculation can be shared by server-side validation and rendering, and
 * loaded by standalone regression tests without bootstrapping all of Dolibarr.
 * This separation was introduced following code review feedback.
 *
 * Calculate the rounded net and gross totals for one invoice review line.
 *
 * This mirrors Dolibarr's line-level HT/TTC conversion at the module's
 * default two-decimal total precision. Each line is rounded before invoice
 * totals are summed, as in SupplierInvoice::addline().
 *
 * @param float $quantity
 * @param float $unitPrice Unit price in the selected price base
 * @param float $vatRate VAT percentage
 * @param string $priceBase HT or TTC
 * @return array{net:float,gross:float}
 */
function auvorechnungsimport_calculate_review_line_totals($quantity, $unitPrice, $vatRate, $priceBase = 'HT')
{
	$base = (float) $quantity * (float) $unitPrice;
	$vatRate = (float) $vatRate;

	if ($priceBase === 'TTC') {
		$gross = round($base, 2);
		$net = $vatRate > 0 ? round($gross / (1 + $vatRate / 100), 2) : $gross;
	} else {
		$net = round($base, 2);
		$gross = round($net * (1 + $vatRate / 100), 2);
	}

	return array('net' => $net, 'gross' => $gross);
}

/**
 * Whether a document text declares the small-business rule (Kleinunternehmerregelung).
 * "§ 19" alone is not enough (it also appears in terms and conditions): the Act has to be named,
 * or the word "Kleinunternehmer" has to stand together with "§ 19".
 *
 * @param string $text
 * @return bool
 */
function auvorechnungsimport_text_declares_small_business($text)
{
	$text = (string) $text;
	$act = '/(?:§|paragraph)\s*19(?:\s*,?\s*Abs(?:atz)?\.?\s*\d+)?(?:\s*,?\s*(?:Satz|S\.)\s*\d+)?\s*,?\s*(?:UStG|Umsatzsteuergesetz)/iu';
	if (preg_match($act, $text)) return true;
	return preg_match('/Kleinunternehmer/iu', $text) === 1 && preg_match('/(?:§|paragraph)\s*19(?=\s|[,.;:]|$)/iu', $text) === 1;
}

/**
 * Kleinbetragsrechnung limit in EUR gross (§ 33 UStDV): up to this amount an invoice needs no tax number or VAT ID.
 */
const AUVORECHNUNGSIMPORT_SMALL_AMOUNT_LIMIT = 250.0;

/**
 * Whether a German supplier's invoice lacks both VAT ID and tax number although it is above the
 * small-amount limit (§ 14 Abs. 4 Nr. 2 UStG; § 33 UStDV exempts invoices up to 250 EUR gross).
 * Only the German rule is implemented; other countries are never reported.
 *
 * @param string $country Supplier country ISO code
 * @param string $vat Supplier VAT ID
 * @param string $taxId Supplier tax number
 * @param float|null $gross Gross invoice total (sign is ignored); null = unknown, treated as above the limit
 * @param bool $ignoreLimit Report regardless of the amount (strict mode: also invoices up to 250 EUR)
 * @return bool
 */
function auvorechnungsimport_german_tax_id_missing($country, $vat, $taxId, $gross, $ignoreLimit = false)
{
	if (strtoupper(trim((string) $country)) !== 'DE') return false;
	if (trim((string) $vat) !== '' || trim((string) $taxId) !== '') return false;
	return $ignoreLimit || $gross === null || abs((float) $gross) > AUVORECHNUNGSIMPORT_SMALL_AMOUNT_LIMIT;
}
