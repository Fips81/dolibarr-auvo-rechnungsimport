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
 * Reading of the answer of the optional bank lookup (SEPA Toolbox, one bank code). Standalone (no Dolibarr),
 * so tests/bank-lookup-tests.php can load it.
 */

/**
 * The bank name and the BIC from the JSON answer of the lookup. Values with control characters or of a wrong form
 * are dropped, so nothing odd reaches the review form.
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
