<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_amounts.php';
require_once dirname(__DIR__, 2).'/core/lib/auvorechnungsimport_text.php';

/**
 * Lines the user leaves out or deletes on the review: the reason setting, deleted lines kept with the review
 * (so a save does not lose them), and the private note of the created invoice that names them with their reason.
 * No Dolibarr dependency, so the tests can load it.
 */
class AuvoRechnungsimportLeftOutLinesService
{
	/** @var int Maximum length of a reason */
	const REASON_MAX_LENGTH = 200;

	/**
	 * Setting AUVORECHNUNGSIMPORT_LEFT_OUT_REASON: optional (default), required or off.
	 *
	 * @param mixed $mode Stored or posted value
	 * @return string
	 */
	public static function reasonMode($mode)
	{
		$mode = strtolower(trim((string) $mode));
		return in_array($mode, array('required', 'optional', 'off'), true) ? $mode : 'optional';
	}

	/**
	 * Free text made safe to store and show, on one line (see auvorechnungsimport_clean_text()).
	 *
	 * @param mixed $text
	 * @return string
	 */
	public static function cleanText($text)
	{
		return auvorechnungsimport_clean_text($text);
	}

	/**
	 * A reason trimmed and cut to its maximum length.
	 *
	 * @param mixed $reason
	 * @param bool $keepFourByteChars False drops emoji (database connection without utf8mb4)
	 * @return string
	 */
	public static function normalizeReason($reason, $keepFourByteChars = true)
	{
		$reason = auvorechnungsimport_clean_text($reason, false, $keepFourByteChars);
		$reason = trim((string) preg_replace('/[ \t]{2,}/u', ' ', $reason));
		return function_exists('mb_substr') ? mb_substr($reason, 0, self::REASON_MAX_LENGTH) : substr($reason, 0, self::REASON_MAX_LENGTH);
	}

	/**
	 * Position of a review line on the supplier's invoice (1-based), or 0 when it is not known.
	 * Known: stored with the line once the review was saved, or the index of a recognized line that was never saved.
	 * Not known: a line the user added by hand, or a line saved before positions were stored (deleted lines were
	 * dropped then and the list re-indexed, so the index may not match the invoice any more).
	 *
	 * @param array<string,mixed> $persistedLine The line as stored in extracted data (empty for a new line)
	 * @param int $index Index in the stored list
	 * @param bool $isPersisted Whether the line exists in extracted data (false: added on the page)
	 * @return int
	 */
	public static function linePosition(array $persistedLine, $index, $isPersisted)
	{
		if (array_key_exists('position', $persistedLine)) return max(0, (int) $persistedLine['position']);
		if ($isPersisted && empty($persistedLine['mode_user_selected'])) return (int) $index + 1;
		return 0;
	}

	/**
	 * Lines left out or deleted on the review, sorted by their position on the original invoice (unknown ones last).
	 *
	 * @param array<int,array<string,mixed>> $lines Review lines (mode, deleted, label, qty, price, vat_rate, price_base, left_out_reason, position)
	 * @param bool $smallBusiness19 Gross prices at 0 %
	 * @return array<int,array{position:int,label:string,gross:float,reason:string,deleted:bool}>
	 */
	public static function leftOutLines(array $lines, $smallBusiness19 = false)
	{
		$result = array();
		foreach ($lines as $index => $line) {
			$deleted = !empty($line['deleted']);
			if (!$deleted && ($line['mode'] ?? '') !== 'skip') continue;
			$label = trim((string) ($line['label'] ?? ''));
			$reason = trim((string) ($line['left_out_reason'] ?? ''));
			// An info line without an amount ("Lieferschein … vom …") is left out on its own; it is named only with a reason.
			if (!self::hasAmount($line) && $reason === '') continue;
			$totals = self::lineTotals($line, $smallBusiness19);
			// The position on the original invoice (see linePosition(); 0 = not known). Without a position key the index is it.
			$position = array_key_exists('position', $line) ? max(0, (int) $line['position']) : (int) $index + 1;
			$result[] = array('position' => $position, 'label' => $label, 'gross' => $totals['gross'], 'reason' => $reason, 'deleted' => $deleted);
		}
		usort($result, function ($a, $b) {
			if (($a['position'] === 0) !== ($b['position'] === 0)) return $a['position'] === 0 ? 1 : -1;
			return $a['position'] <=> $b['position'];
		});
		return $result;
	}

	/**
	 * Whether a deleted line may be stored as deleted. Mirrors the deleted-line checks in
	 * AuvoRechnungsimportInvoiceValidationService::validateLines(): a VAT rate when the line has an amount (its gross is
	 * taken off the expected total) and a reason when the setting is required. A deletion that fails stays on the page
	 * as a left-out line, so the user can add what is missing (the row of a deleted line is gone from the form).
	 *
	 * @param array<string,mixed> $line Review request line
	 * @param string $reasonMode reasonMode()
	 * @param bool $smallBusiness19
	 * @return bool
	 */
	public static function deletionAllowed(array $line, $reasonMode, $smallBusiness19 = false)
	{
		// A line without an amount (info line, quantity or price 0) needs neither VAT rate nor reason (#19, #25).
		if (!self::hasAmount($line)) return true;
		if (!$smallBusiness19 && ($line['vat_rate'] ?? null) === null) return false;
		if (self::reasonMode($reasonMode) === 'required' && self::normalizeReason($line['left_out_reason'] ?? '') === '') return false;
		return true;
	}

	/**
	 * Whether a line has an amount (quantity × price not 0). Lines without one (info lines such as "Lieferschein … vom
	 * …", positions at 0,00) need no VAT rate and no reason and are not named in the note without a reason. Same rule in
	 * the validation service and in the review script (lineHasAmount()).
	 *
	 * @param array<string,mixed> $line qty and price as numbers (form input converted with price2num() first)
	 * @return bool
	 */
	public static function hasAmount(array $line)
	{
		return abs((float) ($line['qty'] ?? 0) * (float) ($line['price'] ?? 0)) >= 0.005;
	}

	/**
	 * The stored form of a line the user deleted on the review (kept in extracted data as deleted_lines, so the
	 * line, its reason and its amounts survive a save of the review: note, totals and position numbers stay right).
	 *
	 * @param array<string,mixed> $line Review line
	 * @param int $position Position of the line on the original invoice (1-based, 0 = not known)
	 * @return array<string,mixed>
	 */
	public static function deletedLineEntry(array $line, $position)
	{
		return array(
			'position' => max(0, (int) $position),
			'label' => (string) ($line['label'] ?? ''),
			'qty' => isset($line['qty']) && $line['qty'] !== '' ? (float) $line['qty'] : null,
			'price' => isset($line['price']) && $line['price'] !== '' ? (float) $line['price'] : null,
			'vat_rate' => isset($line['vat_rate']) && $line['vat_rate'] !== '' ? (float) $line['vat_rate'] : null,
			'price_base' => ($line['price_base'] ?? 'HT') === 'TTC' ? 'TTC' : 'HT',
			'left_out_reason' => self::normalizeReason($line['left_out_reason'] ?? ''),
		);
	}

	/**
	 * The deleted lines of a review request in their stored form, for extracted data deleted_lines. Only deletions
	 * that meet the rules (deletionAllowed()); the others are saved as left-out lines by the caller.
	 *
	 * @param array<int,array<string,mixed>> $lines Review request lines (stored deleted ones included)
	 * @param string $reasonMode reasonMode()
	 * @param bool $smallBusiness19
	 * @return array<int,array<string,mixed>>
	 */
	public static function deletedLinesForSave(array $lines, $reasonMode = 'optional', $smallBusiness19 = false)
	{
		$result = array();
		foreach ($lines as $line) {
			if (empty($line['deleted']) || !self::deletionAllowed($line, $reasonMode, $smallBusiness19)) continue;
			if (trim((string) ($line['label'] ?? '')) === '' && (float) ($line['qty'] ?? 0) == 0.0) continue;
			$result[] = self::deletedLineEntry($line, (int) ($line['position'] ?? 0));
		}
		return $result;
	}

	/**
	 * Deleted lines stored with the review (extracted data deleted_lines), normalized.
	 *
	 * @param array<string,mixed> $extracted
	 * @return array<int,array<string,mixed>>
	 */
	public static function storedDeletedLines(array $extracted)
	{
		$result = array();
		foreach (is_array($extracted['deleted_lines'] ?? null) ? $extracted['deleted_lines'] : array() as $line) {
			if (is_array($line)) $result[] = self::deletedLineEntry($line, (int) ($line['position'] ?? 0));
		}
		return $result;
	}

	/**
	 * Net and gross sum of stored deleted lines (taken off the expected totals in the browser).
	 *
	 * @param array<int,array<string,mixed>> $deletedLines From storedDeletedLines()
	 * @param bool $smallBusiness19
	 * @return array{net:float,gross:float}
	 */
	public static function deletedLinesTotals(array $deletedLines, $smallBusiness19 = false)
	{
		$net = 0.0;
		$gross = 0.0;
		foreach ($deletedLines as $line) {
			$totals = self::lineTotals($line, $smallBusiness19);
			$net += $totals['net'];
			$gross += $totals['gross'];
		}
		return array('net' => round($net, 2), 'gross' => round($gross, 2));
	}

	/**
	 * Private note of the created supplier invoice: origin, header references, warnings, then each left-out or deleted
	 * line with its reason on a line of its own. Texts come from transnoentitiesnoconv() (plain text): trans() encodes
	 * HTML entities, and an entity in a plain note makes Dolibarr show the note as HTML, which drops the line breaks.
	 *
	 * @param object $langs Translate (transnoentitiesnoconv)
	 * @param string $importRef Ref of the import
	 * @param string $headerNote Header references (plain text, may span lines)
	 * @param bool $taxIdMissing
	 * @param array<int,string> $identifierMismatches Plain-text notes
	 * @param array<int,array<string,mixed>> $lines Review lines, deleted ones included
	 * @param bool $smallBusiness19
	 * @param bool $html Whether Dolibarr shows the private note as HTML (WYSIWYG editor)
	 * @param callable $formatAmount float => plain-text amount
	 * @param string $reasonMode reasonMode(): with off the note names no reason, also not one stored earlier
	 * @param array<string,string> $links Text => URL, linked in an HTML note (the import ref, a report ref); plain notes stay text
	 * @param array<int,string> $originLines Plain-text lines added to the origin block (e.g. a receipt submitted late)
	 * @return string
	 */
	public static function buildInvoiceNote($langs, $importRef, $headerNote, $taxIdMissing, array $identifierMismatches, array $lines, $smallBusiness19, $html, $formatAmount, $reasonMode = 'optional', array $links = array(), array $originLines = array())
	{
		// One block per topic (a paragraph); lines of one block belong together (an entry and its reason).
		$blocks = array();
		$blocks[] = array_merge(array($langs->transnoentitiesnoconv('AuvoRechnungsimportCreatedFrom', $importRef)), $originLines, $headerNote !== '' ? preg_split('/\r\n|\r|\n/', $headerNote) : array());
		if ($taxIdMissing) $blocks[] = array($langs->transnoentitiesnoconv('AuvoRechnungsimportNoteTaxIdMissing'));
		foreach ($identifierMismatches as $identifierNote) $blocks[] = array((string) $identifierNote);
		foreach (self::leftOutLines($lines, $smallBusiness19) as $leftOut) {
			$label = self::plainText($leftOut['label']);
			$amount = $formatAmount($leftOut['gross']);
			if ($leftOut['position'] > 0) {
				$entry = $langs->transnoentitiesnoconv($leftOut['deleted'] ? 'AuvoRechnungsimportNoteDeletedLine' : 'AuvoRechnungsimportNoteLeftOutLine', $leftOut['position'], $label, $amount);
			} else {
				// Added by hand, or saved before positions were stored: no position number that could be wrong.
				$entry = $langs->transnoentitiesnoconv($leftOut['deleted'] ? 'AuvoRechnungsimportNoteDeletedLineNoPosition' : 'AuvoRechnungsimportNoteLeftOutLineNoPosition', $label, $amount);
			}
			$block = array($entry);
			$reason = self::plainText($leftOut['reason']);
			if ($reason !== '' && self::reasonMode($reasonMode) !== 'off') {
				$block[] = $langs->transnoentitiesnoconv('AuvoRechnungsimportNoteLeftOutReason', $reason);
			}
			$blocks[] = $block;
		}
		return self::joinNoteBlocks($blocks, $html, $links);
	}

	/**
	 * Plain text of a label or reason for the note: tags removed, entities decoded. A tag or entity in a plain note
	 * would make Dolibarr show the whole note as HTML and drop its line breaks; in HTML mode joinNoteBlocks() escapes.
	 *
	 * @param mixed $text
	 * @return string
	 */
	public static function plainText($text)
	{
		// Decode first (also double-encoded text), so an encoded tag cannot turn into a real one afterwards.
		$text = self::cleanText($text);
		for ($round = 0; $round < 3; $round++) {
			$decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			if ($decoded === $text) break;
			$text = $decoded;
		}
		// Remove real tags only: strip_tags() would also cut "Paket <5kg" after the "<".
		$text = (string) preg_replace('/<\/?[a-z][a-z0-9]*(?:\s[^<>]*)?\/?>/i', '', $text);
		// A "<" left before a letter could still read as the start of a tag: keep it apart.
		$text = (string) preg_replace('/<(?=[a-z\/!?])/i', '< ', $text);
		// Likewise an entity PHP does not decode (&#0;): in a plain note it would switch Dolibarr to HTML.
		$text = (string) preg_replace('/&(?=#?[a-z0-9]+;)/i', '& ', $text);
		// Clean again: decoding can produce control or bidi characters (&#x202E;).
		return trim((string) preg_replace('/ {2,}/u', ' ', self::cleanText($text)));
	}

	/**
	 * Join the blocks of the private invoice note. HTML (WYSIWYG editor): one <p> per block, <br> between the lines of
	 * a block, every line escaped once (reasons are free user text). Plain text: blocks separated by an empty line.
	 *
	 * @param array<int,array<int,string>> $blocks Plain-text lines per block
	 * @param bool $html Whether the private note is edited and shown as HTML
	 * @param array<string,string> $links Text => URL: in an HTML note the first occurrence of the text in a line becomes a
	 *   link (only an absolute http(s) or root-relative URL); a plain note stays text
	 * @return string
	 */
	public static function joinNoteBlocks(array $blocks, $html, array $links = array())
	{
		$parts = array();
		foreach ($blocks as $block) {
			$lines = array();
			foreach ($block as $line) {
				$line = (string) $line;
				if (trim($line) === '') continue;
				if (!$html) {
					$lines[] = $line;
					continue;
				}
				$line = htmlspecialchars($line, ENT_QUOTES | ENT_HTML5, 'UTF-8');
				foreach ($links as $text => $url) {
					$text = htmlspecialchars((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
					$at = $text !== '' ? strpos($line, $text) : false;
					if ($at === false || !preg_match('#^(https?://|/(?!/))#i', (string) $url)) continue;
					$line = substr_replace($line, '<a href="'.htmlspecialchars((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8').'">'.$text.'</a>', $at, strlen($text));
				}
				$lines[] = $line;
			}
			if (empty($lines)) continue;
			$parts[] = $html ? '<p>'.implode("<br>\n", $lines).'</p>' : implode("\n", $lines);
		}
		return implode($html ? "\n" : "\n\n", $parts);
	}

	/**
	 * Net and gross of one left-out or deleted line.
	 *
	 * @param array<string,mixed> $line
	 * @param bool $smallBusiness19
	 * @return array{net:float,gross:float}
	 */
	private static function lineTotals(array $line, $smallBusiness19)
	{
		$base = $smallBusiness19 || ($line['price_base'] ?? 'HT') === 'TTC' ? 'TTC' : 'HT';
		$totals = auvorechnungsimport_calculate_review_line_totals((float) ($line['qty'] ?? 0), (float) ($line['price'] ?? 0), $smallBusiness19 ? 0.0 : (float) ($line['vat_rate'] ?? 0), $base);
		return array('net' => (float) $totals['net'], 'gross' => (float) $totals['gross']);
	}
}
