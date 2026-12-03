<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Streams the original file (PDF or XML e-invoice) of one import record, or
 * a file embedded in the e-invoice (?att=n), scoped strictly to that
 * record's own stored filepath (never trusts a path from the request).
 */

$res = 0;
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die('main.inc.php not found');
}

require_once __DIR__.'/class/importedinvoice.class.php';
require_once __DIR__.'/core/lib/auvorechnungsimport_settings.php';
require_once __DIR__.'/core/lib/auvorechnungsimport_doctype.php';

if (!isModEnabled('auvorechnungsimport')) {
	accessforbidden();
}

$id = GETPOSTINT('id');
// Readers of the invoice import, or the employee whose expense receipt it is (#29).
if ($id <= 0 || !auvorechnungsimport_user_can_view_import($db, $user, $id)) {
	accessforbidden();
}
$object = new ImportedInvoice($db);
if ($object->fetch($id) <= 0 || empty($object->filepath)) {
	accessforbidden('Not found');
}

$fullpath = realpath(DOL_DATA_ROOT.'/auvorechnungsimport/'.$object->filepath);
$basedir = realpath(DOL_DATA_ROOT.'/auvorechnungsimport');
$basedirPrefix = $basedir !== false ? rtrim($basedir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR : '';
if ($fullpath === false || $basedir === false || strncmp($fullpath, $basedirPrefix, strlen($basedirPrefix)) !== 0 || !is_readable($fullpath)) {
	accessforbidden('Not found');
}

// ?embeddedxml=1 downloads the Factur-X/ZUGFeRD XML stored inside a PDF.
if (GETPOSTINT('embeddedxml') === 1) {
	require_once __DIR__.'/core/lib/auvorechnungsimport.lib.php';
	if (auvorechnungsimport_is_xml_file($fullpath)) accessforbidden('Not an embedded PDF invoice');
	$xml = auvorechnungsimport_pdf_embedded_xml($fullpath);
	if ($xml === null) accessforbidden('No embedded invoice XML');
	$name = pathinfo($object->original_filename, PATHINFO_FILENAME).'.xml';
	$name = dol_sanitizeFileName($name);
	header('Content-Type: application/xml; charset=UTF-8');
	header('Content-Disposition: attachment; filename="'.$name.'"');
	header('X-Content-Type-Options: nosniff');
	header('Content-Length: '.strlen($xml));
	print $xml;
	exit;
}

// ?att=n: file n embedded in the e-invoice (BG-24), decoded on the fly
if (GETPOSTISSET('att')) {
	require_once __DIR__.'/core/lib/auvorechnungsimport.lib.php';
	$inv = auvorechnungsimport_load_einvoice($fullpath);
	$att = $inv['attachments'][GETPOSTINT('att')] ?? null;
	if ($att === null || $att['content'] === '') {
		accessforbidden('Not found');
	}
	$name = dol_sanitizeFileName($att['name'] !== '' ? $att['name'] : 'anlage-'.GETPOSTINT('att'));
	// Only the safe types are shown inline; everything else is downloaded.
	$mime = in_array($att['mime'], array('application/pdf', 'image/png', 'image/jpeg'), true) ? $att['mime'] : 'application/octet-stream';
	header('Content-Type: '.$mime);
	header('Content-Disposition: '.($mime === 'application/octet-stream' ? 'attachment' : 'inline').'; filename="'.$name.'"');
	header('X-Content-Type-Options: nosniff');
	header('Content-Length: '.strlen($att['content']));
	print $att['content'];
	exit;
}

$isXml = strtolower(pathinfo($fullpath, PATHINFO_EXTENSION)) === 'xml';
header('Content-Type: '.($isXml ? 'application/xml' : 'application/pdf'));
header('Content-Disposition: '.($isXml ? 'attachment' : 'inline').'; filename="'.dol_sanitizeFileName($object->original_filename).'"');
header('X-Content-Type-Options: nosniff');
header('Content-Length: '.filesize($fullpath));
readfile($fullpath);
exit;
