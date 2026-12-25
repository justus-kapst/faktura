<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\Sepa\Iban;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Dompdf\Dompdf;
use OCA\Faktura\Vendor\Dompdf\Options;
use OCA\Faktura\Vendor\setasign\Fpdi\Fpdi;
use OCA\Faktura\Vendor\setasign\Fpdi\PdfParser\StreamReader;
use OCA\Faktura\Vendor\Twig\Environment;
use OCA\Faktura\Vendor\Twig\Error\Error as TwigError;
use OCA\Faktura\Vendor\Twig\Extension\SandboxExtension;
use OCA\Faktura\Vendor\Twig\Loader\ArrayLoader;
use OCA\Faktura\Vendor\Twig\Loader\ChainLoader;
use OCA\Faktura\Vendor\Twig\Loader\FilesystemLoader;
use OCA\Faktura\Vendor\Twig\Sandbox\SecurityPolicy;
use OCA\Faktura\Vendor\Twig\Sandbox\SourcePolicyInterface;
use OCA\Faktura\Vendor\Twig\Source;
use RuntimeException;

/**
 * Renders the human-readable invoice: Twig template -> HTML -> PDF (dompdf).
 *
 * The output is a plain PDF. PdfA3Composer turns it into PDF/A-3 and embeds
 * the XML. All values are pre-formatted here, so templates contain layout
 * only and never do arithmetic.
 */
class InvoicePdfRenderer {
	public const LAYOUTS = ['klar', 'akzent', 'classic', 'modern', 'compact'];
	/** built on _base.html.twig */
	private const BASE_LAYOUTS = ['classic', 'modern', 'compact'];
	public const FONTS = ['lato', 'dejavu'];
	/** Layout name of a company's own template (design.customTemplate). */
	public const CUSTOM = 'custom';
	public const MAX_CUSTOM_TEMPLATE = 65536;
	/** Entries of a cash book rendered at once */
	public const CASH_ROWS_PER_PART = 200;
	private const CUSTOM_NAME = 'invoice-custom.html.twig';

	/** What a custom template may use; everything else is a security error. */
	private const SANDBOX_TAGS = ['extends', 'block', 'if', 'for', 'set', 'apply', 'with'];
	private const SANDBOX_FILTERS = ['escape', 'e', 'nl2br', 'upper', 'lower', 'title', 'capitalize', 'trim', 'default',
		'length', 'join', 'first', 'last', 'replace', 'format', 'striptags', 'slice', 'split', 'keys', 'abs'];
	private const SANDBOX_FUNCTIONS = ['parent', 'block', 'cycle'];

	/** Fonts shipped in resources/fonts (SIL Open Font License), embedded into the PDF. */
	private const FONT_FACES = [
		'lato' => ['family' => 'Lato', 'files' => ['normal' => 'Lato-Regular.ttf', 'bold' => 'Lato-Bold.ttf']],
	];

	private Environment $twig;
	private FilesystemLoader $files;
	private string $fontDir;

	/**
	 * @param string $fontCacheDir writable directory for dompdf's font metrics
	 */
	public function __construct(
		private string $fontCacheDir,
		private CountryRegistry $countries,
		?string $templateDir = null,
	) {
		$this->files = new FilesystemLoader($templateDir ?? dirname(__DIR__, 2) . '/templates/pdf');
		$this->fontDir = dirname(__DIR__, 2) . '/resources/fonts';
		$this->twig = new Environment($this->files, self::twigOptions());
	}

	/** @return array<string, mixed> */
	private static function twigOptions(): array {
		return ['autoescape' => 'html', 'strict_variables' => true, 'cache' => false];
	}

	/**
	 * Environment for a design: the built-in templates, plus the company's
	 * own template as "invoice-custom.html.twig". Only that template runs in
	 * the sandbox (no methods, properties of objects, includes or file
	 * access; a small list of tags, filters and functions). It usually
	 * extends "_base.html.twig" and overrides blocks.
	 *
	 * @param array<string, ?string> $design normalized design
	 */
	private function environment(array $design): Environment {
		if ($design['layout'] !== self::CUSTOM) {
			return $this->twig;
		}
		$env = new Environment(new ChainLoader([
			new ArrayLoader([self::CUSTOM_NAME => (string)$design['customTemplate']]),
			$this->files,
		]), self::twigOptions());
		$policy = new SecurityPolicy(self::SANDBOX_TAGS, self::SANDBOX_FILTERS, [], [], self::SANDBOX_FUNCTIONS);
		$env->addExtension(new SandboxExtension($policy, false, new class implements SourcePolicyInterface {
			public function enableSandbox(Source $source): bool {
				return $source->getName() === 'invoice-custom.html.twig';
			}
		}));
		return $env;
	}

	/**
	 * Compiles and renders a custom template with the given sample data.
	 *
	 * @return ?string error message, null when the template works
	 */
	public function checkCustomTemplate(string $source, InvoiceData $sample): ?string {
		if (strlen($source) > self::MAX_CUSTOM_TEMPLATE) {
			return 'The template must not be larger than 64 KB';
		}
		try {
			$this->renderHtml($sample, ['layout' => self::CUSTOM, 'customTemplate' => $source]);
			return null;
		} catch (TwigError $e) {
			return $e->getMessage();
		}
	}

	/**
	 * @param array<string, ?string> $design layout, colours, logo (data URI) and
	 *                                       footer text; see defaultDesign()
	 */
	public function renderHtml(InvoiceData $d, array $design = []): string {
		$design = self::normalizeDesign($design);
		$vm = $this->viewModel($d);
		$qr = null;
		if ($design['qrCode'] && $vm['paymentDetails'] !== null && $vm['paymentDetails']['epc'] !== null) {
			$qr = EpcQrCode::png($vm['paymentDetails']['epc']);
		}
		if ($vm['paymentDetails'] !== null) {
			$vm['paymentDetails']['qr'] = $qr;
		}
		return $this->environment($design)->render('invoice-' . $design['layout'] . '.html.twig', $vm + $this->designVars($design, $vm['seller']));
	}

	/**
	 * Payment reminder in the company's layout.
	 *
	 * @param array<string, mixed> $vm pre-formatted values, see DunningService
	 * @param array<string, ?string> $design
	 */
	public function renderDunningHtml(array $vm, array $design = []): string {
		$design = self::normalizeDesign($design);
		return $this->environment($design)->render('dunning.html.twig', $vm + $this->designVars($design, $vm['seller'] ?? []));
	}

	/** @param array<string, mixed> $vm */
	public function renderDunning(array $vm, array $design = []): string {
		return $this->toPdf($this->renderDunningHtml($vm, $design), (string)$vm['title'], (string)($vm['seller']['name'] ?? ''), $this->pageLabel($vm['t']['page'] ?? 'Seite', $design));
	}

	/**
	 * Year-end report (cash-basis summary) in the company's colours, font and
	 * logo; always the built-in template, never a custom one.
	 *
	 * @param array<string, mixed> $vm pre-formatted values, see AnnualReportService
	 * @param array<string, ?string> $design
	 */
	public function renderReportHtml(array $vm, array $design = []): string {
		$design = self::normalizeDesign($design);
		return $this->twig->render('annual-report.html.twig', $vm + $this->designVars($design));
	}

	/**
	 * @param array<string, mixed> $vm
	 * @param array<string, ?string> $design
	 */
	public function renderReport(array $vm, array $design = []): string {
		return $this->toPdf($this->renderReportHtml($vm, $design), (string)$vm['title'], (string)($vm['seller']['name'] ?? ''), $this->pageLabel('Seite', $design));
	}

	/**
	 * Cash book of a month (templates/pdf/cash-book.html.twig).
	 *
	 * @param array<string, mixed> $vm
	 * @param array<string, ?string> $design
	 */
	public function renderCashBook(array $vm, array $design = [], string $template = 'cash-book'): string {
		$design = self::normalizeDesign($design);
		$vars = $this->designVars($design);
		$label = $this->pageLabel('Seite', $design);
		// dompdf needs some 300 KB per row until the document is finished, so
		// a month with many entries is rendered in parts
		$parts = $template === 'cash-book' ? array_chunk($vm['entries'], self::CASH_ROWS_PER_PART) : [$vm['entries'] ?? []];
		$files = [];
		foreach ($parts ?: [[]] as $i => $entries) {
			$part = [
				'entries' => $entries, 'firstPart' => $i === 0, 'lastPart' => $i >= count($parts) - 1,
				'carriedOver' => $i === 0 ? '' : $parts[$i - 1][count($parts[$i - 1]) - 1]['balance'],
			];
			$html = $this->twig->render($template . '.html.twig', $part + $vm + $vars);
			$files[] = $this->toPdf($html, (string)$vm['title'], (string)$vm['seller']['name'], count($parts) > 1 ? null : $label);
			gc_collect_cycles();
		}
		return count($files) === 1 ? $files[0] : self::merge($files, (string)$vm['title'], (string)$vm['seller']['name']);
	}

	/**
	 * Joins PDF files and numbers the pages.
	 *
	 * @param list<string> $files contents
	 */
	private static function merge(array $files, string $title, string $author): string {
		$pdf = new Fpdi('P', 'pt', 'A4');
		$pdf->SetAutoPageBreak(false);
		$pdf->SetTitle($title, true);
		$pdf->SetAuthor($author, true);
		$pdf->AliasNbPages();
		$pdf->SetFont('Helvetica', '', 6.5);
		$pdf->SetTextColor(102, 102, 102);
		foreach ($files as $content) {
			$pages = $pdf->setSourceFile(StreamReader::createByString($content));
			for ($page = 1; $page <= $pages; $page++) {
				$pdf->AddPage();
				$pdf->useTemplate($pdf->importPage($page));
				$pdf->Text($pdf->GetPageWidth() - 100, $pdf->GetPageHeight() - 22, 'Seite ' . $pdf->PageNo() . ' / {nb}');
			}
		}
		return $pdf->Output('S');
	}

	/**
	 * @param array<string, ?string> $design
	 * @return array<string, ?string>
	 */
	private static function normalizeDesign(array $design): array {
		$design = array_intersect_key($design, self::defaultDesign()) + self::defaultDesign();
		$custom = $design['layout'] === self::CUSTOM && trim((string)$design['customTemplate']) !== '';
		if (!$custom && !in_array($design['layout'], self::LAYOUTS, true)) {
			$design['layout'] = 'classic';
		}
		if (!self::isColor((string)$design['accent'])) {
			$design['accent'] = self::defaultDesign()['accent'];
		}
		if ($design['logo'] !== null && preg_match('#^data:image/(png|jpeg);base64,[A-Za-z0-9+/=]+$#', $design['logo']) !== 1) {
			$design['logo'] = null;
		}
		if (!in_array($design['logoPosition'], ['left', 'right'], true)) {
			$design['logoPosition'] = 'right';
		}
		if (!in_array($design['font'], self::FONTS, true)) {
			$design['font'] = self::defaultDesign()['font'];
		}
		$design['qrCode'] = (bool)$design['qrCode'];
		$design['foldMarks'] = (bool)$design['foldMarks'];
		$design['tagline'] = is_string($design['tagline']) && trim($design['tagline']) !== '' ? trim($design['tagline']) : null;
		return $design;
	}

	public static function isColor(string $value): bool {
		return preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1;
	}

	/** @param array<string, mixed> $design */
	public function render(InvoiceData $d, array $design = []): string {
		return $this->toPdf($this->renderHtml($d, $design), $this->title($d) . ' ' . $d->number, (string)($d->seller['name'] ?? ''),
			// The footer of these layouts goes further to the right: the number is below it
			(in_array($design['layout'] ?? null, self::BASE_LAYOUTS, true) ? ['y' => 17] : []) + $this->pageLabel(PdfTexts::texts($d->language)['page'], $design));
	}

	/** @return array{label: string, font: string, y: int} */
	private function pageLabel(string $label, array $design): array {
		$font = self::normalizeDesign($design)['font'];
		return ['label' => $label, 'font' => isset(self::FONT_FACES[$font]) ? self::FONT_FACES[$font]['family'] : 'DejaVu Sans', 'y' => 28];
	}

	/**
	 * Variables every template gets besides the document: the design, a light
	 * tint of the accent colour, extra room for the footer and the font CSS.
	 *
	 * @param array<string, mixed> $design normalized design
	 * @param array<string, mixed> $seller
	 * @return array<string, mixed>
	 */
	private function designVars(array $design, array $seller = []): array {
		$faces = '';
		$family = '"DejaVu Sans", sans-serif';
		if (isset(self::FONT_FACES[$design['font']])) {
			$font = self::FONT_FACES[$design['font']];
			foreach ($font['files'] as $weight => $file) {
				$faces .= sprintf("@font-face { font-family: '%s'; font-weight: %s; font-style: normal; src: url('%s'); }\n",
					$font['family'], $weight, $this->fontDir . '/' . $file);
			}
			$family = "'" . $font['family'] . "', \"DejaVu Sans\", sans-serif";
		}
		return [
			'design' => self::publicDesign($design) + ['accentTint' => self::tint((string)$design['accent'], 0.09)],
			'footerExtra' => self::footerExtra($design, $seller),
			'fontFaces' => $faces,
			'fontFamily' => $family,
		];
	}

	/**
	 * Millimetres the footer needs besides its usual five lines, for the
	 * footer text and for a long company name, e-mail or web address (narrow
	 * columns in the layouts with four columns). None for an own template with its own page
	 * margins: there the footer stays where it was made for.
	 *
	 * @param array<string, mixed> $design
	 * @param array<string, mixed> $seller
	 */
	private static function footerExtra(array $design, array $seller): float {
		if ($design['layout'] === self::CUSTOM && str_contains((string)$design['customTemplate'], '@page') && !str_contains((string)$design['customTemplate'], 'footerExtra')) {
			return 0;
		}
		$fourColumns = !in_array($design['layout'], self::BASE_LAYOUTS, true);
		$perLine = ($design['font'] === 'dejavu' ? 21 : 25) * ($fourColumns ? 1 : 1.6);
		$lines = static fn (mixed $text, float $length): int => (int)ceil(mb_strlen((string)$text) / $length);
		$contact = $lines($seller['email'] ?? '', $perLine) + ($fourColumns ? 1 + $lines($seller['website'] ?? '', $perLine) : 2);
		// Company names break at words, so fewer characters fit on a line
		$address = $lines($seller['name'] ?? '', $perLine * 0.75) + $lines($seller['street'] ?? '', $perLine) + 1;
		return 4.5 * ($lines($design['footerText'], $fourColumns ? 95 : 120) + max(0, max($contact, $address) - 5));
	}

	/** Mixes a #rrggbb colour with white; $share is the colour's part (0..1). */
	public static function tint(string $hex, float $share): string {
		$rgb = array_map('hexdec', str_split(ltrim($hex, '#'), 2));
		return sprintf('#%02x%02x%02x', ...array_map(static fn (int $c): int => (int)round(255 - (255 - $c) * $share), $rgb));
	}

	/** @param array{label: string, font: string, y: int} $page y: points from the bottom */
	private function toPdf(string $html, string $title, string $author, ?array $page = ['label' => 'Seite', 'font' => 'DejaVu Sans', 'y' => 28]): string {
		// @: another request may create it at the same moment
		if (!is_dir($this->fontCacheDir) && !@mkdir($this->fontCacheDir, 0770, true) && !is_dir($this->fontCacheDir)) {
			throw new RuntimeException('Cannot create the directory for the fonts');
		}
		$lock = str_contains($html, $this->fontDir) ? $this->lockFonts() : null;
		$options = new Options();
		// No network and no local files: the template is self-contained
		$options->setIsRemoteEnabled(false);
		$options->setIsPhpEnabled(false);
		$options->setIsJavascriptEnabled(false);
		$options->setDefaultFont('DejaVu Sans');
		// Embedded fonts get their metrics written next to them: keep that in
		// the writable cache directory, not in the (read-only) app folder
		$options->setFontDir($this->fontCacheDir);
		$options->setFontCache($this->fontCacheDir);
		$options->setTempDir($this->fontCacheDir);
		$options->setChroot([$this->fontCacheDir, $this->fontDir]);

		$dompdf = new Dompdf($options);
		$dompdf->loadHtml($html, 'UTF-8');
		$dompdf->setPaper('A4');
		$dompdf->addInfo('Title', $title);
		$dompdf->addInfo('Author', $author);
		$dompdf->render();
		if ($lock !== null) {
			touch($this->fontCacheDir . '/ready');
			fclose($lock);
		}
		// Page numbers only on documents with more than one page
		$dompdf->getCanvas()->page_script(static function (int $number, int $count, $canvas, $metrics) use ($page): void {
			if ($count < 2 || $page === null) {
				return;
			}
			$font = $metrics->getFont($page['font']) ?? $metrics->getFont('DejaVu Sans');
			$text = $page['label'] . ' ' . $number . ' / ' . $count;
			$size = 6.5;
			// dompdf writes a colour only if it differs from the last one it wrote, which
			// may have been on another page: two shades in turn make it write each time
			$grey = $number % 2 === 0 ? 0.4 : 0.41;
			$canvas->text($canvas->get_width() - 56.7 - $metrics->getTextWidth($text, $font, $size), $canvas->get_height() - $page['y'], $text, $font, $size, [$grey, $grey, $grey]);
		});
		return (string)$dompdf->output();
	}

	/**
	 * dompdf copies the fonts of FONT_FACES into the cache when they are used
	 * for the first time. A copy that another request is still writing, or
	 * that a crash cut off, would spoil this PDF and all later ones.
	 *
	 * @return resource|null to be closed when the copies are complete, null if they are
	 */
	private function lockFonts() {
		$ready = $this->fontCacheDir . '/ready';
		$lock = is_file($ready) ? false : @fopen($this->fontCacheDir . '/lock', 'c');
		if ($lock === false) {
			return null;
		}
		flock($lock, LOCK_EX);
		if (is_file($ready)) {
			fclose($lock);
			return null;
		}
		// dompdf makes the copies again if it does not know them
		array_map('unlink', glob($this->fontCacheDir . '/*.json') ?: []);
		return $lock;
	}

	/** @return array<string, ?string> */
	public static function defaultDesign(): array {
		return [
			'layout' => 'klar',
			'accent' => '#1d4f91',
			'text' => '#222222',
			'muted' => '#666666',
			'logo' => null,
			'logoPosition' => 'right',
			'footerText' => null,
			'customTemplate' => null,
			'font' => 'lato',
			'tagline' => null,
			'qrCode' => true,
			'foldMarks' => true,
		];
	}

	/**
	 * Design values visible to templates (not the template source itself).
	 *
	 * @param array<string, ?string> $design
	 * @return array<string, ?string>
	 */
	private static function publicDesign(array $design): array {
		unset($design['customTemplate']);
		return $design;
	}

	public function title(InvoiceData $d): string {
		return $d->title ?? PdfTexts::texts($d->language)[$d->prepayment ? 'prepayment' : $d->type];
	}

	/**
	 * Fixed texts of a document, with the VAT ID called as in the country of the company.
	 *
	 * @return array<string, string>
	 */
	public function texts(string $language, string $country): array {
		$t = PdfTexts::texts($language);
		if ($this->countries->has($country)) {
			$t['vat_id'] = $this->countries->get($country)->getVatIdLabel($language);
		}
		$t['buyer_vat_id'] = sprintf($t['buyer_vat_id'], $t['vat_id']);
		return $t;
	}

	/** @return array<string, mixed> */
	public function viewModel(InvoiceData $d): array {
		$f = new Formatter($d->language);
		$t = $this->texts($d->language, (string)($d->seller['country_code'] ?? ''));
		$hasDiscount = false;
		// Credit notes are stored and exported with positive amounts (type
		// 381); on paper they show with a minus sign so the reader sees at a
		// glance that the amount reduces what is owed.
		$credit = $d->type === 'credit_note';
		$money = static fn (Money $m): string => $credit ? self::minus($f->money($m->negated())) : $f->money($m);

		$lines = [];
		foreach ($d->lines as $line) {
			$discount = BigDecimal::of($line->discountPercent)->isPositive();
			$hasDiscount = $hasDiscount || $discount;
			$lines[] = [
				'position' => $line->position,
				'name' => $line->name,
				'description' => $line->description,
				'quantity' => $f->number($line->quantity),
				'unit' => PdfTexts::unit($line->unitCode, $d->language, $line->quantity),
				'unitPrice' => $credit ? self::minus($f->number((string)BigDecimal::of($line->unitPrice)->negated(), 2, 6)) : $f->number($line->unitPrice, 2, 6),
				'discount' => $discount ? $f->percent($line->discountPercent) : '',
				'vatRate' => $line->vatCategory === 'S' ? $f->percent($line->vatRate) : '0 %',
				'amount' => $money($line->netAmount),
			];
		}

		// Printed lines of an item, to decide what moves to the next page together
		$height = static fn (array $line): int => array_sum(array_map(static fn (string $l): int => max(1, (int)ceil(mb_strlen($l) / 60)), explode("\n", $line['name'] . "\n" . $line['description'])));

		$taxes = [];
		$exemptions = [];
		foreach ($d->taxes as $tax) {
			if ($tax['category'] === 'S') {
				$taxes[] = [
					'label' => sprintf($t['vat_on'], $f->percent($tax['rate']), $money($tax['base'])),
					'amount' => $money($tax['tax']),
				];
			} elseif (($reason = $tax['exemption'] ?? null) !== null && $reason !== '') {
				$exemptions[] = $reason;
			}
		}
		if ($d->smallBusiness && $d->smallBusinessNote !== null) {
			$exemptions[] = $d->smallBusinessNote;
		}

		$period = $d->serviceDateFrom !== null && $d->serviceDateTo !== null && $d->serviceDateFrom != $d->serviceDateTo;
		$serviceDate = $period
			? ['label' => $t['service_period'], 'value' => $f->date($d->serviceDateFrom) . ' – ' . $f->date($d->serviceDateTo)]
			// Without a date a quote or down payment does not say when the work is done
			: (($d->prepayment || in_array($d->type, ['quote', 'order_confirmation'], true)) && $d->serviceDateFrom === null ? null : ['label' => $t['service_date'], 'value' => $f->date($d->serviceDateFrom ?? $d->issueDate)]);

		$payment = null;
		$paymentDetails = null;
		$debit = $d->type === 'invoice' && is_array($d->buyer['sepa_direct_debit'] ?? null) ? $d->buyer['sepa_direct_debit'] : null;
		if ($debit !== null) {
			$date = isset($debit['collection_date']) && is_string($debit['collection_date']) ? new \DateTimeImmutable($debit['collection_date']) : null;
			$payment = sprintf(
				$t[$date !== null ? 'direct_debit' : 'direct_debit_on_due'],
				$f->money($d->grossTotal),
				$date !== null ? $f->date($date) : '',
				Iban::mask((string)($debit['debtor_iban'] ?? '')),
				(string)($debit['mandate_reference'] ?? ''),
				(string)($debit['creditor_id'] ?? ''),
			);
		} elseif ($d->type === 'invoice' && $d->dueDate !== null) {
			$iban = (string)($d->seller['iban'] ?? '');
			// Without an IBAN there is no account "below" to refer to
			$payment = sprintf($t[$iban !== '' ? 'payment' : 'payment_no_account'], $f->date($d->dueDate), $d->number);
			$cashDiscount = null;
			if ($d->cashDiscount !== null) {
				$c = $d->cashDiscount;
				$percent = ($d->language === 'en' ? $c['percent'] : str_replace('.', ',', $c['percent'])) . ' %';
				$cashDiscount = sprintf($t['cash_discount'], $f->date($c['until']), $percent, $f->money($c['amount']), $f->money($d->grossTotal->minus($c['amount'])));
				$payment .= ' ' . $cashDiscount;
			}
			if ($iban !== '' && !$d->grossTotal->isZero()) {
				$paymentDetails = [
					'amount' => $f->money($d->grossTotal),
					'dueDate' => $f->date($d->dueDate),
					'payee' => (string)($d->seller['name'] ?? ''),
					'iban' => self::formatIban($iban),
					'bic' => (string)($d->seller['bic'] ?? ''),
					'reference' => $d->number,
					'cashDiscount' => $cashDiscount,
					'epc' => EpcQrCode::payload((string)($d->seller['name'] ?? ''), $iban, $d->seller['bic'] ?? null, $d->grossTotal, $d->number),
				];
			}
		} elseif ($d->type === 'credit_note') {
			$payment = $t['credit_payment'];
		}

		return [
			't' => $t,
			'lang' => $d->language,
			'title' => $this->title($d),
			'number' => $d->number,
			// Previews of drafts carry the word "ENTWURF" instead of a number
			'draft' => $d->number === $t['draft'],
			'issueDate' => $f->date($d->issueDate),
			'serviceDate' => $serviceDate,
			'dueDate' => $d->type === 'invoice' ? $f->date($d->dueDate) : '',
			'validUntil' => $d->type === 'quote' ? $f->date($d->validUntil) : '',
			'corrects' => $d->referencedNumber !== null
				? sprintf($t['corrects'], $d->referencedNumber, $f->date($d->referencedIssueDate))
				: '',
			'seller' => $d->seller + ['vat_id' => null, 'tax_number' => null, 'iban' => null] + ['iban_formatted' => self::formatIban((string)($d->seller['iban'] ?? ''))],
			'buyer' => $d->buyer + ['street' => null, 'postal_code' => null, 'city' => null, 'vat_id' => null, 'country_code' => ''],
			'buyerCountry' => PdfTexts::country((string)($d->buyer['country_code'] ?? ''), $d->language),
			'buyerReference' => $d->buyerReference,
			'introText' => $d->introText,
			'outroText' => $d->outroText,
			'lines' => $lines,
			// Too long to stay with the table header or with the totals
			'firstItemIsLong' => $lines !== [] && $height($lines[0]) > 40,
			'lastItemIsLong' => $lines !== [] && $height($lines[count($lines) - 1]) > 30,
			'hasDiscount' => $hasDiscount && $d->type !== 'delivery_note',
			// Delivery notes go to whoever takes the goods: no prices
			'prices' => $d->type !== 'delivery_note',
			'netTotal' => $money($d->netTotal),
			'taxes' => $taxes,
			'grossLabel' => $d->type === 'credit_note' ? $t['credit_total'] : $t['gross_total'],
			'grossTotal' => $money($d->grossTotal),
			'exemptions' => array_values(array_unique($exemptions)),
			'payment' => $payment,
			'paymentDetails' => $paymentDetails,
		];
	}

	/** Prints the minus of a formatted amount in front, also of a currency symbol ("€ -10.00" -> "−€ 10.00"), as U+2212. */
	private static function minus(string $formatted): string {
		return str_contains($formatted, '-') ? "\u{2212}" . str_replace('-', '', $formatted) : $formatted;
	}

	private static function formatIban(string $iban): string {
		$iban = strtoupper(str_replace(' ', '', $iban));
		return trim(chunk_split($iban, 4, ' '));
	}
}
