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
 * One place to read the module settings: defaults, allowed values, clean lists. The defaults must match the module descriptor
 * (tests/settings-tests.php compares both).
 */

require_once __DIR__.'/auvorechnungsimport_filehash.php';

/**
 * The default of every setting handled here.
 *
 * @return array<string,int|string>
 */
function auvorechnungsimport_setting_defaults()
{
	return array(
		'AUVORECHNUNGSIMPORT_AUTOCREATE_SUPPLIER' => 0,
		'AUVORECHNUNGSIMPORT_BANK_LOOKUP' => 0,
		'AUVORECHNUNGSIMPORT_EXPENSE_ENABLED' => 0,
		'AUVORECHNUNGSIMPORT_CHECK_DE_TAX_ID' => 1,
		'AUVORECHNUNGSIMPORT_REQUIRE_DE_TAX_ID' => 0,
		'AUVORECHNUNGSIMPORT_OWN_COMPANY_ALIASES' => '',
		'AUVORECHNUNGSIMPORT_DELETE_BLOCKED_STATUSES' => '',
		'AUVORECHNUNGSIMPORT_HASHCHECK_IGNORE_STATUSES' => '8,9',
		'AUVORECHNUNGSIMPORT_EINVOICE_INCOMPLETE_MODE' => 'reject_only',
		'AUVORECHNUNGSIMPORT_CREATE_ORDER_MODE' => 'allow',
		'AUVORECHNUNGSIMPORT_UPDATE_BUYPRICE_MODE' => 'auto',
		'AUVORECHNUNGSIMPORT_NEW_PRODUCT_TYPE' => 'auto',
		'AUVORECHNUNGSIMPORT_NEW_PRODUCT_BUY_ACCOUNT' => 'hide',
		'AUVORECHNUNGSIMPORT_NEW_PRODUCT_REF_REQUIRED' => 0,
		'AUVORECHNUNGSIMPORT_HASHCHECK_IMPORTS' => 1,
		'AUVORECHNUNGSIMPORT_HASHCHECK_ECM' => 1,
		'AUVORECHNUNGSIMPORT_ALLOW_RELEASE_ORDER_BUTTON' => 1,
		'AUVORECHNUNGSIMPORT_ALLOW_DRAFT_TOTAL_MISMATCH' => 0,
		'AUVORECHNUNGSIMPORT_CUSTOMER_NO_TARGET' => 'extrafield',
		'AUVORECHNUNGSIMPORT_LEFT_OUT_REASON' => 'optional',
		'AUVORECHNUNGSIMPORT_OCR_LANGS' => 'deu+fra+eng',
		'AUVORECHNUNGSIMPORT_OCR_MAXPAGES' => 5,
		'AUVORECHNUNGSIMPORT_REMINDER_EMAIL' => '',
		'AUVORECHNUNGSIMPORT_REMINDER_PERIOD_DAYS' => 2,
		'AUVORECHNUNGSIMPORT_SPAM_HEADER' => '',
		'AUVORECHNUNGSIMPORT_SPAM_VALUE' => '',
		'AUVORECHNUNGSIMPORT_PHP_CLI_PATH' => '',
		'AUVORECHNUNGSIMPORT_KEYWORDS_COST' => '',
		'AUVORECHNUNGSIMPORT_KEYWORDS_SKIP' => '',
	);
}

/**
 * The default of one setting.
 *
 * @param string $name Constant name
 * @return int|string
 */
function auvorechnungsimport_setting_default($name)
{
	$defaults = auvorechnungsimport_setting_defaults();
	return array_key_exists($name, $defaults) ? $defaults[$name] : '';
}

/**
 * A yes/no setting.
 *
 * @param string $name Constant name (must be in auvorechnungsimport_setting_defaults())
 * @return bool
 */
function auvorechnungsimport_setting_flag($name)
{
	return getDolGlobalInt($name, (int) auvorechnungsimport_setting_default($name)) !== 0;
}

/**
 * A setting with a fixed set of values; anything else gives the default.
 *
 * @param string $name Constant name (must be in auvorechnungsimport_setting_defaults())
 * @param array<int,string> $allowed The values that exist
 * @return string
 */
function auvorechnungsimport_setting_choice($name, array $allowed)
{
	$default = (string) auvorechnungsimport_setting_default($name);
	$value = strtolower(trim(getDolGlobalString($name, $default)));
	return in_array($value, $allowed, true) ? $value : $default;
}

/**
 * Every status an import can have.
 *
 * @return array<int,int>
 */
function auvorechnungsimport_all_statuses()
{
	return array(
		ImportedInvoice::STATUS_PROCESSING, ImportedInvoice::STATUS_NEEDS_REVIEW, ImportedInvoice::STATUS_IMPORTED,
		ImportedInvoice::STATUS_MATCHED, ImportedInvoice::STATUS_QUEUED, ImportedInvoice::STATUS_SPAM_REVIEW,
		ImportedInvoice::STATUS_DUPLICATE, ImportedInvoice::STATUS_SPAM_CONFIRMED, ImportedInvoice::STATUS_REJECTED,
		ImportedInvoice::STATUS_ERROR,
	);
}

/**
 * A list of statuses in a setting: only statuses that exist, each once.
 *
 * @param string $name Constant name (must be in auvorechnungsimport_setting_defaults())
 * @return array<int,int>
 */
function auvorechnungsimport_setting_statuses($name)
{
	return auvorechnungsimport_parse_status_list(getDolGlobalString($name, (string) auvorechnungsimport_setting_default($name)), auvorechnungsimport_all_statuses());
}

/**
 * Statuses in which an import cannot be deleted.
 *
 * @return array<int,int>
 */
function auvorechnungsimport_delete_blocked_statuses()
{
	return auvorechnungsimport_setting_statuses('AUVORECHNUNGSIMPORT_DELETE_BLOCKED_STATUSES');
}

/**
 * Statuses of earlier imports that do not count as "file already there" in the comparison by file content.
 *
 * @return array<int,int>
 */
function auvorechnungsimport_hashcheck_ignored_statuses()
{
	return auvorechnungsimport_setting_statuses('AUVORECHNUNGSIMPORT_HASHCHECK_IGNORE_STATUSES');
}

/**
 * Own company names besides Dolibarr's company data: split at ";" or line breaks, trimmed, unique.
 *
 * @return array<int,string>
 */
function auvorechnungsimport_own_company_aliases()
{
	$value = str_replace(array('\\r\\n', '\\n', '\\r', "\r\n", "\r", "\n"), ';', getDolGlobalString('AUVORECHNUNGSIMPORT_OWN_COMPANY_ALIASES', (string) auvorechnungsimport_setting_default('AUVORECHNUNGSIMPORT_OWN_COMPANY_ALIASES')));
	return array_values(array_unique(array_filter(array_map('trim', explode(';', $value)), 'strlen')));
}

/**
 * May the module create suppliers and bank accounts?
 *
 * @return bool
 */
function auvorechnungsimport_autocreate_supplier_enabled()
{
	return auvorechnungsimport_setting_flag('AUVORECHNUNGSIMPORT_AUTOCREATE_SUPPLIER');
}

/**
 * Is the bank name looked up from a German IBAN (external request)?
 *
 * @return bool
 */
function auvorechnungsimport_bank_lookup_enabled()
{
	return auvorechnungsimport_setting_flag('AUVORECHNUNGSIMPORT_BANK_LOOKUP');
}

/**
 * Are expense receipts of employees on (#29)? Off: the module only handles supplier invoices, as before.
 *
 * @return bool
 */
function auvorechnungsimport_expense_enabled()
{
	return auvorechnungsimport_setting_flag('AUVORECHNUNGSIMPORT_EXPENSE_ENABLED');
}

/**
 * Is a missing tax number / VAT ID of a German supplier checked (over 250 EUR)?
 *
 * @return bool
 */
function auvorechnungsimport_german_tax_id_checked()
{
	return auvorechnungsimport_setting_flag('AUVORECHNUNGSIMPORT_CHECK_DE_TAX_ID');
}

/**
 * Does a missing tax number / VAT ID also block the draft?
 *
 * @return bool
 */
function auvorechnungsimport_german_tax_id_required()
{
	return auvorechnungsimport_setting_flag('AUVORECHNUNGSIMPORT_REQUIRE_DE_TAX_ID');
}


/**
 * How an incomplete structured e-invoice is handled: "reject_only" or "allow_save".
 *
 * @return string
 */
function auvorechnungsimport_einvoice_incomplete_mode()
{
	return auvorechnungsimport_setting_choice('AUVORECHNUNGSIMPORT_EINVOICE_INCOMPLETE_MODE', array('reject_only', 'allow_save'));
}

/**
 * Behaviour of the additional supplier order: "auto", "allow" or "deny".
 *
 * @return string
 */
function auvorechnungsimport_create_order_mode()
{
	return auvorechnungsimport_setting_choice('AUVORECHNUNGSIMPORT_CREATE_ORDER_MODE', array('auto', 'allow', 'deny'));
}

/**
 * Behaviour of the purchase price update: "auto", "allow" or "deny".
 *
 * @return string
 */
function auvorechnungsimport_update_buyprice_mode()
{
	return auvorechnungsimport_setting_choice('AUVORECHNUNGSIMPORT_UPDATE_BUYPRICE_MODE', array('auto', 'allow', 'deny'));
}

/**
 * Preselected type of a new article: "auto", "product" or "service".
 *
 * @return string
 */
function auvorechnungsimport_new_product_type_setting()
{
	return auvorechnungsimport_setting_choice('AUVORECHNUNGSIMPORT_NEW_PRODUCT_TYPE', array('auto', 'product', 'service'));
}

/**
 * The purchase account field of a new article: "hide", "show" or "required".
 *
 * @return string
 */
function auvorechnungsimport_buy_account_setting()
{
	return auvorechnungsimport_setting_choice('AUVORECHNUNGSIMPORT_NEW_PRODUCT_BUY_ACCOUNT', array('hide', 'show', 'required'));
}

/**
 * A text setting as stored (or its default).
 *
 * @param string $name Constant name (must be in auvorechnungsimport_setting_defaults())
 * @return string
 */
function auvorechnungsimport_setting_text($name)
{
	return getDolGlobalString($name, (string) auvorechnungsimport_setting_default($name));
}

/**
 * A number setting (or its default).
 *
 * @param string $name Constant name (must be in auvorechnungsimport_setting_defaults())
 * @return int
 */
function auvorechnungsimport_setting_int($name)
{
	return getDolGlobalInt($name, (int) auvorechnungsimport_setting_default($name));
}

/**
 * Must the reference of a new article from a line be entered (else Dolibarr's numbering assigns it)?
 *
 * @return bool
 */
function auvorechnungsimport_new_product_ref_required_setting()
{
	return auvorechnungsimport_setting_flag('AUVORECHNUNGSIMPORT_NEW_PRODUCT_REF_REQUIRED');
}

/**
 * Compare the file hash with earlier imports of the module?
 *
 * @return bool
 */
function auvorechnungsimport_hashcheck_imports_enabled()
{
	return auvorechnungsimport_setting_flag('AUVORECHNUNGSIMPORT_HASHCHECK_IMPORTS');
}

/**
 * Compare the file hash with files in the ECM?
 *
 * @return bool
 */
function auvorechnungsimport_hashcheck_ecm_enabled()
{
	return auvorechnungsimport_setting_flag('AUVORECHNUNGSIMPORT_HASHCHECK_ECM');
}

/**
 * Show the button that creates and validates the supplier invoice in one step?
 *
 * @return bool
 */
function auvorechnungsimport_validate_button_shown()
{
	return auvorechnungsimport_setting_flag('AUVORECHNUNGSIMPORT_ALLOW_RELEASE_ORDER_BUTTON');
}

/**
 * May a draft be created although the recognized total differs?
 *
 * @return bool
 */
function auvorechnungsimport_draft_total_mismatch_allowed()
{
	return auvorechnungsimport_setting_flag('AUVORECHNUNGSIMPORT_ALLOW_DRAFT_TOTAL_MISMATCH');
}



/**
 * Tesseract languages, e.g. "deu+fra+eng".
 *
 * @return string
 */
function auvorechnungsimport_ocr_langs()
{
	return auvorechnungsimport_setting_text('AUVORECHNUNGSIMPORT_OCR_LANGS');
}

/**
 * Highest number of pages read by OCR.
 *
 * @return int
 */
function auvorechnungsimport_ocr_max_pages()
{
	return auvorechnungsimport_setting_int('AUVORECHNUNGSIMPORT_OCR_MAXPAGES');
}

/**
 * Recipients of the reminder mail as entered (empty: no mail).
 *
 * @return string
 */
function auvorechnungsimport_reminder_email()
{
	return auvorechnungsimport_setting_text('AUVORECHNUNGSIMPORT_REMINDER_EMAIL');
}

/**
 * Days until the first reminder, at least 1.
 *
 * @return int
 */
function auvorechnungsimport_reminder_period_days()
{
	return max(1, auvorechnungsimport_setting_int('AUVORECHNUNGSIMPORT_REMINDER_PERIOD_DAYS'));
}

/**
 * Mail header for the manual spam check (empty: none).
 *
 * @return string
 */
function auvorechnungsimport_spam_header()
{
	return trim(auvorechnungsimport_setting_text('AUVORECHNUNGSIMPORT_SPAM_HEADER'));
}

/**
 * Expected value of the spam header.
 *
 * @return string
 */
function auvorechnungsimport_spam_value()
{
	return trim(auvorechnungsimport_setting_text('AUVORECHNUNGSIMPORT_SPAM_VALUE'));
}

/**
 * Path of the PHP command line binary for the background queue (empty: found automatically).
 *
 * @return string
 */
function auvorechnungsimport_php_cli_path()
{
	return trim(auvorechnungsimport_setting_text('AUVORECHNUNGSIMPORT_PHP_CLI_PATH'));
}
