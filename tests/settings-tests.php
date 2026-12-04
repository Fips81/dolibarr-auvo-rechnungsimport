<?php

/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * CLI test of the settings helpers and of their defaults against the module descriptor. Run: php tests/settings-tests.php
 */

/** Stub of the invoice import class: only its status constants. */
class ImportedInvoice
{
	const STATUS_PROCESSING = 0;
	const STATUS_NEEDS_REVIEW = 1;
	const STATUS_IMPORTED = 2;
	const STATUS_MATCHED = 3;
	const STATUS_QUEUED = 4;
	const STATUS_SPAM_REVIEW = 5;
	const STATUS_DUPLICATE = 6;
	const STATUS_SPAM_CONFIRMED = 7;
	const STATUS_REJECTED = 8;
	const STATUS_ERROR = 9;
}

$stubSettings = array();

/**
 * Stub: a setting as a number.
 *
 * @param string $name
 * @param int $default
 * @return int
 */
function getDolGlobalInt($name, $default = 0)
{
	global $stubSettings;
	return isset($stubSettings[$name]) ? (int) $stubSettings[$name] : $default;
}

/**
 * Stub: a setting as text.
 *
 * @param string $name
 * @param string $default
 * @return string
 */
function getDolGlobalString($name, $default = '')
{
	global $stubSettings;
	return isset($stubSettings[$name]) ? (string) $stubSettings[$name] : $default;
}

require_once __DIR__.'/../core/lib/auvorechnungsimport_settings.php';

$checks = 0;

/**
 * @param bool   $condition
 * @param string $message
 * @return void
 */
function check($condition, $message)
{
	global $checks;
	$checks++;
	if (!$condition) {
		fwrite(STDERR, "FAIL: $message\n");
		exit(1);
	}
}

// The defaults agree with the descriptor (it creates the constants when the module is activated).
$descriptor = (string) file_get_contents(__DIR__.'/../core/modules/modAuvoRechnungsimport.class.php');
foreach (auvorechnungsimport_setting_defaults() as $name => $default) {
	if (!preg_match("/array\\('".preg_quote($name, '/')."',\\s*'[a-z]+',\\s*'([^']*)'/", $descriptor, $m)) {
		continue; // not a descriptor constant: the code default is the only one
	}
	check($m[1] === (string) $default, "default of $name is the same in the descriptor ('".$m[1]."') and the settings helpers ('".$default."')");
}
check(preg_match("/array\\('AUVORECHNUNGSIMPORT_DELETE_BLOCKED_STATUSES'/", $descriptor) === 1, 'the descriptor knows the delete setting (the loop above found it)');
// Every setting the descriptor creates has its default here, so a new one (e.g. for expense receipts, #29) is not forgotten.
preg_match_all("/array\('(AUVORECHNUNGSIMPORT_[A-Z0-9_]+)',\s*'[a-z]+',/", $descriptor, $all);
check(count($all[1]) >= 20, 'the descriptor constants were found ('.count($all[1]).')');
foreach ($all[1] as $name) {
	check(array_key_exists($name, auvorechnungsimport_setting_defaults()), "descriptor constant $name has a default in the settings helpers");
}
// Defaults of the settings added after the first version of this file.
check(auvorechnungsimport_validate_button_shown() === true, 'the validate button is shown by default');
check(auvorechnungsimport_draft_total_mismatch_allowed() === false, 'a draft with a differing total is refused by default');
check(auvorechnungsimport_hashcheck_imports_enabled() === true && auvorechnungsimport_hashcheck_ecm_enabled() === true, 'both file hash checks are on by default');
check(auvorechnungsimport_new_product_ref_required_setting() === false, 'the reference of a new article is not required by default');
check(auvorechnungsimport_setting_text('AUVORECHNUNGSIMPORT_CUSTOMER_NO_TARGET') === 'extrafield', 'the customer number goes into the extrafield by default');
check(auvorechnungsimport_setting_text('AUVORECHNUNGSIMPORT_LEFT_OUT_REASON') === 'optional', 'the reason for a left-out line is optional by default');
check(auvorechnungsimport_ocr_langs() === 'deu+fra+eng' && auvorechnungsimport_ocr_max_pages() === 5, 'OCR defaults');
check(auvorechnungsimport_reminder_period_days() === 2 && auvorechnungsimport_reminder_email() === '', 'reminder defaults');
$stubSettings['AUVORECHNUNGSIMPORT_REMINDER_PERIOD_DAYS'] = '0';
check(auvorechnungsimport_reminder_period_days() === 1, 'the reminder period is at least one day');
$stubSettings['AUVORECHNUNGSIMPORT_HASHCHECK_ECM'] = '2';
check(auvorechnungsimport_hashcheck_ecm_enabled() === true, 'a yes/no setting counts as on for any number but 0, as getDolGlobalInt() before');
check(auvorechnungsimport_setting_text('AUVORECHNUNGSIMPORT_KEYWORDS_COST') === '', 'no cost keywords by default');
$stubSettings['AUVORECHNUNGSIMPORT_SPAM_HEADER'] = '  X-Spam  ';
check(auvorechnungsimport_spam_header() === 'X-Spam', 'the spam header is trimmed');
unset($stubSettings['AUVORECHNUNGSIMPORT_REMINDER_PERIOD_DAYS'], $stubSettings['AUVORECHNUNGSIMPORT_HASHCHECK_ECM'], $stubSettings['AUVORECHNUNGSIMPORT_SPAM_HEADER']);

// Yes/no settings: default, on, off.
check(auvorechnungsimport_bank_lookup_enabled() === false, 'bank lookup is off by default');
check(auvorechnungsimport_expense_enabled() === false, 'expense receipts are off by default (#29)');
check(auvorechnungsimport_german_tax_id_checked() === true, 'the German tax ID check is on by default');
check(auvorechnungsimport_german_tax_id_required() === false, 'a missing German tax ID blocking the draft is off by default');
check(auvorechnungsimport_autocreate_supplier_enabled() === false, 'creating suppliers is off by default');
$stubSettings['AUVORECHNUNGSIMPORT_BANK_LOOKUP'] = '1';
$stubSettings['AUVORECHNUNGSIMPORT_CHECK_DE_TAX_ID'] = '0';
check(auvorechnungsimport_bank_lookup_enabled() === true && auvorechnungsimport_german_tax_id_checked() === false, 'stored values win over the defaults');
$stubSettings['AUVORECHNUNGSIMPORT_BANK_LOOKUP'] = '2';
check(auvorechnungsimport_bank_lookup_enabled() === true, 'any number but 0 means on');
$stubSettings = array();

// Choice settings: default, valid value, typo and case.
check(auvorechnungsimport_create_order_mode() === 'allow', 'order mode defaults to allow');
check(auvorechnungsimport_update_buyprice_mode() === 'auto', 'buy price mode defaults to auto');
check(auvorechnungsimport_einvoice_incomplete_mode() === 'reject_only', 'incomplete e-invoice mode defaults to reject_only');
check(auvorechnungsimport_new_product_type_setting() === 'auto', 'new article type defaults to auto');
check(auvorechnungsimport_buy_account_setting() === 'hide', 'buy account defaults to hide');
$stubSettings['AUVORECHNUNGSIMPORT_CREATE_ORDER_MODE'] = ' DENY ';
$stubSettings['AUVORECHNUNGSIMPORT_NEW_PRODUCT_BUY_ACCOUNT'] = 'required';
$stubSettings['AUVORECHNUNGSIMPORT_EINVOICE_INCOMPLETE_MODE'] = 'nonsense';
$stubSettings['AUVORECHNUNGSIMPORT_NEW_PRODUCT_TYPE'] = '';
check(auvorechnungsimport_create_order_mode() === 'deny', 'a valid value is accepted, trimmed and in lower case');
check(auvorechnungsimport_buy_account_setting() === 'required', 'the buy account setting is read');
check(auvorechnungsimport_einvoice_incomplete_mode() === 'reject_only', 'an unknown value gives the default');
check(auvorechnungsimport_new_product_type_setting() === 'auto', 'an empty value gives the default');
$stubSettings = array();

// Status lists.
check(auvorechnungsimport_delete_blocked_statuses() === array(), 'by default no status blocks deleting');
check(auvorechnungsimport_hashcheck_ignored_statuses() === array(8, 9), 'by default rejected and error are ignored by the file comparison');
$stubSettings['AUVORECHNUNGSIMPORT_DELETE_BLOCKED_STATUSES'] = '2, 3,x,99,2';
check(auvorechnungsimport_delete_blocked_statuses() === array(2, 3), 'the delete list drops unknown and repeated values');
$stubSettings['AUVORECHNUNGSIMPORT_HASHCHECK_IGNORE_STATUSES'] = '';
check(auvorechnungsimport_hashcheck_ignored_statuses() === array(), 'an empty list stays empty (every status counts)');
$stubSettings['AUVORECHNUNGSIMPORT_HASHCHECK_IGNORE_STATUSES'] = 'none';
check(auvorechnungsimport_hashcheck_ignored_statuses() === array(), '"none" (how the setup stores an empty selection, #33) gives an empty list');
check(count(auvorechnungsimport_all_statuses()) === 10, 'all ten statuses are known');
$stubSettings = array();

// Own company aliases.
check(auvorechnungsimport_own_company_aliases() === array(), 'no aliases by default');
$stubSettings['AUVORECHNUNGSIMPORT_OWN_COMPANY_ALIASES'] = " Muster GmbH ; Muster Shop\nMuster GmbH;;";
check(auvorechnungsimport_own_company_aliases() === array('Muster GmbH', 'Muster Shop'), 'aliases are split at ; and line breaks, trimmed and unique');
$stubSettings['AUVORECHNUNGSIMPORT_OWN_COMPANY_ALIASES'] = 'A\\nB';
check(auvorechnungsimport_own_company_aliases() === array('A', 'B'), 'a stored literal \\n also separates');

echo "settings-tests: $checks checks passed\n";
