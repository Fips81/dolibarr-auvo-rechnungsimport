<?php
/**
 * Fields and lines of an employee's expense receipt (#29): who may edit, how input is applied, what counts as changed.
 * Needs no Dolibarr. Run: php tests/expense-receipt-tests.php
 */

require_once __DIR__.'/../class/service/expensereceipt.service.php';

$failures = 0;
$checks = 0;
function check($condition, $label)
{
	global $failures, $checks;
	$checks++;
	if (!$condition) {
		$failures++;
		echo "FAIL: $label\n";
	}
}

$S = 'AuvoRechnungsimportExpenseReceiptService';

// canEdit(): own, open expense receipt only.
check($S::canEdit('expense', 7, 7, 1), 'the employee edits their open receipt');
check(!$S::canEdit('expense', 7, 8, 1), 'another user does not');
check(!$S::canEdit('invoice', 7, 7, 1), 'an invoice import is not a receipt');
check(!$S::canEdit('expense', 0, 0, 1), 'a receipt without employee is nobody\'s');
foreach (array(0, 2, 4, 5, 6, 7, 8) as $status) check(!$S::canEdit('expense', 7, 7, $status), "not editable in status $status");

// apply(): values, cleaning, recognized date kept once; supplier and amount are not the employee's.
$recognized = array('supplier_name' => 'Hotel Adler', 'invoice_date' => '2026-11-26', 'amount_ttc' => 119.0, 'lines' => array(array('label' => 'Room')));
$input = array('issuer' => 'Other', 'amount' => '1,00', 'date' => '2026-11-25', 'purpose' => 'Kundentermin Köln 🙂', 'hospitality' => '1', 'participants' => 'Frau A, Herr B', 'project_id' => '12');
$result = $S::apply($recognized, $input);
$data = $result['data'];
check($result['error'] === '', 'valid input is applied');
check($data['supplier_name'] === 'Hotel Adler' && $data['amount_ttc'] === 119.0, 'supplier name and amount are not touched');
check($data['invoice_date'] === '2026-11-25', 'date stored as YYYY-MM-DD');
check($data['expense_purpose'] === 'Kundentermin Köln 🙂', 'purpose keeps umlauts and emoji on utf8mb4');
check($data['expense_hospitality'] === true && $data['expense_participants'] === 'Frau A, Herr B', 'hospitality with participants');
check(!array_key_exists('expense_project_id', $data), 'no project on the receipt (it is on the expense report)');
check($data['lines'] === $recognized['lines'], 'apply() leaves the lines alone');
check($data['expense_recognized'] === array('invoice_date' => '2026-11-26', 'lines' => $recognized['lines']), 'the recognized date and lines are kept');
check($data['expense_report_choice'] === array('report_id' => 0, 'kind' => '', 'soc_id' => 0, 'project_id' => 0, 'contact_id' => 0, 'destination' => '', 'trip_start' => '', 'trip_end' => ''), 'no expense report chosen');
$choice = $S::apply($recognized, array('report' => array('report_id' => '5', 'kind' => 'trip', 'title' => ' Messe ', 'soc_id' => '-3', 'project_id' => '9', 'contact_id' => '4', 'destination' => ' Köln ', 'trip_start' => '2026-12-01', 'trip_end' => '3.12.')))['data']['expense_report_choice'];
check($choice === array('report_id' => 5, 'kind' => 'trip', 'soc_id' => 0, 'project_id' => 9, 'contact_id' => 4, 'destination' => 'Köln', 'trip_start' => '2026-12-01', 'trip_end' => ''), 'the expense report choice is kept, cleaned');
check($S::apply($recognized, array('report' => array('kind' => 'holiday')))['data']['expense_report_choice']['kind'] === '', 'an unknown kind is dropped');
$m = $S::apply($recognized, array('merge' => '1', 'merge_fee' => '3'), true, array(1, 2, 3))['data'];
check($m['expense_merge_lines'] === true && $m['expense_merge_fee'] === 3, 'merge per VAT rate with an active expense type');
check($S::apply($recognized, array('merge' => '1', 'merge_fee' => '99'), true, array(1, 2, 3))['data']['expense_merge_fee'] === 0, 'an inactive expense type falls back to the lines');
check($S::apply($recognized, array('merge_fee' => '3'))['data']['expense_merge_fee'] === 0, 'no expense type without merging');
check(!array_key_exists('expense_merge_lines', $S::restoreRecognized($m)), 'merging is dropped when the receipt is given back');
check(!array_key_exists('expense_report_choice', $S::restoreRecognized($data)), 'the choice is removed when the receipt is given back');
$again = $S::apply($data, array('date' => '', 'purpose' => '', 'project_id' => ''))['data'];
check($again['expense_recognized']['invoice_date'] === '2026-11-26', 'kept only once, not overwritten by a later save');
check($again['invoice_date'] === null, 'an empty date is stored as empty');
check($again['expense_hospitality'] === false && $again['expense_participants'] === '', 'participants are dropped without hospitality');
check($S::apply($recognized, array('purpose' => 'Kundentermin'))['data']['expense_purpose'] === '', 'the purpose too: it belongs to a business meal');
check($S::apply($recognized, array('hospitality' => '1', 'purpose' => 'Essen 🙂'), false)['data']['expense_purpose'] === 'Essen', 'emoji dropped without utf8mb4');
check(mb_strlen($S::apply($recognized, array('hospitality' => '1', 'purpose' => str_repeat('a', 400)))['data']['expense_purpose']) === 255, 'purpose is cut to 255 characters');
check($S::apply($recognized, array('date' => '26.11.2026'))['error'] === 'ErrorBadDateFormat', 'a date not in YYYY-MM-DD is refused');
check(!isset($S::apply($recognized, array('date' => 'x'))['data']['expense_recognized']), 'nothing is changed when refused');

// changedFields()
check($S::changedFields($recognized) === array(), 'nothing changed before the employee saved');
check($S::changedFields($data) === array('invoice_date'), 'the date changed');
check($S::changedFields($S::apply($recognized, array('date' => '2026-11-26'))['data']) === array(), 'the same date is not a change');

// restoreRecognized(): back as recognized, the employee's fields removed.
$changed = $data;
$changed['lines'] = array(array('label' => 'Room 12'));
$back = $S::restoreRecognized($changed);
check($back['invoice_date'] === '2026-11-26' && $back['lines'] === $recognized['lines'], 'date and lines come back as recognized');
check(!array_key_exists('expense_purpose', $back) && !array_key_exists('expense_recognized', $back) && !array_key_exists('expense_project_id', $back), 'the employee fields are removed');
check($back['supplier_name'] === 'Hotel Adler', 'the rest stays');
check($S::restoreRecognized($recognized) === $recognized, 'a receipt the employee never saved stays as it is');

// applyLines(): only the employee's line fields; product and mapping stay as stored; no deletion.
$stored = array(
	'lines' => array(
		array('label' => 'Room', 'qty' => 1.0, 'price' => 100.0, 'vat_rate' => 7.0, 'mode' => 'book', 'fk_product' => 55, 'match_source' => 'learned'),
		array('label' => 'Minibar', 'qty' => 1.0, 'price' => 19.0, 'vat_rate' => 19.0, 'mode' => 'book', 'fk_product' => 0),
		array('label' => 'Info', 'qty' => 1.0, 'price' => 0.0, 'vat_rate' => 19.0, 'mode' => 'book', 'fk_product' => 0),
	),
	'deleted_lines' => array(array('position' => 9, 'label' => 'Old', 'qty' => 1.0, 'price' => 5.0, 'vat_rate' => 19.0, 'price_base' => 'TTC', 'left_out_reason' => 'x')),
);
$posted = function (array $over) {
	return array_merge(array('mode' => 'book', 'deleted' => false, 'label' => '', 'ref_supplier' => '', 'qty' => null, 'price' => null, 'vat_rate' => null, 'price_base' => 'TTC', 'left_out_reason' => '', 'fk_product' => 0, 'create_product' => true), $over);
};
$request = array(
	$posted(array('label' => 'Room 12', 'qty' => 2.0, 'price' => 90.0, 'vat_rate' => 7.0, 'fk_product' => 999)),
	$posted(array('label' => 'Minibar', 'qty' => 1.0, 'price' => 19.0, 'vat_rate' => 19.0, 'mode' => 'skip', 'left_out_reason' => 'privat')),
	$posted(array('label' => 'Info', 'qty' => 1.0, 'price' => 0.0, 'vat_rate' => 19.0, 'mode' => 'skip')),
	$posted(array('label' => 'Parking', 'qty' => 1.0, 'price' => 8.0, 'vat_rate' => 19.0, 'mode' => 'cost')),
	$posted(array()), // an added row left empty
	array('deleted' => true, 'mode' => 'skip', 'label' => 'Old'), // the stored deleted line, appended by the request
);
$out = $S::applyLines($stored, $request);
$lines = $out['lines'];
check($out['error'] === '', 'valid lines are applied');
check(count($lines) === 4, 'three stored lines plus the added one; the empty row and the deleted line are not lines');
check($lines[0]['label'] === 'Room 12' && $lines[0]['qty'] === 2.0 && $lines[0]['price'] === 90.0, 'label, quantity and price are corrected');
check($lines[0]['fk_product'] === 55 && $lines[0]['match_source'] === 'learned' && !isset($lines[0]['create_product']), 'product, mapping and product creation are not taken from the form');
check($lines[1]['mode'] === 'skip' && $lines[1]['left_out_reason'] === 'privat', 'a line is left out with its reason');
check($lines[2]['mode'] === 'skip', 'a line at 0,00 is left out without a reason');
check($lines[3]['label'] === 'Parking' && $lines[3]['mode'] === 'cost' && $lines[3]['fk_product'] === 0, 'an added line has no product');
$noReason = $request;
$noReason[1]['left_out_reason'] = '  ';
check($S::applyLines($stored, $noReason)['error'] === 'AuvoRechnungsimportReceiptReasonRequired', 'a left-out line with an amount needs a reason');
check($S::applyLines($stored, $noReason)['lines'] === $stored['lines'], 'nothing is changed when refused');
$deleted = $request;
$deleted[0] = $posted(array('label' => 'Room', 'qty' => 1.0, 'price' => 100.0, 'deleted' => true, 'mode' => 'book', 'left_out_reason' => 'falsch'));
$out = $S::applyLines($stored, $deleted);
check(count($out['lines']) === 4 && $out['lines'][0]['mode'] === 'skip', 'a posted deletion keeps the line, left out');
$short = $S::applyLines($stored, array($request[0], $request[5]));
check(count($short['lines']) === 3 && $short['lines'][2]['label'] === 'Info', 'stored lines missing from the form are kept');

// Expense type: posted, if active; else the default.
$typed = $request;
$typed[0]['fk_c_type_fees'] = '3';
$typed[1]['fk_c_type_fees'] = 99;
$out = $S::applyLines($stored, $typed, array(1, 2, 3), 1)['lines'];
check($out[0]['fk_c_type_fees'] === 3, 'an active expense type is taken, as a number');
check($out[1]['fk_c_type_fees'] === 1 && $out[2]['fk_c_type_fees'] === 1, 'an inactive or missing expense type becomes the default');
check(!isset($S::applyLines($stored, $request)['lines'][0]['fk_c_type_fees']), 'without the list of types, nothing is set');

// grossLines(): receipt lines in gross prices where the gross total stays to the cent.
$gl = $S::grossLines(array(
	array('qty' => 1, 'price' => 126.04, 'vat_rate' => 19, 'price_base' => 'HT'),
	array('qty' => 3, 'price' => 0.99, 'vat_rate' => 19, 'price_base' => 'HT'),
	array('qty' => 2, 'price' => 3.99, 'vat_rate' => 7, 'price_base' => 'TTC'),
	array('qty' => 1, 'price' => 10, 'vat_rate' => null, 'price_base' => 'HT'),
	array('qty' => 0, 'price' => 10, 'vat_rate' => 19, 'price_base' => 'HT'),
));
check($gl[0]['price'] === 149.99 && $gl[0]['price_base'] === 'TTC' && $gl[0]['total'] === 149.99, 'a net line becomes gross (Kassenbon 126,04 + 19 % = 149,99)');
check($gl[1]['price'] === 0.99 && $gl[1]['price_base'] === 'HT', 'stays net where a gross unit price would change the total by a cent');
check($gl[2]['price'] === 3.99 && $gl[2]['price_base'] === 'TTC', 'a gross line stays as it is');
check($gl[3]['price_base'] === 'HT' && $gl[4]['price_base'] === 'HT', 'without VAT rate or quantity nothing is converted');

if ($failures) {
	echo "expense-receipt-tests: $failures of $checks checks failed\n";
	exit(1);
}
echo "expense-receipt-tests: $checks checks passed\n";
