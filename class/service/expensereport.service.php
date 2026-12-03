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
require_once __DIR__.'/leftoutlines.service.php';

/**
 * Takes an employee's expense receipt into one of their Dolibarr expense reports (#29): an open draft or a new one.
 *
 * One report per business trip, with title and business partner or project on the header (module extrafields, see
 * modAuvoRechnungsimport::createExpenseReportExtraFields()); a reimbursement needs nothing. Each booked line of the
 * receipt becomes one line of the report (quantity 1, its gross amount, its expense type and VAT rate; the project of
 * the header comes from the module's trigger), all linked to the receipt file copied to the report. The receipt then has status imported and
 * fk_expensereport.
 */
class AuvoRechnungsimportExpenseReportService
{
	const KIND_TRIP = 'trip';
	const KIND_REIMBURSEMENT = 'reimbursement';
	const TITLE_MAX_LENGTH = 255;
	/** ExpenseReport::STATUS_VALIDATED, here so the pure helpers need no Dolibarr. */
	const STATUS_VALIDATED = 2;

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
	 * Why an expense report cannot be validated, '' when it can (trigger EXPENSE_REPORT_VALIDATE). Only a business trip
	 * has required fields; a report without kind (made in Dolibarr before or without the module) is not held up. Pure.
	 *
	 * @param array<string,mixed> $arrayOptions Extrafields of the report (options_auvori_*)
	 * @return string Translation key or ''
	 */
	public static function validateRefusal(array $arrayOptions)
	{
		if (($arrayOptions['options_auvori_kind'] ?? '') !== self::KIND_TRIP) return '';
		return self::headerRefusal(self::KIND_TRIP, (string) ($arrayOptions['options_auvori_title'] ?? ''), (int) ($arrayOptions['options_auvori_soc'] ?? 0), (int) ($arrayOptions['options_auvori_project'] ?? 0));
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
	 * The user's open expense report drafts, for the choice on the receipt page: id => label ("(PROV12) Business trip –
	 * Fair, 01/12/2026 - 05/12/2026"), kind ('' for a report made in Dolibarr without the module's fields) and period
	 * (YYYY-MM-DD).
	 *
	 * @param DoliDB    $db
	 * @param int       $userId
	 * @param Translate $langs
	 * @return array<int,array{label:string,kind:string,start:string,end:string}>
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
			$drafts[(int) $obj->rowid] = array(
				'label' => trim($obj->ref.' '.$label).', '.dol_print_date($db->jdate($obj->date_debut), 'day').' - '.dol_print_date($db->jdate($obj->date_fin), 'day'),
				'kind' => $kind !== '' ? (string) $obj->auvori_kind : '',
				'start' => dol_print_date($db->jdate($obj->date_debut), '%Y-%m-%d'),
				'end' => dol_print_date($db->jdate($obj->date_fin), '%Y-%m-%d'),
			);
		}
		return $drafts;
	}

	/**
	 * Period of a new report for a receipt of this date: a reimbursement covers the receipt's month when Dolibarr prefills
	 * new reports with the current month (EXPENSEREPORT_PREFILL_DATES_WITH_CURRENT_MONTH; the receipt's month, so a late
	 * receipt lands in its own month), else just the receipt date. Pure, testable.
	 *
	 * @param string $kind         trip or reimbursement
	 * @param string $date         YYYY-MM-DD
	 * @param bool   $prefillMonth EXPENSEREPORT_PREFILL_DATES_WITH_CURRENT_MONTH
	 * @return array{0:string,1:string} start and end, YYYY-MM-DD
	 */
	public static function newPeriod($kind, $date, $prefillMonth)
	{
		if ($kind !== self::KIND_REIMBURSEMENT || !$prefillMonth) return array($date, $date);
		return array(substr($date, 0, 8).'01', date('Y-m-t', (int) strtotime(substr($date, 0, 8).'01')));
	}

	/**
	 * Whether a new reimbursement may be offered for a receipt of this date: not while an open reimbursement covers the
	 * date and Dolibarr does not allow overlapping periods (EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS); the receipt goes
	 * into that one then. Pure, testable.
	 *
	 * @param array<int,array{label:string,kind:string,start:string,end:string}> $drafts ownDrafts()
	 * @param bool   $allowOverlapping EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS
	 * @param string $date             YYYY-MM-DD
	 * @return bool
	 */
	public static function newReimbursementAllowed(array $drafts, $allowOverlapping, $date)
	{
		if ($allowOverlapping) return true;
		foreach ($drafts as $draft) {
			// A draft without kind (made in Dolibarr) is the usual monthly report: it counts like a reimbursement.
			if (($draft['kind'] ?? '') !== self::KIND_TRIP && ($draft['start'] ?? '') <= $date && $date <= ($draft['end'] ?? '')) return false;
		}
		return true;
	}

	/**
	 * Whether the user has a reimbursement or a report without kind (made in Dolibarr), not cancelled, whose period
	 * overlaps this one. Unlike Dolibarr's periodExists(), business trips do not count: they may overlap a month of
	 * reimbursements.
	 *
	 * @param DoliDB $db
	 * @param int    $userId
	 * @param string $start YYYY-MM-DD
	 * @param string $end   YYYY-MM-DD
	 * @return bool
	 */
	public static function reimbursementOverlaps($db, $userId, $start, $end)
	{
		$resql = $db->query("SELECT e.rowid FROM ".MAIN_DB_PREFIX."expensereport as e LEFT JOIN ".MAIN_DB_PREFIX."expensereport_extrafields as x ON x.fk_object = e.rowid"
			." WHERE e.fk_user_author = ".((int) $userId)." AND e.entity IN (".getEntity('expensereport').") AND e.fk_statut <> ".ExpenseReport::STATUS_CANCELED
			." AND (x.auvori_kind IS NULL OR x.auvori_kind <> '".self::KIND_TRIP."') AND e.date_debut <= '".$db->escape($end)."' AND e.date_fin >= '".$db->escape($start)."'".$db->plimit(1));
		return $resql && $db->num_rows($resql) > 0;
	}

	/**
	 * The user's reimbursements past draft, and reports without kind (made in Dolibarr): validated (waiting for
	 * approval, the author can set it back to draft), approved or paid (settled: a receipt of their period is submitted
	 * late). id => ref, status and period (YYYY-MM-DD). Trips do not settle a month.
	 *
	 * @param DoliDB $db
	 * @param int    $userId
	 * @return array<int,array{ref:string,status:int,start:string,end:string}>
	 */
	public static function ownSettled($db, $userId)
	{
		require_once DOL_DOCUMENT_ROOT.'/expensereport/class/expensereport.class.php';
		$settled = array();
		$statuses = implode(',', array(ExpenseReport::STATUS_VALIDATED, ExpenseReport::STATUS_APPROVED, ExpenseReport::STATUS_CLOSED));
		$resql = $db->query("SELECT e.rowid, e.ref, e.fk_statut, e.date_debut, e.date_fin FROM ".MAIN_DB_PREFIX."expensereport as e LEFT JOIN ".MAIN_DB_PREFIX."expensereport_extrafields as x ON x.fk_object = e.rowid"
			." WHERE e.fk_user_author = ".((int) $userId)." AND e.entity IN (".getEntity('expensereport').") AND e.fk_statut IN (".$statuses.")"
			." AND (x.auvori_kind IS NULL OR x.auvori_kind <> '".self::KIND_TRIP."') ORDER BY e.date_fin DESC");
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$settled[(int) $obj->rowid] = array(
				'ref' => (string) $obj->ref,
				'status' => (int) $obj->fk_statut,
				'start' => dol_print_date($db->jdate($obj->date_debut), '%Y-%m-%d'),
				'end' => dol_print_date($db->jdate($obj->date_fin), '%Y-%m-%d'),
			);
		}
		return $settled;
	}

	/**
	 * The approved or paid reimbursement whose period holds the receipt date (the receipt is submitted late), null when
	 * none. Pure, testable.
	 *
	 * @param array<int,array{ref:string,status:int,start:string,end:string}> $settled ownSettled()
	 * @param string $date YYYY-MM-DD
	 * @return array{id:int,ref:string,status:int,start:string,end:string}|null
	 */
	public static function lateTo(array $settled, $date)
	{
		foreach ($settled as $id => $report) {
			if ((int) ($report['status'] ?? 0) === self::STATUS_VALIDATED) continue;
			if (($report['start'] ?? '') <= $date && $date <= ($report['end'] ?? '')) return array('id' => (int) $id) + $report;
		}
		return null;
	}

	/**
	 * The validated reimbursement (waiting for approval) whose period holds the receipt date, null when none: the receipt
	 * belongs in it, so it has to be set back to draft first. Pure, testable.
	 *
	 * @param array<int,array{ref:string,status:int,start:string,end:string}> $settled ownSettled()
	 * @param string $date YYYY-MM-DD
	 * @return array{id:int,ref:string,status:int,start:string,end:string}|null
	 */
	public static function pendingAt(array $settled, $date)
	{
		foreach ($settled as $id => $report) {
			if ((int) ($report['status'] ?? 0) === self::STATUS_VALIDATED && ($report['start'] ?? '') <= $date && $date <= ($report['end'] ?? '')) return array('id' => (int) $id) + $report;
		}
		return null;
	}

	/**
	 * Why a late receipt cannot go into a report of this period, '' when it can: its date stays on the line and the
	 * period is not widened, which Dolibarr refuses with EXPENSEREPORT_BLOCK_LINE_CREATION_IF_NOT_BETWEEN_DATES. Pure.
	 *
	 * @param string $date  YYYY-MM-DD
	 * @param string $start YYYY-MM-DD
	 * @param string $end   YYYY-MM-DD
	 * @param bool   $blockOutside EXPENSEREPORT_BLOCK_LINE_CREATION_IF_NOT_BETWEEN_DATES
	 * @return string
	 */
	public static function lateRefusal($date, $start, $end, $blockOutside)
	{
		return $blockOutside && ($date < $start || $date > $end) ? 'AuvoRechnungsimportReportLateBlocked' : '';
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
		// Reading is needed too: Dolibarr's card refuses a report its author may not read (and so its deletion).
		if (!$user->hasRight('expensereport', 'creer') || !$user->hasRight('expensereport', 'lire')) return 'NotEnoughPermissions';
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
			$isTrip = (string) ($report->array_options['options_auvori_kind'] ?? '') === self::KIND_TRIP;
			$settled = $isTrip ? array() : self::ownSettled($db, (int) $user->id);
			$late = self::lateTo($settled, $date);
			$holdsDate = dol_print_date($report->date_debut, '%Y-%m-%d') <= $date && $date <= dol_print_date($report->date_fin, '%Y-%m-%d');
			if (!$holdsDate && self::pendingAt($settled, $date)) {
				// A report waiting for approval holds the date: the receipt belongs there, set back to draft.
				$db->rollback();
				return $fail('AuvoRechnungsimportReportPending');
			}
			$today = dol_print_date(dol_now(), '%Y-%m-%d');
			if ($late && !(dol_print_date($report->date_debut, '%Y-%m-%d') <= $today && $today <= dol_print_date($report->date_fin, '%Y-%m-%d'))) {
				// Submitted late only into the current reimbursement, not an old draft.
				$db->rollback();
				return $fail('AuvoRechnungsimportReportLateOldDraft');
			}
			if ($late) {
				// Submitted late: the line keeps the receipt date, the period of this report is not widened.
				$lateRefusal = self::lateRefusal($date, dol_print_date($report->date_debut, '%Y-%m-%d'), dol_print_date($report->date_fin, '%Y-%m-%d'), (bool) getDolGlobalString('EXPENSEREPORT_BLOCK_LINE_CREATION_IF_NOT_BETWEEN_DATES'));
				if ($lateRefusal !== '') {
					$db->rollback();
					return $fail($lateRefusal);
				}
			} elseif ($day < $report->date_debut || $day > $report->date_fin) {
				// The period covers every receipt in it.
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
			// A reimbursement for a month already settled is submitted late: the new report is for the current month.
			$settled = $kind === self::KIND_REIMBURSEMENT ? self::ownSettled($db, (int) $user->id) : array();
			if (self::pendingAt($settled, $date) && !getDolGlobalString('EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS')) {
				// A reimbursement waiting for approval holds the date: set it back to draft and add the receipt there.
				$db->rollback();
				return $fail('AuvoRechnungsimportReportPending');
			}
			$late = self::lateTo($settled, $date);
			$period = self::newPeriod($kind, $late ? dol_print_date(dol_now(), '%Y-%m-%d') : $date, (bool) getDolGlobalString('EXPENSEREPORT_PREFILL_DATES_WITH_CURRENT_MONTH'));
			$lateRefusal = $late ? self::lateRefusal($date, $period[0], $period[1], (bool) getDolGlobalString('EXPENSEREPORT_BLOCK_LINE_CREATION_IF_NOT_BETWEEN_DATES')) : '';
			if ($lateRefusal !== '') {
				$db->rollback();
				return $fail($lateRefusal);
			}
			// Like Dolibarr's card, no overlapping periods unless EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS, but only among
			// reimbursements (the receipt goes into the open one); trips may overlap anything (two customers on one trip).
			if ($kind === self::KIND_REIMBURSEMENT && !getDolGlobalString('EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS') && self::reimbursementOverlaps($db, (int) $user->id, $period[0], $period[1])) {
				$db->rollback();
				return $fail('AuvoRechnungsimportReportOverlap');
			}
			$report->date_debut = dol_stringtotime($period[0].' 12:00:00', 0);
			$report->date_fin = dol_stringtotime($period[1].' 12:00:00', 0);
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
			// The project of the header is set on each line by the trigger EXPENSE_REPORT_DET_CREATE.
			// A late receipt is flagged on the line; the details (settled report, receipt date) are in the private note.
			$comment = $late ? trim($line['comment'].' '.$langs->transnoentitiesnoconv('AuvoRechnungsimportReportNoteFlag')) : $line['comment'];
			if ($report->addline(1, $line['gross'], $line['fee_type'], $line['vat_rate'], $date, $comment, 0, 0, 0, (int) $ecmId) <= 0) $error = $report->error ?: 'ErrorRecordNotSaved';
		}
		if ($error === '') {
			// Private note of the report, one paragraph per receipt: origin (the import ref linked in an HTML note), a late
			// receipt with the settled report, left-out lines with reason. Appended; the line comment only flags it.
			$html = isModEnabled('fckeditor') && (bool) getDolGlobalString('FCKEDITOR_ENABLE_NOTE_PRIVATE');
			$noteLines = is_array($extracted['lines'] ?? null) ? $extracted['lines'] : array();
			foreach (AuvoRechnungsimportLeftOutLinesService::storedDeletedLines($extracted) as $deletedLine) $noteLines[] = array_merge($deletedLine, array('deleted' => true));
			$links = array((string) $import->ref => dol_buildpath('/auvorechnungsimport/auvorechnungsimport_card.php', 1).'?id='.((int) $import->id));
			$originLines = array();
			if ($late) {
				$originLines[] = $langs->transnoentitiesnoconv('AuvoRechnungsimportNoteLateTo', $late['ref'], $late['id'], dol_print_date($day, 'day'));
				$links[$late['ref']] = DOL_URL_ROOT.'/expensereport/card.php?id='.((int) $late['id']);
			}
			$note = AuvoRechnungsimportLeftOutLinesService::buildInvoiceNote($langs, (string) $import->ref, '', false, array(), $noteLines, false, $html,
				function ($amount) use ($langs) {
					return price($amount, 0, $langs, 0, -1, 2);
				},
				AuvoRechnungsimportLeftOutLinesService::reasonMode(getDolGlobalString('AUVORECHNUNGSIMPORT_LEFT_OUT_REASON')), $links, $originLines);
			$existing = trim((string) $report->note_private);
			if ($report->update_note($existing === '' ? $note : $existing.($html ? "\n" : "\n\n").$note, '_private') < 0) $error = $report->error ?: 'ErrorRecordNotSaved';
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
