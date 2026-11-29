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
 * CLI test of the German tax-ID rule (§ 14 Abs. 4 Nr. 2 UStG, § 33 UStDV small-amount limit).
 * Needs no Dolibarr: php tests/tax-id-check-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_amounts.php';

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

check(auvorechnungsimport_german_tax_id_missing('DE', '', '', 250.01), 'above the limit without any identifier is reported');
check(!auvorechnungsimport_german_tax_id_missing('DE', '', '', 250.0), 'exactly 250 EUR is a small-amount invoice');
check(!auvorechnungsimport_german_tax_id_missing('DE', '', '', 80.0), 'small-amount invoice needs no identifier');
check(auvorechnungsimport_german_tax_id_missing('de', ' ', ' ', -1000.0), 'country is case-insensitive, whitespace counts as empty, sign is ignored');
check(!auvorechnungsimport_german_tax_id_missing('DE', 'DE123456789', '', 5000.0), 'a VAT ID is enough');
check(!auvorechnungsimport_german_tax_id_missing('DE', '', '12/345/67890', 5000.0), 'a tax number is enough');
check(!auvorechnungsimport_german_tax_id_missing('AT', '', '', 5000.0), 'other countries are never reported');
check(!auvorechnungsimport_german_tax_id_missing('', '', '', 5000.0), 'unknown country is never reported');
check(auvorechnungsimport_german_tax_id_missing('DE', '', '', null), 'unknown amount counts as above the limit');
check(auvorechnungsimport_german_tax_id_missing('DE', '', '', 80.0, true), 'strict mode reports small amounts too');
check(!auvorechnungsimport_german_tax_id_missing('DE', 'DE123456789', '', 80.0, true), 'strict mode accepts an identifier');
check(!auvorechnungsimport_german_tax_id_missing('FR', '', '', 80.0, true), 'strict mode never reports other countries');

echo "OK: $checks tax-ID check passed.\n";
