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
 * Pure helpers for the file-hash duplicate check (no Dolibarr needed, so the CLI tests can load them).
 *
 * An identical file hash means identical bytes. It is a strong hint for a duplicate, not proof of anything else:
 * the SHA-256 is stored with the import; the MD5 exists only because Dolibarr's ECM index keeps the MD5 of every
 * file it knows (ecm_files.label), so it is used to find candidates there. The candidate is then verified by
 * reading the real file and comparing the SHA-256, so MD5 alone never decides.
 */

/**
 * Hashes of a file's content.
 *
 * @param string $content Raw file content
 * @return array{sha256:string,md5:string}
 */
function auvorechnungsimport_content_hashes($content)
{
	return array('sha256' => hash('sha256', (string) $content), 'md5' => md5((string) $content));
}

/**
 * Hashes of a file on disk, or null when it cannot be read.
 *
 * @param string $path
 * @return array{sha256:string,md5:string}|null
 */
function auvorechnungsimport_file_hashes($path)
{
	if (!is_string($path) || $path === '' || !is_file($path) || !is_readable($path)) return null;
	$sha256 = hash_file('sha256', $path);
	$md5 = md5_file($path);
	if ($sha256 === false || $md5 === false) return null;
	return array('sha256' => $sha256, 'md5' => $md5);
}

/**
 * Whether a string looks like a SHA-256 / MD5 hex digest.
 *
 * @param string $value
 * @param int $length 64 (SHA-256) or 32 (MD5)
 * @return bool
 */
function auvorechnungsimport_is_hex_hash($value, $length)
{
	return is_string($value) && preg_match('/^[a-f0-9]{'.((int) $length).'}$/', $value) === 1;
}

/**
 * Absolute path of an ECM file, only if it really lies inside the Dolibarr data root.
 * The ECM index stores a relative directory and a file name; both come from the database and are not trusted,
 * so a path that leaves the data root (".." or a symbolic link) is rejected.
 *
 * @param string $dataRoot Dolibarr data directory (DOL_DATA_ROOT)
 * @param string $relativeDir ecm_files.filepath
 * @param string $filename ecm_files.filename
 * @return string Real path, or '' if unsafe or missing
 */
function auvorechnungsimport_ecm_safe_path($dataRoot, $relativeDir, $filename)
{
	$root = realpath((string) $dataRoot);
	if ($root === false) return '';
	$path = realpath($root.DIRECTORY_SEPARATOR.trim((string) $relativeDir, '/\\').DIRECTORY_SEPARATOR.(string) $filename);
	$prefix = rtrim($root, '/\\').DIRECTORY_SEPARATOR;
	if ($path === false || strncmp($path, $prefix, strlen($prefix)) !== 0 || !is_file($path) || !is_readable($path)) return '';
	return $path;
}

/**
 * The "duplicate_confirmation" block stored with an import that was recognized as a file duplicate.
 * The same key is used for duplicates confirmed by hand, so the status panel handles both.
 *
 * @param array<string,mixed> $match Result of AuvoRechnungsimportFileDuplicateService::find()
 * @param int $now Timestamp
 * @return array<string,mixed>
 */
function auvorechnungsimport_hash_duplicate_data(array $match, $now)
{
	$data = array('reason' => ($match['source'] ?? '') === 'ecm' ? 'ecm_file' : 'file_hash', 'date' => (int) $now);
	if (!empty($match['id'])) {
		$data['duplicate_of_import_id'] = (int) $match['id'];
		$data['duplicate_of_import_ref'] = (string) ($match['ref'] ?? '');
	}
	if (!empty($match['ecm_id'])) {
		$data['duplicate_of_ecm_id'] = (int) $match['ecm_id'];
		$data['duplicate_of_ecm_filename'] = (string) ($match['filename'] ?? '');
		$data['duplicate_of_ecm_filepath'] = (string) ($match['filepath'] ?? '');
	}
	if (!empty($match['object_type']) && !empty($match['object_id'])) {
		$data['duplicate_of_ecm_object_type'] = (string) $match['object_type'];
		$data['duplicate_of_ecm_object_id'] = (int) $match['object_id'];
	}
	if (!empty($match['fk_facture_fourn'])) $data['duplicate_of_supplier_invoice_id'] = (int) $match['fk_facture_fourn'];
	return $data;
}

/**
 * Which original to name when a file matches several: lower is better. One tied to a supplier invoice first (0), then an
 * ECM file attached to any document (1), then an earlier import (2), then a bare ECM file (3). Equal ranks keep their order.
 *
 * @param array<string,mixed> $match An import match or an ECM match
 * @return int
 */
function auvorechnungsimport_duplicate_rank(array $match)
{
	if (!empty($match['fk_facture_fourn'])) return 0;
	if ((string) ($match['source'] ?? '') === 'ecm') return !empty($match['object_type']) ? 1 : 3;
	return 2;
}

/**
 * Directory of a file relative to the data root, the way the ECM index stores it (no leading or trailing slash).
 *
 * @param string $dataRoot Dolibarr data directory (DOL_DATA_ROOT)
 * @param string $dir Absolute directory of the file
 * @return string
 */
function auvorechnungsimport_ecm_relative_dir($dataRoot, $dir)
{
	$dataRoot = rtrim(str_replace('\\', '/', (string) $dataRoot), '/');
	$dir = str_replace('\\', '/', (string) $dir);
	if ($dataRoot !== '' && strpos($dir, $dataRoot.'/') === 0) $dir = substr($dir, strlen($dataRoot));
	return trim($dir, '/');
}

/**
 * Where Dolibarr's document download (document.php) serves an ECM file: its modulepart and the file path relative to the
 * module's document folder. Only Dolibarr's standard document folders are known; anything else (or a path with "..")
 * gives null. document.php checks the user's rights itself.
 *
 * @param string $filepath ecm_files.filepath (relative to the data directory)
 * @param string $filename ecm_files.filename
 * @return array{modulepart:string,file:string}|null
 */
function auvorechnungsimport_ecm_download_target($filepath, $filename)
{
	$filepath = trim(str_replace('\\', '/', (string) $filepath), '/');
	$filename = (string) $filename;
	if ($filename === '' || strpos($filename, '/') !== false || strpos($filepath.'/'.$filename, '..') !== false) return null;
	// Longest prefix first, so fournisseur/facture/ wins over facture/.
	$folders = array(
		'fournisseur/facture/' => 'facture_fournisseur',
		'fournisseur/commande/' => 'commande_fournisseur',
		'facture/' => 'facture',
		'commande/' => 'commande',
		'propale/' => 'propale',
		'ecm/' => 'ecm',
	);
	foreach ($folders as $prefix => $modulepart) {
		if (strpos($filepath.'/', $prefix) !== 0) continue;
		$rest = trim(substr($filepath.'/', strlen($prefix)), '/');
		return array('modulepart' => $modulepart, 'file' => ($rest !== '' ? $rest.'/' : '').$filename);
	}
	return null;
}

/**
 * Identity of a match, to tell whether two matches are the same file: "import:<id>" or "ecm:<id>", '' if neither.
 *
 * @param array<string,mixed> $match
 * @return string
 */
function auvorechnungsimport_duplicate_key(array $match)
{
	if (!empty($match['id'])) return 'import:'.(int) $match['id'];
	if (!empty($match['ecm_id'])) return 'ecm:'.(int) $match['ecm_id'];
	return '';
}

/**
 * The value to store for a status list. Dolibarr deletes a constant saved as an empty string, so the default would
 * come back on the next read; an empty selection is stored as "none" instead, which no status matches.
 *
 * @param array<int,int> $statuses Cleaned statuses (auvorechnungsimport_parse_status_list())
 * @return string "8,9" or "none"
 */
function auvorechnungsimport_status_list_setting_value(array $statuses)
{
	return $statuses ? implode(',', $statuses) : 'none';
}

/**
 * A list of status values from a setting ("8,9" or an array): whole numbers that are valid statuses, each once, in the order given.
 *
 * @param string|array<int,mixed> $list Setting value, comma separated, or an array
 * @param array<int,int> $validStatuses The status values that exist
 * @return array<int,int>
 */
function auvorechnungsimport_parse_status_list($list, array $validStatuses)
{
	$parts = is_array($list) ? $list : explode(',', (string) $list);
	$result = array();
	foreach ($parts as $part) {
		$part = trim((string) $part);
		if ($part === '' || !preg_match('/^\d+$/', $part)) continue;
		$status = (int) $part;
		if (in_array($status, $validStatuses, true) && !in_array($status, $result, true)) $result[] = $status;
	}
	return $result;
}
