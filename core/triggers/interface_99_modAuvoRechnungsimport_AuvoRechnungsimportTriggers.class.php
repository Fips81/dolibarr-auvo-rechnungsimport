<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';

/**
 * Rules of the module's expense report extrafields (#29), also for reports made directly in Dolibarr:
 * - EXPENSE_REPORT_VALIDATE: a business trip needs a title and a business partner or project.
 * - EXPENSE_REPORT_DET_CREATE: a line without project gets the project of the header.
 * - EXPENSE_REPORT_DELETE: receipts taken into the report are open again (they would stay locked otherwise).
 * All run inside the transaction of the Dolibarr action; a refusal (-1) rolls it back.
 */
class InterfaceAuvoRechnungsimportTriggers extends DolibarrTriggers
{
	/**
	 * @param DoliDB $db
	 */
	public function __construct($db)
	{
		parent::__construct($db);
		$this->family = 'financial';
		$this->description = 'AuVo Rechnungsimport: rules of the expense report fields, receipts of a deleted expense report';
		$this->version = self::VERSIONS['prod'];
		$this->picto = 'fa-file-invoice';
	}

	/**
	 * @param string    $action
	 * @param object    $object
	 * @param User      $user
	 * @param Translate $langs
	 * @param Conf      $conf
	 * @return int <0 refuses, 0 nothing done, >0 done
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('auvorechnungsimport') || !isModEnabled('expensereport')) return 0;
		if (!in_array($action, array('EXPENSE_REPORT_VALIDATE', 'EXPENSE_REPORT_DET_CREATE', 'EXPENSE_REPORT_DELETE', 'EXPENSE_REPORT_CANCEL'), true)) return 0;
		require_once dirname(__DIR__, 2).'/class/importedinvoice.class.php';
		require_once dirname(__DIR__, 2).'/class/service/expensereport.service.php';

		if ($action === 'EXPENSE_REPORT_VALIDATE') {
			if (empty($object->array_options)) $object->fetch_optionals();
			$refusal = AuvoRechnungsimportExpenseReportService::validateRefusal(is_array($object->array_options) ? $object->array_options : array());
			if ($refusal === '') return 0;
			$langs->load('auvorechnungsimport@auvorechnungsimport');
			$this->errors[] = $langs->trans($refusal);
			return -1;
		}

		if ($action === 'EXPENSE_REPORT_DET_CREATE') {
			if ((int) ($object->fk_project ?? 0) > 0 || (int) ($object->fk_expensereport ?? 0) <= 0) return 0;
			$resql = $this->db->query("SELECT auvori_project FROM ".MAIN_DB_PREFIX."expensereport_extrafields WHERE fk_object = ".((int) $object->fk_expensereport));
			$obj = $resql ? $this->db->fetch_object($resql) : null;
			$projectId = $obj ? (int) $obj->auvori_project : 0;
			if ($projectId <= 0) return 0;
			if (!$this->db->query("UPDATE ".MAIN_DB_PREFIX."expensereport_det SET fk_projet = ".$projectId." WHERE rowid = ".((int) $object->id))) return -1;
			$object->fk_project = $object->fk_projet = $projectId;
			return 1;
		}

		// EXPENSE_REPORT_DELETE (called before the report is removed) and EXPENSE_REPORT_CANCEL (the report is not paid): The receipt goes back to its open status: ready when
		// its supplier is known, else needs review. Before update_004.sql there is no column and nothing to do.
		$resql = $this->db->query("SELECT 1 FROM ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice WHERE fk_expensereport = ".((int) $object->id).$this->db->plimit(1));
		if (!$resql || !$this->db->num_rows($resql)) return 0;
		$sql = "UPDATE ".MAIN_DB_PREFIX."auvorechnungsimport_importedinvoice SET fk_expensereport = NULL, fk_user_modif = ".((int) $user->id)
			.", status = CASE WHEN fk_soc > 0 THEN ".ImportedInvoice::STATUS_MATCHED." ELSE ".ImportedInvoice::STATUS_NEEDS_REVIEW." END"
			." WHERE fk_expensereport = ".((int) $object->id)." AND status = ".ImportedInvoice::STATUS_IMPORTED;
		return $this->db->query($sql) ? 1 : -1;
	}
}
