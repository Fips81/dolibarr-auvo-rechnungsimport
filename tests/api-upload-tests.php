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
 * CLI test of the checks for a file sent through the REST API (name, base64, size, type). Needs no Dolibarr.
 * Run: php tests/api-upload-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_apiupload.php';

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

$pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
$xml = "<?xml version=\"1.0\"?>\n<Invoice/>";

// File names.
check(auvorechnungsimport_api_clean_filename('rechnung.pdf') === 'rechnung.pdf', 'a plain name is kept');
check(auvorechnungsimport_api_clean_filename('Rechnung März.PDF') === 'Rechnung März.PDF', 'umlauts and a capital extension are kept');
check(auvorechnungsimport_api_clean_filename('../../etc/passwd.pdf') === 'passwd.pdf', 'a path is cut off (unix)');
check(auvorechnungsimport_api_clean_filename('..\\..\\evil.pdf') === 'evil.pdf', 'a path is cut off (windows)');
check(auvorechnungsimport_api_clean_filename('shell.php') === '', 'a php file is refused');
check(auvorechnungsimport_api_clean_filename('invoice.pdf.php') === '', 'a double extension ending in php is refused');
check(auvorechnungsimport_api_clean_filename('noextension') === '', 'a name without extension is refused');
check(auvorechnungsimport_api_clean_filename('') === '', 'an empty name is refused');
check(auvorechnungsimport_api_clean_filename(".pdf") === '', 'a name of only the extension is refused');
check(auvorechnungsimport_api_clean_filename("a\x00b.pdf") === 'ab.pdf', 'control characters are removed');
check(auvorechnungsimport_api_clean_filename(str_repeat('a', 250).'.pdf') === '', 'a very long name is refused');
check(auvorechnungsimport_api_clean_filename('a<b>|c.xml') === 'abc.xml', 'characters that are not allowed in names are removed');

// Content.
$ok = auvorechnungsimport_api_check_upload('r.pdf', base64_encode($pdf));
check($ok['ok'] && $ok['content'] === $pdf && $ok['name'] === 'r.pdf', 'a valid PDF is accepted and decoded');
$ok = auvorechnungsimport_api_check_upload('r.xml', base64_encode($xml));
check($ok['ok'] && $ok['content'] === $xml, 'a valid XML is accepted');
$ok = auvorechnungsimport_api_check_upload('r.xml', base64_encode("\xEF\xBB\xBF  \n<Invoice/>"));
check($ok['ok'], 'XML after a byte order mark and blanks is accepted');
$ok = auvorechnungsimport_api_check_upload('r.pdf', chunk_split(base64_encode($pdf), 20, "\r\n"));
check($ok['ok'] && $ok['content'] === $pdf, 'base64 with line breaks is accepted');

$bad = auvorechnungsimport_api_check_upload('r.pdf', base64_encode('not a pdf at all'));
check(!$bad['ok'] && $bad['error'] === 'type', 'text with the extension .pdf is refused as the wrong type');
$bad = auvorechnungsimport_api_check_upload('r.xml', base64_encode($pdf));
check(!$bad['ok'] && $bad['error'] === 'type', 'a PDF with the extension .xml is refused as the wrong type');
$bad = auvorechnungsimport_api_check_upload('r.pdf', '!!!not base64!!!');
check(!$bad['ok'] && $bad['error'] === 'content', 'content that is not base64 is refused');
$bad = auvorechnungsimport_api_check_upload('r.pdf', '');
check(!$bad['ok'] && $bad['error'] === 'content', 'empty content is refused');
$bad = auvorechnungsimport_api_check_upload('r.php', base64_encode($pdf));
check(!$bad['ok'] && $bad['error'] === 'filename', 'a bad name is refused before the content is looked at');
$bad = auvorechnungsimport_api_check_upload('r.pdf', base64_encode($pdf.str_repeat('x', 100)), 50);
check(!$bad['ok'] && $bad['error'] === 'size', 'a file over the limit is refused');
$bad = auvorechnungsimport_api_check_upload('r.pdf', str_repeat('QUJD', 1000), 100);
check(!$bad['ok'] && $bad['error'] === 'size', 'a too long base64 string is refused before it is decoded');

// Where an identical file already is (entries of the 409 error).
check(auvorechnungsimport_api_describe_duplicate(array('id' => 7, 'ref' => 'AI-0007', 'fk_facture_fourn' => 0)) === array('type' => 'import', 'id' => 7, 'ref' => 'AI-0007', 'supplier_invoice_id' => null), 'an import is named with id and ref');
check(auvorechnungsimport_api_describe_duplicate(array('id' => 7, 'ref' => 'AI-0007', 'fk_facture_fourn' => 12))['supplier_invoice_id'] === 12, 'an import with an invoice adds its id');
check(auvorechnungsimport_api_describe_duplicate(array('id' => 0, 'ref' => '', 'fk_facture_fourn' => 12, 'filename' => 'a.pdf', 'filepath' => 'x')) === array('type' => 'supplier_invoice', 'id' => 12), 'an ECM file of an invoice is named by the invoice');
check(auvorechnungsimport_api_describe_duplicate(array('id' => 0, 'ref' => '', 'fk_facture_fourn' => 0, 'filename' => 'a.pdf', 'filepath' => '/ecm/x/')) === array('type' => 'document', 'path' => 'ecm/x/a.pdf'), 'a bare ECM file is named by its path');

// For a caller who may see only his own imports: own imports with id and ref, everything else without detail.
$entries = array(
	array('type' => 'import', 'id' => 7, 'ref' => 'AI-0007', 'supplier_invoice_id' => 12),
	array('type' => 'import', 'id' => 8, 'ref' => 'AI-0008', 'supplier_invoice_id' => null),
	array('type' => 'supplier_invoice', 'id' => 12),
	array('type' => 'document', 'path' => 'x/y/rechnung.pdf'),
);
$limited = auvorechnungsimport_api_limit_duplicates($entries, array(7));
check($limited === array(array('type' => 'import', 'id' => 7, 'ref' => 'AI-0007'), array('type' => 'other')), 'own import named with id and ref only; foreign import, invoice and document collapse to one "other"');
check(auvorechnungsimport_api_limit_duplicates($entries, array()) === array(array('type' => 'other')), 'nothing own: only "other"');
check(strpos(json_encode(auvorechnungsimport_api_limit_duplicates($entries, array(7))), 'rechnung.pdf') === false, 'no path or invoice detail leaks');

echo "OK: $checks API upload checks passed.\n";
