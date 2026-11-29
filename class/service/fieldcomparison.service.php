<?php
/* Copyright (C) 2026 auvo-design <r.vogel@auvo-design.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License, either version 3
 * of the License, or (at your option) any later version.
 */

/** Shared comparison rules for supplier and bank review fields. */
class AuvoRechnungsimportFieldComparisonService
{
	/**
	 * Normalize presentation-only whitespace and casing before comparing values.
	 *
	 * @param mixed $value Any scalar or null; compared as a string
	 * @return string
	 */
	public static function normalize($value)
	{
		$normalized = preg_replace('/\s+/u', ' ', (string) $value);
		return dol_strtolower(trim((string) $normalized), 'UTF-8');
	}

	/**
	 * A required field cannot be overwritten with an empty recognized value.
	 *
	 * @param mixed $current Value stored on the existing record (not used for the decision)
	 * @param mixed $recognized Value recognized from the document or typed by the user
	 * @param bool $requiredValue Whether the field is mandatory
	 * @return bool
	 */
	public static function requiresNonEmptyChoice($current, $recognized, $requiredValue)
	{
		return (bool) $requiredValue && self::normalize($recognized) === '';
	}

	/**
	 * Whether an existing record has a difference that requires an explicit choice.
	 *
	 * @param mixed $current Value stored on the existing record
	 * @param mixed $recognized Value recognized from the document or typed by the user
	 * @param bool $existingMode Whether an existing record is selected (false when a new one is created)
	 * @param bool $requiredValue Whether the field is mandatory
	 * @return bool
	 */
	public static function isConflict($current, $recognized, $existingMode, $requiredValue = false)
	{
		return (bool) $existingMode
			&& self::normalize($current) !== self::normalize($recognized)
			&& !self::requiresNonEmptyChoice($current, $recognized, $requiredValue);
	}
}
