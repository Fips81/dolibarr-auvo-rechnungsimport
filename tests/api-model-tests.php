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
 * CLI test of the fixed API model and the choice of properties. Needs no Dolibarr.
 * Run: php tests/api-model-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_apimodel.php';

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

$record = array('id' => 17, 'filename' => 'r.pdf', 'status' => 'needs_review', 'source' => 'upload', 'date_creation' => '2026-11-30T02:37:04', 'supplier_id' => 414, 'supplier_invoice_id' => null);
// Internal form of the analysis, with review state that must not leak into the model.
$extracted = array(
	'invoice_ref' => 'RE-1', 'invoice_date' => '2026-05-29', 'due_date' => '', 'currency' => 'EUR',
	'amount_ht' => 100, 'amount_ttc' => '119', 'payment_means_hint' => 'debit',
	'supplier' => array('name' => 'Muster GmbH', 'vat' => 'DE123456789', 'tax_id' => '', 'iban' => 'DE02120300000000202051', 'bic' => 'BYLADEM1001', 'account_name' => 'x', 'code' => '34018046'),
	'supplier_actions' => array('name' => 'skip'),
	'bank_field_actions' => array('iban' => 'skip'),
	'lines' => array(
		array('label' => 'Toner', 'qty' => 2, 'price' => 50, 'price_base' => 'HT', 'vat_rate' => 19, 'total' => 100, 'mode' => 'book', 'create_product' => true, 'new_product_account' => '64301', 'fk_product' => 0),
		array('label' => 'Porto', 'qty' => '1', 'price' => 5, 'price_base' => 'TTC', 'vat_rate' => 7, 'total' => 5, 'mode' => 'skip'),
	),
);

$model = auvorechnungsimport_api_model($record, $extracted);
check(array_keys($model) === auvorechnungsimport_api_model_properties(), 'the model has exactly the published properties, in order');
check($model['invoice_ref'] === 'RE-1' && $model['amount_ttc'] === 119.0 && $model['amount_ht'] === 100.0, 'values and numbers (also numeric strings) are read');
check($model['due_date'] === null, 'an empty text is null');
check($model['supplier'] === array('name' => 'Muster GmbH', 'vat' => 'DE123456789', 'tax_id' => null, 'iban' => 'DE02120300000000202051', 'bic' => 'BYLADEM1001'), 'the supplier shows only name, VAT ID, tax number and bank details');
check(count($model['lines']) === 2 && array_keys($model['lines'][0]) === array('label', 'qty', 'price', 'price_base', 'vat_rate', 'total'), 'a line shows only its six published fields');
check($model['lines'][1]['price_base'] === 'TTC' && $model['lines'][0]['price_base'] === 'HT' && $model['lines'][1]['qty'] === 1.0, 'the price base and the quantity are kept');
check(strpos(json_encode($model), 'create_product') === false && strpos(json_encode($model), 'supplier_actions') === false && strpos(json_encode($model), '64301') === false, 'internal review state does not appear');

// Not analysed yet.
$empty = auvorechnungsimport_api_model(array('id' => 3, 'filename' => 'a.pdf', 'status' => 'queued', 'source' => 'upload'), array());
check($empty['invoice_ref'] === null && $empty['amount_ttc'] === null && $empty['lines'] === array() && $empty['supplier']['name'] === null, 'a queued import has empty values and no lines');
$legacy = auvorechnungsimport_api_model($record, array('supplier_name' => 'Alt GmbH', 'supplier_vat' => 'DE1', 'iban' => 'DE99'));
check($legacy['supplier']['name'] === 'Alt GmbH' && $legacy['supplier']['vat'] === 'DE1' && $legacy['supplier']['iban'] === 'DE99', 'without the supplier block the flat fields are used');

// Choice of properties.
$unknown = array();
$all = auvorechnungsimport_api_select($model, '', array(), $unknown);
check($all === $model && $unknown === array(), 'no choice and no default: the whole model');
$pick = auvorechnungsimport_api_select($model, ' amount_ttc , invoice_ref', array(), $unknown);
check(array_keys($pick) === array('invoice_ref', 'amount_ttc'), 'asked properties come in the order of the model, blanks are ignored');
$pick = auvorechnungsimport_api_select($model, 'invoice_ref,nonsense,lines,foo', array(), $unknown);
check(array_keys($pick) === array('invoice_ref', 'lines') && $unknown === array('nonsense', 'foo'), 'unknown names are reported, known ones are kept');
$light = auvorechnungsimport_api_select($model, '', auvorechnungsimport_api_list_default_properties(), $unknown);
check(array_keys($light) === auvorechnungsimport_api_list_default_properties() && !isset($light['lines']) && !isset($light['supplier']), 'the list default is light: no supplier, no lines');
$pick = auvorechnungsimport_api_select($model, 'lines', auvorechnungsimport_api_list_default_properties(), $unknown);
check(array_keys($pick) === array('lines'), 'a choice replaces the default');
$pick = auvorechnungsimport_api_select($model, 'foo', array(), $unknown);
check($pick === array() || count($pick) === count($model), 'only unknown names: caller decides (the API answers 400)');
check($unknown === array('foo'), 'the unknown name is reported');

echo "OK: $checks API model checks passed.\n";
