<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

require_once __DIR__.'/importedinvoice.class.php';
require_once __DIR__.'/service/reminderdigest.service.php';

/** Dolibarr cron entry point of the reminder digest. */
class AuvoRechnungsimportCron
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var array<int,string> */
	public $errors = array();
	/** @var string */
	public $output = '';

	/**
	 * @param DoliDB $db
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Send one mail listing the imports that wait for someone and are due for a reminder (see the settings page).
	 * Does nothing without a configured recipient.
	 *
	 * @param string $parameters Cron parameters (unused)
	 * @return int 0 on success, -1 on failure
	 */
	public function sendReminders($parameters = '')
	{
		global $langs;
		$langs->load('auvorechnungsimport@auvorechnungsimport');
		$result = AuvoRechnungsimportReminderService::run($this->db, $langs, false);
		switch ($result['state']) {
			case 'disabled':
				$this->output = $langs->transnoentities('AuvoRechnungsimportReminderCronDisabled');
				return 0;
			case 'nothing_due':
				$this->output = $langs->transnoentities('AuvoRechnungsimportReminderCronNothingDue');
				return 0;
			case 'sent':
				$this->output = $langs->transnoentities('AuvoRechnungsimportReminderCronSent', $result['sent']);
				return 0;
		}
		$this->error = $langs->transnoentities('AuvoRechnungsimportReminderCronFailed', $result['detail']);
		$this->errors[] = $this->error;
		return -1;
	}
}
