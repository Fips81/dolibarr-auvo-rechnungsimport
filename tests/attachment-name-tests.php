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
 * CLI test of the mail attachment name decoding. Needs no Dolibarr: php tests/attachment-name-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_attachment.php';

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

$ext = function ($name) { return strtolower(pathinfo($name, PATHINFO_EXTENSION)); };

check(auvorechnungsimport_decode_attachment_name('rechnung.pdf') === 'rechnung.pdf', 'a plain name is unchanged');
check(auvorechnungsimport_decode_attachment_name('  rechnung.pdf ') === 'rechnung.pdf', 'surrounding blanks are trimmed');
check(auvorechnungsimport_decode_attachment_name('') === '', 'an empty name stays empty');

$q = '=?UTF-8?Q?Abl=C3=B6se_Mico_Wind.pdf?=';
check($ext($q) !== 'pdf', 'the raw encoded name hides the extension (the bug)');
check(auvorechnungsimport_decode_attachment_name($q) === "Abl\u{00F6}se Mico Wind.pdf", 'quoted-printable encoded word is decoded');
check($ext(auvorechnungsimport_decode_attachment_name($q)) === 'pdf', 'the decoded name has the extension');

$b = '=?UTF-8?B?'.base64_encode("Abl\u{00F6}se Mico Wind.pdf").'?=';
check(auvorechnungsimport_decode_attachment_name($b) === "Abl\u{00F6}se Mico Wind.pdf", 'base64 encoded word is decoded');

$latin = '=?ISO-8859-1?Q?Abl=F6se.pdf?=';
check(auvorechnungsimport_decode_attachment_name($latin) === "Abl\u{00F6}se.pdf", 'a Latin-1 encoded word is converted to UTF-8');

$split = '=?UTF-8?Q?Abl=C3=B6se?= =?UTF-8?Q?_Mico.pdf?=';
check($ext(auvorechnungsimport_decode_attachment_name($split)) === 'pdf', 'several encoded words are joined');

check(auvorechnungsimport_decode_attachment_name("UTF-8''Abl%C3%B6se%20Mico%20Wind.pdf") === "Abl\u{00F6}se Mico Wind.pdf", 'RFC 2231 value is decoded');
check(auvorechnungsimport_decode_attachment_name("iso-8859-1'de'Abl%F6se.pdf") === "Abl\u{00F6}se.pdf", 'RFC 2231 with another charset and a language');
check(auvorechnungsimport_decode_attachment_name('Rechnung =?Q?x') !== '', 'a broken encoded word does not produce an empty name');

echo "OK: $checks attachment name checks passed.\n";
