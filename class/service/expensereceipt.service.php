<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_doctype.php';
require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_text.php';

/**
 * The few fields an employee fills in on their expense receipt (#29): issuer, date, gross amount, purpose, hospitality
 * with participants, project. Stored in the recognized data of the import, next to what the recognition found; the
 * recognized values are kept once ("expense_recognized") so the reviewer can see what the employee changed.
 */
class AuvoRechnungsimportExpenseReceiptService
{
	const PURPOSE_MAX_LENGTH = 255;
	const PARTICIPANTS_MAX_LENGTH = 500;
	const ISSUER_MAX_LENGTH = 128;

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
			&& in_array((int) $status, array(1, 3, 9), true); // NEEDS_REVIEW, MATCHED, ERROR: nothing submitted or created yet
	}

	/**
	 * The recognized data with the employee's input applied. Pure, testable.
	 *
	 * @param array<string,mixed> $extracted Recognized data as stored
	 * @param array<string,mixed> $input     issuer, date (YYYY-MM-DD or ''), amount (string, "," or "."), purpose,
	 *                                       hospitality (bool), participants, project_id (int)
	 * @param bool $keepFourByteChars        Whether the database keeps emojis (utf8mb4)
	 * @return array{data:array<string,mixed>,error:string} error is a translation key, '' when fine
	 */
	public static function apply(array $extracted, array $input, $keepFourByteChars = true)
	{
		$date = trim((string) ($input['date'] ?? ''));
		if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return array('data' => $extracted, 'error' => 'ErrorBadDateFormat');
		$amountText = str_replace(array(' ', "\u{00A0}"), '', trim((string) ($input['amount'] ?? '')));
		if (strpos($amountText, ',') !== false) $amountText = str_replace(array('.', ','), array('', '.'), $amountText);
		if ($amountText !== '' && !is_numeric($amountText)) return array('data' => $extracted, 'error' => 'AuvoRechnungsimportReceiptBadAmount');

		// What the recognition found, kept once, before the first change by the employee.
		if (!isset($extracted['expense_recognized'])) {
			$extracted['expense_recognized'] = array(
				'supplier_name' => $extracted['supplier_name'] ?? null,
				'invoice_date' => $extracted['invoice_date'] ?? null,
				'amount_ttc' => $extracted['amount_ttc'] ?? null,
			);
		}
		$clean = function ($text, $max) use ($keepFourByteChars) {
			return mb_substr(trim(auvorechnungsimport_clean_text((string) $text, false, $keepFourByteChars)), 0, $max);
		};
		$extracted['supplier_name'] = $clean($input['issuer'] ?? '', self::ISSUER_MAX_LENGTH);
		$extracted['invoice_date'] = $date !== '' ? $date : null;
		$extracted['amount_ttc'] = $amountText !== '' ? round((float) $amountText, 2) : null;
		$extracted['expense_purpose'] = $clean($input['purpose'] ?? '', self::PURPOSE_MAX_LENGTH);
		$extracted['expense_hospitality'] = !empty($input['hospitality']);
		$extracted['expense_participants'] = $extracted['expense_hospitality'] ? $clean($input['participants'] ?? '', self::PARTICIPANTS_MAX_LENGTH) : '';
		$extracted['expense_project_id'] = max(0, (int) ($input['project_id'] ?? 0));
		return array('data' => $extracted, 'error' => '');
	}

	/**
	 * Which of the employee's values differ from what the recognition found (for markers on the page and the reviewer).
	 *
	 * @param array<string,mixed> $extracted
	 * @return array<int,string> Keys of changed fields: supplier_name, invoice_date, amount_ttc
	 */
	public static function changedFields(array $extracted)
	{
		$recognized = $extracted['expense_recognized'] ?? null;
		if (!is_array($recognized)) return array();
		$changed = array();
		foreach (array('supplier_name', 'invoice_date', 'amount_ttc') as $key) {
			$before = $recognized[$key] ?? null;
			$after = $extracted[$key] ?? null;
			if ($key === 'amount_ttc') {
				if (($before === null || $before === '') !== ($after === null || $after === '') || ($before !== null && $before !== '' && $after !== null && $after !== '' && abs((float) $before - (float) $after) >= 0.005)) $changed[] = $key;
			} elseif (trim((string) $before) !== trim((string) $after)) {
				$changed[] = $key;
			}
		}
		return $changed;
	}
}
