<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\EInvoice;

use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CustomTemplateTest extends TestCase {
	private InvoicePdfRenderer $renderer;

	protected function setUp(): void {
		$this->renderer = new InvoicePdfRenderer(sys_get_temp_dir() . '/faktura-test-fonts', InvoiceFixtures::countries());
	}

	public function testExtendsBaseAndOverridesBlocks(): void {
		$template = "{% extends '_base.html.twig' %}{% block styles %}h1 { color: #ff0000; }{% endblock %}"
			. '{% block logo %}<div class="my-head">{{ seller.name|upper }}</div>{% endblock %}';
		$this->assertNull($this->renderer->checkCustomTemplate($template, InvoiceFixtures::invoice()));
		$html = $this->renderer->renderHtml(InvoiceFixtures::invoice(), ['layout' => 'custom', 'customTemplate' => $template]);
		$this->assertStringContainsString('h1 { color: #ff0000; }', $html);
		$this->assertStringContainsString('<div class="my-head">', $html);
		// Mandatory content of the base template is still there
		$this->assertStringContainsString(InvoiceFixtures::invoice()->number, $html);
	}

	public function testDunningUsesCustomTemplate(): void {
		$template = "{% extends '_base.html.twig' %}{% block styles %}.custom-marker {}{% endblock %}";
		$this->assertNull($this->renderer->checkCustomTemplate($template, InvoiceFixtures::invoice()));
	}

	/** @return array<string, array{string}> */
	public static function forbidden(): array {
		return [
			'raw filter' => ['{{ seller.name|raw }}'],
			'include' => ["{% include '_base.html.twig' %}"],
			'source function' => ["{{ source('_base.html.twig') }}"],
			'range' => ['{% for i in 1..1000000000 %}x{% endfor %}'],
			'template source not visible' => ['{{ design.customTemplate }}'],
			'syntax error' => ['{% if %}'],
		];
	}

	#[DataProvider('forbidden')]
	public function testSandboxRejects(string $template): void {
		$this->assertNotNull($this->renderer->checkCustomTemplate($template, InvoiceFixtures::invoice()));
	}

	public function testSizeLimit(): void {
		$this->assertNotNull($this->renderer->checkCustomTemplate(str_repeat('x', InvoicePdfRenderer::MAX_CUSTOM_TEMPLATE + 1), InvoiceFixtures::invoice()));
	}

	public function testEmptyCustomFallsBackToClassic(): void {
		$html = $this->renderer->renderHtml(InvoiceFixtures::invoice(), ['layout' => 'custom', 'customTemplate' => '  ']);
		$this->assertStringContainsString(InvoiceFixtures::invoice()->number, $html);
	}
}
