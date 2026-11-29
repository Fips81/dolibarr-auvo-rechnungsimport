<?php
/*
 * Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Address helpers without Dolibarr dependency, so the tests can load them.
 */

/**
 * Normalize a country name for comparison: no dots, single spaces, lower case.
 *
 * @param string $name
 * @return string
 */
function auvorechnungsimport_normalize_country_name($name)
{
	$name = str_replace('.', '', (string) $name);
	$name = preg_replace('/\s+/u', ' ', trim($name));
	return function_exists('mb_strtolower') ? mb_strtolower((string) $name, 'UTF-8') : strtolower((string) $name);
}

/**
 * Split a trailing country name off a town, for example "Musterstadt, Deutschland".
 *
 * Only the part after the last comma is considered, and only when it is a known country name
 * (see auvorechnungsimport_known_country_names()). "Frankfurt, Hessen" stays unchanged.
 *
 * @param string $town Town text as read from the document
 * @param array<string,string> $countryNames Normalized country name => ISO code
 * @return array{0:string,1:string} Town without the country, and the ISO code (empty if nothing was split off)
 */
function auvorechnungsimport_split_city_country($town, array $countryNames)
{
	$town = trim((string) $town);
	$pos = strrpos($town, ',');
	if ($pos === false || !$countryNames) {
		return array($town, '');
	}
	$head = trim(substr($town, 0, $pos));
	$tail = trim(substr($town, $pos + 1));
	if ($head === '' || $tail === '') {
		return array($town, '');
	}
	$key = auvorechnungsimport_normalize_country_name($tail);
	if (isset($countryNames[$key])) {
		return array($head, $countryNames[$key]);
	}
	return array($town, '');
}
