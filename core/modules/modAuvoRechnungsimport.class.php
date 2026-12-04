<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Module descriptor for AuVo Rechnungsimport (formerly InvoiceImport)
 */

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

class modAuvoRechnungsimport extends DolibarrModules
{
	/** @param DoliDB $db Dolibarr's active database handler */
	public function __construct($db)
	{
		global $conf, $langs;

		$this->db = $db;
		// Block 194202–194211 reserved for auvo-design in the Dolibarr wiki
		$this->numero = 194203;
		$this->rights_class = 'auvorechnungsimport';
		$this->family = "financial";
		$this->module_position = 90;
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = "Eingangsrechnungen per Upload erfassen: liest XRechnung (CII/UBL), Factur-X/ZUGFeRD oder Text/OCR aus dem PDF und ordnet den Lieferanten automatisch zu";
		$this->descriptionlong = "Eingangsrechnungen als PDF oder XML hochladen. Das Modul liest XRechnung und andere E-Rechnungen (CII und UBL), eingebettetes Factur-X/ZUGFeRD-XML, sonst den Textlayer des PDFs oder per Tesseract-OCR. Lieferant, Rechnungsnummer, Datum, Betrag und Positionen werden vorgeschlagen; nach Prüfung wird daraus eine Lieferantenrechnung angelegt.";
		$this->version = '1.0.2';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'fa-file-invoice';
		$this->editor_name = 'auvo-design';
		$this->editor_url = 'https://auvo-design.de';

		$this->phpmin = array(8, 1);
		$this->need_dolibarr_version = array(19, 0);

		$this->module_parts = array(
			'triggers' => 1, // expense report rules (#29), see core/triggers/
			'login' => 0,
			'substitutions' => 0,
			'menus' => 0,
			'theme' => 0,
			'tpl' => 0,
			'barcode' => 0,
			'models' => 0,
			'hooks' => array('data' => array('emailcollectorcard', 'emailcolector', 'emailcollector', 'expensereportcard')),
		);

		$this->dirs = array('/auvorechnungsimport/temp');
		$this->config_page_url = array('setup.php@auvorechnungsimport');

		$this->depends = array('modFournisseur', 'modSociete');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('auvorechnungsimport@auvorechnungsimport');

		$this->const = array(
			array('AUVORECHNUNGSIMPORT_OCR_LANGS', 'chaine', 'deu+fra+eng', 'Sprachen fuer Tesseract-OCR (tesseract --list-langs fuer verfuegbare Codes)', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_OCR_MAXPAGES', 'int', '5', 'Maximale Seitenzahl fuer OCR bei gescannten PDFs (Positionen koennen ueber mehrere Seiten gehen)', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_AUTOCREATE_SUPPLIER', 'int', '0', 'Neuanlage von Lieferanten und Bankkonten im Rechnungsimport erlauben', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_CUSTOMER_NO_TARGET', 'chaine', 'extrafield', 'Eigene Kundennummer beim Lieferanten (BT-46): extrafield (Zusatzfeld, Standard), supplier_code (Lieferantennummer) oder off', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_CHECK_DE_TAX_ID', 'int', '1', 'Bei deutschen Lieferanten ueber 250 EUR ohne Steuernummer/USt-IdNr.: direkte Freigabe sperren, Hinweis in die Notiz', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_REQUIRE_DE_TAX_ID', 'int', '0', 'Deutsche Lieferanten ohne Steuernummer/USt-IdNr.: Ueber 250 EUR brutto auch das Anlegen als Entwurf sperren (nicht nur die Freigabe)', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_HASHCHECK_IMPORTS', 'int', '1', 'Datei-Hash-Abgleich gegen fruehere Importe des Moduls', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_HASHCHECK_IGNORE_STATUSES', 'chaine', '8,9', 'Importe in diesen Status zaehlen beim Dateivergleich nicht als vorhanden (Standard: Zurueckgewiesen 8, Fehler 9)', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_HASHCHECK_ECM', 'int', '1', 'Datei-Hash-Abgleich gegen Dateien im ECM (und Originaldatei beim Anlegen einer Rechnung in den ECM-Index eintragen)', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_BANK_LOOKUP', 'int', '0', 'Bankname zur deutschen IBAN ueber fintechtoolbox.com abfragen (externe Anfrage)', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_EXPENSE_ENABLED', 'int', '0', 'Spesenbelege der Mitarbeiter (Meine Belege, Weiterleiten) einschalten', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_REMINDER_EMAIL', 'chaine', '', 'Empfaenger der Erinnerungs-Mail zu offenen Importen (leer = keine Mail)', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_REMINDER_PERIOD_DAYS', 'int', '2', 'Tage bis zur ersten Erinnerung; danach doppelt, vierfach usw.', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_NEW_PRODUCT_TYPE', 'chaine', 'auto', 'Vorgewaehlter Typ eines neuen Artikels aus einer Position: auto (Standard: Dienstleistung bei Zeiteinheiten), product oder service', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_NEW_PRODUCT_REF_REQUIRED', 'int', '0', 'Referenz eines neuen Artikels aus einer Position ist Pflicht (sonst vergibt Dolibarr sie nach der Nummerierungsmaske)', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_NEW_PRODUCT_BUY_ACCOUNT', 'chaine', 'hide', 'Buchungskonto (Einkauf) beim Anlegen eines neuen Artikels aus einer Position: hide (Standard), show oder required', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_LEFT_OUT_REASON', 'chaine', 'optional', 'Grund beim Weglassen oder Loeschen einer Position: optional (Standard), required (Pflicht) oder off', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_UPDATE_BUYPRICE_MODE', 'chaine', 'auto', 'Verhalten der Aktualisierung von Lieferantenpreisen und -referenzen: auto, allow oder deny', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_CREATE_ORDER_MODE', 'chaine', 'allow', 'Verhalten der zusätzlichen Lieferantenbestellung: auto, allow oder deny', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_ALLOW_RELEASE_ORDER_BUTTON', 'int', '1', 'Schaltfläche zum direkten Validieren der Lieferantenrechnung anzeigen', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_ALLOW_DRAFT_TOTAL_MISMATCH', 'int', '0', 'Rechnungsentwurf trotz abweichender erkannter Summe erlauben', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_DELETE_BLOCKED_STATUSES', 'chaine', '', 'Status, für die das Löschen von Importen gesperrt ist', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_SPAM_HEADER', 'chaine', '', 'Optionaler Mail-Header zur manuellen Spam-Pruefung', 1, 'current', 0),
			array('AUVORECHNUNGSIMPORT_SPAM_VALUE', 'chaine', '', 'Erwarteter Wert des Spam-Headers', 1, 'current', 0),
		);

		// Scheduled job: works through the analysis queue. Fallback for systems
		// where the detached worker cannot be started from the web request
		// (Windows/DoliWamp, exec() disabled, PHP CLI not found). Shares the
		// queue lock with the worker, so both never run at the same time.
		$this->cronjobs = array(
			0 => array(
				'label' => 'AuvoRechnungsimportCronLabel',
				'jobtype' => 'method',
				'class' => '/auvorechnungsimport/class/importedinvoice.class.php',
				'objectname' => 'ImportedInvoice',
				'method' => 'runQueue',
				'parameters' => '',
				'comment' => 'AuvoRechnungsimportCronComment',
				'frequency' => 5,
				'unitfrequency' => 60,
				'priority' => 50,
				'status' => 1,
				'test' => 'isModEnabled("auvorechnungsimport")',
				'datestart' => dol_now(),
			),
			1 => array(
				'label' => 'AuvoRechnungsimportReminderCronLabel',
				'jobtype' => 'method',
				'class' => '/auvorechnungsimport/class/auvorechnungsimportcron.class.php',
				'objectname' => 'AuvoRechnungsimportCron',
				'method' => 'sendReminders',
				'parameters' => '',
				'comment' => 'AuvoRechnungsimportReminderCronComment',
				'frequency' => 1,
				'unitfrequency' => 86400,
				'priority' => 60,
				'status' => 1,
				'test' => 'isModEnabled("auvorechnungsimport")',
				'datestart' => dol_now(),
			),
		);

		if (!isset($conf->auvorechnungsimport) || !isset($conf->auvorechnungsimport->enabled)) {
			$conf->auvorechnungsimport = new stdClass();
			$conf->auvorechnungsimport->enabled = 0;
		}

		$r = 0;
		$this->rights = array();
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Eingangsrechnungs-Importe einsehen';
		$this->rights[$r][4] = 'imports';
		$this->rights[$r][5] = 'read';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Rechnungen hochladen und daraus Lieferantenrechnungen anlegen';
		$this->rights[$r][4] = 'imports';
		$this->rights[$r][5] = 'write';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Über die API nur eigene Rechnungen einliefern und deren Status abfragen';
		// Own group (not 'imports'): Dolibarr grants the 'read' right of the same group with any other right of it.
		$this->rights[$r][4] = 'api';
		$this->rights[$r][5] = 'own';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Eigene Spesenbelege sehen und hochladen (Meine Belege)';
		// Own group, so this right does not grant reading the invoice imports (#29).
		$this->rights[$r][4] = 'expense';
		$this->rights[$r][5] = 'own';
		$r++;

		$this->menu = array();
		$this->menu[] = array(
			'fk_menu' => '',
			'type' => 'top',
			'titre' => 'AuvoRechnungsimportTopMenu',
			'prefix' => img_picto('', $this->picto, 'class="pictofixedwidth valignmiddle"'),
			'mainmenu' => 'auvorechnungsimport',
			'leftmenu' => '',
			'url' => '/auvorechnungsimport/auvorechnungsimport_list.php',
			'langs' => 'auvorechnungsimport@auvorechnungsimport',
			'position' => 1100,
			'enabled' => "isModEnabled('auvorechnungsimport')",
			// Invoice import readers, and employees for "My receipts" (#29).
			'perms' => '$user->hasRight("auvorechnungsimport", "imports", "read") || (getDolGlobalInt("AUVORECHNUNGSIMPORT_EXPENSE_ENABLED") && $user->hasRight("auvorechnungsimport", "expense", "own"))',
			'target' => '',
			'user' => 2,
		);

		// Left menu: the list by status - "to review" is where a batch upload
		// is worked through.
		$list = '/auvorechnungsimport/auvorechnungsimport_list.php';
		$left = array(
			// leftmenu => [label, url, position]
			'auvorechnungsimport' => array('AuvoRechnungsimportMenuAll', $list, 1100),
			'auvorechnungsimport_upload' => array('AuvoRechnungsimportMenuUpload', $list.'?mode=upload', 1101),
			'auvorechnungsimport_review' => array('AuvoRechnungsimportFilterToReview', $list.'?search_status=1,3', 1102),
			'auvorechnungsimport_queued' => array('AuvoRechnungsimportStatusQueued', $list.'?search_status=4,0', 1103),
			'auvorechnungsimport_spam' => array('AuvoRechnungsimportStatusSpamReview', $list.'?search_status=5', 1104),
			'auvorechnungsimport_irrelevant' => array('AuvoRechnungsimportMenuIrrelevant', $list.'?search_status=6,7', 1105),
			'auvorechnungsimport_rejected' => array('AuvoRechnungsimportStatusRejected', $list.'?search_status=8', 1106),
			'auvorechnungsimport_error' => array('AuvoRechnungsimportStatusError', $list.'?search_status=9', 1107),
			'auvorechnungsimport_imported' => array('AuvoRechnungsimportStatusImported', $list.'?search_status=2', 1108),
		);
		foreach ($left as $leftmenu => list($label, $url, $position)) {
			$this->menu[] = array(
				'fk_menu' => $leftmenu === 'auvorechnungsimport' ? 'fk_mainmenu=auvorechnungsimport' : 'fk_mainmenu=auvorechnungsimport,fk_leftmenu=auvorechnungsimport',
				'type' => 'left',
				'titre' => $label,
				'prefix' => $leftmenu === 'auvorechnungsimport' ? img_picto('', $this->picto, 'class="pictofixedwidth valignmiddle"') : '',
				'mainmenu' => 'auvorechnungsimport',
				'leftmenu' => $leftmenu,
				'url' => $url,
				'langs' => 'auvorechnungsimport@auvorechnungsimport',
				'position' => $position,
				'enabled' => "isModEnabled('auvorechnungsimport')",
				'perms' => $leftmenu === 'auvorechnungsimport_upload' ? '$user->hasRight("auvorechnungsimport", "imports", "write")' : '$user->hasRight("auvorechnungsimport", "imports", "read")',
				'target' => '',
				'user' => 2,
			);
		}
		// "My receipts" (#29): own entry, also for employees without access to the invoice import.
		$this->menu[] = array(
			'fk_menu' => 'fk_mainmenu=auvorechnungsimport',
			'type' => 'left',
			'titre' => 'AuvoRechnungsimportMenuMyReceipts',
			'prefix' => img_picto('', 'fa-receipt', 'class="pictofixedwidth valignmiddle"'),
			'mainmenu' => 'auvorechnungsimport',
			'leftmenu' => 'auvorechnungsimport_myreceipts',
			'url' => $list.'?mode=expense',
			'langs' => 'auvorechnungsimport@auvorechnungsimport',
			'position' => 1120,
			'enabled' => "isModEnabled('auvorechnungsimport') && getDolGlobalInt('AUVORECHNUNGSIMPORT_EXPENSE_ENABLED')",
			'perms' => '$user->hasRight("auvorechnungsimport", "expense", "own")',
			'target' => '',
			'user' => 2,
		);
		$this->menu[] = array(
			'fk_menu' => 'fk_mainmenu=auvorechnungsimport,fk_leftmenu=auvorechnungsimport',
			'type' => 'left',
			'titre' => 'Setup',
			'mainmenu' => 'auvorechnungsimport',
			'leftmenu' => 'auvorechnungsimport_setup',
			'url' => '/auvorechnungsimport/admin/setup.php',
			'langs' => 'admin',
			'position' => 1110,
			'enabled' => "isModEnabled('auvorechnungsimport')",
			'perms' => '$user->admin',
			'target' => '',
			'user' => 2,
		);
	}

	public function init($options = '')
	{
		$result = $this->_load_tables('/auvorechnungsimport/sql/');
		if ($result < 0) {
			return -1;
		}
		// Before _init(): migrated settings must not be replaced by the defaults.
		$this->migrateFromInvoiceImport();
		$result = $this->_init(array(), $options);
		$this->migrateRightsFromInvoiceImport();
		if ($result > 0) $this->createCustomerNoExtraField();
		if ($result > 0) $this->createExpenseReportExtraFields();
		return $result;
	}

	/**
	 * Third-party extrafield "Unsere Kundennummer beim Lieferanten (BT-46)" (issue #24): Dolibarr has no field for our
	 * customer number at a supplier, and the supplier code is unique and may be numbered by Dolibarr. Idempotent;
	 * kept when the module is disabled, like the entered values.
	 *
	 * @return void
	 */
	private function createCustomerNoExtraField()
	{
		require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($this->db);
		$extrafields->fetch_name_optionals_label('societe');
		if (!empty($extrafields->attributes['societe']['label']['auvori_customer_no'])) return;
		// (attrname, label, type, pos, size, elementtype, unique, required, default, param, alwayseditable, perms, list,
		// help, computed, entity, langfile, enabled)
		$result = $extrafields->addExtraField(
			'auvori_customer_no', 'AuvoRechnungsimportEfCustomerNo', 'varchar', 210, '64', 'societe',
			0, 0, '', '', 1, '', '1', 'AuvoRechnungsimportEfCustomerNoHelp', '', '',
			'auvorechnungsimport@auvorechnungsimport', 'isModEnabled("auvorechnungsimport")'
		);
		if ($result <= 0) dol_syslog('AuVo Rechnungsimport: creating the customer number extrafield failed: '.$extrafields->error, LOG_WARNING);
	}

	/**
	 * Expense report extrafields (#29): kind (business trip or reimbursement), title, business partner and project of a
	 * report. Dolibarr has a project only per line; one report per trip has them on the header, and the module copies the
	 * project into the lines it adds. Shown in Dolibarr's expense report list. Idempotent; kept when the module is disabled.
	 *
	 * @return void
	 */
	private function createExpenseReportExtraFields()
	{
		require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($this->db);
		$extrafields->fetch_name_optionals_label('expensereport');
		$fields = array(
			// name => (label, type, position, size, param)
			'auvori_kind' => array('AuvoRechnungsimportEfReportKind', 'select', 100, '', array('options' => array('trip' => 'AuvoRechnungsimportReportKindTrip', 'reimbursement' => 'AuvoRechnungsimportReportKindReimbursement'))),
			'auvori_title' => array('AuvoRechnungsimportEfReportTitle', 'varchar', 101, '255', ''),
			'auvori_soc' => array('AuvoRechnungsimportEfReportSoc', 'link', 102, '', array('options' => array('Societe:societe/class/societe.class.php' => null))),
			'auvori_project' => array('AuvoRechnungsimportEfReportProject', 'link', 103, '', array('options' => array('Project:projet/class/project.class.php:1' => null))),
			'auvori_contact' => array('AuvoRechnungsimportEfReportContact', 'link', 104, '', array('options' => array('Contact:contact/class/contact.class.php' => null))),
			'auvori_destination' => array('AuvoRechnungsimportEfReportDestination', 'varchar', 105, '255', ''),
		);
		foreach ($fields as $name => $field) {
			if (!empty($extrafields->attributes['expensereport']['label'][$name])) continue;
			// (attrname, label, type, pos, size, elementtype, unique, required, default, param, alwayseditable, perms, list,
			// help, computed, entity, langfile, enabled)
			$result = $extrafields->addExtraField($name, $field[0], $field[1], $field[2], $field[3], 'expensereport', 0, 0, '', $field[4], 1, '', '1', '', '', '',
				'auvorechnungsimport@auvorechnungsimport', 'isModEnabled("auvorechnungsimport") && isModEnabled("expensereport")');
			if ($result <= 0) dol_syslog('AuVo Rechnungsimport: creating the expense report extrafield '.$name.' failed: '.$extrafields->error, LOG_WARNING);
		}
	}

	/**
	 * Takes over an installation of the module under its former name
	 * InvoiceImport (folder custom/invoiceimport, module number 500410).
	 * Copies, never moves: the old constants, tables and files stay in place,
	 * so the old module can still be switched back on. Idempotent.
	 *  - constants INVOICEIMPORT_* → AUVORECHNUNGSIMPORT_* (unless already set);
	 *  - tables llx_invoiceimport_* → llx_auvorechnungsimport_* (only while the
	 *    new table is empty), row ids kept;
	 *  - uploaded PDFs documents/invoiceimport → documents/auvorechnungsimport
	 *    (the stored file paths are relative to that directory).
	 */
	private function migrateFromInvoiceImport()
	{
		$sql = "SELECT name, entity, value, type, visible, note FROM ".MAIN_DB_PREFIX."const";
		$sql .= " WHERE name LIKE 'INVOICEIMPORT\\_%'";
		$resql = $this->db->query($sql);
		$rows = array();
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$rows[] = $obj;
		}
		foreach ($rows as $obj) {
			$newName = 'AUVORECHNUNGSIMPORT_'.substr($obj->name, strlen('INVOICEIMPORT_'));
			$check = $this->db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."const WHERE name = '".$this->db->escape($newName)."' AND entity = ".((int) $obj->entity));
			if ($check && $this->db->num_rows($check) > 0) {
				continue;
			}
			$ins = "INSERT INTO ".MAIN_DB_PREFIX."const (name, entity, value, type, visible, note) VALUES (";
			$ins .= "'".$this->db->escape($newName)."', ".((int) $obj->entity).", '".$this->db->escape($obj->value)."', '".$this->db->escape($obj->type)."', ".((int) $obj->visible).", '".$this->db->escape((string) $obj->note)."')";
			$this->db->query($ins);
		}

		foreach (array('importedinvoice', 'linemap') as $table) {
			$old = MAIN_DB_PREFIX.'invoiceimport_'.$table;
			$new = MAIN_DB_PREFIX.'auvorechnungsimport_'.$table;
			$exists = $this->db->query("SHOW TABLES LIKE '".$this->db->escape($old)."'");
			if (!$exists || $this->db->num_rows($exists) === 0) {
				continue;
			}
			$count = $this->db->query("SELECT COUNT(*) as nb FROM ".$new);
			$obj = $count ? $this->db->fetch_object($count) : null;
			if ($obj && (int) $obj->nb === 0) {
				$this->db->query("INSERT INTO ".$new." SELECT * FROM ".$old);
			}
		}

		$oldDir = DOL_DATA_ROOT.'/invoiceimport';
		$newDir = DOL_DATA_ROOT.'/auvorechnungsimport';
		if (is_dir($oldDir) && count(glob($newDir.'/[0-9]*', GLOB_ONLYDIR) ?: array()) === 0) {
			require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
			dolCopyDir($oldDir, $newDir, '0', 0);
		}
	}

	/**
	 * Grants the new permissions to the users and groups that held the
	 * matching permissions of InvoiceImport (50041001 → 19420301, 50041002 →
	 * 19420302). Run after _init(), once the new permissions exist. Idempotent.
	 */
	private function migrateRightsFromInvoiceImport()
	{
		$map = array(50041001 => (int) ($this->numero.'01'), 50041002 => (int) ($this->numero.'02'));
		foreach ($map as $oldId => $newId) {
			foreach (array('user_rights' => 'fk_user', 'usergroup_rights' => 'fk_usergroup') as $table => $col) {
				$sql = "INSERT INTO ".MAIN_DB_PREFIX.$table." (entity, ".$col.", fk_id)";
				$sql .= " SELECT o.entity, o.".$col.", ".$newId." FROM ".MAIN_DB_PREFIX.$table." as o";
				$sql .= " WHERE o.fk_id = ".$oldId;
				$sql .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX.$table." as n WHERE n.entity = o.entity AND n.".$col." = o.".$col." AND n.fk_id = ".$newId.")";
				$this->db->query($sql);
			}
		}
	}

	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
