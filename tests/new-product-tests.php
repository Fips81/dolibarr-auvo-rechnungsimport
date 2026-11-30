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
 * CLI test of the entries of a new article: the reference and the purchase account modes (hide, show, required). Needs no Dolibarr:
 * php tests/new-product-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_newproduct.php';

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

check(auvorechnungsimport_buy_account_mode('hide') === 'hide' && auvorechnungsimport_buy_account_mode('show') === 'show' && auvorechnungsimport_buy_account_mode('required') === 'required', 'the three modes are known');
check(auvorechnungsimport_buy_account_mode(' Required ') === 'required', 'a mode is read case-insensitively and trimmed');
check(auvorechnungsimport_buy_account_mode('') === 'hide' && auvorechnungsimport_buy_account_mode('nonsense') === 'hide', 'an unset or unknown mode counts as hide, so nothing changes by default');

// Missing: only when required, only for a line that creates an article, only when empty.
check(auvorechnungsimport_buy_account_missing('required', true, ''), 'required and empty is missing');
check(auvorechnungsimport_buy_account_missing('required', true, '   '), 'blanks only count as empty');
check(!auvorechnungsimport_buy_account_missing('required', true, '606400'), 'a filled account is not missing');
check(!auvorechnungsimport_buy_account_missing('required', false, ''), 'a line that creates no article needs no account');
check(!auvorechnungsimport_buy_account_missing('show', true, ''), 'show leaves the field optional');
check(!auvorechnungsimport_buy_account_missing('hide', true, ''), 'hide never asks for it');

// Dolibarr's account list posts "-1" for its empty entry.
check(auvorechnungsimport_buy_account_clean('-1') === '' && auvorechnungsimport_buy_account_clean(' 606400 ') === '606400', 'the empty marker "-1" is no account');
check(auvorechnungsimport_buy_account_missing('required', true, '-1'), 'a required account that was posted as "-1" is missing');
check(auvorechnungsimport_buy_account_value('show', '-1') === '', 'the empty marker is never stored with the article');

// Value to store.
check(auvorechnungsimport_buy_account_value('show', ' 606400 ') === '606400', 'the entered account is trimmed');
check(auvorechnungsimport_buy_account_value('required', '606400') === '606400', 'required stores it too');
check(auvorechnungsimport_buy_account_value('hide', '606400') === '', 'hide stores nothing, even if a value was posted');
check(strlen(auvorechnungsimport_buy_account_value('show', str_repeat('1', 50))) === 32, 'the value is cut to the database length');

// Reference: only an entry when required (setting, or numbering cannot assign one).
check(auvorechnungsimport_new_product_ref_missing(true, true, ''), 'a required reference must be filled');
check(auvorechnungsimport_new_product_ref_missing(true, true, '  '), 'blanks only count as empty');
check(!auvorechnungsimport_new_product_ref_missing(true, true, 'ART-1'), 'a filled reference is not missing');
check(!auvorechnungsimport_new_product_ref_missing(false, true, ''), 'without the requirement an empty reference is fine (Dolibarr numbers it)');
check(!auvorechnungsimport_new_product_ref_missing(true, false, ''), 'a line that creates no article needs no reference');

// Label: always required for a new article.
check(auvorechnungsimport_new_product_label_missing(true, ''), 'a new article needs a label');
check(auvorechnungsimport_new_product_label_missing(true, '  '), 'blanks only count as empty');
check(!auvorechnungsimport_new_product_label_missing(true, 'Folie gelb'), 'a filled label is not missing');
check(!auvorechnungsimport_new_product_label_missing(false, ''), 'a line that creates no article needs no label');

// Preselected type.
check(auvorechnungsimport_new_product_type_mode('service') === 'service' && auvorechnungsimport_new_product_type_mode('PRODUCT') === 'product' && auvorechnungsimport_new_product_type_mode('') === 'auto' && auvorechnungsimport_new_product_type_mode('x') === 'auto', 'the type modes, anything else is auto');
check(auvorechnungsimport_new_product_default_type('auto', false) === 0 && auvorechnungsimport_new_product_default_type('auto', true) === 1, 'auto: a service for time units, a product otherwise');
check(auvorechnungsimport_new_product_default_type('product', true) === 0, 'product: always a product, even for time units');
check(auvorechnungsimport_new_product_default_type('service', false) === 1, 'service: always a service');

echo "OK: $checks new product checks passed.\n";
