<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Asset;

/** The input tax of an asset and what decides whether it has to be corrected later. */
final class AssetInputTax {
	/** Useful life from which an asset is taken for a building, which has a longer period */
	public const PROPERTY_YEARS = 25;

	/**
	 * @param int $tax cents, input tax for the business share
	 * @param bool $deducted whether it was deducted when the asset was bought
	 * @param ?string $leftKind Disposal::KINDS, null if it was not entered
	 */
	public function __construct(
		public readonly int $tax,
		public readonly bool $deducted,
		public readonly string $acquiredOn,
		public readonly string $inServiceOn,
		public readonly int $usefulLifeYears,
		public readonly ?string $leftOn = null,
		public readonly ?string $leftKind = null,
	) {
	}

	public function isProperty(): bool {
		return $this->usefulLifeYears >= self::PROPERTY_YEARS;
	}

	/** Sold or taken for private use: that is a supply of its own, which decides for the rest of the period. */
	public function supplied(): bool {
		return $this->leftOn !== null && Disposal::hasProceeds($this->leftKind);
	}
}
