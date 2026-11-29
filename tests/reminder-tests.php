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
 * CLI test of the reminder digest helpers (recipients, intervals). Needs no Dolibarr: php tests/reminder-tests.php
 */

require_once __DIR__.'/../core/lib/auvorechnungsimport_reminder.php';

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

// Recipients.
check(auvorechnungsimport_reminder_parse_recipients('a@example.org') === array('a@example.org'), 'one address');
check(auvorechnungsimport_reminder_parse_recipients("a@example.org, b@example.org;c@example.org\nd@example.org") === array('a@example.org', 'b@example.org', 'c@example.org', 'd@example.org'), 'comma, semicolon and line break separate addresses');
check(auvorechnungsimport_reminder_parse_recipients('a@example.org, A@Example.org, a@example.org') === array('a@example.org'), 'an address is kept once, case-insensitively');
check(auvorechnungsimport_reminder_parse_recipients('not-an-address, b@example.org, @x, y@') === array('b@example.org'), 'invalid addresses are dropped');
check(auvorechnungsimport_reminder_parse_recipients('') === array() && auvorechnungsimport_reminder_parse_recipients(' ,; ') === array(), 'nothing configured means no recipient');
check(auvorechnungsimport_reminder_parse_recipients('x@example.org, y@example.org', function ($a) { return $a === 'y@example.org'; }) === array('y@example.org'), 'a custom validator decides');

// Intervals: period, then twice, four times ...
check(auvorechnungsimport_reminder_interval(2, 0) === 2 * 86400, 'first reminder after the period');
check(auvorechnungsimport_reminder_interval(2, 1) === 4 * 86400, 'second after twice the period');
check(auvorechnungsimport_reminder_interval(2, 3) === 16 * 86400, 'the interval doubles each time');
check(auvorechnungsimport_reminder_interval(1, 8) === 256 * 86400 && auvorechnungsimport_reminder_interval(1, 50) === 256 * 86400, 'the factor is capped at 2^8');
check(auvorechnungsimport_reminder_interval(0, 0) === 86400 && auvorechnungsimport_reminder_interval(-3, -1) === 86400, 'a period below 1 day counts as 1 day, a negative count as 0');

// Due or not.
$day = 86400;
$t0 = 1700000000;
check(!auvorechnungsimport_reminder_is_due($t0 + 2 * $day - 1, $t0, null, 0, 2), 'not due just before the period');
check(auvorechnungsimport_reminder_is_due($t0 + 2 * $day, $t0, null, 0, 2), 'due when the period has passed since the import arrived');
check(!auvorechnungsimport_reminder_is_due($t0 + 5 * $day, $t0, $t0 + 3 * $day, 1, 2), 'after a reminder the longer interval counts from that reminder');
check(auvorechnungsimport_reminder_is_due($t0 + 7 * $day, $t0, $t0 + 3 * $day, 1, 2), 'due again after twice the period since the last reminder');
check(!auvorechnungsimport_reminder_is_due($t0 + 100 * $day, null, null, 0, 2), 'an import without a date is never due');
check(auvorechnungsimport_reminder_is_due($t0 + 2 * $day, $t0, 0, 0, 2), 'a last-reminder value of 0 means never reminded');

// Age.
check(auvorechnungsimport_reminder_age_days($t0 + 3 * $day + 100, $t0) === 3, 'age in whole days');
check(auvorechnungsimport_reminder_age_days($t0, $t0 + $day) === 0, 'age is never negative');

// Message building: the service needs a few Dolibarr names; small stubs stand in for them.
class ImportedInvoice
{
	const STATUS_NEEDS_REVIEW = 1;
	const STATUS_MATCHED = 3;
	const STATUS_QUEUED = 4;
	const STATUS_SPAM_REVIEW = 5;
	const STATUS_ERROR = 9;
}
/**
 * Stub: Dolibarr escapes for HTML output.
 *
 * @param string $value
 * @return string
 */
function dol_escape_htmltag($value)
{
	return htmlspecialchars((string) $value, ENT_QUOTES);
}
/**
 * Stub: absolute URL of a module page.
 *
 * @param string $path
 * @param int $type
 * @return string
 */
function dol_buildpath($path, $type = 0)
{
	return 'https://erp.example.org/custom'.$path;
}
/** Stub of the translator: returns the key, with the first parameter appended so it can be checked. */
class StubLangs
{
	/**
	 * @param string $file
	 * @return void
	 */
	public function load($file)
	{
	}
	/**
	 * @param string $key
	 * @param string|int $a
	 * @return string
	 */
	public function transnoentities($key, $a = '')
	{
		return $key.($a !== '' ? '['.$a.']' : '');
	}
}
require_once __DIR__.'/../class/service/reminderdigest.service.php';

$langs = new StubLangs();
$now = 1700000000;
$rows = array(
	array('id' => 7, 'ref' => '(PROV7)', 'status' => 1, 'filename' => '<script>alert(1)</script>.pdf', 'source' => 'manual', 'created' => $now - 3 * 86400 - 50, 'count' => 0, 'last' => null),
	array('id' => 9, 'ref' => '(PROV9)', 'status' => 9, 'filename' => 'b.pdf', 'source' => 'emailcollector', 'created' => $now - 86400, 'count' => 1, 'last' => $now - 3600),
);
$message = AuvoRechnungsimportReminderService::buildMessage($langs, $rows, $now, false);
check($message['subject'] === 'AuvoRechnungsimportReminderSubject[2]', 'the subject carries the number of imports');
check(strpos($message['html'], '<script>') === false && strpos($message['html'], '&lt;script&gt;') !== false, 'a file name is escaped in the mail');
check(strpos($message['html'], 'href="https://erp.example.org/custom/auvorechnungsimport/auvorechnungsimport_card.php?id=7"') !== false, 'every import links to its card');
check(strpos($message['html'], 'AuvoRechnungsimportReminderDays[3]') !== false && strpos($message['html'], 'AuvoRechnungsimportReminderDays[1]') !== false, 'the waiting time is shown in whole days');
check(strpos($message['html'], 'AuvoRechnungsimportStatusNeedsReview') !== false && strpos($message['html'], 'AuvoRechnungsimportStatusError') !== false, 'the status of each import is named');
check(strpos($message['html'], 'AuvoRechnungsimportReminderFooterTest') === false, 'a real mail has the normal footer');

$test = AuvoRechnungsimportReminderService::buildMessage($langs, array(), $now, true);
check(strpos($test['subject'], 'AuvoRechnungsimportReminderTestPrefix') === 0, 'a test mail is marked in the subject');
check(strpos($test['html'], 'AuvoRechnungsimportReminderIntroNone') !== false && strpos($test['html'], '<table') === false, 'a test mail without open imports says so and has no table');

$due = AuvoRechnungsimportReminderService::dueRows(array(
	array('id' => 1, 'created' => $now - 3 * 86400, 'last' => null, 'count' => 0),
	array('id' => 2, 'created' => $now - 1 * 86400, 'last' => null, 'count' => 0),
	array('id' => 3, 'created' => $now - 30 * 86400, 'last' => $now - 3 * 86400, 'count' => 2),
), $now, 2);
check(count($due) === 1 && $due[0]['id'] === 1, 'only imports whose interval has passed are due');
check(in_array(ImportedInvoice::STATUS_QUEUED, AuvoRechnungsimportReminderService::waitingStatuses(), true) && !in_array(2, AuvoRechnungsimportReminderService::waitingStatuses(), true), 'imported ones do not count as waiting');

echo "OK: $checks reminder checks passed.\n";
