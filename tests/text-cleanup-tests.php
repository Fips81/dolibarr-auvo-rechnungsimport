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
 * CLI test of the text cleanup for form input and recognized data (#26). Run: php tests/text-cleanup-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_text.php';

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

$party = "\u{1F973}";

// Single-line (form fields)
check(auvorechnungsimport_clean_text('Schrauben M8') === 'Schrauben M8', 'plain text unchanged');
check(auvorechnungsimport_clean_text("Zeile 1\r\nZeile 2\tEnde") === 'Zeile 1 Zeile 2 Ende', 'line breaks and tabs become spaces');
check(auvorechnungsimport_clean_text("A\x00B\x07C\x7FD\u{0085}E") === 'ABCDE', 'control characters removed');
check(auvorechnungsimport_clean_text("abc\u{202E}fed\u{202C} \u{2066}x\u{2069}") === 'abcfed x', 'bidi overrides removed');
check(auvorechnungsimport_clean_text("A\x0BB\x0CC\x1AD\x1BE") === 'ABCDE', 'VT, FF, SUB and ESC removed');
check(auvorechnungsimport_clean_text("a\u{FFFE}b\u{FFFF}c\u{FDD0}d\u{FDEF}e\u{1FFFE}f\u{10FFFF}g") === 'abcdefg', 'noncharacters removed');
check(auvorechnungsimport_clean_text("\u{FFFD}\u{FDCF}\u{FDF0}\u{1FFFD}") === "\u{FFFD}\u{FDCF}\u{FDF0}\u{1FFFD}", 'neighbours of noncharacters kept');
check(auvorechnungsimport_clean_text("x\xED\xA0\x80y") === 'x???y' || auvorechnungsimport_clean_text("x\xED\xA0\x80y") === 'x?y', 'UTF-8 encoded surrogate is invalid and replaced');
check(auvorechnungsimport_clean_text("Gr\xFC\xDFe aus K\xF6ln") === 'Gr??e aus K?ln', 'invalid UTF-8 bytes become ?, the text is kept');
check(auvorechnungsimport_clean_text('Müller & Söhne GmbH – Köln') === 'Müller & Söhne GmbH – Köln', 'umlauts, dash and ampersand kept');
check(auvorechnungsimport_clean_text('Party '.$party, false, true) === 'Party '.$party, 'emoji kept with utf8mb4');
check(auvorechnungsimport_clean_text('Party '.$party, false, false) === 'Party ', 'emoji removed without utf8mb4');
check(auvorechnungsimport_clean_text('€ ½ 中文', false, false) === '€ ½ 中文', 'BMP characters kept without utf8mb4');
check(auvorechnungsimport_clean_text(null) === '' && auvorechnungsimport_clean_text(12.5) === '12.5', 'null and numbers');

// Multi-line (recognized data)
check(auvorechnungsimport_clean_text("Zeile 1\r\nZeile 2\rZeile 3\tx", true) === "Zeile 1\nZeile 2\nZeile 3\tx", 'multi-line keeps line breaks (normalized) and tabs');
check(auvorechnungsimport_clean_text("a\x00b\x0Bc\x0Cd\u{202E}", true) === 'abcd', 'multi-line still removes other control characters and bidi');

// Nested data
$data = array(
	'supplier_name' => "ACME\u{202E} GmbH ".$party,
	'amount_ttc' => 119.0,
	'lines_check' => null,
	'small_business' => false,
	'lines' => array(array('label' => "Pos\x001", 'qty' => 2)),
	'raw_text' => "Rechnung\nNr. 1\xFF",
);
$cleaned = auvorechnungsimport_clean_value($data, false);
check($cleaned['supplier_name'] === 'ACME GmbH ', 'nested: bidi and emoji removed');
check($cleaned['amount_ttc'] === 119.0 && $cleaned['lines_check'] === null && $cleaned['small_business'] === false, 'nested: non-strings untouched');
check($cleaned['lines'][0]['label'] === 'Pos1' && $cleaned['lines'][0]['qty'] === 2, 'nested: lists cleaned');
check($cleaned['raw_text'] === "Rechnung\nNr. 1?", 'nested: line breaks kept, invalid byte replaced');

// JSON for extracted_data
$conf = new stdClass();
$conf->db = new stdClass();
$conf->db->character_set = 'utf8';
check(!auvorechnungsimport_db_keeps_four_byte_chars(), 'utf8 connection detected');
$json = auvorechnungsimport_encode_extracted(array('label' => "Bad\xFF ".$party));
check($json !== '' && json_decode($json, true) === array('label' => 'Bad? '), 'invalid UTF-8 no longer makes json_encode fail, emoji removed on utf8');
$conf->db->character_set = 'utf8mb4';
check(auvorechnungsimport_db_keeps_four_byte_chars(), 'utf8mb4 connection detected');
check(json_decode(auvorechnungsimport_encode_extracted(array('label' => $party)), true) === array('label' => $party), 'emoji kept on utf8mb4');
check(strpos(auvorechnungsimport_encode_extracted(array('path' => 'a/b')), 'a\/b') !== false, 'default flags escape slashes like before');
check(strpos(auvorechnungsimport_encode_extracted(array('path' => 'a/b'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'a/b') !== false, 'flags are passed through');

echo "OK: ".$checks." checks\n";
