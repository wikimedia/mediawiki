<?php

namespace MediaWiki\Tests\Integration\HTMLForm\Field;

use MediaWiki\HTMLForm\Field\HTMLTextAreaField;
use MediaWiki\Tests\Integration\HTMLForm\HTMLFormFieldTestCase;

/**
 * @covers \MediaWiki\HTMLForm\Field\HTMLTextAreaField
 */
class HTMLTextAreaFieldTest extends HTMLFormFieldTestCase {
	/** @inheritDoc */
	protected $className = HTMLTextAreaField::class;

	public static function provideInputHtml(): iterable {
		yield 'basic textarea' => [
			[],
			'',
			<<<HTML
			<textarea id="mw-input-testfield" cols="80" rows="25" name="testfield"></textarea>
			HTML
		];
	}

	public static function provideInputOOUI(): iterable {
		yield 'basic textarea' => [
			[],
			'',
			<<<HTML
			<div id='mw-input-testfield' class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-textInputWidget oo-ui-textInputWidget-type-text oo-ui-textInputWidget-php'>
				<textarea tabindex='0' name='testfield' rows='25' class='oo-ui-inputWidget-input'></textarea>
				<span class='oo-ui-iconElement-icon oo-ui-iconElement-noIcon'></span>
				<span class='oo-ui-indicatorElement-indicator oo-ui-indicatorElement-noIndicator'></span>
			</div>
			HTML
		];
	}

	public static function provideInputCodex(): iterable {
		yield 'basic textarea' => [
			[],
			'',
			false,
			<<<HTML
				<div class="cdx-text-area">
					<textarea id="mw-input-testfield" cols="80" rows="25" class="cdx-text-area__textarea" name="testfield"></textarea>
				</div>
			HTML
		];

		yield 'textarea with value and attributes' => [
			[ 'cssclass' => 'my-textarea', 'cols' => 20, 'rows' => 4, 'placeholder' => 'Type something', 'spellcheck' => false, 'maxlength' => 50, 'readonly' => true ],
			'Some <b>text</b> & more',
			false,
			<<<HTML
				<div class="cdx-text-area">
					<textarea id="mw-input-testfield" cols="20" rows="4" spellcheck="false" class="cdx-text-area__textarea my-textarea" placeholder="Type something" maxlength="50" readonly="" name="testfield">Some &lt;b>text&lt;/b> &amp; more</textarea>
				</div>
			HTML
		];

		yield 'disabled textarea with error state' => [
			[ 'disabled' => true ],
			'Bleh!',
			true,
			<<<HTML
				<div class="cdx-text-area cdx-text-area--status-error">
					<textarea id="mw-input-testfield" cols="80" rows="25" class="cdx-text-area__textarea" disabled="" name="testfield">Bleh!</textarea>
				</div>
			HTML
		];
	}

	public static function provideCodex(): iterable {
		yield 'basic textarea' => [
			[],
			'',
			<<<HTML
			<div class="mw-htmlform-field-HTMLTextAreaField cdx-field">
				<div class="cdx-field__control">
					<div class="cdx-text-area">
						<textarea id="mw-input-testfield" cols="80" rows="25" class="cdx-text-area__textarea" name="testfield"></textarea>
					</div>
				</div>
			</div>
			HTML
		];
	}
}
