<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_doctype.php';
require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_text.php';
require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_amounts.php';
require_once __DIR__.'/leftoutlines.service.php';
require_once __DIR__.'/expenseforward.service.php';

/**
 * What an employee fills in on their expense receipt (#29): date, hospitality with purpose and participants, and
 * corrections of the recognized lines (the amount follows from them). Stored in the recognized data of the import; the
 * recognized date and lines are kept once ("expense_recognized"): the reviewer sees what the employee changed, and a
 * receipt given back to the invoice review goes back as recognized.
 */
class AuvoRechnungsimportExpenseReceiptService
{
	const PURPOSE_MAX_LENGTH = 255;
	const PARTICIPANTS_MAX_LENGTH = 500;
	/** What an employee may change on a line; product, account and the rest stay as stored. */
	const LINE_FIELDS = array('mode', 'label', 'ref_supplier', 'qty', 'price', 'vat_rate', 'price_base', 'left_out_reason', 'total', 'fk_c_type_fees');

	/**
	 * Active expense types of Dolibarr (dictionary c_type_fees), for the expense type of a receipt line, and the default
	 * (TF_OTHER when active, else the first).
	 *
	 * @param DoliDB    $db
	 * @param Translate $langs With "trips" loaded
	 * @return array{types:array<int,string>,default:int}
	 */
	public static function feeTypes($db, $langs)
	{
		$types = array();
		$default = 0;
		$resql = $db->query("SELECT id, code, label FROM ".MAIN_DB_PREFIX."c_type_fees WHERE active = 1 ORDER BY id");
		while ($resql && ($obj = $db->fetch_object($resql))) {
			// Dolibarr translates the code where it can, else the label (as on its own expense report card).
			$label = $langs->trans($obj->code);
			$types[(int) $obj->id] = $label !== $obj->code ? $label : $langs->trans($obj->label);
			if ($obj->code === 'TF_OTHER') $default = (int) $obj->id;
		}
		if ($default === 0 && $types) $default = (int) array_key_first($types);
		return array('types' => $types, 'default' => $default);
	}

	/**
	 * May this user edit this receipt? Only the employee it belongs to, while it is still open.
	 *
	 * @param string $docType    Stored document type
	 * @param int    $ownerId    fk_user_expense
	 * @param int    $userId     Current user
	 * @param int    $status     Import status
	 * @return bool
	 */
	public static function canEdit($docType, $ownerId, $userId, $status)
	{
		return auvorechnungsimport_normalize_doc_type($docType) === AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE
			&& (int) $ownerId > 0 && (int) $ownerId === (int) $userId
			&& in_array((int) $status, AuvoRechnungsimportExpenseForwardService::FORWARDABLE_STATUSES, true); // still open, nothing created yet
	}

	/**
	 * The recognized data with the employee's input applied. Pure, testable.
	 *
	 * @param array<string,mixed> $extracted Recognized data as stored
	 * @param array<string,mixed> $input     date (YYYY-MM-DD or ''), purpose, hospitality (bool), participants, merge (bool),
	 *                                       merge_fee, report (report_id, kind, soc_id, project_id, contact_id, destination, trip_start, trip_end)
	 * @param bool $keepFourByteChars        Whether the database keeps emojis (utf8mb4)
	 * @param array<int,int> $feeTypeIds     Active expense types; another merge_fee becomes 0 (the lines' types)
	 * @return array{data:array<string,mixed>,error:string} error is a translation key, '' when fine
	 */
	public static function apply(array $extracted, array $input, $keepFourByteChars = true, array $feeTypeIds = array())
	{
		$date = trim((string) ($input['date'] ?? ''));
		if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return array('data' => $extracted, 'error' => 'ErrorBadDateFormat');

		// What the recognition found, kept once, before the first change by the employee.
		if (!isset($extracted['expense_recognized'])) {
			$extracted['expense_recognized'] = array('invoice_date' => $extracted['invoice_date'] ?? null, 'lines' => $extracted['lines'] ?? array());
		}
		$clean = function ($text, $max) use ($keepFourByteChars) {
			return mb_substr(trim(auvorechnungsimport_clean_text((string) $text, false, $keepFourByteChars)), 0, $max);
		};
		$extracted['invoice_date'] = $date !== '' ? $date : null;
		// Purpose and participants belong to a business meal (hospitality) only.
		$extracted['expense_hospitality'] = !empty($input['hospitality']);
		$extracted['expense_purpose'] = $extracted['expense_hospitality'] ? $clean($input['purpose'] ?? '', self::PURPOSE_MAX_LENGTH) : '';
		$extracted['expense_participants'] = $extracted['expense_hospitality'] ? $clean($input['participants'] ?? '', self::PARTICIPANTS_MAX_LENGTH) : '';
		// Lines merged per VAT rate in the expense report, with one expense type (an active one, else that of the lines).
		$extracted['expense_merge_lines'] = !empty($input['merge']);
		$mergeFee = max(0, (int) ($input['merge_fee'] ?? 0));
		$extracted['expense_merge_fee'] = $extracted['expense_merge_lines'] && (!$feeTypeIds || in_array($mergeFee, $feeTypeIds, true)) ? $mergeFee : 0;
		// The choice of expense report on top of the page, kept until the receipt is taken into it.
		$report = is_array($input['report'] ?? null) ? $input['report'] : array();
		$extracted['expense_report_choice'] = array(
			'report_id' => max(0, (int) ($report['report_id'] ?? 0)),
			'kind' => in_array($report['kind'] ?? '', array('trip', 'reimbursement'), true) ? $report['kind'] : '',
			'soc_id' => max(0, (int) ($report['soc_id'] ?? 0)),
			'project_id' => max(0, (int) ($report['project_id'] ?? 0)),
			'contact_id' => max(0, (int) ($report['contact_id'] ?? 0)),
			'destination' => $clean($report['destination'] ?? '', 255),
			'trip_start' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($report['trip_start'] ?? '')) ? (string) $report['trip_start'] : '',
			'trip_end' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($report['trip_end'] ?? '')) ? (string) $report['trip_end'] : '',
		);
		return array('data' => $extracted, 'error' => '');
	}

	/**
	 * The stored lines with the employee's corrections. Pure, testable.
	 *
	 * Taken from the form: book/cost/skip, label, supplier ref, quantity, price, VAT rate, price base, reason, expense type. Product,
	 * learned mapping and everything else come from the stored line, whatever was posted; a line cannot be deleted
	 * (a posted deletion becomes a left-out line). A left-out line with an amount needs a reason. Lines deleted on an
	 * earlier review stay as they are (deleted_lines is not touched).
	 *
	 * @param array<string,mixed>            $extracted    Recognized data as stored
	 * @param array<int,array<string,mixed>> $requestLines Lines of AuvoRechnungsimportReviewRequest (posted, parsed)
	 * @param array<int,int>                 $feeTypeIds   Active expense types; a posted type not among them becomes the default
	 * @param int                            $defaultFeeType Expense type of a line without (valid) type
	 * @return array{lines:array<int,array<string,mixed>>,error:string} error is a translation key, '' when fine
	 */
	public static function applyLines(array $extracted, array $requestLines, array $feeTypeIds = array(), $defaultFeeType = 0)
	{
		$stored = is_array($extracted['lines'] ?? null) ? array_values($extracted['lines']) : array();
		// The request appends the stored deleted lines after the posted ones; they are not the employee's to change.
		$postedCount = max(0, count($requestLines) - count(AuvoRechnungsimportLeftOutLinesService::storedDeletedLines($extracted)));
		$lines = array();
		for ($i = 0; $i < max($postedCount, count($stored)); $i++) {
			$posted = $i < $postedCount && is_array($requestLines[$i] ?? null) ? $requestLines[$i] : null;
			$line = is_array($stored[$i] ?? null) ? $stored[$i] : array('source' => 'manual', 'fk_product' => 0);
			if ($posted === null) {
				$lines[] = $line;
				continue;
			}
			foreach (self::LINE_FIELDS as $key) {
				if (array_key_exists($key, $posted)) $line[$key] = $posted[$key];
			}
			if (!empty($posted['deleted'])) $line['mode'] = 'skip';
			elseif (!in_array($line['mode'] ?? '', array('book', 'cost', 'skip'), true)) $line['mode'] = 'book';
			if ($feeTypeIds && !in_array((int) ($line['fk_c_type_fees'] ?? 0), $feeTypeIds, true)) $line['fk_c_type_fees'] = (int) $defaultFeeType;
			elseif (isset($line['fk_c_type_fees'])) $line['fk_c_type_fees'] = (int) $line['fk_c_type_fees'];
			$line['mode_user_selected'] = 1;
			// An added line left empty is not kept.
			if (!isset($stored[$i]) && trim((string) ($line['label'] ?? '')) === '' && ($line['qty'] ?? null) === null && ($line['price'] ?? null) === null) continue;
			if ($line['mode'] === 'skip' && AuvoRechnungsimportLeftOutLinesService::hasAmount($line) && trim((string) ($line['left_out_reason'] ?? '')) === '') {
				return array('lines' => $stored, 'error' => 'AuvoRechnungsimportReceiptReasonRequired');
			}
			$lines[] = $line;
		}
		return array('lines' => $lines, 'error' => '');
	}

	/**
	 * A receipt's lines in gross prices, as on a receipt: a net line with a known VAT rate gets its gross unit price,
	 * where that keeps the line's gross total to the cent (otherwise it stays net). Pure, testable.
	 *
	 * @param array<int,array<string,mixed>> $lines
	 * @return array<int,array<string,mixed>>
	 */
	public static function grossLines(array $lines)
	{
		foreach ($lines as $i => $line) {
			if (!is_array($line) || ($line['price_base'] ?? 'HT') === 'TTC' || ($line['vat_rate'] ?? null) === null || ($line['price'] ?? null) === null) continue;
			$qty = (float) ($line['qty'] ?? 0);
			if ($qty == 0.0) continue;
			$gross = auvorechnungsimport_calculate_review_line_totals($qty, (float) $line['price'], (float) str_replace(',', '.', (string) $line['vat_rate']), 'HT')['gross'];
			$unit = round($gross / $qty, 2);
			if (abs($unit * $qty - $gross) >= 0.005) continue;
			$lines[$i]['price'] = $unit;
			$lines[$i]['price_base'] = 'TTC';
			$lines[$i]['total'] = $gross;
		}
		return $lines;
	}

	/**
	 * The recognized data as before the employee's changes: date and lines back from the snapshot, the employee's
	 * fields removed. Used when a receipt is given back to the invoice review. Pure, testable.
	 *
	 * @param array<string,mixed> $extracted
	 * @return array<string,mixed>
	 */
	public static function restoreRecognized(array $extracted)
	{
		$recognized = is_array($extracted['expense_recognized'] ?? null) ? $extracted['expense_recognized'] : array();
		foreach (array('invoice_date', 'lines') as $key) {
			if (array_key_exists($key, $recognized)) $extracted[$key] = $recognized[$key];
		}
		foreach (array('expense_recognized', 'expense_purpose', 'expense_hospitality', 'expense_participants', 'expense_project_id', 'expense_report_choice', 'expense_merge_lines', 'expense_merge_fee') as $key) unset($extracted[$key]);
		return $extracted;
	}

	/**
	 * Which of the employee's values differ from what the recognition found (for markers on the page and the reviewer).
	 *
	 * @param array<string,mixed> $extracted
	 * @return array<int,string> Keys of changed fields: invoice_date
	 */
	public static function changedFields(array $extracted)
	{
		$recognized = $extracted['expense_recognized'] ?? null;
		if (!is_array($recognized) || !array_key_exists('invoice_date', $recognized)) return array();
		return trim((string) $recognized['invoice_date']) !== trim((string) ($extracted['invoice_date'] ?? '')) ? array('invoice_date') : array();
	}
}
