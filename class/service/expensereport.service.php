<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_doctype.php';
require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_amounts.php';
require_once __DIR__.'/expenseforward.service.php';

/**
 * Takes an employee's expense receipt into one of their Dolibarr expense reports (#29): an open draft or a new one.
 *
 * One report per business trip, with title and business partner or project on the header (module extrafields, see
 * modAuvoRechnungsimport::createExpenseReportExtraFields()); a reimbursement needs nothing. Each booked line of the
 * receipt becomes one line of the report (quantity 1, its gross amount, its expense type and VAT rate, the project of
 * the header), all linked to the receipt file copied to the report. The receipt then has status imported and
 * fk_expensereport.
 */
class AuvoRechnungsimportExpenseReportService
{
	const KIND_TRIP = 'trip';
	const KIND_REIMBURSEMENT = 'reimbursement';
	const TITLE_MAX_LENGTH = 255;

	/**
	 * Why a new report cannot be created with this header, '' when it can. Pure, testable.
	 *
	 * @param string $kind      trip or reimbursement
	 * @param string $title     Title of a trip
	 * @param int    $socId     Business partner
	 * @param int    $projectId Project
	 * @return string Translation key or ''
	 */
	public static function headerRefusal($kind, $title, $socId, $projectId)
	{
		if (!in_array($kind, array(self::KIND_TRIP, self::KIND_REIMBURSEMENT), true)) return 'AuvoRechnungsimportReportKindMissing';
		if ($kind !== self::KIND_TRIP) return '';
		if (trim((string) $title) === '') return 'AuvoRechnungsimportReportTitleMissing';
		if ((int) $socId <= 0 && (int) $projectId <= 0) return 'AuvoRechnungsimportReportPartnerMissing';
		return '';
	}

	/**
	 * The report lines of a receipt: one per booked line with an amount, quantity 1 and its gross amount (no rounding
	 * difference to the receipt total). Left-out lines are not taken. Pure, testable.
	 *
	 * @param array<int,array<string,mixed>> $lines   Lines of the receipt as stored
	 * @param string                         $comment Added to each line's label (purpose, participants), may be ''
	 * @return array<int,array{gross:float,fee_type:int,vat_rate:float,comment:string}>
	 */
	public static function reportLines(array $lines, $comment = '')
	{
		$result = array();
		foreach ($lines as $line) {
			if (!is_array($line) || ($line['mode'] ?? 'book') === 'skip') continue;
			$qty = (float) ($line['qty'] ?? 0);
			$vatRate = (float) str_replace(',', '.', (string) ($line['vat_rate'] ?? 0));
			$gross = auvorechnungsimport_calculate_review_line_totals($qty, (float) ($line['price'] ?? 0), $vatRate, ($line['price_base'] ?? 'HT') === 'TTC' ? 'TTC' : 'HT')['gross'];
			if (abs($gross) < 0.005) continue;
			$label = trim((string) ($line['label'] ?? ''));
			// Quantity 1 carries the line total; another quantity stays readable in the label.
			if ($qty != 1.0 && $qty != 0.0) $label = rtrim(rtrim(number_format($qty, 3, ',', ''), '0'), ',').' × '.$label;
			$result[] = array(
				'gross' => $gross,
				'fee_type' => (int) ($line['fk_c_type_fees'] ?? 0),
				'vat_rate' => $vatRate,
				'comment' => trim($label.($comment !== '' ? ' – '.$comment : '')),
			);
		}
		return $result;
	}

	/**
	 * Purpose and participants of a receipt as one comment for its report lines. Pure, testable.
	 *
	 * @param array<string,mixed> $extracted
	 * @param Translate|null      $langs
	 * @return string
	 */
	public static function lineComment(array $extracted, $langs = null)
	{
		$parts = array();
		if (trim((string) ($extracted['expense_purpose'] ?? '')) !== '') $parts[] = trim((string) $extracted['expense_purpose']);
		if (!empty($extracted['expense_hospitality']) && trim((string) ($extracted['expense_participants'] ?? '')) !== '') {
			$parts[] = ($langs ? $langs->transnoentitiesnoconv('AuvoRechnungsimportReceiptParticipants') : 'Participants').': '.trim((string) $extracted['expense_participants']);
		}
		return implode('; ', $parts);
	}

	/**
	 * The user's open expense report drafts, for the choice on the receipt page: id => "(PROV12) Business trip – Fair, 01/12/2026 - 05/12/2026".
	 *
	 * @param DoliDB    $db
	 * @param int       $userId
	 * @param Translate $langs
	 * @return array<int,string>
	 */
	public static function ownDrafts($db, $userId, $langs)
	{
		$drafts = array();
		$sql = "SELECT e.rowid, e.ref, e.date_debut, e.date_fin, x.auvori_kind, x.auvori_title FROM ".MAIN_DB_PREFIX."expensereport as e"
			." LEFT JOIN ".MAIN_DB_PREFIX."expensereport_extrafields as x ON x.fk_object = e.rowid"
			." WHERE e.fk_user_author = ".((int) $userId)." AND e.fk_statut = 0 AND e.entity IN (".getEntity('expensereport').")"
			." ORDER BY e.rowid DESC";
		$resql = $db->query($sql);
		if (!$resql) {
			// Without the extrafields table (module never activated since): the drafts without kind and title.
			$resql = $db->query("SELECT e.rowid, e.ref, e.date_debut, e.date_fin, NULL as auvori_kind, NULL as auvori_title FROM ".MAIN_DB_PREFIX."expensereport as e"
				." WHERE e.fk_user_author = ".((int) $userId)." AND e.fk_statut = 0 AND e.entity IN (".getEntity('expensereport').") ORDER BY e.rowid DESC");
		}
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$kind = in_array($obj->auvori_kind, array(self::KIND_TRIP, self::KIND_REIMBURSEMENT), true) ? $langs->transnoentitiesnoconv($obj->auvori_kind === self::KIND_TRIP ? 'AuvoRechnungsimportReportKindTrip' : 'AuvoRechnungsimportReportKindReimbursement') : '';
			$label = trim($kind.((string) $obj->auvori_title !== '' ? ' – '.$obj->auvori_title : ''), ' –');
			$drafts[(int) $obj->rowid] = trim($obj->ref.' '.$label).', '.dol_print_date($db->jdate($obj->date_debut), 'day').' - '.dol_print_date($db->jdate($obj->date_fin), 'day');
		}
		return $drafts;
	}

	/**
	 * Why this user cannot take receipts into expense reports at all, '' when they can.
	 *
	 * @param User $user
	 * @return string Translation key or ''
	 */
	public static function refusal($user)
	{
		if (!isModEnabled('expensereport')) return 'AuvoRechnungsimportReportModuleOff';
		if (!$user->hasRight('expensereport', 'creer')) return 'NotEnoughPermissions';
		return '';
	}

	/**
	 * Takes the receipt into a draft of the user (reportId > 0) or a new report (header). One transaction: report,
	 * file, lines, receipt status. The receipt must be the user's own and still open (guarded update).
	 *
	 * @param DoliDB              $db
	 * @param User                $user
	 * @param Translate           $langs
	 * @param ImportedInvoice     $import
	 * @param array<string,mixed> $extracted Receipt data as saved just before
	 * @param int                 $reportId  Existing draft, 0 for a new report
	 * @param array<string,mixed> $header    kind, title, soc_id, project_id (new report only)
	 * @return array{report_id:int,error:string} error is a translation key (or Dolibarr message), '' when fine
	 */
	public static function attach($db, $user, $langs, $import, array $extracted, $reportId, array $header)
	{
		global $conf;
		require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';

		$fail = function ($error) {
			return array('report_id' => 0, 'error' => $error);
		};
		$refusal = self::refusal($user);
		if ($refusal !== '') return $fail($refusal);
		$date = (string) ($extracted['invoice_date'] ?? '');
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return $fail('AuvoRechnungsimportReportDateMissing');
		$lines = self::reportLines(is_array($extracted['lines'] ?? null) ? $extracted['lines'] : array(), self::lineComment($extracted, $langs));
		if (!$lines) return $fail('AuvoRechnungsimportReportNoLines');
		$source = DOL_DATA_ROOT.'/auvorechnungsimport/'.$import->filepath;
		if ((string) $import->filepath === '' || !is_file($source)) return $fail('ErrorFileNotFound');
		$day = dol_stringtotime($date.' 12:00:00', 0);

		$report = new ExpenseReport($db);
		$db->begin();
		if ((int) $reportId > 0) {
			// Only the user's own draft.
			if ($report->fetch((int) $reportId) <= 0 || (int) $report->fk_user_author !== (int) $user->id || (int) $report->status !== ExpenseReport::STATUS_DRAFT) {
				$db->rollback();
				return $fail('AuvoRechnungsimportReportNotOwnDraft');
			}
			$report->fetch_optionals();
			$projectId = (int) ($report->array_options['options_auvori_project'] ?? 0);
			// The period covers every receipt in it.
			if ($day < $report->date_debut || $day > $report->date_fin) {
				$report->date_debut = min($report->date_debut, $day);
				$report->date_fin = max($report->date_fin, $day);
				if ($report->update($user) <= 0) {
					$db->rollback();
					return $fail($report->error ?: 'ErrorRecordNotSaved');
				}
			}
		} else {
			$kind = (string) ($header['kind'] ?? '');
			$title = mb_substr(trim((string) ($header['title'] ?? '')), 0, self::TITLE_MAX_LENGTH);
			$socId = max(0, (int) ($header['soc_id'] ?? 0));
			$projectId = max(0, (int) ($header['project_id'] ?? 0));
			$headerRefusal = self::headerRefusal($kind, $title, $socId, $projectId);
			if ($headerRefusal !== '') {
				$db->rollback();
				return $fail($headerRefusal);
			}
			if ($kind !== self::KIND_TRIP) $title = '';
			$report->date_debut = $day;
			$report->date_fin = $day;
			$report->fk_user_author = (int) $user->id;
			$report->fk_user_validator = (int) $user->fk_user > 0 ? (int) $user->fk_user : 0;
			$report->status = ExpenseReport::STATUS_DRAFT;
			$report->array_options = array('options_auvori_kind' => $kind, 'options_auvori_title' => $title, 'options_auvori_soc' => $socId ?: null, 'options_auvori_project' => $projectId ?: null);
			if ($report->create($user) <= 0) {
				$db->rollback();
				return $fail($report->error ?: 'ErrorRecordNotSaved');
			}
			$report->fetch($report->id);
		}

		// The receipt file, in the report's folder (a name already there gets the import id in front).
		$dir = $conf->expensereport->dir_output.'/'.dol_sanitizeFileName($report->ref);
		$name = dol_sanitizeFileName(basename((string) $import->filepath));
		if (file_exists($dir.'/'.$name)) $name = $import->id.'_'.$name;
		$ecmId = 0;
		$copied = dol_mkdir($dir) >= 0 && dol_copy($source, $dir.'/'.$name, '0', 0) > 0;
		if ($copied) $ecmId = addFileIntoDatabaseIndex($dir, $name, $source, 'uploaded', 0, $report);
		$error = $copied && $ecmId > 0 ? '' : 'ErrorFailToCopyFile';

		foreach ($lines as $line) {
			if ($error !== '') break;
			if ($report->addline(1, $line['gross'], $line['fee_type'], $line['vat_rate'], $date, $line['comment'], $projectId, 0, 0, (int) $ecmId) <= 0) $error = $report->error ?: 'ErrorRecordNotSaved';
		}
		if ($error === '') {
			// Guarded: still the user's own open receipt, not taken into a report yet.
			$error = AuvoRechnungsimportExpenseForwardService::guardedUpdate($db, $import, $user, "status = ".ImportedInvoice::STATUS_IMPORTED.", fk_expensereport = ".((int) $report->id),
				"doc_type = '".AUVORECHNUNGSIMPORT_DOC_TYPE_EXPENSE."' AND fk_user_expense = ".((int) $user->id)." AND fk_expensereport IS NULL");
		}
		if ($error !== '') {
			$db->rollback();
			if ($copied) dol_delete_file($dir.'/'.$name, 0, 0, 0, null, false, 0);
			return $fail($error);
		}
		$db->commit();
		$import->status = ImportedInvoice::STATUS_IMPORTED;
		return array('report_id' => (int) $report->id, 'error' => '');
	}
}
