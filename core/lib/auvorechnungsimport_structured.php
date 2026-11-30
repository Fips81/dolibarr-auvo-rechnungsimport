<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/*
 * Field lock for structured e-invoices (ZUGFeRD/Factur-X PDF, XRechnung CII/UBL).
 * The XML is the invoice: its mandatory invoice data is shown read-only and must not be
 * edited in the review. A mandatory value missing in the XML blocks invoice creation.
 * Pure functions only (no Dolibarr), so tests can load this file directly.
 * Mapping choices (supplier selection, take/skip against master data, product, line mode,
 * payment terms, bank data) stay editable and are not handled here.
 */

/** Supplier fields taken read-only from the seller (BG-4/BG-5); take/skip against master data stays possible. */
const AUVORECHNUNGSIMPORT_STRUCTURED_SUPPLIER_FIELDS = array('name', 'address', 'zip', 'town', 'country', 'vat', 'tax_id');

/**
 * Whether the extraction method comes from structured e-invoice data.
 *
 * @param string|null $method ImportedInvoice::extraction_method ('facturx', 'xml-cii', 'xml-ubl', 'text', ...)
 * @return bool
 */
function auvorechnungsimport_is_structured_method($method)
{
	$method = (string) $method;
	return $method === 'facturx' || strpos($method, 'xml-') === 0;
}

/**
 * Read-only values from freshly parsed e-invoice fields (auvorechnungsimport_einvoice_to_fields()).
 *
 * @param array<string,mixed> $fields
 * @return array{invoice_ref:string,invoice_date:string,supplier:array<string,string>,lines:array<int,array<string,mixed>>}
 */
function auvorechnungsimport_structured_locked_values(array $fields)
{
	$seller = is_array($fields['supplier'] ?? null) ? $fields['supplier'] : array();
	$supplier = array();
	foreach (AUVORECHNUNGSIMPORT_STRUCTURED_SUPPLIER_FIELDS as $field) $supplier[$field] = trim((string) ($seller[$field] ?? ''));
	if ($supplier['name'] === '') $supplier['name'] = trim((string) ($fields['supplier_name'] ?? ''));
	// VAT ID only from BT-31. Never fall back to fields['supplier_vat']: the reader fills that with the
	// tax number (BT-32) when no VAT ID exists, and a tax number must never appear as a VAT ID.
	if ($supplier['tax_id'] === '') $supplier['tax_id'] = trim((string) ($fields['supplier_tax_id'] ?? ''));
	$supplier['country'] = strtoupper($supplier['country']);
	$lines = array();
	foreach (is_array($fields['lines'] ?? null) ? $fields['lines'] : array() as $line) {
		if (!is_array($line)) continue;
		$lines[] = array(
			'label' => trim((string) ($line['label'] ?? '')),
			'ref_supplier' => trim((string) ($line['ref_supplier'] ?? '')),
			'qty' => isset($line['qty']) && $line['qty'] !== '' ? (float) $line['qty'] : null,
			'price' => isset($line['price']) && $line['price'] !== '' ? (float) $line['price'] : null,
			'vat_rate' => isset($line['vat_rate']) && $line['vat_rate'] !== '' ? (float) $line['vat_rate'] : null,
			'price_base' => ($line['price_base'] ?? 'HT') === 'TTC' ? 'TTC' : 'HT',
			'unit_code' => (string) ($line['unit_code'] ?? ''),
			'source' => (string) ($line['source'] ?? 'line'),
		);
	}
	return array(
		'invoice_ref' => trim((string) ($fields['invoice_ref'] ?? '')),
		'invoice_date' => trim((string) ($fields['invoice_date'] ?? '')),
		'supplier' => $supplier,
		'lines' => $lines,
	);
}

/**
 * An information-only line: quantity and price both present and 0. Some senders put
 * delivery-note or order references into such a line instead of a note.
 *
 * @param array<string,mixed> $line
 * @return bool
 */
function auvorechnungsimport_is_info_line(array $line)
{
	return isset($line['qty'], $line['price']) && $line['qty'] !== '' && $line['price'] !== ''
		&& (float) $line['qty'] == 0 && (float) $line['price'] == 0;
}

/**
 * Mandatory values missing in the e-invoice. Each entry names the review field and the EN 16931 term.
 * Rules match the review's own requirements (full supplier address per § 14 UStG, German supplier
 * needs VAT ID or tax number, booked line needs description, quantity, price and an explicit VAT rate).
 *
 * @param array<string,mixed> $locked Result of auvorechnungsimport_structured_locked_values()
 * @return array<int,array{key:string,bt:string,line?:int}>
 */
function auvorechnungsimport_structured_missing(array $locked)
{
	$missing = array();
	if (($locked['invoice_ref'] ?? '') === '') $missing[] = array('key' => 'invoice_ref', 'bt' => 'BT-1');
	if (($locked['invoice_date'] ?? '') === '') $missing[] = array('key' => 'invoice_date', 'bt' => 'BT-2');
	$supplier = $locked['supplier'] ?? array();
	foreach (array('name' => 'BT-27', 'address' => 'BT-35', 'zip' => 'BT-38', 'town' => 'BT-37', 'country' => 'BT-40') as $field => $term) {
		if (trim((string) ($supplier[$field] ?? '')) === '') $missing[] = array('key' => 'supplier_'.$field, 'bt' => $term);
	}
	$lines = $locked['lines'] ?? array();
	if (empty($lines)) $missing[] = array('key' => 'lines', 'bt' => 'BG-25');
	foreach ($lines as $i => $line) {
		if (($line['label'] ?? '') === '') $missing[] = array('key' => 'line_label', 'bt' => 'BT-153', 'line' => $i);
		// Quantity 0 at price 0 is an information line (e.g. "Lieferschein ... vom ..."):
		// BT-129 is present, the line is skipped, not booked.
		if (($line['qty'] ?? null) === null || ((float) $line['qty'] == 0 && !auvorechnungsimport_is_info_line($line))) $missing[] = array('key' => 'line_qty', 'bt' => 'BT-129', 'line' => $i);
		if (($line['price'] ?? null) === null) $missing[] = array('key' => 'line_price', 'bt' => 'BT-146', 'line' => $i);
		if (($line['vat_rate'] ?? null) === null) $missing[] = array('key' => 'line_vat', 'bt' => 'BT-152', 'line' => $i);
	}
	return $missing;
}

/**
 * Put the read-only values into the persisted review data, keeping review choices
 * (product, line mode, learned mapping info) from the stored lines by position.
 * Lines beyond the e-invoice's lines (manual additions) are dropped.
 *
 * @param array<string,mixed> $extracted Persisted extracted_data
 * @param array<string,mixed> $locked Result of auvorechnungsimport_structured_locked_values()
 * @return array<string,mixed>
 */
function auvorechnungsimport_structured_apply_to_extracted(array $extracted, array $locked)
{
	$extracted['invoice_ref'] = $locked['invoice_ref'];
	$extracted['invoice_date'] = $locked['invoice_date'];
	$seller = is_array($extracted['supplier'] ?? null) ? $extracted['supplier'] : array();
	foreach (AUVORECHNUNGSIMPORT_STRUCTURED_SUPPLIER_FIELDS as $field) $seller[$field] = $locked['supplier'][$field];
	$extracted['supplier'] = $seller;
	$extracted['supplier_name'] = $locked['supplier']['name'];
	$extracted['supplier_vat'] = $locked['supplier']['vat'];
	$extracted['supplier_tax_id'] = $locked['supplier']['tax_id'];
	$extracted['supplier_country'] = $locked['supplier']['country'];
	$stored = is_array($extracted['lines'] ?? null) ? array_values($extracted['lines']) : array();
	$lines = array();
	foreach ($locked['lines'] as $i => $line) {
		$merged = is_array($stored[$i] ?? null) ? $stored[$i] : array();
		foreach (array('label', 'ref_supplier', 'qty', 'price', 'vat_rate', 'price_base', 'unit_code') as $key) $merged[$key] = $line[$key];
		if (!isset($merged['source'])) $merged['source'] = $line['source'];
		$merged['total'] = (float) ($line['qty'] ?? 0) * (float) ($line['price'] ?? 0);
		$lines[] = $merged;
	}
	$extracted['lines'] = $lines;
	return $extracted;
}

/**
 * Supplier decision for a structured e-invoice, from identifier matches (VAT ID / tax number).
 * One match: that partner, not changeable. Several: blocked (no choice) until the duplicates are cleaned up.
 * None ("unmatched"): the selection stays free, so an existing partner whose VAT ID / tax number is not
 * maintained yet (or an e-invoice with a wrong identifier) can still be assigned; a new supplier can be
 * created if allowed. Without any identifier in the XML the normal selection stays available as well.
 *
 * @param array{by:string,ids:array<int,int>} $match Result of auvorechnungsimport_structured_find_suppliers()
 * @param int $postedId Partner id chosen in the review (only used when several partners match)
 * @return array{locked:bool,mode:string,id:int,choices:array<int,int>,by:string,ambiguous:bool,unmatched:bool}
 */
function auvorechnungsimport_structured_supplier_decision(array $match, $postedId)
{
	$ids = array_values(array_unique(array_map('intval', $match['ids'] ?? array())));
	$by = (string) ($match['by'] ?? 'none');
	if ($by === 'none') return array('locked' => false, 'mode' => '', 'id' => 0, 'choices' => array(), 'by' => $by, 'ambiguous' => false, 'unmatched' => false);
	if (count($ids) === 1) return array('locked' => true, 'mode' => 'existing', 'id' => $ids[0], 'choices' => $ids, 'by' => $by, 'ambiguous' => false, 'unmatched' => false);
	// Ambiguous identifier: no partner is used and nothing can be chosen; creation stays blocked.
	if (count($ids) > 1) return array('locked' => true, 'mode' => 'existing', 'id' => 0, 'choices' => $ids, 'by' => $by, 'ambiguous' => true, 'unmatched' => false);
	// No partner has the identifier: free selection (an existing partner or, if allowed, a new one).
	return array('locked' => false, 'mode' => '', 'id' => 0, 'choices' => array(), 'by' => $by, 'ambiguous' => false, 'unmatched' => true);
}

/**
 * Comparable form of a supplier identifier: VAT ID upper case without blanks, dots and dashes; tax number digits only
 * (the same normalization as the identifier search).
 *
 * @param string $field 'vat' or 'tax_id'
 * @param string $value
 * @return string
 */
function auvorechnungsimport_supplier_identifier_normalize($field, $value)
{
	if ($field === 'tax_id') return (string) preg_replace('/[^0-9]/', '', (string) $value);
	return strtoupper((string) preg_replace('/[\s.\-]/', '', (string) $value));
}

/**
 * How an identifier of an e-invoice without matching partner (see auvorechnungsimport_structured_supplier_decision(),
 * "unmatched") relates to the existing partner chosen by the user:
 *  - 'fill':     the partner has no value yet; the one from the invoice can be taken over (then the partner is found
 *                automatically next time)
 *  - 'conflict': the partner has a different value; it is never overwritten, the invoice gets a note instead
 *  - 'same' or '' (nothing to do: equal, or the invoice has no value)
 *
 * @param string $field 'vat' or 'tax_id'
 * @param string $current Value of the chosen partner
 * @param string $recognized Value of the e-invoice
 * @return string
 */
function auvorechnungsimport_supplier_identifier_rule($field, $current, $recognized)
{
	if (!in_array($field, array('vat', 'tax_id'), true)) return '';
	$current = auvorechnungsimport_supplier_identifier_normalize($field, $current);
	$recognized = auvorechnungsimport_supplier_identifier_normalize($field, $recognized);
	if ($recognized === '') return '';
	if ($current === '') return 'fill';
	return $current === $recognized ? 'same' : 'conflict';
}
