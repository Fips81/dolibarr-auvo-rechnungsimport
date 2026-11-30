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
 * CLI test of the reading of the bank lookup answer (bank name and BIC). Needs no Dolibarr and makes no request.
 * Run: php tests/bank-lookup-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_banklookup.php';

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

// The answer of the service for the example bank code 37040044.
$answer = '{"bank_code":{"code":"37040044","property":"1","description":"Commerzbank","postal_code":"50447","city":"Köln","bank_name":"Commerzbank Köln","pan":"24370","bic":"COBADEFFXXX","mark_of_conformity":"13"}}';
check(auvorechnungsimport_parse_bank_lookup($answer) === array('bank_name' => 'Commerzbank Köln', 'bic' => 'COBADEFFXXX'), 'name and BIC are read');

check(auvorechnungsimport_parse_bank_lookup('{"bank_code":{"description":"Beispielbank","bic":"cobadeffxxx"}}') === array('bank_name' => 'Beispielbank', 'bic' => 'COBADEFFXXX'), 'the description is the name if there is no bank name; the BIC is put in capitals');
check(auvorechnungsimport_parse_bank_lookup('{"bank_code":{"bank_name":"Kurzbank","bic":"GENODEF1ABC"}}')['bic'] === 'GENODEF1ABC', 'an 11 character BIC is accepted');
check(auvorechnungsimport_parse_bank_lookup('{"bank_code":{"bank_name":"Kurzbank","bic":"GENODEF1"}}')['bic'] === 'GENODEF1', 'an 8 character BIC is accepted');
check(auvorechnungsimport_parse_bank_lookup('{"bank_code":{"bank_name":"X","bic":"not a bic"}}')['bic'] === '', 'a BIC of a wrong form is dropped');
check(auvorechnungsimport_parse_bank_lookup('{"bank_code":{"bank_name":"X","bic":"COBADEFFXXXX"}}')['bic'] === '', 'a BIC with 12 characters is dropped');
check(auvorechnungsimport_parse_bank_lookup('{"bank_code":{"bank_name":"A\nB","bic":"COBADEFFXXX"}}') === array('bank_name' => '', 'bic' => 'COBADEFFXXX'), 'a name with a line break is dropped, the BIC stays');
check(auvorechnungsimport_parse_bank_lookup('{"bank_code":{"bank_name":"'.str_repeat('ä', 200).'"}}')['bank_name'] === str_repeat('ä', 128), 'a long name is cut to 128 characters, not in the middle of a character');
check(auvorechnungsimport_parse_bank_lookup('not json') === array('bank_name' => '', 'bic' => ''), 'an answer that is not JSON gives nothing');
check(auvorechnungsimport_parse_bank_lookup('{"other":1}') === array('bank_name' => '', 'bic' => ''), 'an answer without bank_code gives nothing');
check(auvorechnungsimport_parse_bank_lookup('{"bank_code":"x"}') === array('bank_name' => '', 'bic' => ''), 'a bank_code that is not an object gives nothing');

echo "OK: $checks bank lookup checks passed.\n";
