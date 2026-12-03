<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

/**
 * Text cleanup for form input and recognized data before it is stored (#26). Standalone (no Dolibarr) so tests can load it.
 */

/**
 * Clean a text: invalid UTF-8 bytes become "?" (preg_* with /u would return null and drop the whole text), control
 * characters are removed, bidi overrides (U+202A-U+202E, U+2066-U+2069) are removed so a text cannot reverse itself
 * in master data or notes, noncharacters (U+FDD0-U+FDEF, U+FFFE/U+FFFF of every plane; not allowed in XML) are
 * removed, and without utf8mb4 characters outside the Basic Multilingual Plane (emoji) are removed, because a
 * database connection with utf8 (utf8mb3, older Dolibarr installations) refuses them.
 *
 * @param mixed $text
 * @param bool $multiline True keeps line breaks (as "\n") and tabs; false turns them into spaces
 * @param bool $keepFourByteChars False drops emoji and other 4-byte characters
 * @return string
 */
function auvorechnungsimport_clean_text($text, $multiline = false, $keepFourByteChars = true)
{
	$text = (string) $text;
	if ($text === '') return '';
	if (function_exists('mb_scrub')) {
		$text = mb_scrub($text, 'UTF-8');
	} elseif (!preg_match('//u', $text)) {
		$text = (string) iconv('UTF-8', 'UTF-8//IGNORE', $text);
	}
	$text = str_replace(array("\r\n", "\r"), "\n", $text);
	if (!$multiline) $text = str_replace(array("\n", "\t"), ' ', $text);
	$controls = $multiline ? '\x{0000}-\x{0008}\x{000B}-\x{001F}' : '\x{0000}-\x{001F}';
	$text = (string) preg_replace('/['.$controls.'\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FDD0}-\x{FDEF}]/u', '', $text);
	// Noncharacters U+FFFE/U+FFFF of every plane (U+FFFE, U+1FFFE, … U+10FFFF): not allowed in XML either.
	$text = (string) preg_replace('/[\x{FFFE}\x{FFFF}]|[\x{10000}-\x{10FFFF}](?<=[\x{1FFFE}\x{1FFFF}\x{2FFFE}\x{2FFFF}\x{3FFFE}\x{3FFFF}\x{4FFFE}\x{4FFFF}\x{5FFFE}\x{5FFFF}\x{6FFFE}\x{6FFFF}\x{7FFFE}\x{7FFFF}\x{8FFFE}\x{8FFFF}\x{9FFFE}\x{9FFFF}\x{AFFFE}\x{AFFFF}\x{BFFFE}\x{BFFFF}\x{CFFFE}\x{CFFFF}\x{DFFFE}\x{DFFFF}\x{EFFFE}\x{EFFFF}\x{FFFFE}\x{FFFFF}\x{10FFFE}\x{10FFFF}])/u', '', $text);
	if (!$keepFourByteChars) $text = (string) preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $text);
	return $text;
}

/**
 * Clean every string in a nested array (keys included), e.g. recognized data before it is stored as JSON.
 *
 * @param mixed $value
 * @param bool $keepFourByteChars
 * @return mixed
 */
function auvorechnungsimport_clean_value($value, $keepFourByteChars = true)
{
	if (is_string($value)) return auvorechnungsimport_clean_text($value, true, $keepFourByteChars);
	if (!is_array($value)) return $value;
	$result = array();
	foreach ($value as $key => $item) {
		if (is_string($key)) $key = auvorechnungsimport_clean_text($key, false, $keepFourByteChars);
		$result[$key] = auvorechnungsimport_clean_value($item, $keepFourByteChars);
	}
	return $result;
}

/**
 * Whether the database connection stores 4-byte UTF-8 characters (utf8mb4).
 *
 * @return bool
 */
function auvorechnungsimport_db_keeps_four_byte_chars()
{
	global $conf;
	return isset($conf->db->character_set) && stripos((string) $conf->db->character_set, 'utf8mb4') === 0;
}

/**
 * Recognized or reviewed data as JSON for the extracted_data column, cleaned first. Without the cleanup, invalid
 * UTF-8 made json_encode() return false (the data was lost) and an emoji made saving fail on a utf8 connection.
 *
 * @param array<mixed> $data
 * @param int $flags Additional json_encode() flags
 * @return string
 */
function auvorechnungsimport_encode_extracted(array $data, $flags = JSON_UNESCAPED_UNICODE)
{
	return (string) json_encode(auvorechnungsimport_clean_value($data, auvorechnungsimport_db_keeps_four_byte_chars()), $flags | JSON_INVALID_UTF8_SUBSTITUTE);
}
