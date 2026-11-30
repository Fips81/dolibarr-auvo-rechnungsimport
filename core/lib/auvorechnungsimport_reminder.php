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
 * Pure helpers of the reminder digest (no Dolibarr needed, so the CLI tests can load them).
 *
 * The digest is one mail listing imports that still wait for someone. Each import is mentioned again after a growing
 * interval: the configured period, then twice that, then four times, and so on (at most 2^8 times), so a forgotten
 * import does not fill the mailbox.
 */

/**
 * The addresses in a setting value: separated by comma, semicolon, blank or line break; invalid ones are dropped,
 * each address is kept once (case-insensitive).
 *
 * @param string $text Setting value
 * @param callable|null $isValid Validator for one address; defaults to PHP's filter
 * @return array<int,string>
 */
function auvorechnungsimport_reminder_parse_recipients($text, $isValid = null)
{
	if ($isValid === null) {
		$isValid = function ($address) { return filter_var($address, FILTER_VALIDATE_EMAIL) !== false; };
	}
	$result = array();
	$seen = array();
	foreach (preg_split('/[\s,;]+/', (string) $text, -1, PREG_SPLIT_NO_EMPTY) as $address) {
		$key = strtolower($address);
		if (isset($seen[$key]) || !$isValid($address)) continue;
		$seen[$key] = true;
		$result[] = $address;
	}
	return $result;
}

/**
 * Seconds to wait before an import is mentioned again: period * 2^(number of reminders already sent), the factor
 * capped at 2^8.
 *
 * @param int $periodDays Configured period in days (at least 1)
 * @param int $sentCount Reminders already sent for this import
 * @return int
 */
function auvorechnungsimport_reminder_interval($periodDays, $sentCount)
{
	return max(1, (int) $periodDays) * 86400 * (2 ** min(max(0, (int) $sentCount), 8));
}

/**
 * Whether an import is due for a (further) reminder.
 *
 * @param int $now Now (timestamp)
 * @param int|null $createdTs When the import arrived
 * @param int|null $lastReminderTs When it was last mentioned, null if never
 * @param int $sentCount Reminders already sent
 * @param int $periodDays Configured period in days
 * @return bool
 */
function auvorechnungsimport_reminder_is_due($now, $createdTs, $lastReminderTs, $sentCount, $periodDays)
{
	$base = $lastReminderTs !== null && $lastReminderTs > 0 ? $lastReminderTs : $createdTs;
	if ($base === null || $base <= 0) return false;
	return ((int) $now - (int) $base) >= auvorechnungsimport_reminder_interval($periodDays, $sentCount);
}

/**
 * Whole days between two timestamps (for "waiting for 3 days"), never negative.
 *
 * @param int $now
 * @param int $since
 * @return int
 */
function auvorechnungsimport_reminder_age_days($now, $since)
{
	return max(0, (int) floor(((int) $now - (int) $since) / 86400));
}
