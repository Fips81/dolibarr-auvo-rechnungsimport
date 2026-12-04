<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

/** Request-boundary checks for the invoice card entry point. */
class AuvoRechnungsimportInvoiceCardController
{
	/** @var array<int,string> */
	private static $postOnlyActions = array('upload', 'startqueue', 'savereview', 'createinvoice', 'createinvoice_validate', 'createorder', 'releaseorder', 'attachpdf', 'reprocess', 'confirmspam', 'releasespam', 'reject', 'confirmduplicate', 'confirm_delete', 'confirm_forward', 'giveback', 'savereceipt', 'attachreport');

	/**
	 * Require the module's read permission before rendering or processing this card.
	 *
	 * @param User $user
	 * @return void
	 */
	public static function requireReadPermission($user)
	{
		if (!$user->hasRight('auvorechnungsimport', 'imports', 'read')) accessforbidden();
	}

	/**
	 * Mutating card operations must not be triggerable by link following or prefetch.
	 *
	 * @param string $action
	 * @return void
	 */
	public static function requirePostForMutation($action)
	{
		if (in_array($action, self::$postOnlyActions, true) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
			accessforbidden('POST required for state-changing action');
		}
	}
}
