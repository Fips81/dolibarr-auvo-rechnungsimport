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
 * CLI test of the supplier name match guard (#24): a supplier found only by its name is not used when its VAT ID or
 * tax number differs from the invoice. The database lookup itself needs Dolibarr. Run: php tests/supplier-match-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_suppliermatch.php';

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
		fwrite(STDERR, "FAIL: ".$message."\n");
		exit(1);
	}
}

// Case of #24: same name, different VAT ID and tax number
check(auvorechnungsimport_name_match_conflicts('DE021053542', '85/902/62380', 'DE538040679', '35/151/74807'), 'different VAT ID and tax number conflict');
check(auvorechnungsimport_name_match_conflicts('DE021053542', '', 'DE538040679', ''), 'different VAT ID alone conflicts');
check(auvorechnungsimport_name_match_conflicts('', '85/902/62380', '', '35/151/74807'), 'different tax number alone conflicts');
check(auvorechnungsimport_name_match_conflicts('DE021053542', '85/902/62380', 'DE021053542', '35/151/74807'), 'same VAT ID but different tax number conflicts');

// No conflict
check(!auvorechnungsimport_name_match_conflicts('DE021053542', '', 'de 021 053 542', ''), 'same VAT ID in another spelling');
check(!auvorechnungsimport_name_match_conflicts('', '85/902/62380', '', '8590262380'), 'same tax number in another spelling');
check(!auvorechnungsimport_name_match_conflicts('DE021053542', '85/902/62380', '', ''), 'supplier without identifiers keeps the name match');
check(!auvorechnungsimport_name_match_conflicts('', '', 'DE538040679', '35/151/74807'), 'invoice without identifiers keeps the name match');
check(!auvorechnungsimport_name_match_conflicts('DE021053542', '', '', '35/151/74807'), 'VAT ID on one side, tax number on the other: no comparison');
check(!auvorechnungsimport_name_match_conflicts('', '123', '', '35/151/74807'), 'short tax number is not compared');
check(!auvorechnungsimport_name_match_conflicts(null, null, null, null), 'nulls');

echo "OK: ".$checks." supplier match checks passed.\n";
