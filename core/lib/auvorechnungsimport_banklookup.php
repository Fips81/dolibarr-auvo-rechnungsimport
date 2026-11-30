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
 * Reading of the answer of the optional bank lookup. Standalone, loaded by tests/bank-lookup-tests.php.
 */

/**
 * The bank name and the BIC from the JSON answer; values of a wrong form are dropped.
 *
 * @param string $json Body of the answer
 * @return array{bank_name:string,bic:string}
 */
function auvorechnungsimport_parse_bank_lookup($json)
{
	$result = array('bank_name' => '', 'bic' => '');
	$data = json_decode((string) $json, true);
	$bank = is_array($data['bank_code'] ?? null) ? $data['bank_code'] : array();
	$name = trim((string) ($bank['bank_name'] ?? $bank['description'] ?? ''));
	if ($name !== '' && !preg_match('/[\r\n\x00-\x1F]/', $name)) {
		$result['bank_name'] = mb_substr($name, 0, 128, 'UTF-8');
	}
	$bic = strtoupper(trim((string) ($bank['bic'] ?? '')));
	if (preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $bic)) {
		$result['bic'] = $bic;
	}
	return $result;
}
