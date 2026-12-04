<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_reminder.php';
require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_doctype.php';
require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_settings.php';

/**
 * Reminder digest: one mail that lists the imports still waiting for someone (queued, to review, ready to import,
 * spam review, extraction failed). Run by a Dolibarr cron job; the admin page can send a test mail.
 *
 * It reads and writes only its own two columns (reminder_count, last_reminder) with plain SQL and does not use the
 * ImportedInvoice class, so it depends on nothing else in the module except the status constants.
 */
class AuvoRechnungsimportReminderService
{
	/** Most imports listed in one mail. */
	private const MAX_ROWS = 100;

	/**
	 * Statuses that count as "still waiting for someone".
	 *
	 * @return array<int,int>
	 */
	public static function waitingStatuses()
	{
		return array(
			ImportedInvoice::STATUS_QUEUED,
			ImportedInvoice::STATUS_NEEDS_REVIEW,
			ImportedInvoice::STATUS_MATCHED,
			ImportedInvoice::STATUS_SPAM_REVIEW,
			ImportedInvoice::STATUS_ERROR,
		);
	}

	/**
	 * Translation key of a waiting status.
	 *
	 * @param int $status
	 * @return string
	 */
	private static function statusKey($status)
	{
		$keys = array(
			ImportedInvoice::STATUS_QUEUED => 'AuvoRechnungsimportStatusQueued',
			ImportedInvoice::STATUS_NEEDS_REVIEW => 'AuvoRechnungsimportStatusNeedsReview',
			ImportedInvoice::STATUS_MATCHED => 'AuvoRechnungsimportStatusMatched',
			ImportedInvoice::STATUS_SPAM_REVIEW => 'AuvoRechnungsimportStatusSpamReview',
			ImportedInvoice::STATUS_ERROR => 'AuvoRechnungsimportStatusError',
		);
		return $keys[(int) $status] ?? 'AuvoRechnungsimportStatusNeedsReview';
	}

	/**
	 * The waiting imports, oldest first.
	 *
	 * @param DoliDB $db
	 * @return array<int,array<string,mixed>>|null Rows, or null if the query failed (for example the columns are missing
	 *                                             because the module was not deactivated and activated after the update)
	 */
	public static function fetchWaiting($db)
	{
		$sql = "SELECT rowid, ref, status, original_filename, source, date_creation, reminder_count, last_reminder";
		$sql .= " FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice";
		$sql .= " WHERE entity IN (".getEntity('importedinvoice').") AND status IN (".implode(',', array_map('intval', self::waitingStatuses())).")";
		// Only supplier invoices (#29).
		$docTypeSql = auvorechnungsimport_invoice_doc_type_sql($db);
		if ($docTypeSql !== '') $sql .= " AND ".$docTypeSql;
		$sql .= " ORDER BY date_creation ASC, rowid ASC".$db->plimit(self::MAX_ROWS);
		$resql = $db->query($sql);
		if (!$resql) return null;
		$rows = array();
		while ($obj = $db->fetch_object($resql)) {
			$rows[] = array(
				'id' => (int) $obj->rowid,
				'ref' => (string) $obj->ref,
				'status' => (int) $obj->status,
				'filename' => (string) $obj->original_filename,
				'source' => (string) $obj->source,
				'created' => (int) $db->jdate($obj->date_creation),
				'count' => (int) $obj->reminder_count,
				'last' => !empty($obj->last_reminder) ? (int) $db->jdate($obj->last_reminder) : null,
			);
		}
		return $rows;
	}

	/**
	 * The rows that are due for a reminder now.
	 *
	 * @param array<int,array<string,mixed>> $rows Result of fetchWaiting()
	 * @param int $now
	 * @param int $periodDays
	 * @return array<int,array<string,mixed>>
	 */
	public static function dueRows(array $rows, $now, $periodDays)
	{
		$due = array();
		foreach ($rows as $row) {
			if (auvorechnungsimport_reminder_is_due($now, $row['created'], $row['last'], $row['count'], $periodDays)) $due[] = $row;
		}
		return $due;
	}

	/**
	 * Subject and HTML body of the digest. Every value from the database is escaped here.
	 *
	 * @param Translate $langs
	 * @param array<int,array<string,mixed>> $rows Imports to list (may be empty for a test mail)
	 * @param int $now
	 * @param bool $isTest
	 * @return array{subject:string,html:string}
	 */
	public static function buildMessage($langs, array $rows, $now, $isTest = false)
	{
		$langs->load('auvorechnungsimport@auvorechnungsimport');
		$subject = ($isTest ? $langs->transnoentities('AuvoRechnungsimportReminderTestPrefix').' ' : '').$langs->transnoentities('AuvoRechnungsimportReminderSubject', count($rows));
		$cell = 'padding:8px 10px;border-bottom:1px solid #e5e7eb;text-align:left;vertical-align:top';
		$html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#263238">';
		$html .= '<p>'.dol_escape_htmltag($langs->transnoentities($rows ? 'AuvoRechnungsimportReminderIntro' : 'AuvoRechnungsimportReminderIntroNone')).'</p>';
		if ($rows) {
			// Table attributes besides the style: Outlook (Word's renderer) honours them where it ignores some CSS.
			$html .= '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="border-collapse:collapse;width:100%"><thead><tr>';
			foreach (array('AuvoRechnungsimportReminderColImport', 'AuvoRechnungsimportReminderColFile', 'AuvoRechnungsimportReminderColStatus', 'AuvoRechnungsimportReminderColWaiting') as $key) {
				$html .= '<th style="'.$cell.';background:#f4f6f8">'.dol_escape_htmltag($langs->transnoentities($key)).'</th>';
			}
			$html .= '</tr></thead><tbody>';
			foreach ($rows as $row) {
				$url = dol_buildpath('/auvorechnungsimport/auvorechnungsimport_card.php', 2).'?id='.(int) $row['id'];
				$days = auvorechnungsimport_reminder_age_days($now, $row['created']);
				$html .= '<tr>';
				$html .= '<td style="'.$cell.'"><a href="'.dol_escape_htmltag($url).'">'.dol_escape_htmltag($row['ref']).'</a></td>';
				$html .= '<td style="'.$cell.'">'.dol_escape_htmltag($row['filename']).'</td>';
				$html .= '<td style="'.$cell.'">'.dol_escape_htmltag($langs->transnoentities(self::statusKey($row['status']))).'</td>';
				$html .= '<td style="'.$cell.'">'.dol_escape_htmltag($langs->transnoentities('AuvoRechnungsimportReminderDays', $days)).'</td>';
				$html .= '</tr>';
			}
			$html .= '</tbody></table>';
		}
		$html .= '<p style="color:#667085;font-size:12px">'.dol_escape_htmltag($langs->transnoentities($isTest ? 'AuvoRechnungsimportReminderFooterTest' : 'AuvoRechnungsimportReminderFooter')).'</p>';
		$html .= '</div>';
		return array('subject' => $subject, 'html' => $html);
	}

	/**
	 * Send the digest with Dolibarr's own mail class and the sender from the Dolibarr mail setup (MAIN_MAIL_EMAIL_FROM).
	 *
	 * @param array<int,string> $recipients
	 * @param string $subject
	 * @param string $html
	 * @return array{ok:bool,error:string}
	 */
	public static function send(array $recipients, $subject, $html)
	{
		$from = getDolGlobalString('MAIN_MAIL_EMAIL_FROM');
		if ($from === '') return array('ok' => false, 'error' => 'MAIN_MAIL_EMAIL_FROM');
		require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';
		$mail = new CMailFile($subject, implode(', ', $recipients), $from, $html, array(), array(), array(), '', '', 0, 1, '', '', 'auvorechnungsimport', '', 'standard');
		if (!empty($mail->error)) return array('ok' => false, 'error' => (string) $mail->error);
		if (!$mail->sendfile()) return array('ok' => false, 'error' => (string) $mail->error);
		return array('ok' => true, 'error' => '');
	}

	/**
	 * Remember that these imports were mentioned now.
	 *
	 * @param DoliDB $db
	 * @param array<int,array<string,mixed>> $rows
	 * @param int $now
	 * @return bool
	 */
	public static function markSent($db, array $rows, $now)
	{
		if (!$rows) return true;
		$ids = array_map(function ($row) { return (int) $row['id']; }, $rows);
		$sql = "UPDATE ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice SET reminder_count = reminder_count + 1, last_reminder = '".$db->idate($now)."'";
		$sql .= " WHERE rowid IN (".implode(',', $ids).") AND entity IN (".getEntity('importedinvoice').")";
		return (bool) $db->query($sql);
	}

	/**
	 * One run: the cron job (only due imports, then counted) or a test (all waiting imports, nothing counted).
	 *
	 * @param DoliDB $db
	 * @param Translate $langs
	 * @param bool $isTest
	 * @return array{state:string,sent:int,detail:string} state: disabled | nothing_due | sent | error
	 */
	public static function run($db, $langs, $isTest = false)
	{
		$recipients = auvorechnungsimport_reminder_parse_recipients(auvorechnungsimport_reminder_email(), function ($address) { return isValidEmail($address); });
		if (!$recipients) return array('state' => 'disabled', 'sent' => 0, 'detail' => '');
		$rows = self::fetchWaiting($db);
		if ($rows === null) return array('state' => 'error', 'sent' => 0, 'detail' => $db->lasterror());
		$now = dol_now();
		if (!$isTest) {
			$rows = self::dueRows($rows, $now, auvorechnungsimport_reminder_period_days());
			if (!$rows) return array('state' => 'nothing_due', 'sent' => 0, 'detail' => '');
		}
		$message = self::buildMessage($langs, $rows, $now, $isTest);
		$result = self::send($recipients, $message['subject'], $message['html']);
		if (!$result['ok']) return array('state' => 'error', 'sent' => 0, 'detail' => $result['error']);
		if (!$isTest && !self::markSent($db, $rows, $now)) return array('state' => 'error', 'sent' => count($rows), 'detail' => 'reminder state: '.$db->lasterror());
		return array('state' => 'sent', 'sent' => count($rows), 'detail' => implode(', ', $recipients));
	}
}
