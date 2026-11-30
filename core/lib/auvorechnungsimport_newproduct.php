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
 * Standalone helpers for the entries of a new article created from a line: the reference and the purchase accounting account
 * ("Buchungskonto (Einkauf)") (no Dolibarr needed, so the CLI tests can load them).
 *
 * The setting AUVORECHNUNGSIMPORT_NEW_PRODUCT_BUY_ACCOUNT decides how the review page treats the field next to
 * reference, label and type when an article is created from a line:
 *  - hide:     no field (the article gets no account, as before)
 *  - show:     the field is there and may stay empty
 *  - required: the field is there and must be filled before the invoice can be created
 * The value is stored in the article's accountancy_code_buy.
 */

/**
 * A valid mode (hide, show, required); anything else counts as "hide".
 *
 * @param string $mode Setting value
 * @return string
 */
function auvorechnungsimport_buy_account_mode($mode)
{
	$mode = strtolower(trim((string) $mode));
	return in_array($mode, array('hide', 'show', 'required'), true) ? $mode : 'hide';
}

/**
 * The entered account without Dolibarr's empty marker: its account list posts "-1" for the empty entry, which is "no account".
 *
 * @param string $account What was posted
 * @return string
 */
function auvorechnungsimport_buy_account_clean($account)
{
	$account = trim((string) $account);
	return $account === '-1' ? '' : $account;
}

/**
 * Whether a required account is missing for a line that creates a new article.
 *
 * @param string $mode Mode, see auvorechnungsimport_buy_account_mode()
 * @param bool $createsProduct The line creates a new article
 * @param string $account What was entered
 * @return bool
 */
function auvorechnungsimport_buy_account_missing($mode, $createsProduct, $account)
{
	return auvorechnungsimport_buy_account_mode($mode) === 'required' && $createsProduct && auvorechnungsimport_buy_account_clean($account) === '';
}

/**
 * The account to store with the new article: the entered value, cut to the database length, or '' when the field is hidden.
 *
 * @param string $mode Mode, see auvorechnungsimport_buy_account_mode()
 * @param string $account What was entered
 * @return string
 */
function auvorechnungsimport_buy_account_value($mode, $account)
{
	if (auvorechnungsimport_buy_account_mode($mode) === 'hide') return '';
	return substr(auvorechnungsimport_buy_account_clean($account), 0, 32);
}

/**
 * Whether the reference of a new article is missing. The reference is only a required entry when the admin setting says so, or
 * when Dolibarr's numbering cannot assign one itself (for example "Leopard"); otherwise an empty reference is fine and gets
 * the next number from the numbering mask when the article is created.
 *
 * @param bool $required The reference is required (setting, or no automatic numbering)
 * @param bool $createsProduct The line creates a new article
 * @param string $ref What was entered
 * @return bool
 */
function auvorechnungsimport_new_product_ref_missing($required, $createsProduct, $ref)
{
	return $required && $createsProduct && trim((string) $ref) === '';
}

/**
 * Whether the label (Bezeichnung) of a new article is missing. Dolibarr always requires a label for an article, so it is
 * required whenever a line creates one.
 *
 * @param bool $createsProduct The line creates a new article
 * @param string $label What was entered
 * @return bool
 */
function auvorechnungsimport_new_product_label_missing($createsProduct, $label)
{
	return $createsProduct && trim((string) $label) === '';
}

/**
 * A valid default-type mode (auto, product, service); anything else counts as "auto".
 *
 * @param string $mode Setting value
 * @return string
 */
function auvorechnungsimport_new_product_type_mode($mode)
{
	$mode = strtolower(trim((string) $mode));
	return in_array($mode, array('auto', 'product', 'service'), true) ? $mode : 'auto';
}

/**
 * The type preselected for a new article (the user can still change it): 0 product, 1 service. "auto" picks a service for a line
 * counted in time units (hour, day, minute, week, month, year) and a product otherwise.
 *
 * @param string $mode Mode, see auvorechnungsimport_new_product_type_mode()
 * @param bool $timeUnit The line's unit is a unit of time
 * @return int
 */
function auvorechnungsimport_new_product_default_type($mode, $timeUnit)
{
	switch (auvorechnungsimport_new_product_type_mode($mode)) {
		case 'product':
			return 0;
		case 'service':
			return 1;
		default:
			return $timeUnit ? 1 : 0;
	}
}
