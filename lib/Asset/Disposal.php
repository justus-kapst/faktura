<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Asset;

/** Ways an asset leaves the business. */
final class Disposal {
	public const SOLD = 'sold';
	/** Taken for private use; its value counts as income */
	public const WITHDRAWN = 'withdrawn';
	public const SCRAPPED = 'scrapped';
	/** Accident, fire, theft */
	public const DESTROYED = 'destroyed';
	public const KINDS = [self::SOLD, self::WITHDRAWN, self::SCRAPPED, self::DESTROYED];

	/** Whether there is an amount that counts as income. */
	public static function hasProceeds(?string $kind): bool {
		return $kind === self::SOLD || $kind === self::WITHDRAWN;
	}
}
