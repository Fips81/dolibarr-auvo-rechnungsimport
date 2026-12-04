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
require_once __DIR__.'/../class/service/leftoutlines.service.php';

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

// Lines left out or deleted are named in the note of the invoice, with the reason if one was given.
$noteLines = array(
	0 => array('mode' => 'book', 'label' => 'Papier', 'qty' => 3, 'price' => 4.2, 'vat_rate' => 19, 'price_base' => 'HT'),
	1 => array('mode' => 'skip', 'label' => 'Werbung', 'qty' => 1, 'price' => 100, 'vat_rate' => 19, 'price_base' => 'HT', 'left_out_reason' => ' nicht bestellt '),
	2 => array('mode' => 'book', 'deleted' => true, 'label' => 'Lieferung', 'qty' => 10, 'price' => 5.9, 'vat_rate' => 19, 'price_base' => 'HT'),
	3 => array('mode' => 'book', 'label' => '', 'qty' => '', 'price' => null, 'vat_rate' => null),
	4 => array('mode' => 'skip', 'label' => '', 'qty' => '', 'price' => null, 'vat_rate' => null),
);
$noted = AuvoRechnungsimportLeftOutLinesService::leftOutLines($noteLines);
check(count($noted) === 2, 'only real left-out and deleted lines are named (not booked or empty ones)');
check($noted[0]['position'] === 2 && $noted[0]['reason'] === 'nicht bestellt' && !$noted[0]['deleted'] && abs($noted[0]['gross'] - 119) < 0.001, 'left-out line: position, trimmed reason, gross');
check($noted[1]['position'] === 3 && $noted[1]['deleted'] && $noted[1]['reason'] === '' && abs($noted[1]['gross'] - 70.21) < 0.001, 'deleted line: position, no reason, gross');
check(abs(AuvoRechnungsimportLeftOutLinesService::leftOutLines($noteLines, true)[0]['gross'] - 100) < 0.001, 'small business: gross equals the price');

// Setting "reason": required refuses a left-out or deleted line without one; optional and off do not.
check(AuvoRechnungsimportLeftOutLinesService::reasonMode('bogus') === 'optional' && AuvoRechnungsimportLeftOutLinesService::reasonMode('REQUIRED') === 'required' && AuvoRechnungsimportLeftOutLinesService::reasonMode('off') === 'off', 'reason setting: known values, optional as default');
$reasonLines = array(
	0 => array('qty' => 2, 'price' => 10, 'price_base' => 'HT', 'vat_rate' => 19),
	1 => array('qty' => 4, 'price' => 95, 'price_base' => 'HT', 'vat_rate' => 19),
);
$bookedFirst = array('mode' => 'book', 'label' => 'Service', 'qty_input' => '2', 'price_input' => '10', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 7);
$skipNoReason = (object) array('lines' => array(0 => $bookedFirst, 1 => array('mode' => 'skip', 'label' => 'Werbung', 'qty_input' => '4', 'price_input' => '95', 'vat_input' => '19', 'price_base' => 'HT', 'left_out_reason' => '')));
$skipReason = (object) array('lines' => array(0 => $bookedFirst, 1 => array('mode' => 'skip', 'label' => 'Werbung', 'qty_input' => '4', 'price_input' => '95', 'vat_input' => '19', 'price_base' => 'HT', 'left_out_reason' => 'nicht bestellt')));
$deleteNoReason = (object) array('lines' => array(0 => $bookedFirst, 1 => array('deleted' => 1, 'left_out_reason' => '')));
$deleteReason = (object) array('lines' => array(0 => $bookedFirst, 1 => array('deleted' => 1, 'left_out_reason' => 'Erkennungsfehler')));
$v = function ($request, $mode) use ($reasonLines) { return AuvoRechnungsimportInvoiceValidationService::validateLines($request, $reasonLines, array(), false, false, false, 'hide', true, $mode)['error']; };
check($v($skipNoReason, 'required') === 'AuvoRechnungsimportErrLeftOutReason', 'required: a left-out line without reason is refused');
check($v($deleteNoReason, 'required') === 'AuvoRechnungsimportErrLeftOutReason', 'required: a deleted line without reason is refused');
check($v($skipReason, 'required') === '' && $v($deleteReason, 'required') === '', 'required: with a reason both are accepted');
check($v($skipNoReason, 'optional') === '' && $v($deleteNoReason, 'optional') === '', 'optional: no reason is fine');
check($v($skipNoReason, 'off') === '' && $v($deleteNoReason, 'off') === '', 'off: no reason is asked');
// An info line without an amount (quantity or price 0, e.g. "Lieferschein … vom …") is left out on its own; under
// "required" it must not block the invoice (#25, same case as the VAT rate in #19).
$infoLines = array(
	0 => $reasonLines[0],
	1 => array('qty' => 0, 'price' => 0, 'price_base' => 'HT', 'vat_rate' => null),
	2 => array('qty' => 3, 'price' => 0, 'price_base' => 'HT', 'vat_rate' => null),
);
$infoRequest = (object) array('lines' => array(
	0 => $bookedFirst,
	1 => array('mode' => 'skip', 'label' => 'Lieferschein 4711 vom 01.12.2026', 'qty_input' => '0', 'price_input' => '0', 'vat_input' => '', 'price_base' => 'HT', 'left_out_reason' => ''),
	2 => array('deleted' => 1, 'left_out_reason' => ''),
));
$vi = AuvoRechnungsimportInvoiceValidationService::validateLines($infoRequest, $infoLines, array(), false, false, false, 'hide', true, 'required');
check($vi['error'] === '', 'required: left-out and deleted lines without an amount need no reason');
$infoPriceOnly = (object) array('lines' => array(0 => $bookedFirst, 1 => array('mode' => 'skip', 'label' => 'Bundle-Teil', 'qty_input' => '2', 'price_input' => '0,00', 'vat_input' => '', 'price_base' => 'HT', 'left_out_reason' => '')));
check(AuvoRechnungsimportInvoiceValidationService::validateLines($infoPriceOnly, $infoLines, array(), false, false, false, 'hide', true, 'required')['error'] === '', 'required: a left-out line with quantity but price 0 needs no reason');
check(AuvoRechnungsimportLeftOutLinesService::hasAmount(array('qty' => 4, 'price' => 95)) && !AuvoRechnungsimportLeftOutLinesService::hasAmount(array('qty' => 0, 'price' => 95)) && !AuvoRechnungsimportLeftOutLinesService::hasAmount(array('qty' => 2, 'price' => 0.001)), 'hasAmount: quantity × price at least 0.005');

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

// Private note of the invoice: one entry per line, the reason on a line of its own, plain text unless the WYSIWYG editor shows notes.
// The translator stub behaves like transnoentitiesnoconv() with the real German strings (no HTML entities).
$noteLangs = new class {
	/** @var array<string,string> */
	private $texts = array(
		'AuvoRechnungsimportCreatedFrom' => 'Automatisch erzeugt aus Eingangsrechnungs-Import %s',
		'AuvoRechnungsimportNoteTaxIdMissing' => 'Achtung: USt-IdNr. fehlt',
		'AuvoRechnungsimportNoteLeftOutLine' => 'Weggelassen: Position %s „%s“ (%s brutto).',
		'AuvoRechnungsimportNoteDeletedLine' => 'Gelöscht: Position %s „%s“ (%s brutto).',
		'AuvoRechnungsimportNoteLeftOutLineNoPosition' => 'Weggelassen: Position „%s“ (%s brutto).',
		'AuvoRechnungsimportNoteDeletedLineNoPosition' => 'Gelöscht: Position „%s“ (%s brutto).',
		'AuvoRechnungsimportNoteLeftOutReason' => 'Grund: %s',
	);
	public function transnoentitiesnoconv($key, ...$params) { return vsprintf($this->texts[$key] ?? $key, $params); }
};
$noteFormat = function ($amount) { return number_format((float) $amount, 2, ',', '.'); };
$noteReviewLines = array(
	0 => array('mode' => 'book', 'label' => 'Ballset', 'qty' => 1, 'price' => 199, 'price_base' => 'TTC', 'vat_rate' => 19, 'position' => 1),
	1 => array('mode' => 'skip', 'label' => 'Jugendball 290', 'qty' => 10, 'price' => 0, 'price_base' => 'TTC', 'vat_rate' => 19, 'left_out_reason' => '0 € <b>keine</b> Zeile & weg', 'position' => 2),
	// Deleted before the review was saved: it comes back after the remaining lines, with its original position.
	2 => array('mode' => 'skip', 'deleted' => true, 'label' => 'Werbung', 'qty' => 1, 'price' => 100, 'price_base' => 'HT', 'vat_rate' => 19, 'left_out_reason' => 'nicht bestellt', 'position' => 4),
	3 => array('mode' => 'skip', 'label' => 'Lieferschein 4711', 'qty' => 0, 'price' => 0, 'price_base' => 'HT', 'vat_rate' => null, 'position' => 3),
	// Added by hand (position not known): named without a number, after the numbered ones; tags and entities from the form are dropped.
	4 => array('mode' => 'skip', 'label' => 'Montage <b>Express</b> R&amp;D', 'qty' => 1, 'price' => 10, 'price_base' => 'HT', 'vat_rate' => 19, 'left_out_reason' => 'doppelt', 'position' => 0),
);
$plainNote = AuvoRechnungsimportLeftOutLinesService::buildInvoiceNote($noteLangs, 'PROV43', '', false, array(), $noteReviewLines, false, false, $noteFormat);
check(explode("\n\n", $plainNote) === array(
	'Automatisch erzeugt aus Eingangsrechnungs-Import PROV43',
	"Weggelassen: Position 2 „Jugendball 290“ (0,00 brutto).\nGrund: 0 € keine Zeile & weg",
	// Position 3 "Lieferschein 4711" (no amount, no reason) is not named.
	"Gelöscht: Position 4 „Werbung“ (119,00 brutto).\nGrund: nicht bestellt",
	"Weggelassen: Position „Montage Express R&D“ (11,90 brutto).\nGrund: doppelt",
), 'plain note: one paragraph per entry, its reason on the next line, sorted by original position, unknown position without number');
check(!preg_match('/<[a-z\/]|&(?:[a-z]+|#\d+);/i', $plainNote), 'plain note: no tags and no HTML entities (Dolibarr would show it as HTML and drop the line breaks)');
$htmlNote = AuvoRechnungsimportLeftOutLinesService::buildInvoiceNote($noteLangs, 'PROV43', '', false, array(), $noteReviewLines, false, true, $noteFormat);
check(substr_count($htmlNote, '<p>') === 4 && substr_count($htmlNote, '</p>') === 4, 'HTML note: one paragraph per entry (import, each named left-out or deleted line)');
check(strpos($htmlNote, "<p>Gelöscht: Position 4 „Werbung“ (119,00 brutto).<br>\nGrund: nicht bestellt</p>") !== false, 'HTML note: the reason joins its entry with <br> inside the paragraph');
check(substr_count($htmlNote, '<br>') === 3, 'HTML note: <br> only between an entry and its reason');
$headerNote = AuvoRechnungsimportLeftOutLinesService::buildInvoiceNote($noteLangs, 'PROV43', "Bestellung: 4711\nZeitraum: 11/2026", true, array(), array(), false, true, $noteFormat);
check($headerNote === "<p>Automatisch erzeugt aus Eingangsrechnungs-Import PROV43<br>\nBestellung: 4711<br>\nZeitraum: 11/2026</p>\n<p>Achtung: USt-IdNr. fehlt</p>", 'HTML note: header references stay with the import paragraph, a warning gets its own');
check(strpos($htmlNote, '<b>') === false && strpos($htmlNote, 'keine Zeile &amp; weg') !== false && strpos($htmlNote, 'R&amp;D') !== false, 'HTML note: text is escaped exactly once');
check(strpos($htmlNote, '„Jugendball 290“') !== false && strpos($htmlNote, 'Gelöscht') !== false, 'HTML note: quotes and umlauts stay readable (no double escaping)');
$offNote = AuvoRechnungsimportLeftOutLinesService::buildInvoiceNote($noteLangs, 'PROV43', '', false, array(), $noteReviewLines, false, false, $noteFormat, 'off');
check(strpos($offNote, 'Grund:') === false && strpos($offNote, 'Gelöscht: Position 4') !== false, 'setting off: the note names the lines but no reason, also not a stored one');
// Links in the note: HTML only, the text escaped, only http(s) or root-relative URLs.
$linked = AuvoRechnungsimportLeftOutLinesService::joinNoteBlocks(array(array('Angelegt aus PROV43 <b>'), array('Nachgereicht zu ER2611-0003 (ID 12)')), true, array('PROV43' => '/custom/x/card.php?id=4&a=1', 'ER2611-0003' => 'javascript:alert(1)'));
check(strpos($linked, '<a href="/custom/x/card.php?id=4&amp;a=1">PROV43</a> &lt;b&gt;') !== false, 'HTML note: the ref is linked, the rest escaped');
check(strpos($linked, 'javascript') === false && strpos($linked, 'ER2611-0003 (ID 12)') !== false, 'HTML note: no link to a script URL');
check(strpos(AuvoRechnungsimportLeftOutLinesService::joinNoteBlocks(array(array('Aus PROV43')), false, array('PROV43' => '/x')), '<a') === false, 'plain note: no link');
check(AuvoRechnungsimportLeftOutLinesService::joinNoteBlocks(array(array('Aus //PROV43')), true, array('PROV43' => '//evil.example')) === '<p>Aus //PROV43</p>', 'HTML note: no protocol-relative link');

// Position on the supplier's invoice: stored, or the index of a recognized line never saved; else not known (0).
check(AuvoRechnungsimportLeftOutLinesService::linePosition(array('label' => 'A', 'position' => 4), 2, true) === 4, 'position: the stored position wins');
check(AuvoRechnungsimportLeftOutLinesService::linePosition(array('label' => 'A'), 2, true) === 3, 'position: a recognized line never saved is numbered by its index');
check(AuvoRechnungsimportLeftOutLinesService::linePosition(array('label' => 'A', 'mode_user_selected' => 1), 2, true) === 0, 'position: a line saved before positions were stored is not numbered');
check(AuvoRechnungsimportLeftOutLinesService::linePosition(array(), 5, false) === 0, 'position: a line added by hand is not numbered');
check(AuvoRechnungsimportLeftOutLinesService::linePosition(array('position' => 0), 1, true) === 0, 'position: a stored unknown position stays unknown');

// Saving keeps deleted lines with position and reason (empty deleted rows are dropped).
$forSave = AuvoRechnungsimportLeftOutLinesService::deletedLinesForSave(array(
	array('label' => 'Ballset', 'qty' => 1, 'price' => 199, 'position' => 1),
	array('deleted' => true, 'label' => 'Werbung', 'qty' => 1, 'price' => 100, 'vat_rate' => 19, 'price_base' => 'HT', 'left_out_reason' => ' nicht bestellt ', 'position' => 4),
	array('deleted' => true, 'label' => '', 'qty' => 0, 'position' => 0),
));
check(count($forSave) === 1 && $forSave[0]['position'] === 4 && $forSave[0]['left_out_reason'] === 'nicht bestellt' && $forSave[0]['vat_rate'] === 19.0, 'save: deleted lines are kept with position, amounts and reason');

// A deletion is stored only when it meets the rules of validateLines(); else the card saves it as a left-out line
// (back on the page to add the reason or VAT rate), so a stored deletion can never block the invoice unseen.
$delOk = array('deleted' => true, 'label' => 'Werbung', 'qty' => 1, 'price' => 100, 'vat_rate' => 19, 'left_out_reason' => 'nicht bestellt');
check(AuvoRechnungsimportLeftOutLinesService::deletionAllowed($delOk, 'required'), 'deletion allowed: VAT rate and reason given');
check(!AuvoRechnungsimportLeftOutLinesService::deletionAllowed(array_merge($delOk, array('left_out_reason' => ' ')), 'required'), 'deletion refused: no reason under required');
check(AuvoRechnungsimportLeftOutLinesService::deletionAllowed(array_merge($delOk, array('left_out_reason' => '')), 'optional'), 'deletion allowed: no reason under optional');
check(!AuvoRechnungsimportLeftOutLinesService::deletionAllowed(array_merge($delOk, array('vat_rate' => null)), 'optional'), 'deletion refused: amount without VAT rate');
check(AuvoRechnungsimportLeftOutLinesService::deletionAllowed(array_merge($delOk, array('vat_rate' => null, 'price' => 0)), 'optional'), 'deletion allowed: info line without amount needs no VAT rate');
check(AuvoRechnungsimportLeftOutLinesService::deletionAllowed(array_merge($delOk, array('vat_rate' => null)), 'optional', true), 'deletion allowed: small business needs no VAT rate');
check(AuvoRechnungsimportLeftOutLinesService::deletionAllowed(array_merge($delOk, array('vat_rate' => null, 'qty' => 0, 'left_out_reason' => '')), 'required'), 'deletion allowed: info line without amount needs no reason under required');
// The note names a line without an amount only when the user gave a reason.
$infoNoted = AuvoRechnungsimportLeftOutLinesService::leftOutLines(array(
	array('mode' => 'skip', 'label' => 'Lieferschein 4711', 'qty' => 0, 'price' => 0, 'vat_rate' => null, 'position' => 1),
	array('mode' => 'skip', 'deleted' => true, 'label' => 'Bundle-Teil', 'qty' => 2, 'price' => 0, 'vat_rate' => null, 'position' => 2),
	array('mode' => 'skip', 'label' => 'Jugendball', 'qty' => 10, 'price' => 0, 'vat_rate' => 19, 'left_out_reason' => 'Gratis', 'position' => 3),
));
check(count($infoNoted) === 1 && $infoNoted[0]['label'] === 'Jugendball', 'note: lines without an amount only with a reason');
$forSaveRequired = AuvoRechnungsimportLeftOutLinesService::deletedLinesForSave(array(
	array_merge($delOk, array('position' => 2)),
	array_merge($delOk, array('position' => 3, 'left_out_reason' => '')),
), 'required');
check(count($forSaveRequired) === 1 && $forSaveRequired[0]['position'] === 2, 'save under required: a deletion without reason is not stored as deleted');
$deletedNoReason = AuvoRechnungsimportInvoiceValidationService::validateLines((object) array('lines' => array(
	0 => array('mode' => 'book', 'label' => 'Service', 'qty_input' => '2', 'price_input' => '10', 'vat_input' => '19', 'price_base' => 'HT', 'product_input_id' => 7),
	1 => array('deleted' => true, 'left_out_reason' => ''),
)), array(0 => array('qty' => 2, 'price' => 10, 'price_base' => 'HT', 'vat_rate' => 19), 1 => array('qty' => 1, 'price' => 100, 'price_base' => 'HT', 'vat_rate' => 19)), array(), false, false, false, 'hide', true, 'required');
check($deletedNoReason['error'] === 'AuvoRechnungsimportErrLeftOutReason', 'validation: a deleted line without reason is refused under required');

// Plain text for the note: entities decoded first (an encoded tag cannot become a real one), real tags removed, a bare "<" kept.
check(AuvoRechnungsimportLeftOutLinesService::plainText('&lt;Express&gt; Versand') === 'Versand' && !preg_match('/<[a-z]/i', AuvoRechnungsimportLeftOutLinesService::plainText('&amp;lt;script&amp;gt;x')), 'plain text: an encoded tag does not end up as a real tag');
check(AuvoRechnungsimportLeftOutLinesService::normalizeReason('passt 🥳 schon  ✓ ä', false) === 'passt schon ✓ ä' && AuvoRechnungsimportLeftOutLinesService::normalizeReason('passt 🥳') === 'passt 🥳', 'reason: emoji kept, dropped only for a connection without utf8mb4');
check(AuvoRechnungsimportLeftOutLinesService::plainText('Rabatt <10% Staffel') === 'Rabatt <10% Staffel', 'plain text: a bare "<" does not cut the text');
check(AuvoRechnungsimportLeftOutLinesService::plainText('Montage <b>Express</b> R&amp;amp;D') === 'Montage Express R&D', 'plain text: tags removed, double-encoded entities decoded');

// Deleted lines stored with the review keep position, amounts and reason; their sum goes to the browser.
$storedDeleted = AuvoRechnungsimportLeftOutLinesService::storedDeletedLines(array('deleted_lines' => array(
	array('position' => 4, 'label' => 'Werbung', 'qty' => 1, 'price' => 100, 'vat_rate' => 19, 'price_base' => 'HT', 'left_out_reason' => str_repeat('x', 250)),
	'garbage',
)));
check(count($storedDeleted) === 1 && $storedDeleted[0]['position'] === 4 && mb_strlen($storedDeleted[0]['left_out_reason']) === 200, 'stored deleted lines are normalized (reason at most 200 characters)');
$storedTotals = AuvoRechnungsimportLeftOutLinesService::deletedLinesTotals($storedDeleted, false);
check(abs($storedTotals['net'] - 100) < 0.001 && abs($storedTotals['gross'] - 119) < 0.001, 'stored deleted lines: net and gross sum');


// Nasty input in a reason or label (only from a manipulated form; browsers send valid UTF-8): nothing breaks, nothing is lost.
check(AuvoRechnungsimportLeftOutLinesService::normalizeReason("nicht bestellt \xE4 weg") === 'nicht bestellt ? weg', 'reason: an invalid UTF-8 byte becomes "?" instead of emptying the whole reason');
check(AuvoRechnungsimportLeftOutLinesService::normalizeReason("a\x00b\x1B[31mrot") === 'ab[31mrot', 'reason: control characters are removed');
check(AuvoRechnungsimportLeftOutLinesService::normalizeReason("Grund \u{202E}tiaw") === 'Grund tiaw', 'reason: a bidi override cannot reverse the text of the note');
check(AuvoRechnungsimportLeftOutLinesService::plainText('Grund &#x202E;tiaw&#0;') === 'Grund tiaw& #0;', 'plain text: decoded entities are cleaned, an undecodable entity is kept apart');
check(json_encode(array('r' => AuvoRechnungsimportLeftOutLinesService::normalizeReason("x\xF0\x9F\xA5"))) !== false, 'reason: a broken 4-byte sequence still gives valid JSON for the review data');
echo "OK: ".$checks." invoice validation checks passed.\n";
