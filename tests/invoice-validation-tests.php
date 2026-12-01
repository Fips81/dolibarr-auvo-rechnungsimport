<?php
/*
 * Standalone checks for server-side invoice-line validation.
 * Run with: php tests/invoice-validation-tests.php
 */

if (PHP_SAPI !== 'cli') exit(1);

define('AUVORECHNUNGSIMPORT_LINE_MODES', array('book', 'cost', 'skip'));
// Stub of Dolibarr's price2num(): like Core, a non-numeric input stays non-numeric,
// so the service's is_numeric() guards are actually exercised.
/**
 * @param mixed $value
 * @param string $type
 * @return float|string Number, or the input itself if it is not numeric
 */
function price2num($value, $type = 'MU')
{
	$value = str_replace(',', '.', trim((string) $value));
	return is_numeric($value) ? (float) $value : $value;
}
// Use the real line-amount helper, not a copy, so the test follows production arithmetic.
require_once __DIR__.'/../core/lib/auvorechnungsimport_amounts.php';
require_once __DIR__.'/../class/service/invoicevalidation.service.php';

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

$request = (object) array('lines' => array(
	0 => array('mode' => 'book', 'label' => 'Service', 'qty_input' => '2', 'price_input' => '10', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 7),
	1 => array('mode' => 'skip', 'label' => 'Ignored', 'qty_input' => '1', 'price_input' => '5', 'vat_input' => '20', 'price_base' => 'HT', 'product_input_id' => 0),
));
$lines = array($request->lines[0], $request->lines[1]);
$valid = AuvoRechnungsimportInvoiceValidationService::validateLines($request, $lines, array('amount_ht' => 25, 'amount_ttc' => 29.8), false, false);
check($valid['error'] === '', 'valid book and skipped lines accepted');
check($valid['bookable_count'] === 1 && $valid['has_positive_vat'], 'bookable count and VAT flag');
check(abs($valid['net'] - 20) < 0.001 && abs($valid['gross'] - 23.8) < 0.001, 'bookable totals');
check(abs($valid['skipped_net'] - 5) < 0.001 && abs($valid['skipped_gross'] - 6) < 0.001, 'skipped totals');
check(!$valid['net_mismatch'] && !$valid['gross_mismatch'], 'full invoice totals subtract skipped rows');

// A deleted line is taken off the expected totals like an omitted one (issue #16): its fields are not posted, the amount comes from the recognized line.
$deletedLines = array(
	0 => array('qty' => 2, 'price' => 10, 'price_base' => 'HT', 'vat_rate' => 19),
	1 => array('qty' => 4, 'price' => 95, 'price_base' => 'HT', 'vat_rate' => 19),
);
$deletedRequest = (object) array('lines' => array(
	0 => array('mode' => 'book', 'label' => 'Service', 'qty_input' => '2', 'price_input' => '10', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 7),
	1 => array('deleted' => 1),
));
$deleted = AuvoRechnungsimportInvoiceValidationService::validateLines($deletedRequest, $deletedLines, array('amount_ht' => 400, 'amount_ttc' => 476), false, false);
check($deleted['error'] === '' && $deleted['bookable_count'] === 1, 'a deleted line is not booked');
check(abs($deleted['skipped_net'] - 380) < 0.001 && abs($deleted['skipped_gross'] - 452.2) < 0.001, 'a deleted line counts in the skipped totals');
check(!$deleted['net_mismatch'] && !$deleted['gross_mismatch'], 'full invoice totals subtract deleted rows');
$deletedOff = AuvoRechnungsimportInvoiceValidationService::validateLines($deletedRequest, $deletedLines, array('amount_ht' => 500, 'amount_ttc' => 595), false, false);
check($deletedOff['net_mismatch'] && $deletedOff['gross_mismatch'], 'a real difference is still found after a delete');

// Leaving out or deleting a line needs its VAT rate (the gross amount is taken off the expected total).
$noVatLines = array(
	0 => array('qty' => 2, 'price' => 10, 'price_base' => 'HT', 'vat_rate' => 19),
	1 => array('qty' => 4, 'price' => 95, 'price_base' => 'HT', 'vat_rate' => null),
);
$noVatDeleted = AuvoRechnungsimportInvoiceValidationService::validateLines((object) array('lines' => array(
	0 => array('mode' => 'book', 'label' => 'Service', 'qty_input' => '2', 'price_input' => '10', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 7),
	1 => array('deleted' => 1),
)), $noVatLines, array(), false, false);
check($noVatDeleted['error'] === 'AuvoRechnungsimportErrLeftOutVat', 'a deleted line without VAT rate is refused');
$noVatSkipped = AuvoRechnungsimportInvoiceValidationService::validateLines((object) array('lines' => array(
	0 => array('mode' => 'book', 'label' => 'Service', 'qty_input' => '2', 'price_input' => '10', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 7),
	1 => array('mode' => 'skip', 'label' => 'Lieferung', 'qty_input' => '4', 'price_input' => '95', 'vat_input' => '', 'price_base' => 'HT'),
)), $noVatLines, array(), false, false);
check($noVatSkipped['error'] === 'AuvoRechnungsimportErrLeftOutVat', 'a left-out line without VAT rate is refused');
// Info lines without an amount ("Lieferschein ... vom ...", qty 0; bundle part, qty 10 x 0.00) need no VAT rate.
$infoLines = array(
	0 => array('qty' => 2, 'price' => 10, 'price_base' => 'HT', 'vat_rate' => 19),
	1 => array('qty' => 0, 'price' => 0, 'price_base' => 'HT', 'vat_rate' => null),
	2 => array('qty' => 10, 'price' => 0, 'price_base' => 'HT', 'vat_rate' => null),
);
$infoSkipped = AuvoRechnungsimportInvoiceValidationService::validateLines((object) array('lines' => array(
	0 => array('mode' => 'book', 'label' => 'Service', 'qty_input' => '2', 'price_input' => '10', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 7),
	1 => array('mode' => 'skip', 'label' => 'Lieferschein 4711 vom 01.11.2026', 'qty_input' => '0', 'price_input' => '0', 'vat_input' => '', 'price_base' => 'HT'),
	2 => array('mode' => 'skip', 'label' => 'Jugendball (Bundle-Teil)', 'qty_input' => '10', 'price_input' => '0,00', 'vat_input' => '', 'price_base' => 'HT'),
)), $infoLines, array('amount_ht' => 20, 'amount_ttc' => 23.8), false, false);
check($infoSkipped['error'] === '' && $infoSkipped['bookable_count'] === 1, 'left-out info lines without amount need no VAT rate');
check(!$infoSkipped['net_mismatch'] && !$infoSkipped['gross_mismatch'], 'left-out info lines do not change the totals');
$infoDeleted = AuvoRechnungsimportInvoiceValidationService::validateLines((object) array('lines' => array(
	0 => array('mode' => 'book', 'label' => 'Service', 'qty_input' => '2', 'price_input' => '10', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 7),
	1 => array('deleted' => 1),
	2 => array('deleted' => 1),
)), $infoLines, array('amount_ht' => 20, 'amount_ttc' => 23.8), false, false);
check($infoDeleted['error'] === '' && !$infoDeleted['gross_mismatch'], 'deleted info lines without amount need no VAT rate');
$smallDeleted = AuvoRechnungsimportInvoiceValidationService::validateLines((object) array('lines' => array(
	0 => array('mode' => 'book', 'label' => 'Service', 'qty_input' => '2', 'price_input' => '10', 'vat_input' => '0', 'price_base' => 'TTC', 'product_input_id' => 7),
	1 => array('deleted' => 1),
)), $noVatLines, array(), true, false);
check($smallDeleted['error'] === '', 'small business: a deleted line needs no VAT rate');

$mismatch = AuvoRechnungsimportInvoiceValidationService::validateLines($request, $lines, array('amount_ht' => 26, 'amount_ttc' => 29.8), false, false);
check($mismatch['net_mismatch'] && !$mismatch['gross_mismatch'], 'net and gross mismatch are detected independently');

$invalidRequest = (object) array('lines' => array(array('mode' => 'book', 'label' => 'No product', 'qty_input' => '1', 'price_input' => '10', 'vat_input' => '0', 'price_base' => 'HT', 'product_input_id' => 0)));
$invalid = AuvoRechnungsimportInvoiceValidationService::validateLines($invalidRequest, $invalidRequest->lines, array(), false, false);
check($invalid['error'] === 'AuvoRechnungsimportErrProductRequired', 'book mode requires a product');

$skipRequest = (object) array('lines' => array(array('mode' => 'skip', 'label' => '', 'qty_input' => '', 'price_input' => '', 'vat_input' => '', 'product_input_id' => 0)));
$skip = AuvoRechnungsimportInvoiceValidationService::validateLines($skipRequest, $skipRequest->lines, array(), false, false);
check($skip['error'] === '' && $skip['bookable_count'] === 0, 'empty skipped line is ignored');

$smallBusiness = (object) array('lines' => array(array('mode' => 'book', 'label' => 'Fee', 'qty_input' => '1', 'price_input' => '119', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 7)));
$small = AuvoRechnungsimportInvoiceValidationService::validateLines($smallBusiness, $smallBusiness->lines, array(), true, false);
check($small['error'] === '' && !$small['has_positive_vat'], 'small-business rule forces gross zero-VAT handling');
check(abs($small['net'] - 119) < 0.001 && abs($small['gross'] - 119) < 0.001, 'small-business amounts remain equal');

$badPrice = (object) array('lines' => array(array('mode' => 'book', 'label' => 'X', 'qty_input' => '1', 'price_input' => 'abc', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 7)));
$bad = AuvoRechnungsimportInvoiceValidationService::validateLines($badPrice, $badPrice->lines, array(), false, false);
check($bad['error'] === 'AuvoRechnungsimportErrManualLine', 'non-numeric price is rejected');

$badVat = (object) array('lines' => array(array('mode' => 'cost', 'label' => 'X', 'qty_input' => '1', 'price_input' => '10', 'vat_input' => 'n/a', 'price_base' => 'HT', 'product_input_id' => 0)));
$bad = AuvoRechnungsimportInvoiceValidationService::validateLines($badVat, $badVat->lines, array(), false, false);
check($bad['error'] === 'AuvoRechnungsimportErrVatRate', 'non-numeric VAT rate is rejected');

$zeroVat = (object) array('lines' => array(array('mode' => 'cost', 'label' => 'X', 'qty_input' => '1', 'price_input' => '10', 'vat_input' => '0', 'price_base' => 'HT', 'product_input_id' => 0)));
$zero = AuvoRechnungsimportInvoiceValidationService::validateLines($zeroVat, $zeroVat->lines, array(), false, false);
check($zero['error'] === '' && !$zero['has_positive_vat'], 'explicit 0 % VAT is valid and not treated as empty');

// A new product created from the line replaces the product choice, but needs a reference and the right.
$newProduct = (object) array('lines' => array(array('mode' => 'book', 'label' => 'Folie gelb', 'qty_input' => '31,5', 'price_input' => '3,14', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 0, 'create_product' => true, 'new_product_label' => 'Folie gelb', 'new_product_ref' => '621-022-126')));
$created = AuvoRechnungsimportInvoiceValidationService::validateLines($newProduct, $newProduct->lines, array(), false, false, true);
check($created['error'] === '' && $created['bookable_count'] === 1, 'book line with "create new product" and a reference is valid');
check(abs($created['net'] - 98.91) < 0.001, 'decimal quantity 31,5 x 3,14 = 98,91');
$denied = AuvoRechnungsimportInvoiceValidationService::validateLines($newProduct, $newProduct->lines, array(), false, false, false);
check($denied['error'] === 'AuvoRechnungsimportErrProductRequired', 'without the right to create products a product is still required');
$noRef = $newProduct;
$noRef->lines[0]['new_product_ref'] = '  ';
$missingRef = AuvoRechnungsimportInvoiceValidationService::validateLines($noRef, $noRef->lines, array(), false, false, true);
check($missingRef['error'] === 'AuvoRechnungsimportErrNewProductRef', 'a new product needs a reference');

// The label of a new article is always required (Dolibarr requires one for every article).
$noLabel = (object) array('lines' => array(array('mode' => 'book', 'label' => 'Folie gelb', 'qty_input' => '1', 'price_input' => '10', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 0, 'create_product' => true, 'new_product_label' => '  ', 'new_product_ref' => 'FOLIE', 'new_product_account' => '')));
$missingLabel = AuvoRechnungsimportInvoiceValidationService::validateLines($noLabel, $noLabel->lines, array(), false, false, true, 'hide', false);
check($missingLabel['error'] === 'AuvoRechnungsimportErrNewProductLabel', 'a new article needs a label');

// The reference of a new article is only an entry when required (setting, or numbering cannot assign one).
$refLine = (object) array('lines' => array(array('mode' => 'book', 'label' => 'Folie gelb', 'qty_input' => '1', 'price_input' => '10', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 0, 'create_product' => true, 'new_product_label' => 'Folie gelb', 'new_product_ref' => '', 'new_product_account' => '')));
$refRequired = AuvoRechnungsimportInvoiceValidationService::validateLines($refLine, $refLine->lines, array(), false, false, true, 'hide', true);
check($refRequired['error'] === 'AuvoRechnungsimportErrNewProductRef', 'an empty reference is an error when it is required');
$refAuto = AuvoRechnungsimportInvoiceValidationService::validateLines($refLine, $refLine->lines, array(), false, false, true, 'hide', false);
check($refAuto['error'] === '' && $refAuto['bookable_count'] === 1, 'an empty reference is fine when Dolibarr numbers the article itself');

// The purchase accounting account of a new article: hidden/optional never blocks, required does.
$accountLine = (object) array('lines' => array(array('mode' => 'book', 'label' => 'Folie gelb', 'qty_input' => '1', 'price_input' => '10', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 0, 'create_product' => true, 'new_product_label' => 'Folie gelb', 'new_product_ref' => 'FOLIE', 'new_product_account' => '')));
$accRequired = AuvoRechnungsimportInvoiceValidationService::validateLines($accountLine, $accountLine->lines, array(), false, false, true, 'required');
check($accRequired['error'] === 'AuvoRechnungsimportErrNewProductAccount', 'a required purchase account must be filled for a new article');
$accShow = AuvoRechnungsimportInvoiceValidationService::validateLines($accountLine, $accountLine->lines, array(), false, false, true, 'show');
check($accShow['error'] === '', 'a visible purchase account may stay empty');
$accHide = AuvoRechnungsimportInvoiceValidationService::validateLines($accountLine, $accountLine->lines, array(), false, false, true, 'hide');
check($accHide['error'] === '', 'a hidden purchase account never blocks');
$accountLine->lines[0]['new_product_account'] = '606400';
$accFilled = AuvoRechnungsimportInvoiceValidationService::validateLines($accountLine, $accountLine->lines, array(), false, false, true, 'required');
check($accFilled['error'] === '' && $accFilled['bookable_count'] === 1, 'a filled required purchase account is valid');
$accSelected = (object) array('lines' => array(array('mode' => 'book', 'label' => 'Folie gelb', 'qty_input' => '1', 'price_input' => '10', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 5, 'create_product' => false, 'new_product_ref' => '', 'new_product_account' => '')));
$accExisting = AuvoRechnungsimportInvoiceValidationService::validateLines($accSelected, $accSelected->lines, array(), false, false, true, 'required');
check($accExisting['error'] === '', 'a line with an existing product needs no account');

echo "OK: ".$checks." invoice validation checks passed.\n";
