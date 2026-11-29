<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Standalone tests of the e-invoice reader (no Dolibarr needed):
 *   php tests/einvoice-tests.php [KoSIT testsuite instances dir]
 * The fixtures are XRechnungen written by AuVo E-Rechnung (dummy data).
 * With the KoSIT testsuite (tests/kosit-testsuite.sh downloads it), every
 * official sample must parse, its lines must add up to the net total, and
 * the CII and UBL variants of one case must give the same import fields.
 */

if (PHP_SAPI !== 'cli') {
	exit(1);
}
// Same as the module's helper (core/lib/auvorechnungsimport.lib.php)
/**
 * Same as the module helper: VAT ID without spaces, dots and dashes, upper case.
 *
 * @param mixed $vat
 * @return string
 */
function auvorechnungsimport_normalize_vat($vat)
{
	return strtoupper(preg_replace('/[\s.\-]/', '', (string) $vat));
}
require_once __DIR__.'/../core/lib/auvorechnungsimport_einvoice.php';

$passed = 0;
$failures = array();
/**
 * Count a passed check or remember the failure.
 *
 * @param bool $cond
 * @param string $label
 * @return void
 */
function check($cond, $label)
{
	global $passed, $failures;
	if ($cond) {
		$passed++;
	} else {
		$failures[] = $label;
	}
}
/**
 * Compare two values (numbers with a tolerance of half a cent).
 *
 * @param mixed $expected
 * @param mixed $actual
 * @param string $label
 * @return void
 */
function eq($expected, $actual, $label)
{
	$ok = $expected === $actual || (is_numeric($expected) && is_numeric($actual) && abs($expected - $actual) < 0.005);
	check($ok, $label.' (expected '.var_export($expected, true).', got '.var_export($actual, true).')');
}
/**
 * Parse one fixture file from tests/fixtures/.
 *
 * @param string $name Fixture file name
 * @return array<string,mixed>|null
 */
function load($name)
{
	return auvorechnungsimport_parse_einvoice(file_get_contents(__DIR__.'/fixtures/'.$name));
}
/**
 * Sum of quantity times price over all lines.
 *
 * @param array<string,mixed> $fields Fields from auvorechnungsimport_einvoice_to_fields()
 * @return float
 */
function lines_sum($fields)
{
	$sum = 0.0;
	foreach ($fields['lines'] as $l) {
		$sum += $l['qty'] * $l['price'];
	}
	return round($sum, 2);
}

// Not an e-invoice
check(auvorechnungsimport_parse_einvoice('<foo/>') === null, 'unknown XML is rejected');
check(auvorechnungsimport_parse_einvoice('not xml') === null, 'garbage is rejected');
check(auvorechnungsimport_parse_einvoice('') === null, 'empty input is rejected');
// this verifies the DTD/entity guard.
$dtdInvoice = str_replace('<Invoice ', '<!DOCTYPE Invoice [<!ENTITY harmless "expanded">]>'."\n".'<Invoice ', file_get_contents(__DIR__.'/fixtures/xrechnung-ubl-standard.xml'));
check(auvorechnungsimport_parse_einvoice($dtdInvoice) === null, 'DTD and entity declarations are rejected');

// UBL invoice: allowance, Skonto, two VAT rates
$inv = load('xrechnung-ubl-standard.xml');
check($inv !== null && $inv['syntax'] === 'ubl', 'UBL invoice parsed');
eq('RE2026-0700', $inv['document']['id'], 'BT-1');
eq('380', $inv['document']['type_code'], 'BT-3');
eq('2026-06-01', $inv['document']['issue_date'], 'BT-2');
eq('2026-06-15', $inv['document']['due_date'], 'BT-9');
eq('991-33333TEST-33', $inv['document']['buyer_reference'], 'BT-10');
eq('BEST-4711', $inv['document']['order_reference'], 'BT-13');
eq('MUSTER GMBH', $inv['seller']['name'], 'BT-27');
eq('DE811111111', $inv['seller']['vat_id'], 'BT-31');
eq('HRB 12345', $inv['seller']['legal_id'], 'BT-30');
eq('Erika Mustermann', $inv['seller']['contact']['name'] ?? null, 'BT-41');
eq(array('scheme' => '0204', 'id' => '991-33333TEST-33'), $inv['buyer']['endpoint'], 'BT-49');
eq(2, count($inv['lines']), 'lines');
eq(1, count($inv['allowances']), 'document allowance');
eq(2, count($inv['vat_breakdown']), 'two VAT rates');
eq(961.40, $inv['totals']['grand_total'], 'BT-112');
eq("Zahlbar innerhalb 14 Tagen.\n#SKONTO#TAGE=7#PROZENT=2.00#", $inv['document']['payment_terms'], 'BT-20');
eq('DE02120300000000202051', $inv['payment']['means'][0]['iban'] ?? null, 'BT-84');
$f = auvorechnungsimport_einvoice_to_fields($inv);
eq('DE811111111', $f['supplier_vat'], 'import: supplier VAT');
eq(961.40, $f['amount_ttc'], 'import: gross total');
eq(820.00, $f['amount_ht'], 'import: net total');
eq(3, count($f['lines']), 'import: 2 lines + allowance line');
eq(820.00, lines_sum($f), 'import: lines add up to the net total');
eq(95.0, $f['lines'][0]['price'], 'import: unit price');
eq(-60.0, $f['lines'][2]['price'], 'import: allowance as negative line');

// CII invoice with Skonto: same content must read the same
$cii = load('xrechnung-cii-skonto.xml');
check($cii !== null && $cii['syntax'] === 'cii', 'CII invoice parsed');
eq('2026-06-15', $cii['document']['due_date'], 'CII BT-9');
eq("Zahlbar innerhalb 14 Tagen. #Bei Zahlung innerhalb 7 Tagen 2 % Skonto.\n#SKONTO#TAGE=7#PROZENT=2.00#", $cii['document']['payment_terms'], 'CII BT-20');
$fc = auvorechnungsimport_einvoice_to_fields($cii);
eq(lines_sum($fc), $fc['amount_ht'], 'CII lines add up to the net total');

// Credit note (UBL CreditNote)
$cn = load('xrechnung-ubl-gutschrift.xml');
check($cn !== null && $cn['document']['is_credit_note'], 'credit note recognised');
eq('381', $cn['document']['type_code'], 'credit note BT-3');
eq('2026-06-30', $cn['document']['due_date'], 'credit note BT-9 from PaymentMeans');
eq('RE2026-0700', $cn['document']['preceding_invoices'][0]['ref'] ?? null, 'BG-3');
eq(1, count($cn['lines']), 'credit note line');
eq(1.0, $cn['lines'][0]['quantity'], 'CreditedQuantity');
$fcn = auvorechnungsimport_einvoice_to_fields($cn);
check($fcn['is_credit_note'] === true, 'import: credit note flag');

// Partial invoice of a small business: tax number, exemption, attachment
$ab = load('xrechnung-ubl-abschlag.xml');
eq('326', $ab['document']['type_code'], '326');
eq('', $ab['seller']['vat_id'], 'no VAT ID');
eq('22/180/80394', $ab['seller']['tax_id'], 'BT-32');
eq('E', $ab['vat_breakdown'][0]['category'] ?? null, 'category E');
check(($ab['vat_breakdown'][0]['exemption_reason'] ?? '') !== '', 'BT-120');
eq("Datum;Stunden\n", $ab['attachments'][0]['content'] ?? null, 'BG-24 decoded');
eq('Stundennachweis.csv', $ab['attachments'][0]['name'] ?? null, 'BG-24 file name');
$fab = auvorechnungsimport_einvoice_to_fields($ab);
eq('22/180/80394', $fab['supplier_tax_id'], 'import: tax number for supplier matching');
eq('22/180/80394', $fab['supplier_vat'], 'import: tax number as fallback identifier');
eq(1, $fab['attachments'], 'import: attachment count');

// CII with two attachments
$an = load('xrechnung-cii-anlagen.xml');
eq(2, count($an['attachments']), 'CII attachments');
eq('application/pdf', $an['attachments'][0]['mime'] ?? null, 'CII attachment MIME type');
check(strpos($an['attachments'][0]['content'] ?? '', '%PDF') === 0, 'CII attachment content decoded');

// Official KoSIT testsuite (optional)
$dir = $argv[1] ?? getenv('KOSIT_TESTSUITE') ?: '';
if ($dir !== '' && is_dir($dir)) {
	// Differences that are in the testsuite data itself, not in the reader
	// 01.03/01.04: the comprehensive samples name the seller contact differently (CII DepartmentName
	// "Testorganisation", UBL Name "Tim Tester"); phone and e-mail agree.
	$knownDataDiffs = array('order_reference', '01.21:supplier_vat', '01.21:supplier', '01.20:supplier', '03.06:supplier', '01.01:preceding_invoices', '01.03:supplier_contact', '01.04:supplier_contact');
	$n = 0;
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
		$file = (string) $file;
		if (substr($file, -4) !== '.xml') {
			continue;
		}
		$n++;
		$p = auvorechnungsimport_parse_einvoice(file_get_contents($file));
		check($p !== null, 'KoSIT '.basename($file).' parsed');
		if ($p === null) {
			continue;
		}
		$fields = auvorechnungsimport_einvoice_to_fields($p);
		// qty x unit price is rounded per line: a few cents of drift are normal
		if ($p['totals']['tax_basis'] !== null) {
			check(abs($p['totals']['tax_basis'] - lines_sum($fields)) <= 0.02, 'KoSIT '.basename($file).' lines add up to the net total');
		}
		// Plausibility hints: the official samples are consistent, except these
		// (05.01a states an amount due that differs from the total; the minimal
		// samples name no seller tax ID)
		$hintKeys = array_column(auvorechnungsimport_check_einvoice($p), 'key');
		$expectedHints = array('05.01a-INVOICE_ubl.xml' => array('DuePayable'), '01.05_minimal_test_ubl.xml' => array('MissingSellerTaxId'), '01.05_minimal_test_uncefact.xml' => array('MissingSellerTaxId'));
		eq($expectedHints[basename($file)] ?? array(), $hintKeys, 'KoSIT '.basename($file).' plausibility hints');
		if (substr($file, -13) === '_uncefact.xml' && is_file($ubl = substr($file, 0, -13).'_ubl.xml')) {
			$fu = auvorechnungsimport_einvoice_to_fields(auvorechnungsimport_parse_einvoice(file_get_contents($ubl)));
			$case = substr(basename($file), 0, 5);
			foreach ($fields as $k => $v) {
				if ($k === 'syntax' || in_array($k, $knownDataDiffs, true) || in_array($case.':'.$k, $knownDataDiffs, true)) {
					continue;
				}
				check(json_encode($v) === json_encode($fu[$k] ?? null), 'KoSIT '.$case.' CII and UBL agree on '.$k);
			}
		}
	}
	echo "KoSIT testsuite: $n documents\n";
}

// Header data for the supplier invoice (due date, payment, references)
$std = auvorechnungsimport_einvoice_to_fields(load('xrechnung-ubl-standard.xml'));
$cii = auvorechnungsimport_einvoice_to_fields(load('xrechnung-cii-skonto.xml'));
eq('DE02120300000000202051', $std['iban'], 'IBAN (UBL)');
eq('BYLADEM1001', $std['bic'], 'BIC (UBL)');
eq('58', $std['payment_means_code'], 'payment means code');
eq('2026-06-15', $std['due_date'], 'due date (UBL)');
eq('2026-06-15', $cii['due_date'], 'due date (CII)');
eq('2026-05-01', $std['period_start'], 'service period start');
eq('2026-05-31', $std['period_end'], 'service period end');
eq('BEST-4711', $std['order_reference'], 'order reference');
check(strpos($cii['payment_terms'], '#SKONTO#TAGE=7#PROZENT=2.00#') !== false, 'Skonto stays in the payment terms (CII)');
eq($std['iban'], $cii['iban'], 'CII and UBL give the same IBAN');
eq('VIR', auvorechnungsimport_payment_means_to_dolibarr('58'), 'means 58 -> VIR');
eq('VIR', auvorechnungsimport_payment_means_to_dolibarr('30'), 'means 30 -> VIR');
eq('PRE', auvorechnungsimport_payment_means_to_dolibarr('59'), 'means 59 -> PRE');
eq('', auvorechnungsimport_payment_means_to_dolibarr('1'), 'unknown means -> none');
$labels = array('order' => 'Order', 'contract' => 'Contract', 'buyer' => 'Buyer', 'reference' => 'Ref', 'period' => 'Period', 'terms' => 'Terms');
$note = auvorechnungsimport_header_note($std, $labels);
check(strpos($note, 'Order: BEST-4711') !== false, 'header note has the order reference');
check(strpos($note, 'Period: 2026-05-01 - 2026-05-31') !== false, 'header note has the period');
check(strpos($note, "\n") !== false && strpos($note, 'Terms: Zahlbar innerhalb 14 Tagen. / #SKONTO#') !== false, 'header note has the terms on one line');
eq('', auvorechnungsimport_header_note(array(), $labels), 'empty fields give no note');
eq('Order: F 261617', auvorechnungsimport_header_note(array('order_reference' => 'F 261617', 'buyer_reference' => 'F 261617'), $labels), 'buyer reference equal to the order number is shown once');
eq('ZUGFeRD/Factur-X EXTENDED (CII)', auvorechnungsimport_einvoice_format_label('urn:cen.eu:en16931:2017#conformant#urn:factur-x.eu:1p0:extended', 'cii'), 'format: Factur-X EXTENDED');
eq('ZUGFeRD/Factur-X BASIC WL (CII)', auvorechnungsimport_einvoice_format_label('urn:factur-x.eu:1p0:basicwl', 'cii'), 'format: Factur-X BASIC WL');
eq('XRechnung 3.0 (UBL)', auvorechnungsimport_einvoice_format_label('urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0', 'ubl'), 'format: XRechnung with version');
eq('EN 16931 (CII)', auvorechnungsimport_einvoice_format_label('urn:cen.eu:en16931:2017', 'cii'), 'format: plain EN 16931');
eq('Period: 2026-05-01', auvorechnungsimport_header_note(array('period_start' => '2026-05-01', 'period_end' => '2026-05-01'), $labels), 'one-day period is shown once');

// Seller master data for creating a supplier
$sd = $std['supplier'];
check($sd['name'] !== '', 'seller name');
check($sd['zip'] !== '' && $sd['town'] !== '' && strlen($sd['country']) === 2, 'seller address and country code');
eq($sd['vat'], auvorechnungsimport_normalize_vat($sd['vat']), 'seller VAT ID is normalized');
foreach (array('name', 'address', 'zip', 'town', 'country', 'email', 'phone', 'vat') as $k) {
	eq($sd[$k], $cii['supplier'][$k], 'CII and UBL give the same seller '.$k);
}
eq('HRB 12345', $sd['legal_id'], 'seller registration number (UBL)');
// Seller contact (BG-6) is a person, not company data: kept apart from the company e-mail/phone.
$sc = $std['supplier_contact'];
eq('Erika Mustermann', $sc['name'], 'seller contact name (BT-41)');
check($sc['email'] !== '' || $sc['phone'] !== '', 'seller contact e-mail or phone (BT-42/43)');
eq('', $sd['phone'], 'no company phone from the seller contact');
$only = auvorechnungsimport_seller_details(array('name' => 'X GmbH', 'contact' => array('name' => 'Orth', 'email' => 'orth@x.example', 'phone' => '0651-1'), 'endpoint' => array('scheme' => 'EM', 'id' => 'rechnung@x.example')));
eq('rechnung@x.example', $only['email'], 'company e-mail = BT-34');
eq('', $only['phone'], 'company phone stays empty');
eq(array('name' => 'Orth', 'email' => 'orth@x.example', 'phone' => '0651-1'), auvorechnungsimport_seller_contact(array('contact' => array('name' => 'Orth', 'email' => 'orth@x.example', 'phone' => '0651-1'))), 'contact BT-41/42/43');
eq('', auvorechnungsimport_seller_details(array('endpoint' => array('scheme' => '0204', 'id' => '991-1')))['email'], 'a Leitweg-ID is no e-mail');
// BT-46: our customer number at the seller, used as supplier code; ids with a scheme are registry ids.
eq('108377', auvorechnungsimport_buyer_customer_number(array('ids' => array(array('id' => '4000001987650', 'scheme' => '0088'), array('id' => '108377', 'scheme' => '')))), 'customer number = buyer id without scheme');
eq('', auvorechnungsimport_buyer_customer_number(array('ids' => array(array('id' => '4000001987650', 'scheme' => '0088')))), 'a GLN is no customer number');
eq('', auvorechnungsimport_buyer_customer_number(null), 'no buyer, no customer number');
eq('', auvorechnungsimport_seller_details(array())['name'], 'no seller gives empty details');

// Credit note: reference to the invoice it corrects (BT-25) reaches the review fields
$gs = auvorechnungsimport_einvoice_to_fields(load('xrechnung-ubl-gutschrift.xml'));
check(!empty($gs['is_credit_note']), 'credit note is flagged');
eq('RE2026-0700', $gs['preceding_invoices'][0]['ref'] ?? null, 'credit note names the original invoice in the review fields');
check(lines_sum($gs) > 0, 'credit note lines are positive');

// Units (BT-130) -> Dolibarr units, buyer article number (BT-156)
eq('H', auvorechnungsimport_unit_code_to_dolibarr('HUR'), 'HUR -> H');
eq('P', auvorechnungsimport_unit_code_to_dolibarr('C62'), 'C62 -> P');
eq('P', auvorechnungsimport_unit_code_to_dolibarr('h87'), 'H87 -> P (lower case)');
eq('MO', auvorechnungsimport_unit_code_to_dolibarr('MON'), 'MON -> MO (month)');
eq('KG', auvorechnungsimport_unit_code_to_dolibarr('KGM'), 'KGM -> KG');
eq('', auvorechnungsimport_unit_code_to_dolibarr('XYZ'), 'unknown unit -> none');
eq('', auvorechnungsimport_unit_code_to_dolibarr(''), 'empty unit -> none');
check(array_key_exists('buyer_item_id', $std['lines'][0]), 'review lines carry the buyer article number');

// Plausibility hints: clean invoices give none, broken ones name the problem
foreach (array('xrechnung-ubl-standard.xml', 'xrechnung-cii-skonto.xml', 'xrechnung-cii-anlagen.xml', 'xrechnung-ubl-abschlag.xml', 'xrechnung-ubl-gutschrift.xml') as $fx) {
	eq(array(), auvorechnungsimport_check_einvoice(load($fx)), 'no hints for '.$fx);
}
$bad = load('xrechnung-ubl-standard.xml');
$bad['totals']['grand_total'] += 5;
$bad['totals']['line_total'] += 3;
$bad['document']['id'] = '';
$bad['seller']['vat_id'] = '';
$bad['seller']['tax_id'] = '';
$bad['seller']['legal_id'] = '';
$bad['document']['due_date'] = '';
$bad['document']['payment_terms'] = '';
$bad['vat_breakdown'][0]['category'] = 'Z';
$keys = array_column(auvorechnungsimport_check_einvoice($bad), 'key');
foreach (array('LineSum', 'TaxBasis', 'GrandTotal', 'DuePayable', 'VatRateZero', 'MissingInvoiceNumber', 'MissingSellerTaxId', 'MissingDue') as $k) {
	check(in_array($k, $keys, true), 'hint '.$k.' for a broken invoice');
}

echo "Passed: $passed\nFailed: ".count($failures)."\n";
foreach ($failures as $f) {
	echo "  - $f\n";
}
exit($failures ? 1 : 0);
