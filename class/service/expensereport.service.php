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
	const DESTINATION_MAX_LENGTH = 255;
	/** ExpenseReport::STATUS_VALIDATED, here so the pure helpers need no Dolibarr. */
	const STATUS_VALIDATED = 2;

	/**
	 * Why a new report cannot be created with this header, '' when it can (the title is set by the module). Pure.
	 *
	 * @param string $kind      trip or reimbursement
	 * @param int    $socId     Business partner
	 * @param int    $projectId Project
	 * @return string Translation key or ''
	 */
	public static function headerRefusal($kind, $socId, $projectId)
	{
		if (!in_array($kind, array(self::KIND_TRIP, self::KIND_REIMBURSEMENT), true)) return 'AuvoRechnungsimportReportKindMissing';
		if ($kind === self::KIND_TRIP && (int) $socId <= 0 && (int) $projectId <= 0) return 'AuvoRechnungsimportReportPartnerMissing';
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
		if (trim((string) ($arrayOptions['options_auvori_title'] ?? '')) === '') return 'AuvoRechnungsimportReportTitleMissing';
		return self::headerRefusal(self::KIND_TRIP, (int) ($arrayOptions['options_auvori_soc'] ?? 0), (int) ($arrayOptions['options_auvori_project'] ?? 0));
	}

	/**
	 * The report lines of a receipt: one per booked line with an amount, quantity 1 and its gross amount (no rounding
	 * difference to the receipt total). Left-out lines are not taken. Merged (a restaurant bill of 15 lines): one line
	 * per VAT rate with the gross sum, labelled "<label> <rate> %", with the chosen expense type (else that of the first
	 * line). Pure, testable.
	 *
	 * @param array<int,array<string,mixed>> $lines   Lines of the receipt as stored
	 * @param array{label:string,fee_type:int,text?:string}|null $merge Merge per VAT rate, per expense type too when
	 *   fee_type is 0 (text, e.g. purpose and
	 *   participants of a business meal, follows the label), null for one report line per receipt line
	 * @return array<int,array{gross:float,fee_type:int,vat_rate:float,comment:string}>
	 */
	public static function reportLines(array $lines, $merge = null)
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
				'comment' => $label,
			);
		}
		if (!is_array($merge) || !$result) return $result;
		$merged = array();
		foreach ($result as $line) {
			// Without a chosen expense type, lines of different types stay apart.
			$key = number_format($line['vat_rate'], 3, '.', '').((int) ($merge['fee_type'] ?? 0) > 0 ? '' : '|'.$line['fee_type']);
			if (!isset($merged[$key])) {
				$rate = rtrim(rtrim(number_format($line['vat_rate'], 3, ',', ''), '0'), ',');
				$merged[$key] = array('gross' => 0.0, 'fee_type' => (int) ($merge['fee_type'] ?? 0) > 0 ? (int) $merge['fee_type'] : $line['fee_type'], 'vat_rate' => $line['vat_rate'], 'comment' => trim(((string) ($merge['label'] ?? '')).' '.$rate.' %'.(trim((string) ($merge['text'] ?? '')) !== '' ? ' – '.trim((string) $merge['text']) : '')));
			}
			$merged[$key]['gross'] = round($merged[$key]['gross'] + $line['gross'], 2);
		}
		return array_values($merged);
	}

	/**
	 * Why a receipt with hospitality cannot be taken yet, '' when it can: a business meal needs its purpose and the
	 * participants (German tax rules for Bewirtungsbelege). Pure, testable.
	 *
	 * @param array<string,mixed> $extracted
	 * @return string Translation key or ''
	 */
	public static function hospitalityRefusal(array $extracted)
	{
		if (empty($extracted['expense_hospitality'])) return '';
		return trim((string) ($extracted['expense_purpose'] ?? '')) === '' || trim((string) ($extracted['expense_participants'] ?? '')) === '' ? 'AuvoRechnungsimportReportHospitalityMissing' : '';
	}

	/**
	 * The paragraph of a receipt with hospitality in the public note of the report: which receipt (date, gross, import),
	 * the purpose and the participants. Once per receipt, not on each of its lines. Pure, testable.
	 *
	 * @param array<string,mixed> $extracted
	 * @param Translate           $langs
	 * @param string              $receipt Date, gross amount and import ref, already formatted
	 * @return array<int,string> Plain-text lines, empty without hospitality
	 */
	public static function hospitalityLines(array $extracted, $langs, $receipt)
	{
		if (empty($extracted['expense_hospitality'])) return array();
		return array(
			$langs->transnoentitiesnoconv('AuvoRechnungsimportNoteHospitality', $receipt),
			$langs->transnoentitiesnoconv('AuvoRechnungsimportReceiptPurpose').': '.AuvoRechnungsimportLeftOutLinesService::plainText($extracted['expense_purpose'] ?? ''),
			$langs->transnoentitiesnoconv('AuvoRechnungsimportReceiptParticipants').': '.AuvoRechnungsimportLeftOutLinesService::plainText($extracted['expense_participants'] ?? ''),
		);
	}

	/**
	 * The user's open expense report drafts, for the choice on the receipt page: id => label ("(PROV12) Business trip –
	 * Fair, 01/12/2026 - 05/12/2026"), kind ('' for a report made in Dolibarr without the module's fields) and period
	 * (YYYY-MM-DD). The extrafields table exists from the module's activation on.
	 *
	 * @param DoliDB    $db
	 * @param int       $userId
	 * @param Translate $langs
	 * @return array<int,array{label:string,kind:string,title:string,start:string,end:string}>
	 */
	public static function ownDrafts($db, $userId, $langs)
	{
		$drafts = array();
		$resql = $db->query("SELECT e.rowid, e.ref, e.date_debut, e.date_fin, x.auvori_kind, x.auvori_title".self::fromReports($userId)
			." AND e.fk_statut = 0 ORDER BY e.rowid DESC");
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$kind = self::kindLabel($langs, (string) $obj->auvori_kind);
			$label = trim($kind.((string) $obj->auvori_title !== '' ? ' – '.$obj->auvori_title : ''), ' –');
			$drafts[(int) $obj->rowid] = array(
				'label' => trim($obj->ref.' '.$label).', '.dol_print_date($db->jdate($obj->date_debut), 'day').' - '.dol_print_date($db->jdate($obj->date_fin), 'day'),
				'kind' => $kind !== '' ? (string) $obj->auvori_kind : '',
				'title' => (string) $obj->auvori_title,
				'start' => self::ymd($db->jdate($obj->date_debut)),
				'end' => self::ymd($db->jdate($obj->date_fin)),
			);
		}
		return $drafts;
	}

	/**
	 * Title of a report, always set by the module: "start - end - kind [- partner] [- project]", so Dolibarr's report
	 * list sorts by period. Pure, testable.
	 *
	 * @param string            $start     YYYY-MM-DD
	 * @param string            $end       YYYY-MM-DD
	 * @param string            $kindLabel Translated kind
	 * @param array<int,string> $names     Business partner and project of a trip
	 * @return string
	 */
	public static function title($start, $end, $kindLabel, array $names = array())
	{
		$parts = array_filter(array_map('trim', array_merge(array($start, $end, $kindLabel), $names)), 'strlen');
		return mb_substr(implode(' - ', $parts), 0, self::TITLE_MAX_LENGTH);
	}

	/**
	 * Period of a new business trip: the start and end entered (the receipt date where empty); the receipt must lie in
	 * it. Pure, testable.
	 *
	 * @param string $start YYYY-MM-DD or ''
	 * @param string $end   YYYY-MM-DD or ''
	 * @param string $date  Receipt date, YYYY-MM-DD
	 * @return array{0:string,1:string}|null null when not a valid period holding the receipt date
	 */
	public static function tripPeriod($start, $end, $date)
	{
		$start = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $start) ? (string) $start : $date;
		$end = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $end) ? (string) $end : $date;
		return $start <= $date && $date <= $end ? array($start, $end) : null;
	}

	/**
	 * Period of a new report for a receipt of this date: a reimbursement covers the month when Dolibarr prefills new
	 * reports with the current month (EXPENSEREPORT_PREFILL_DATES_WITH_CURRENT_MONTH), else just the date. A late
	 * receipt passes today. Pure, testable.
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
	 * Whether the user has a reimbursement or a report without kind (made in Dolibarr), not cancelled, whose period
	 * overlaps this one. Unlike Dolibarr's periodExists(), business trips do not count: they may overlap a month of
	 * reimbursements.
	 *
	 * @param DoliDB $db
	 * @param int    $userId
	 * @param string $start YYYY-MM-DD
	 * @param string $end   YYYY-MM-DD
	 * @param int    $exceptId A report left out (the draft being widened)
	 * @return bool
	 */
	public static function reimbursementOverlaps($db, $userId, $start, $end, $exceptId = 0)
	{
		$resql = $db->query("SELECT e.rowid".self::fromReports($userId, true)." AND e.fk_statut <> ".ExpenseReport::STATUS_CANCELED
			.($exceptId > 0 ? " AND e.rowid <> ".((int) $exceptId) : '')
			." AND e.date_debut <= '".$db->escape($end)."' AND e.date_fin >= '".$db->escape($start)."'".$db->plimit(1));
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
		$resql = $db->query("SELECT e.rowid, e.ref, e.fk_statut, e.date_debut, e.date_fin".self::fromReports($userId, true)
			." AND e.fk_statut IN (".$statuses.") ORDER BY e.date_fin DESC");
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$settled[(int) $obj->rowid] = array(
				'ref' => (string) $obj->ref,
				'status' => (int) $obj->fk_statut,
				'start' => self::ymd($db->jdate($obj->date_debut)),
				'end' => self::ymd($db->jdate($obj->date_fin)),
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
		return self::settledAt($settled, $date, false);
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
		return self::settledAt($settled, $date, true);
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
	 * Town of a business partner and its active contacts with their town, for the destination of a business trip (the
	 * contact's town, else the partner's). Only a partner the user may see (Dolibarr's rule: read right, and without
	 * "see all customers" only as its sales representative; an external user only their own company); private
	 * contacts only of their author, as in Dolibarr's contact lists.
	 *
	 * @param DoliDB $db
	 * @param User   $user
	 * @param int    $socId
	 * @return array{town:string,contacts:array<int,array{id:int,name:string,town:string}>}
	 */
	public static function partnerPlaces($db, $user, $socId)
	{
		$places = array('town' => '', 'contacts' => array());
		if (!self::userSeesPartner($db, $user, $socId)) return $places;
		$resql = $db->query("SELECT town FROM ".MAIN_DB_PREFIX."societe WHERE rowid = ".((int) $socId)." AND entity IN (".getEntity('societe').")");
		$obj = $resql ? $db->fetch_object($resql) : null;
		if (!$obj) return $places;
		$places['town'] = (string) $obj->town;
		$resql = $db->query("SELECT rowid, firstname, lastname, town FROM ".MAIN_DB_PREFIX."socpeople WHERE fk_soc = ".((int) $socId)
			." AND statut = 1 AND entity IN (".getEntity('contact').") AND (priv = 0 OR fk_user_creat = ".((int) $user->id).") ORDER BY lastname, firstname");
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$places['contacts'][] = array('id' => (int) $obj->rowid, 'name' => trim(dolGetFirstLastname((string) $obj->firstname, (string) $obj->lastname)), 'town' => (string) $obj->town);
		}
		return $places;
	}

	/**
	 * Whether the user may see this business partner: Dolibarr's read right, without "see all customers" only as its
	 * sales representative, an external user only their own company.
	 *
	 * @param DoliDB $db
	 * @param User   $user
	 * @param int    $socId
	 * @return bool
	 */
	public static function userSeesPartner($db, $user, $socId)
	{
		if ((int) $socId <= 0 || !$user->hasRight('societe', 'lire')) return false;
		// Dolibarr's rule as in restrictedArea() (sales representatives, external users, multicompany), without dying.
		return (bool) checkUserAccessToObject($user, array('societe'), (int) $socId, '&societe');
	}

	/**
	 * Whether the user may see this project: Dolibarr's list of projects authorized for them (public ones and those
	 * they are a contact of, all with the right to read all projects), of this entity.
	 *
	 * @param DoliDB $db
	 * @param User   $user
	 * @param int    $projectId
	 * @return bool
	 */
	public static function userSeesProject($db, $user, $projectId)
	{
		if ((int) $projectId <= 0 || !isModEnabled('project')) return false;
		require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
		$project = new Project($db);
		// The same projects as Dolibarr's project select (FormProjets::select_projects()): all with "read all projects",
		// else the public ones and those the user is a contact of.
		if ($user->hasRight('projet', 'all', 'lire')) return $project->fetch((int) $projectId) > 0 && in_array((int) $project->entity, array_map('intval', explode(',', getEntity('project'))), true);
		$ids = $project->getProjectsAuthorizedForUser($user, 0, 1);
		return in_array((int) $projectId, array_map('intval', explode(',', (string) $ids)), true);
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
	 * Takes the receipt into a draft of the user (reportId > 0) or a new report (header). First every check (reading
	 * only), then one transaction: report, file, lines, note, receipt status. The receipt must be the user's own and
	 * still open (guarded update).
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
		// ExpenseReport::addline() calls calcul_price_total() but does not load it (Dolibarr's card does).
		require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';

		$fail = function ($error) {
			return array('report_id' => 0, 'error' => $error);
		};
		$refusal = self::refusal($user);
		if ($refusal !== '') return $fail($refusal);
		$date = (string) ($extracted['invoice_date'] ?? '');
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return $fail('AuvoRechnungsimportReportDateMissing');
		// Merged per VAT rate if the employee asked for it (the receipt itself keeps its lines).
		$merge = empty($extracted['expense_merge_lines']) ? null : array(
			'label' => $langs->transnoentitiesnoconv(empty($extracted['expense_hospitality']) ? 'AuvoRechnungsimportReceiptMergedLabel' : 'AuvoRechnungsimportReceiptHospitality'),
			'fee_type' => (int) ($extracted['expense_merge_fee'] ?? 0),
			// A few merged lines may carry purpose and participants (not each of 15 lines; the public note has them too).
			'text' => empty($extracted['expense_hospitality']) ? '' : AuvoRechnungsimportLeftOutLinesService::plainText($extracted['expense_purpose'] ?? '')
				.'; '.$langs->transnoentitiesnoconv('AuvoRechnungsimportReceiptParticipants').': '.AuvoRechnungsimportLeftOutLinesService::plainText($extracted['expense_participants'] ?? ''),
		);
		$lines = self::reportLines(is_array($extracted['lines'] ?? null) ? $extracted['lines'] : array(), $merge);
		if (!$lines) return $fail('AuvoRechnungsimportReportNoLines');
		$hospitalityRefusal = self::hospitalityRefusal($extracted);
		if ($hospitalityRefusal !== '') return $fail($hospitalityRefusal);
		$source = DOL_DATA_ROOT.'/auvorechnungsimport/'.$import->filepath;
		if ((string) $import->filepath === '' || !is_file($source)) return $fail('ErrorFileNotFound');

		$report = new ExpenseReport($db);
		$isNew = (int) $reportId <= 0;
		$target = $isNew ? self::newTarget($db, $user, $report, $date, $header) : self::draftTarget($db, $user, $report, (int) $reportId, $date, $header);
		if ($target['error'] !== '') return $fail($target['error']);
		$late = $target['late'];

		$db->begin();
		$error = '';
		if ($isNew) {
			if ($report->create($user) > 0) $report->fetch($report->id);
			else $error = $report->error ?: 'ErrorRecordNotSaved';
		} elseif ($target['widen'] && $report->update($user) <= 0) {
			$error = $report->error ?: 'ErrorRecordNotSaved';
		}
		// The title follows period, kind, partner and project of the report (also after its period was widened).
		if ($error === '') {
			$title = self::reportTitle($db, $langs, $report);
			$titleChanged = $title !== (string) ($report->array_options['options_auvori_title'] ?? '');
			$report->array_options['options_auvori_title'] = $title;
			if (($titleChanged || $target['options']) && $report->insertExtraFields() < 0) $error = $report->error ?: 'ErrorRecordNotSaved';
		}

		// The receipt file, in the report's folder (a name already there gets the import id in front).
		$copied = false;
		$dir = $name = '';
		$ecmId = 0;
		if ($error === '') {
			$dir = $conf->expensereport->dir_output.'/'.dol_sanitizeFileName($report->ref);
			$name = dol_sanitizeFileName(basename((string) $import->filepath));
			if (file_exists($dir.'/'.$name)) $name = $import->id.'_'.$name;
			$copied = dol_mkdir($dir) >= 0 && dol_copy($source, $dir.'/'.$name, '0', 0) > 0;
			if ($copied) $ecmId = addFileIntoDatabaseIndex($dir, $name, $source, 'uploaded', 0, $report);
			if ($ecmId <= 0) $error = 'ErrorFailToCopyFile';
		}
		foreach ($lines as $line) {
			if ($error !== '') break;
			// The project of the header on each line (the trigger EXPENSE_REPORT_DET_CREATE does it for lines added in Dolibarr).
			// A late receipt is flagged on the line; the details (settled report, receipt date) are in the private note.
			$comment = $late ? trim($line['comment'].' '.$langs->transnoentitiesnoconv('AuvoRechnungsimportReportNoteFlag')) : $line['comment'];
			if ($report->addline(1, $line['gross'], $line['fee_type'], $line['vat_rate'], dol_stringtotime($date.' 12:00:00', 0), $comment, (int) ($report->array_options['options_auvori_project'] ?? 0), 0, 0, (int) $ecmId) <= 0) $error = $report->error ?: 'ErrorRecordNotSaved';
		}
		if ($error === '') $error = self::appendNote($report, $langs, $import, $extracted, $late, $date, array_sum(array_column($lines, 'gross')));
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

	/**
	 * Checks an existing draft as target (reading only) and loads it into $report. With widen its period now covers the
	 * receipt date, saved by attach().
	 *
	 * @param DoliDB        $db
	 * @param User          $user
	 * @param ExpenseReport $report
	 * @param int           $reportId
	 * @param string        $date   YYYY-MM-DD
	 * @param array<string,mixed> $header kind: set on a draft without (made in Dolibarr)
	 * @return array{error:string,late:?array,widen:bool,options:bool} options: kind set, to be saved
	 */
	private static function draftTarget($db, $user, $report, $reportId, $date, array $header = array())
	{
		$refuse = function ($error) {
			return array('error' => $error, 'late' => null, 'widen' => false, 'options' => false);
		};
		// Only the user's own draft.
		if ($report->fetch($reportId) <= 0 || (int) $report->fk_user_author !== (int) $user->id || (int) $report->status !== ExpenseReport::STATUS_DRAFT) return $refuse('AuvoRechnungsimportReportNotOwnDraft');
		$report->fetch_optionals();
		// A draft without kind is the monthly report made in Dolibarr: for reimbursements only (it gets that kind, its
		// title is set by attach()); a trip gets its own report.
		$options = false;
		$draftKind = (string) ($report->array_options['options_auvori_kind'] ?? '');
		if ($draftKind === '') {
			if ((string) ($header['kind'] ?? '') !== self::KIND_REIMBURSEMENT) return $refuse('AuvoRechnungsimportReportNotOwnDraft');
			$report->array_options['options_auvori_kind'] = $draftKind = self::KIND_REIMBURSEMENT;
			$options = true;
		}
		// The kind chosen on the page must be the draft's (the page offers only those, but the form is untrusted).
		if ((string) ($header['kind'] ?? '') !== $draftKind) return $refuse('AuvoRechnungsimportReportNotOwnDraft');
		$start = self::ymd($report->date_debut);
		$end = self::ymd($report->date_fin);
		$settled = $draftKind === self::KIND_TRIP ? array() : self::ownSettled($db, (int) $user->id);
		$holdsDate = $start <= $date && $date <= $end;
		// A report waiting for approval holds the date: the receipt belongs there, set back to draft.
		if (!$holdsDate && self::pendingAt($settled, $date)) return $refuse('AuvoRechnungsimportReportPending');
		$late = self::lateTo($settled, $date);
		if ($late) {
			// Submitted late only into the current reimbursement, not an old draft; its period is not widened.
			$today = self::ymd(dol_now());
			if ($today < $start || $today > $end) return $refuse('AuvoRechnungsimportReportLateOldDraft');
			$lateRefusal = self::lateRefusal($date, $start, $end, (bool) getDolGlobalString('EXPENSEREPORT_BLOCK_LINE_CREATION_IF_NOT_BETWEEN_DATES'));
			return $lateRefusal !== '' ? $refuse($lateRefusal) : array('error' => '', 'late' => $late, 'widen' => false, 'options' => $options);
		}
		if ($holdsDate) return array('error' => '', 'late' => null, 'widen' => false, 'options' => $options);
		// The period covers every receipt in it; a reimbursement not over another one (as Dolibarr's card).
		$day = dol_stringtotime($date.' 12:00:00', 0);
		if ($draftKind === self::KIND_REIMBURSEMENT && !getDolGlobalString('EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS')
			&& self::reimbursementOverlaps($db, (int) $user->id, min($start, $date), max($end, $date), (int) $report->id)) return $refuse('AuvoRechnungsimportReportOverlap');
		$report->date_debut = min($report->date_debut, $day);
		$report->date_fin = max($report->date_fin, $day);
		return array('error' => '', 'late' => null, 'widen' => true, 'options' => $options);
	}

	/**
	 * Checks the header of a new report (reading only) and fills $report, created by attach().
	 *
	 * @param DoliDB              $db
	 * @param User                $user
	 * @param ExpenseReport       $report
	 * @param string              $date   YYYY-MM-DD
	 * @param array<string,mixed> $header kind, soc_id, project_id, contact_id, destination, trip_start, trip_end
	 * @return array{error:string,late:?array}
	 */
	private static function newTarget($db, $user, $report, $date, array $header)
	{
		$refuse = function ($error) {
			return array('error' => $error, 'late' => null);
		};
		$kind = (string) ($header['kind'] ?? '');
		$socId = max(0, (int) ($header['soc_id'] ?? 0));
		$projectId = max(0, (int) ($header['project_id'] ?? 0));
		// Only a partner the user may see (the select on the page filters too, but the form is untrusted).
		if ($socId > 0 && !self::userSeesPartner($db, $user, $socId)) $socId = 0;
		if ($projectId > 0 && !self::userSeesProject($db, $user, $projectId)) $projectId = 0;
		// Contact and destination of a trip: the contact only of the chosen partner.
		$contactId = max(0, (int) ($header['contact_id'] ?? 0));
		$destination = mb_substr(trim((string) ($header['destination'] ?? '')), 0, self::DESTINATION_MAX_LENGTH);
		if ($kind !== self::KIND_TRIP) {
			$contactId = 0;
			$destination = '';
		}
		if ($contactId > 0) {
			// The same contacts as the select (partnerPlaces()): active, of this entity, not another user's private one.
			$resql = $db->query("SELECT fk_soc FROM ".MAIN_DB_PREFIX."socpeople WHERE rowid = ".$contactId." AND statut = 1"
				." AND entity IN (".getEntity('contact').") AND (priv = 0 OR fk_user_creat = ".((int) $user->id).")");
			$obj = $resql ? $db->fetch_object($resql) : null;
			if (!$obj || $socId <= 0 || (int) $obj->fk_soc !== $socId) $contactId = 0;
		}
		$headerRefusal = self::headerRefusal($kind, $socId, $projectId);
		if ($headerRefusal !== '') return $refuse($headerRefusal);
		$allowOverlapping = (bool) getDolGlobalString('EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS');
		$settled = $kind === self::KIND_REIMBURSEMENT ? self::ownSettled($db, (int) $user->id) : array();
		// A reimbursement waiting for approval holds the date: set it back to draft and add the receipt there.
		if (!$allowOverlapping && self::pendingAt($settled, $date)) return $refuse('AuvoRechnungsimportReportPending');
		// A reimbursement for a month already settled is submitted late: the new report is for the current month.
		$late = self::lateTo($settled, $date);
		// A trip from its start to its end, the receipt in between.
		$period = $kind === self::KIND_TRIP ? self::tripPeriod((string) ($header['trip_start'] ?? ''), (string) ($header['trip_end'] ?? ''), $date)
			: self::newPeriod($kind, $late ? self::ymd(dol_now()) : $date, (bool) getDolGlobalString('EXPENSEREPORT_PREFILL_DATES_WITH_CURRENT_MONTH'));
		if ($period === null) return $refuse('AuvoRechnungsimportReportTripDates');
		$lateRefusal = $late ? self::lateRefusal($date, $period[0], $period[1], (bool) getDolGlobalString('EXPENSEREPORT_BLOCK_LINE_CREATION_IF_NOT_BETWEEN_DATES')) : '';
		if ($lateRefusal !== '') return $refuse($lateRefusal);
		// Like Dolibarr's card, no overlapping periods unless EXPENSEREPORT_ALLOW_OVERLAPPING_PERIODS, but only among
		// reimbursements (the receipt goes into the open one); trips may overlap anything (two customers on one trip).
		if ($kind === self::KIND_REIMBURSEMENT && !$allowOverlapping && self::reimbursementOverlaps($db, (int) $user->id, $period[0], $period[1])) return $refuse('AuvoRechnungsimportReportOverlap');

		$report->date_debut = dol_stringtotime($period[0].' 12:00:00', 0);
		$report->date_fin = dol_stringtotime($period[1].' 12:00:00', 0);
		$report->fk_user_author = (int) $user->id;
		$report->fk_user_validator = (int) $user->fk_user > 0 ? (int) $user->fk_user : 0;
		$report->status = ExpenseReport::STATUS_DRAFT;
		$report->array_options = array('options_auvori_kind' => $kind, 'options_auvori_title' => '', 'options_auvori_soc' => $socId ?: null, 'options_auvori_project' => $projectId ?: null,
			'options_auvori_contact' => $contactId ?: null, 'options_auvori_destination' => $destination);
		return array('error' => '', 'late' => $late);
	}

	/**
	 * Appends the receipt's paragraph to the private note of the report: origin (the import ref linked in an HTML note),
	 * a late receipt with the settled report, left-out lines with reason. With hospitality also a paragraph to the
	 * public note (printed with the report): purpose and participants, once per receipt.
	 *
	 * @param ExpenseReport       $report
	 * @param Translate           $langs
	 * @param ImportedInvoice     $import
	 * @param array<string,mixed> $extracted
	 * @param array|null          $late lateTo()
	 * @param string              $date  YYYY-MM-DD
	 * @param float               $gross Gross total of the receipt's report lines
	 * @return string Error, '' when saved
	 */
	private static function appendNote($report, $langs, $import, array $extracted, $late, $date, $gross)
	{
		global $conf;
		$receiptDay = dol_print_date(dol_stringtotime($date.' 12:00:00', 0), 'day');
		$html = isModEnabled('fckeditor') && (bool) getDolGlobalString('FCKEDITOR_ENABLE_NOTE_PRIVATE');
		$noteLines = is_array($extracted['lines'] ?? null) ? $extracted['lines'] : array();
		foreach (AuvoRechnungsimportLeftOutLinesService::storedDeletedLines($extracted) as $deletedLine) $noteLines[] = array_merge($deletedLine, array('deleted' => true));
		$links = array((string) $import->ref => dol_buildpath('/auvorechnungsimport/auvorechnungsimport_card.php', 1).'?id='.((int) $import->id));
		$originLines = array();
		if ($late) {
			$originLines[] = $langs->transnoentitiesnoconv('AuvoRechnungsimportNoteLateTo', $late['ref'], $late['id'], $receiptDay);
			$links[$late['ref']] = DOL_URL_ROOT.'/expensereport/card.php?id='.((int) $late['id']);
		}
		$note = AuvoRechnungsimportLeftOutLinesService::buildInvoiceNote($langs, (string) $import->ref, '', false, array(), $noteLines, false, $html,
			function ($amount) use ($langs) {
				return price($amount, 0, $langs, 0, -1, 2);
			},
			AuvoRechnungsimportLeftOutLinesService::reasonMode(getDolGlobalString('AUVORECHNUNGSIMPORT_LEFT_OUT_REASON')), $links, $originLines);
		$error = self::appendToNote($report, $note, '_private', $html);
		if ($error !== '') return $error;
		$receipt = $receiptDay.', '.price($gross, 0, $langs, 0, -1, 2, $conf->currency).' ('.$import->ref.')';
		$hospitality = self::hospitalityLines($extracted, $langs, $receipt);
		if (!$hospitality) return '';
		$htmlPublic = isModEnabled('fckeditor') && (bool) getDolGlobalString('FCKEDITOR_ENABLE_NOTE_PUBLIC');
		return self::appendToNote($report, AuvoRechnungsimportLeftOutLinesService::joinNoteBlocks(array($hospitality), $htmlPublic), '_public', $htmlPublic);
	}

	/**
	 * Appends a paragraph to the private or public note of the report.
	 *
	 * @param ExpenseReport $report
	 * @param string        $paragraph Already joined (escaped for HTML)
	 * @param string        $suffix    _private or _public
	 * @param bool          $html
	 * @return string Error, '' when saved
	 */
	private static function appendToNote($report, $paragraph, $suffix, $html)
	{
		$existing = trim((string) ($suffix === '_public' ? $report->note_public : $report->note_private));
		if ($report->update_note($existing === '' ? $paragraph : $existing.($html ? "\n" : "\n\n").$paragraph, $suffix) < 0) return $report->error ?: 'ErrorRecordNotSaved';
		return '';
	}

	/**
	 * The module's title of a report from its period and fields (title()); for a report without kind the period only.
	 *
	 * @param DoliDB        $db
	 * @param Translate     $langs
	 * @param ExpenseReport $report With array_options
	 * @return string
	 */
	private static function reportTitle($db, $langs, $report)
	{
		$kind = (string) ($report->array_options['options_auvori_kind'] ?? '');
		$kindLabel = self::kindLabel($langs, $kind);
		$names = array();
		if ($kind === self::KIND_TRIP) {
			$socId = (int) ($report->array_options['options_auvori_soc'] ?? 0);
			$projectId = (int) ($report->array_options['options_auvori_project'] ?? 0);
			$resql = $socId > 0 ? $db->query("SELECT nom FROM ".MAIN_DB_PREFIX."societe WHERE rowid = ".$socId." AND entity IN (".getEntity('societe').")") : false;
			$obj = $resql ? $db->fetch_object($resql) : null;
			if ($obj) $names[] = (string) $obj->nom;
			$resql = $projectId > 0 ? $db->query("SELECT ref, title FROM ".MAIN_DB_PREFIX."projet WHERE rowid = ".$projectId." AND entity IN (".getEntity('project').")") : false;
			$obj = $resql ? $db->fetch_object($resql) : null;
			if ($obj) $names[] = (string) ($obj->title !== '' ? $obj->title : $obj->ref);
		}
		return self::title(self::ymd($report->date_debut), self::ymd($report->date_fin), $kindLabel, $names);
	}

	/**
	 * The validated (pending) or the approved or paid (settled) report whose period holds the date. Pure.
	 *
	 * @param array<int,array{ref:string,status:int,start:string,end:string}> $settled ownSettled()
	 * @param string $date    YYYY-MM-DD
	 * @param bool   $pending true: validated, false: approved or paid
	 * @return array{id:int,ref:string,status:int,start:string,end:string}|null
	 */
	private static function settledAt(array $settled, $date, $pending)
	{
		foreach ($settled as $id => $report) {
			$isPending = (int) ($report['status'] ?? 0) === self::STATUS_VALIDATED;
			if ($isPending === $pending && ($report['start'] ?? '') <= $date && $date <= ($report['end'] ?? '')) return array('id' => (int) $id) + $report;
		}
		return null;
	}

	/**
	 * FROM and WHERE of the user's expense reports with the module's extrafields, without trips if asked.
	 *
	 * @param int  $userId
	 * @param bool $withoutTrips
	 * @return string
	 */
	private static function fromReports($userId, $withoutTrips = false)
	{
		return " FROM ".MAIN_DB_PREFIX."expensereport as e LEFT JOIN ".MAIN_DB_PREFIX."expensereport_extrafields as x ON x.fk_object = e.rowid"
			." WHERE e.fk_user_author = ".((int) $userId)." AND e.entity IN (".getEntity('expensereport').")"
			.($withoutTrips ? " AND (x.auvori_kind IS NULL OR x.auvori_kind <> '".self::KIND_TRIP."')" : '');
	}

	/**
	 * The translated kind of a report, '' for none or an unknown one.
	 *
	 * @param Translate $langs
	 * @param string    $kind
	 * @return string
	 */
	private static function kindLabel($langs, $kind)
	{
		if ($kind === self::KIND_TRIP) return $langs->transnoentitiesnoconv('AuvoRechnungsimportReportKindTrip');
		return $kind === self::KIND_REIMBURSEMENT ? $langs->transnoentitiesnoconv('AuvoRechnungsimportReportKindReimbursement') : '';
	}

	/**
	 * A timestamp as YYYY-MM-DD.
	 *
	 * @param int|string $timestamp
	 * @return string
	 */
	private static function ymd($timestamp)
	{
		return (string) dol_print_date($timestamp, '%Y-%m-%d');
	}
}
