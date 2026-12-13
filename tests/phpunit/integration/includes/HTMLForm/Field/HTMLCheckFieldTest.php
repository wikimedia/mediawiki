<?php
namespace MediaWiki\Tests\Integration\HTMLForm\Field;

use MediaWiki\HTMLForm\Field\HTMLCheckField;
use MediaWiki\Tests\Integration\HTMLForm\HTMLFormFieldTestCase;

/**
 * @covers \MediaWiki\HTMLForm\Field\HTMLCheckField
 */
class HTMLCheckFieldTest extends HTMLFormFieldTestCase {
	/** @inheritDoc */
	protected $className = HTMLCheckField::class;

	public static function provideInputHtml(): iterable {
		yield 'Basic checkbox' => [
			[
				'label' => 'Check me',
			],
			false,
			<<<HTML
			<input id="mw-input-testfield" type="checkbox" value="1" name="testfield">
			 <label for="mw-input-testfield">Check me</label>
			HTML
		];
	}

	public static function provideInputOOUI(): iterable {
		yield 'Basic checkbox' => [
			[
				'label' => 'Check me',
			],
			false,
			<<<HTML
			<span id='mw-input-testfield' class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-checkboxInputWidget'>
				<input type='checkbox' tabindex='0' name='testfield' value='1' class='oo-ui-inputWidget-input' />
				<span class='oo-ui-checkboxInputWidget-checkIcon oo-ui-widget oo-ui-widget-enabled oo-ui-iconElement-icon oo-ui-icon-check oo-ui-iconElement oo-ui-labelElement-invisible oo-ui-iconWidget'></span>
			</span>
			HTML
		];
	}

	public static function provideInputCodex(): iterable {
		yield 'Basic checkbox' => [
			[
				'label' => 'Check me',
			],
			false,
			false,
			<<<HTML
			<div class="cdx-checkbox">
				<input id="mw-input-testfield" class="cdx-checkbox__input" type="checkbox" value="1" name="testfield">
				<span class="cdx-checkbox__icon">\u{00A0}</span>
				<label for="mw-input-testfield" class="cdx-checkbox__label">Check me</label>
			</div>
			HTML
		];

		yield 'Checked checkbox with CSS class' => [
			[
				'label' => 'Check me',
				'cssclass' => 'my-checkbox'
			],
			'1',
			false,
			<<<HTML
			<div class="cdx-checkbox">
				<input id="mw-input-testfield" class="my-checkbox cdx-checkbox__input" checked="" type="checkbox" value="1" name="testfield">
				<span class="cdx-checkbox__icon">\u{00A0}</span>
				<label for="mw-input-testfield" class="cdx-checkbox__label">Check me</label>
			</div>
			HTML
		];

		yield 'Inverted checkbox' => [
			[
				'label' => 'Check me',
				'invert' => true
			],
			false,
			false,
			<<<HTML
			<div class="cdx-checkbox">
				<input id="mw-input-testfield" class="cdx-checkbox__input" checked="" type="checkbox" value="1" name="testfield">
				<span class="cdx-checkbox__icon">\u{00A0}</span>
				<label for="mw-input-testfield" class="cdx-checkbox__label">Check me</label>
			</div>
			HTML
		];

		yield 'Disabled checkbox with error state' => [
			[
				'label' => 'Check me',
				'disabled' => true,
			],
			false,
			true,
			<<<HTML
			<div class="cdx-checkbox cdx-checkbox--status-error">
				<input id="mw-input-testfield" disabled="" class="cdx-checkbox__input" type="checkbox" value="1" name="testfield">
				<span class="cdx-checkbox__icon">\u{00A0}</span>
				<label for="mw-input-testfield" class="cdx-checkbox__label">Check me</label>
			</div>
			HTML
		];

		yield 'Checkbox with tooltip and accesskey' => [
			[
				'label' => 'Watch',
				'tooltip' => 'watch'
			],
			false,
			false,
			<<<HTML
			<div class="cdx-checkbox" title="Add this page to your watchlist [w]">
				<input title="Add this page to your watchlist [w]" accesskey="w" id="mw-input-testfield" class="cdx-checkbox__input" type="checkbox" value="1" name="testfield">
				<span class="cdx-checkbox__icon">\u{00A0}</span>
				<label for="mw-input-testfield" class="cdx-checkbox__label">Watch</label>
			</div>
			HTML
		];
	}

	public static function provideCodex(): iterable {
		yield 'Basic checkbox' => [
			[
				'label' => 'Check me',
			],
			false,
			<<<HTML
			<div class="mw-htmlform-field-HTMLCheckField cdx-field">
				<div class="cdx-field__control">
					<div class="cdx-checkbox">
						<input id="mw-input-testfield" class="cdx-checkbox__input" type="checkbox" value="1" name="testfield">
						<span class="cdx-checkbox__icon"> </span>
						<label for="mw-input-testfield" class="cdx-checkbox__label">Check me</label>
					</div>
				</div>
			</div>
			HTML
		];
	}
}
