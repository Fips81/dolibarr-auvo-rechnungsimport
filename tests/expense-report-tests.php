<?php
/**
 * Taking an expense receipt into an expense report (#29): header rules of a new report, the report lines of a receipt
 * and their comment. Needs no Dolibarr. Run: php tests/expense-report-tests.php
 */

require_once __DIR__.'/../class/service/expensereport.service.php';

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

$S = 'AuvoRechnungsimportExpenseReportService';

// headerRefusal(): a business trip needs a title and a business partner or project, a reimbursement nothing.
check($S::headerRefusal('', '', 0, 0) === 'AuvoRechnungsimportReportKindMissing', 'the kind is required');
check($S::headerRefusal('holiday', 'x', 1, 0) === 'AuvoRechnungsimportReportKindMissing', 'an unknown kind is refused');
check($S::headerRefusal('reimbursement', '', 0, 0) === '', 'a reimbursement needs nothing');
check($S::headerRefusal('trip', '  ', 3, 0) === 'AuvoRechnungsimportReportTitleMissing', 'a trip needs a title');
check($S::headerRefusal('trip', 'Messe Köln', 0, 0) === 'AuvoRechnungsimportReportPartnerMissing', 'a trip needs a partner or project');
check($S::headerRefusal('trip', 'Messe Köln', 3, 0) === '', 'a trip with a business partner');
check($S::headerRefusal('trip', 'Messe Köln', 0, 9) === '', 'a trip with a project');

// reportLines(): one line per booked line with an amount, quantity 1 and the gross amount.
$lines = array(
	array('mode' => 'book', 'label' => 'Übernachtung', 'qty' => 2, 'price' => 100, 'vat_rate' => 7, 'price_base' => 'HT', 'fk_c_type_fees' => 4),
	array('mode' => 'cost', 'label' => 'Frühstück', 'qty' => 1, 'price' => 19.9, 'vat_rate' => '19', 'price_base' => 'TTC', 'fk_c_type_fees' => 5),
	array('mode' => 'skip', 'label' => 'Minibar', 'qty' => 1, 'price' => 8, 'vat_rate' => 19, 'left_out_reason' => 'privat'),
	array('mode' => 'book', 'label' => 'Info', 'qty' => 1, 'price' => 0, 'vat_rate' => 0),
	array('label' => 'Parken', 'qty' => 1.5, 'price' => 4, 'vat_rate' => '19,0', 'price_base' => 'TTC'),
	'not a line',
);
$report = $S::reportLines($lines, 'Kundentermin');
check(count($report) === 3, 'left-out, zero and broken lines are not taken');
check($report[0]['gross'] === 214.0 && $report[0]['vat_rate'] === 7.0 && $report[0]['fee_type'] === 4, 'net price: gross of the whole line, VAT rate and expense type');
check($report[0]['comment'] === '2 × Übernachtung – Kundentermin', 'another quantity stays readable in the label, comment appended');
check($report[1]['gross'] === 19.9 && $report[1]['comment'] === 'Frühstück – Kundentermin', 'gross price taken as it is, quantity 1 not shown');
check($report[2]['gross'] === 6.0 && $report[2]['vat_rate'] === 19.0 && $report[2]['fee_type'] === 0, 'decimal comma in the VAT rate, missing mode books, missing type is 0');
check($report[2]['comment'] === '1,5 × Parken – Kundentermin', 'a decimal quantity');
check($S::reportLines(array(array('mode' => 'book', 'label' => 'Taxi', 'qty' => 1, 'price' => 20, 'vat_rate' => 7, 'price_base' => 'TTC')))[0]['comment'] === 'Taxi', 'no comment, label only');
check(abs(array_sum(array_column($report, 'gross')) - 239.9) < 0.001, 'the report lines add up to the booked total');

// lineComment(): purpose, and participants only for hospitality.
check($S::lineComment(array()) === '', 'nothing filled in, no comment');
check($S::lineComment(array('expense_purpose' => ' Messe ')) === 'Messe', 'the purpose');
check($S::lineComment(array('expense_purpose' => 'Essen', 'expense_hospitality' => true, 'expense_participants' => 'Frau A')) === 'Essen; Participants: Frau A', 'participants with hospitality');
check($S::lineComment(array('expense_participants' => 'Frau A')) === '', 'participants without hospitality are not named');

echo $failures ? "expense-report-tests: $failures of $checks checks FAILED\n" : "expense-report-tests: $checks checks passed\n";
exit($failures ? 1 : 0);
