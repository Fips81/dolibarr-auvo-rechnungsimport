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
 * Fixed data model of an import in the REST API and the choice of properties. Standalone, loaded by tests/api-model-tests.php.
 */

/**
 * The properties of the API model, in the order they are shown.
 *
 * @return array<int,string>
 */
function auvorechnungsimport_api_model_properties()
{
	return array(
		'id', 'filename', 'status', 'source', 'date_creation', 'supplier_id', 'supplier_invoice_id',
		'invoice_ref', 'invoice_date', 'due_date', 'currency', 'amount_ht', 'amount_ttc', 'payment_means_hint',
		'supplier', 'lines',
	);
}

/**
 * The properties a list shows when "properties" is not given: one light row per import.
 *
 * @return array<int,string>
 */
function auvorechnungsimport_api_list_default_properties()
{
	return array('id', 'filename', 'status', 'source', 'date_creation', 'supplier_id', 'supplier_invoice_id', 'invoice_ref', 'invoice_date', 'amount_ttc');
}

/**
 * A number from the analysis, or null if there is none.
 *
 * @param mixed $value Value
 * @return float|null
 */
function auvorechnungsimport_api_number($value)
{
	return is_numeric($value) ? (float) $value : null;
}

/**
 * A text from the analysis, or null if it is empty.
 *
 * @param mixed $value Value
 * @return string|null
 */
function auvorechnungsimport_api_text($value)
{
	$value = is_scalar($value) ? trim((string) $value) : '';
	return $value === '' ? null : $value;
}

/**
 * The model of one import: the record data plus the recognized values, in a fixed form.
 *
 * @param array<string,mixed> $record id, filename, status, source, date_creation, supplier_id, supplier_invoice_id
 * @param array<string,mixed> $extracted The analysis result of the import (internal form), empty while it is not analysed
 * @return array<string,mixed>
 */
function auvorechnungsimport_api_model(array $record, array $extracted)
{
	$supplier = isset($extracted['supplier']) && is_array($extracted['supplier']) ? $extracted['supplier'] : array();
	$lines = array();
	foreach ((array) ($extracted['lines'] ?? array()) as $line) {
		if (!is_array($line)) continue;
		$lines[] = array(
			'label' => auvorechnungsimport_api_text($line['label'] ?? ''),
			'qty' => auvorechnungsimport_api_number($line['qty'] ?? null),
			'price' => auvorechnungsimport_api_number($line['price'] ?? null),
			'price_base' => ($line['price_base'] ?? '') === 'TTC' ? 'TTC' : 'HT',
			'vat_rate' => auvorechnungsimport_api_number($line['vat_rate'] ?? null),
			'total' => auvorechnungsimport_api_number($line['total'] ?? null),
		);
	}
	$model = array(
		'id' => (int) ($record['id'] ?? 0),
		'filename' => (string) ($record['filename'] ?? ''),
		'status' => (string) ($record['status'] ?? ''),
		'source' => (string) ($record['source'] ?? ''),
		'date_creation' => $record['date_creation'] ?? null,
		'supplier_id' => $record['supplier_id'] ?? null,
		'supplier_invoice_id' => $record['supplier_invoice_id'] ?? null,
		'invoice_ref' => auvorechnungsimport_api_text($extracted['invoice_ref'] ?? ''),
		'invoice_date' => auvorechnungsimport_api_text($extracted['invoice_date'] ?? ''),
		'due_date' => auvorechnungsimport_api_text($extracted['due_date'] ?? ''),
		'currency' => auvorechnungsimport_api_text($extracted['currency'] ?? ''),
		'amount_ht' => auvorechnungsimport_api_number($extracted['amount_ht'] ?? null),
		'amount_ttc' => auvorechnungsimport_api_number($extracted['amount_ttc'] ?? null),
		'payment_means_hint' => auvorechnungsimport_api_text($extracted['payment_means_hint'] ?? ''),
		'supplier' => array(
			'name' => auvorechnungsimport_api_text($supplier['name'] ?? ($extracted['supplier_name'] ?? '')),
			'vat' => auvorechnungsimport_api_text($supplier['vat'] ?? ($extracted['supplier_vat'] ?? '')),
			'tax_id' => auvorechnungsimport_api_text($supplier['tax_id'] ?? ($extracted['supplier_tax_id'] ?? '')),
			'iban' => auvorechnungsimport_api_text($supplier['iban'] ?? ($extracted['supplier_iban'] ?? ($extracted['iban'] ?? ''))),
			'bic' => auvorechnungsimport_api_text($supplier['bic'] ?? ($extracted['bic'] ?? '')),
		),
		'lines' => $lines,
	);
	return $model;
}

/**
 * Keeps the asked properties of a model, in the order of the model.
 *
 * @param array<string,mixed> $model The full model
 * @param string $properties Comma separated names; empty = $default
 * @param array<int,string> $default Properties for an empty $properties; empty array = all
 * @param array<int,string> $unknown Receives the names that are not properties of the model
 * @return array<string,mixed>
 */
function auvorechnungsimport_api_select(array $model, $properties, array $default, &$unknown)
{
	$unknown = array();
	$asked = array();
	foreach (explode(',', (string) $properties) as $name) {
		$name = trim($name);
		if ($name === '') continue;
		if (!in_array($name, auvorechnungsimport_api_model_properties(), true)) {
			$unknown[] = $name;
			continue;
		}
		$asked[$name] = true;
	}
	$keep = $asked ? array_keys($asked) : ($default ?: auvorechnungsimport_api_model_properties());
	$result = array();
	foreach (auvorechnungsimport_api_model_properties() as $name) {
		if (in_array($name, $keep, true) && array_key_exists($name, $model)) $result[$name] = $model[$name];
	}
	return $result;
}
