<?php
/*
 * Standalone checks for the structured e-invoice field lock (no Dolibarr needed):
 * which mandatory values count as missing, and how locked values are merged into review data.
 * Run with: php tests/structured-lock-tests.php
 */

if (PHP_SAPI !== 'cli') exit(1);

// Same as the module's helper (core/lib/auvorechnungsimport.lib.php)
/**
 * @param mixed $vat
 * @return string
 */
function auvorechnungsimport_normalize_vat($vat)
{
	return strtoupper(preg_replace('/[\s.\-]/', '', (string) $vat));
}
require_once __DIR__.'/../core/lib/auvorechnungsimport_einvoice.php';
require_once __DIR__.'/../core/lib/auvorechnungsimport_structured.php';
require_once __DIR__.'/../core/lib/auvorechnungsimport_amounts.php';
require_once __DIR__.'/../core/lib/auvorechnungsimport_address.php';

$checks = 0;
/**
 * Count a passed check or stop with the failure.
 *
 * @param bool $condition
 * @param string $label
 * @return void
 */
function check($condition, $label)
{
	global $checks;
	if (!$condition) {
		fwrite(STDERR, "FAIL: $label\n");
		exit(1);
	}
	$checks++;
}
/**
 * Keys of the missing values, with "#line" for line values.
 *
 * @param array<int,array<string,mixed>> $missing Result of auvorechnungsimport_structured_missing()
 * @return array<int,string>
 */
function missing_keys(array $missing)
{
	return array_map(function ($m) { return $m['key'].(isset($m['line']) ? '#'.$m['line'] : ''); }, $missing);
}
/**
 * Parse an e-invoice XML and return its locked values.
 *
 * @param string $xml
 * @return array<string,mixed>
 */
function locked_from_xml($xml)
{
	$inv = auvorechnungsimport_parse_einvoice($xml);
	check($inv !== null, 'fixture parses');
	return auvorechnungsimport_structured_locked_values(auvorechnungsimport_einvoice_to_fields($inv));
}

check(auvorechnungsimport_is_structured_method('facturx'), 'facturx is structured');
check(auvorechnungsimport_is_structured_method('xml-cii') && auvorechnungsimport_is_structured_method('xml-ubl'), 'xml-* is structured');
check(!auvorechnungsimport_is_structured_method('text') && !auvorechnungsimport_is_structured_method('text+ocr') && !auvorechnungsimport_is_structured_method(''), 'text/OCR is not structured');

// Every bundled fixture is a complete invoice: nothing may count as missing.
foreach (glob(__DIR__.'/fixtures/*.xml') as $fixture) {
	$locked = locked_from_xml(file_get_contents($fixture));
	check(auvorechnungsimport_structured_missing($locked) === array(), basename($fixture).': complete, missing='.implode(',', missing_keys(auvorechnungsimport_structured_missing($locked))));
	check($locked['invoice_ref'] !== '' && $locked['supplier']['name'] !== '' && count($locked['lines']) > 0, basename($fixture).': locked values read');
}

// A seller with only a tax number (BT-32): the reader puts it into supplier_vat as a matching
// fallback, but the locked VAT ID must stay empty and the tax number must stay a tax number.
$taxOnly = auvorechnungsimport_structured_locked_values(array(
	'supplier_vat' => '1825003663',
	'supplier_tax_id' => '12 345 67890',
	'supplier' => array('name' => 'Verein', 'vat' => '', 'tax_id' => '12 345 67890', 'country' => 'DE'),
	'lines' => array(),
));
check($taxOnly['supplier']['vat'] === '', 'tax number is never used as VAT ID');
check($taxOnly['supplier']['tax_id'] === '12 345 67890', 'tax number stays in the tax number field');

// Missing header values, supplier address and line values are reported with their EN 16931 term.
$base = locked_from_xml(file_get_contents(__DIR__.'/fixtures/xrechnung-ubl-standard.xml'));
$broken = $base;
$broken['invoice_date'] = '';
$broken['supplier']['address'] = '';
$broken['lines'][0]['vat_rate'] = null;
$broken['lines'][0]['qty'] = 0.0;
$missing = auvorechnungsimport_structured_missing($broken);
$keys = missing_keys($missing);
check(in_array('invoice_date', $keys, true), 'missing invoice date reported');
check(in_array('supplier_address', $keys, true), 'missing street reported (full address per § 14 UStG)');
check(in_array('line_vat#0', $keys, true) && in_array('line_qty#0', $keys, true), 'missing line VAT rate and zero quantity reported');
$terms = array();
foreach ($missing as $m) $terms[$m['key']] = $m['bt'];
check($terms['invoice_date'] === 'BT-2' && $terms['supplier_address'] === 'BT-35', 'EN 16931 terms attached');

// Quantity 0 at price 0 is an information line (delivery note reference), not a missing quantity.
$info = $base;
$info['lines'][0]['qty'] = 0.0;
$info['lines'][0]['price'] = 0.0;
check(!in_array('line_qty#0', missing_keys(auvorechnungsimport_structured_missing($info)), true), 'information line (qty 0, price 0) is not missing BT-129');
check(auvorechnungsimport_is_info_line($info['lines'][0]) && !auvorechnungsimport_is_info_line($broken['lines'][0]), 'only qty 0 at price 0 is an information line');

// 0 % is an explicit rate, not a missing one.
$zero = $base;
$zero['lines'][0]['vat_rate'] = 0.0;
check(!in_array('line_vat#0', missing_keys(auvorechnungsimport_structured_missing($zero)), true), '0 % VAT is not missing');

// A German supplier without VAT ID and tax number is only a warning (invoices up to 250 EUR need neither), never a missing field.
$de = $base;
$de['supplier']['country'] = 'DE';
$de['supplier']['vat'] = '';
$de['supplier']['tax_id'] = '';
check(!in_array('supplier_vat_or_tax_id', missing_keys(auvorechnungsimport_structured_missing($de)), true), 'German supplier without VAT ID and tax number is not a blocking missing field');

$empty = $base;
$empty['lines'] = array();
check(in_array('lines', missing_keys(auvorechnungsimport_structured_missing($empty)), true), 'e-invoice without lines is incomplete');

// Merge into review data: document values win, review choices survive by position, extra lines are dropped.
$stored = array(
	'invoice_ref' => 'EDITED',
	'supplier' => array('name' => 'Edited name', 'email' => 'keep@example.org'),
	'lines' => array(
		array('label' => 'edited label', 'qty' => 99, 'price' => 1, 'fk_product' => 42, 'mode' => 'cost', 'match_source' => 'learned_label'),
		array('label' => 'manual extra', 'qty' => 1, 'price' => 5, 'fk_product' => 0, 'mode' => 'book'),
	),
);
$one = $base;
$one['lines'] = array($base['lines'][0]);
$merged = auvorechnungsimport_structured_apply_to_extracted($stored, $one);
check($merged['invoice_ref'] === $base['invoice_ref'], 'document invoice number wins over edited value');
check($merged['supplier']['name'] === $base['supplier']['name'] && $merged['supplier']['email'] === 'keep@example.org', 'locked supplier fields replaced, others kept');
check(count($merged['lines']) === 1, 'manual extra line dropped');
check($merged['lines'][0]['label'] === $base['lines'][0]['label'] && $merged['lines'][0]['qty'] === $base['lines'][0]['qty'], 'line values from the document');
check($merged['lines'][0]['fk_product'] === 42 && $merged['lines'][0]['mode'] === 'cost' && $merged['lines'][0]['match_source'] === 'learned_label', 'review choices kept');


// Identifier-based supplier decision for e-invoices.
$d = auvorechnungsimport_structured_supplier_decision(array('by' => 'vat', 'ids' => array(7)), 99);
check($d['locked'] && $d['mode'] === 'existing' && $d['id'] === 7, 'one VAT match: that partner, posted id ignored');
$d = auvorechnungsimport_structured_supplier_decision(array('by' => 'tax_id', 'ids' => array(7, 8)), 8);
check($d['locked'] && $d['ambiguous'] && $d['id'] === 0 && $d['choices'] === array(7, 8), 'several matches: blocked, even a posted id among them is not used');
$d = auvorechnungsimport_structured_supplier_decision(array('by' => 'vat', 'ids' => array(7, 8)), 99);
check($d['id'] === 0, 'several matches: foreign posted id rejected');
$d = auvorechnungsimport_structured_supplier_decision(array('by' => 'vat', 'ids' => array()), 5);
check(!$d['locked'] && $d['unmatched'] && $d['by'] === 'vat', 'no match: selection stays free, marked as unmatched');
$d = auvorechnungsimport_structured_supplier_decision(array('by' => 'tax_id', 'ids' => array()), 5);
check(!$d['locked'] && $d['unmatched'] && $d['by'] === 'tax_id', 'no match by tax number: selection stays free');
$d = auvorechnungsimport_structured_supplier_decision(array('by' => 'none', 'ids' => array()), 5);
check(!$d['locked'] && !$d['unmatched'], 'no identifier in the XML: selection stays free, not marked as unmatched');
// Identifiers of an unmatched e-invoice against the chosen partner: fill an empty field, never overwrite a different one.
check(auvorechnungsimport_supplier_identifier_rule('tax_id', '', '41/762/02349') === 'fill', 'partner without tax number: fill');
check(auvorechnungsimport_supplier_identifier_rule('tax_id', '4176202349', '41/762/02349') === 'same', 'tax number compared by digits');
check(auvorechnungsimport_supplier_identifier_rule('tax_id', '1234567890', '4176202349') === 'conflict', 'different tax number: conflict');
check(auvorechnungsimport_supplier_identifier_rule('vat', 'de 123.456-789', 'DE123456789') === 'same', 'VAT ID compared without blanks, dots, dashes, case');
check(auvorechnungsimport_supplier_identifier_rule('vat', 'DE999999999', 'DE123456789') === 'conflict', 'different VAT ID: conflict');
check(auvorechnungsimport_supplier_identifier_rule('vat', 'DE999999999', '') === '', 'invoice without VAT ID: nothing to do');
check(auvorechnungsimport_supplier_identifier_rule('email', '', 'a@b.de') === '', 'only VAT ID and tax number are identifiers');
// Small-business declaration: the Act has to be named; a bare "§ 19" (for example in terms) is not enough.
check(auvorechnungsimport_text_declares_small_business('Gemäß § 19 UStG wird keine Umsatzsteuer berechnet.'), '§ 19 UStG is detected');
check(auvorechnungsimport_text_declares_small_business('Kleinunternehmer im Sinne von § 19 Abs. 1 UStG'), '§ 19 Abs. 1 UStG is detected');
check(auvorechnungsimport_text_declares_small_business('Steuerbefreit nach § 19, Abs. 1 Umsatzsteuergesetz'), '§ 19, Abs. 1 Umsatzsteuergesetz is detected');
check(auvorechnungsimport_text_declares_small_business('Kleinunternehmer gemäß § 19.'), 'Kleinunternehmer together with § 19 is detected');
check(!auvorechnungsimport_text_declares_small_business('Haftung gemäß § 19 AGB, Umsatzsteuer 19 %'), 'a bare § 19 in terms is not a small-business declaration');
check(!auvorechnungsimport_text_declares_small_business('Zahlbar innerhalb von 19 Tagen, § 190 BGB'), '§ 190 and plain 19 are not detected');
// A trailing country is split off the town only when Dolibarr knows the name.
$countries = array('deutschland' => 'DE', 'germany' => 'DE', 'österreich' => 'AT', 'u s a' => 'US');
check(auvorechnungsimport_split_city_country('Musterstadt, Deutschland', $countries) === array('Musterstadt', 'DE'), 'known country after the town is split off');
check(auvorechnungsimport_split_city_country('Wien,  ÖSTERREICH', $countries) === array('Wien', 'AT'), 'case and spaces do not matter');
check(auvorechnungsimport_split_city_country('Frankfurt, Hessen', $countries) === array('Frankfurt, Hessen', ''), 'an unknown suffix stays part of the town');
check(auvorechnungsimport_split_city_country('Musterstadt', $countries) === array('Musterstadt', ''), 'a town without comma is unchanged');
check(auvorechnungsimport_split_city_country('Deutschland', $countries) === array('Deutschland', ''), 'a town that is itself a country name is kept');
check(auvorechnungsimport_split_city_country('Bonn, Deutschland', array()) === array('Bonn, Deutschland', ''), 'without a country list nothing is stripped');
echo "OK: ".$checks." structured lock checks passed.\n";
