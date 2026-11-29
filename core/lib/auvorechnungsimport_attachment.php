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
 * Standalone helper for mail attachment names (no Dolibarr needed, so the CLI tests can load it).
 *
 * Dolibarr's Email Collector hands over the attachment name exactly as the mail carries it. A name with a
 * non-ASCII character (an umlaut) is MIME-encoded then, for example "=?UTF-8?Q?Abl=C3=B6se.pdf?=" or, per
 * RFC 2231, "UTF-8''Abl%C3%B6se.pdf". Such a name has no ".pdf" at its end, so a file type check on the raw name
 * would skip a perfectly good PDF.
 */

/**
 * Readable name of an attachment: decodes RFC 2047 encoded words and an RFC 2231 value; a plain name is returned as is.
 *
 * @param string $name Attachment name as delivered
 * @return string UTF-8 name (the input if nothing could be decoded)
 */
function auvorechnungsimport_decode_attachment_name($name)
{
	$name = trim((string) $name);
	if ($name === '') return '';

	// RFC 2231: charset'language'percent-encoded
	if (preg_match("/^([A-Za-z0-9_.:-]+)'[A-Za-z0-9_-]*'(.+)$/", $name, $reg)) {
		$decoded = rawurldecode($reg[2]);
		$charset = strtoupper($reg[1]);
		if ($charset !== 'UTF-8' && $charset !== 'UTF8' && function_exists('mb_convert_encoding')) {
			$converted = @mb_convert_encoding($decoded, 'UTF-8', $charset);
			if (is_string($converted) && $converted !== '') $decoded = $converted;
		}
		return $decoded !== '' ? $decoded : $name;
	}

	// RFC 2047: =?charset?B|Q?text?=
	if (strpos($name, '=?') !== false) {
		$decoded = false;
		if (function_exists('iconv_mime_decode')) $decoded = @iconv_mime_decode($name, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
		if (($decoded === false || $decoded === '') && function_exists('mb_decode_mimeheader')) $decoded = @mb_decode_mimeheader($name);
		if (is_string($decoded) && $decoded !== '') return $decoded;
	}
	return $name;
}
