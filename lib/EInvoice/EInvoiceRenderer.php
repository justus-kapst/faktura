<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Vendor\horstoeko\zugferd\ZugferdDocumentBuilder;
use OCA\Faktura\Vendor\horstoeko\zugferd\ZugferdDocumentPdfBuilder;
use OCA\Faktura\Vendor\horstoeko\zugferd\ZugferdXsdValidator;

/**
 * Produces the files of a finalized document, without touching storage:
 *
 * - a hybrid PDF/A-3 (ZUGFeRD / Factur-X, profile EN 16931) with the CII XML
 *   embedded, readable by humans and machines
 * - for German public sector buyers additionally an XRechnung 3 XML, which German
 *   authorities expect as a separate file
 *
 * The XML is schema-checked (XSD) before anything is returned. The full
 * Schematron check (KoSIT) needs Java and is run in development and CI only.
 */
class EInvoiceRenderer {
	public function __construct(
		private CiiXmlBuilder $xmlBuilder,
		private InvoicePdfRenderer $pdfRenderer,
	) {
	}

	/** @param array<string, string> $design */
	public function render(InvoiceData $d, array $design = []): RenderedInvoice {
		$zugferd = $this->xmlBuilder->build($d, CiiXmlBuilder::PROFILE_ZUGFERD);
		self::assertSchemaValid($zugferd);

		$xrechnung = null;
		if ($d->needsXrechnung()) {
			$doc = $this->xmlBuilder->build($d, CiiXmlBuilder::PROFILE_XRECHNUNG);
			self::assertSchemaValid($doc);
			$xrechnung = $doc->getContent();
		}

		$plainPdf = $this->pdfRenderer->render($d, $design);
		$pdf = self::withBundledFiles(static fn (): string => (new ZugferdDocumentPdfBuilder($zugferd, $plainPdf))
			// Same input, same bytes: lets us hash and compare re-renders
			->setDeterministicModeEnabled(true)
			->setAdditionalCreatorTool('Faktura for Nextcloud')
			->generateDocument()
			->downloadString());

		return new RenderedInvoice($pdf, $zugferd->getContent(), $xrechnung);
	}

	private static function assertSchemaValid(ZugferdDocumentBuilder $doc): void {
		$validator = self::withBundledFiles(static fn () => (new ZugferdXsdValidator($doc))->validate());
		if ($validator->hasValidationErrors()) {
			throw new EInvoiceException('invalid_xml', 'The generated e-invoice violates the schema: ' . implode('; ', array_map('strval', $validator->validationErrors())));
		}
	}

	/**
	 * Nextcloud disables libxml's external entity loader globally (XXE
	 * protection), which also blocks simplexml_load_file() and XSD imports.
	 * horstoeko loads its bundled XSD and XMP files that way, so while it runs
	 * we allow exactly files inside the horstoeko package, then restore.
	 *
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	private static function withBundledFiles(callable $fn): mixed {
		$packageDir = realpath(dirname((string)(new \ReflectionClass(ZugferdXsdValidator::class))->getFileName()));
		$previous = libxml_get_external_entity_loader();
		libxml_set_external_entity_loader(static function (?string $public, string $system) use ($packageDir): ?string {
			$path = realpath(str_starts_with($system, 'file://') ? substr($system, 7) : $system);
			return $path !== false && $packageDir !== false && str_starts_with($path, $packageDir . DIRECTORY_SEPARATOR) ? $path : null;
		});
		try {
			return $fn();
		} finally {
			libxml_set_external_entity_loader($previous);
		}
	}
}
