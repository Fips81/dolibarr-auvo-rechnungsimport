<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

/**
 * Pure helpers of the supplier matching. Standalone (no Dolibarr) so tests can load it.
 */

/**
 * Whether a supplier found only by its name is a different company: the invoice and the supplier both have a VAT ID
 * and they differ, or both have a tax number and they differ. Then a "new supplier" must not be merged into it (#24),
 * else the invoice and its bank account would go to the wrong supplier. A missing identifier on either side is no
 * conflict, the name match stays as before.
 *
 * @param string $invoiceVat VAT ID on the invoice
 * @param string $invoiceTaxId Tax number on the invoice
 * @param string $supplierVat VAT ID of the supplier found by name (tva_intra)
 * @param string $supplierTaxId Tax number of the supplier found by name (idprof1, column siren)
 * @return bool
 */
function auvorechnungsimport_name_match_conflicts($invoiceVat, $invoiceTaxId, $supplierVat, $supplierTaxId)
{
	$normalizeVat = function ($vat) {
		return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $vat));
	};
	$a = $normalizeVat($invoiceVat);
	$b = $normalizeVat($supplierVat);
	if ($a !== '' && $b !== '' && $a !== $b) return true;
	// Same rule as the tax number match: digits only, at least 10 (shorter values are not a usable tax number).
	$c = (string) preg_replace('/[^0-9]/', '', (string) $invoiceTaxId);
	$d = (string) preg_replace('/[^0-9]/', '', (string) $supplierTaxId);
	if (strlen($c) >= 10 && strlen($d) >= 10 && $c !== $d) return true;
	return false;
}
