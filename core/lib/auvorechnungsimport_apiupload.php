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
 * Checks of a file sent through the REST API (base64 in JSON). Standalone, loaded by tests/api-upload-tests.php.
 */

/** Largest accepted file, in bytes. */
const AUVORECHNUNGSIMPORT_API_MAX_BYTES = 20971520;

/**
 * The name of an uploaded file: no path, no control characters, only a PDF or XML extension.
 *
 * @param string $filename Name as sent
 * @return string The clean name, or '' if the name or the extension is not acceptable
 */
function auvorechnungsimport_api_clean_filename($filename)
{
	$name = basename(str_replace('\\', '/', (string) $filename));
	$name = preg_replace('/[\x00-\x1f\x7f<>:"|?*]+/u', '', $name);
	$name = trim((string) $name, ". \t");
	if ($name === '' || strlen($name) > 200) return '';
	if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), array('pdf', 'xml'), true)) return '';
	return $name;
}

/**
 * Checks and decodes a file sent through the API.
 *
 * @param string $filename Name as sent
 * @param string $base64 File content, base64
 * @param int $maxBytes Largest accepted size of the decoded file
 * @return array{ok:bool,error:string,name:string,content:string} error is a short code: filename, content, size, type
 */
function auvorechnungsimport_api_check_upload($filename, $base64, $maxBytes = AUVORECHNUNGSIMPORT_API_MAX_BYTES)
{
	$result = array('ok' => false, 'error' => '', 'name' => '', 'content' => '');
	$name = auvorechnungsimport_api_clean_filename($filename);
	if ($name === '') {
		$result['error'] = 'filename';
		return $result;
	}
	$base64 = preg_replace('/\s+/', '', (string) $base64);
	if ($base64 === '' || strlen($base64) > (int) ceil($maxBytes * 4 / 3) + 8) {
		$result['error'] = $base64 === '' ? 'content' : 'size';
		return $result;
	}
	$content = base64_decode($base64, true);
	if ($content === false || $content === '') {
		$result['error'] = 'content';
		return $result;
	}
	if (strlen($content) > $maxBytes) {
		$result['error'] = 'size';
		return $result;
	}
	// The content must match the extension (PDF: %PDF-, XML: a tag).
	$extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
	$head = ltrim(substr($content, 0, 1024), "\xEF\xBB\xBF \t\r\n");
	$isPdf = strpos(substr($content, 0, 1024), '%PDF-') !== false;
	$isXml = isset($head[0]) && $head[0] === '<';
	if (($extension === 'pdf' && !$isPdf) || ($extension === 'xml' && !$isXml)) {
		$result['error'] = 'type';
		return $result;
	}
	return array('ok' => true, 'error' => '', 'name' => $name, 'content' => $content);
}

/**
 * One match of the duplicate check as an entry for the API error: type import (id, ref, supplier_invoice_id),
 * supplier_invoice (id) or document (path).
 *
 * @param array<string,mixed> $match A match of AuvoRechnungsimportFileDuplicateService
 * @return array<string,mixed>
 */
function auvorechnungsimport_api_describe_duplicate(array $match)
{
	if (!empty($match['id'])) {
		return array('type' => 'import', 'id' => (int) $match['id'], 'ref' => (string) $match['ref'], 'supplier_invoice_id' => ((int) $match['fk_facture_fourn']) ?: null);
	}
	if (!empty($match['fk_facture_fourn'])) return array('type' => 'supplier_invoice', 'id' => (int) $match['fk_facture_fourn']);
	return array('type' => 'document', 'path' => trim((string) ($match['filepath'] ?? ''), '/').'/'.($match['filename'] ?? ''));
}

/**
 * Entries of the duplicate error for a caller who may see only his own imports: an own import with id and ref,
 * everything else (other imports, invoices, documents) only as type "other", without any detail.
 *
 * @param array<int,array<string,mixed>> $entries Entries of auvorechnungsimport_api_describe_duplicate()
 * @param array<int,int> $ownImportIds Ids of the imports the caller handed in
 * @return array<int,array<string,mixed>>
 */
function auvorechnungsimport_api_limit_duplicates(array $entries, array $ownImportIds)
{
	$limited = array();
	foreach ($entries as $entry) {
		$own = $entry['type'] === 'import' && in_array((int) $entry['id'], $ownImportIds, true);
		$limited[] = $own ? array('type' => 'import', 'id' => (int) $entry['id'], 'ref' => (string) $entry['ref']) : array('type' => 'other');
	}
	return array_values(array_unique($limited, SORT_REGULAR));
}
