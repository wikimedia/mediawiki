<?php

namespace MediaWiki\Tests\Integration\HTMLForm\Field;

use MediaWiki\HTMLForm\Field\HTMLMultiSelectField;
use MediaWiki\Tests\Integration\HTMLForm\HTMLFormFieldTestCase;

/**
 * @covers \MediaWiki\HTMLForm\Field\HTMLMultiSelectField
 */
class HTMLMultiSelectFieldTest extends HTMLFormFieldTestCase {
	/** @inheritDoc */
	protected $className = HTMLMultiSelectField::class;

	public static function provideInputHtml(): iterable {
		yield 'basic field' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ] ],
			[],
			<<<HTML
			 <div class="mw-htmlform-flatlist-item">
				<input id="mw-input-testfield-a" type="checkbox" value="a" name="testfield[]">
				 <label for="mw-input-testfield-a">Apple</label>
			</div>
			 <div class="mw-htmlform-flatlist-item">
				<input id="mw-input-testfield-b" type="checkbox" value="b" name="testfield[]">
				 <label for="mw-input-testfield-b">Banana</label>
			</div>
			HTML
		];
	}

	public static function provideInputOOUI(): iterable {
		yield 'basic field' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ] ],
			[],
			<<<HTML
			<div class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-checkboxMultiselectInputWidget'>
				<div class='oo-ui-layout oo-ui-labelElement oo-ui-fieldLayout oo-ui-fieldLayout-align-inline'>
					<div class='oo-ui-fieldLayout-body'>
						<span class='oo-ui-fieldLayout-field'>
							<span class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-checkboxInputWidget'>
								<input type='checkbox' tabindex='0' name='testfield[]' value='a' id='ooui-php-1' class='oo-ui-inputWidget-input' />
								<span class='oo-ui-checkboxInputWidget-checkIcon oo-ui-widget oo-ui-widget-enabled oo-ui-iconElement-icon oo-ui-icon-check oo-ui-iconElement oo-ui-labelElement-invisible oo-ui-iconWidget'></span>
							</span>
						</span>
						<span class='oo-ui-fieldLayout-header'>
							<label for='ooui-php-1' class='oo-ui-labelElement-label'>Apple</label>
						</span>
					</div>
				</div>
				<div class='oo-ui-layout oo-ui-labelElement oo-ui-fieldLayout oo-ui-fieldLayout-align-inline'>
					<div class='oo-ui-fieldLayout-body'>
						<span class='oo-ui-fieldLayout-field'>
							<span class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-checkboxInputWidget'>
								<input type='checkbox' tabindex='0' name='testfield[]' value='b' id='ooui-php-2' class='oo-ui-inputWidget-input' />
								<span class='oo-ui-checkboxInputWidget-checkIcon oo-ui-widget oo-ui-widget-enabled oo-ui-iconElement-icon oo-ui-icon-check oo-ui-iconElement oo-ui-labelElement-invisible oo-ui-iconWidget'></span>
							</span>
						</span>
						<span class='oo-ui-fieldLayout-header'>
							<label for='ooui-php-2' class='oo-ui-labelElement-label'>Banana</label>
						</span>
					</div>
				</div>
			</div>
			HTML
		];
	}

	public static function provideInputCodex(): iterable {
		yield 'basic field' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ] ],
			[],
			false,
			<<<HTML
				<div class="cdx-checkbox">
					<input id="mw-input-testfield-a" class="cdx-checkbox__input" type="checkbox" value="a" name="testfield[]">
					<span class="cdx-checkbox__icon">\u{00A0}</span>
					<label for="mw-input-testfield-a" class="cdx-checkbox__label">Apple</label>
				</div>
				<div class="cdx-checkbox">
					<input id="mw-input-testfield-b" class="cdx-checkbox__input" type="checkbox" value="b" name="testfield[]">
					<span class="cdx-checkbox__icon">\u{00A0}</span>
					<label for="mw-input-testfield-b" class="cdx-checkbox__label">Banana</label>
				</div>
			HTML
		];

		yield 'flatlist with values and a disabled option' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b', 'Cherry' => 'c' ], 'flatlist' => true, 'disabled-options' => [ 'c' ] ],
			[ 'b', 'c' ],
			false,
			<<<HTML
				<div class="cdx-checkbox cdx-checkbox--inline">
					<input id="mw-input-testfield-a" class="cdx-checkbox__input" type="checkbox" value="a" name="testfield[]">
					<span class="cdx-checkbox__icon">\u{00A0}</span>
					<label for="mw-input-testfield-a" class="cdx-checkbox__label">Apple</label>
				</div>
				<div class="cdx-checkbox cdx-checkbox--inline">
					<input id="mw-input-testfield-b" class="cdx-checkbox__input" checked="" type="checkbox" value="b" name="testfield[]">
					<span class="cdx-checkbox__icon">\u{00A0}</span>
					<label for="mw-input-testfield-b" class="cdx-checkbox__label">Banana</label>
				</div>
				<div class="cdx-checkbox cdx-checkbox--inline">
					<input id="mw-input-testfield-c" class="cdx-checkbox__input" checked="" type="checkbox" value="c" name="testfield[]" disabled="">
					<span class="cdx-checkbox__icon">\u{00A0}</span>
					<label for="mw-input-testfield-c" class="cdx-checkbox__label">Cherry</label>
				</div>
			HTML
		];

		yield 'disabled field with tabindex' => [
			[ 'options' => [ 'Apple' => 'a' ], 'disabled' => true, 'tabindex' => 2 ],
			[ 'a' ],
			false,
			<<<HTML
				<div class="cdx-checkbox">
					<input disabled="" tabindex="2" id="mw-input-testfield-a" class="cdx-checkbox__input" checked="" type="checkbox" value="a" name="testfield[]">
					<span class="cdx-checkbox__icon">\u{00A0}</span>
					<label for="mw-input-testfield-a" class="cdx-checkbox__label">Apple</label>
				</div>
			HTML
		];

		yield 'option groups with error state' => [
			[ 'options' => [ 'Fruit' => [ 'Apple' => 'a' ], 'Other' => 'o' ] ],
			[ 'o' ],
			true,
			<<<HTML
				<fieldset class="cdx-field cdx-field--is-fieldset">
					<legend class="cdx-label">
						<span class="cdx-label__label__text">Fruit</span>
					</legend>
					<div class="cdx-checkbox cdx-checkbox--status-error">
						<input id="mw-input-testfield-a" class="cdx-checkbox__input" type="checkbox" value="a" name="testfield[]">
						<span class="cdx-checkbox__icon">\u{00A0}</span>
						<label for="mw-input-testfield-a" class="cdx-checkbox__label">Apple</label>
					</div>
				</fieldset>
				<div class="cdx-checkbox cdx-checkbox--status-error">
					<input id="mw-input-testfield-o" class="cdx-checkbox__input" checked="" type="checkbox" value="o" name="testfield[]">
					<span class="cdx-checkbox__icon">\u{00A0}</span>
					<label for="mw-input-testfield-o" class="cdx-checkbox__label">Other</label>
				</div>
			HTML
		];

		yield 'options labels are HTML' => [
			[ 'options' => [ '<b>Bold</b>' => 'b' ] ],
			[],
			false,
			<<<HTML
				<div class="cdx-checkbox">
					<input id="mw-input-testfield-b" class="cdx-checkbox__input" type="checkbox" value="b" name="testfield[]">
					<span class="cdx-checkbox__icon">\u{00A0}</span>
					<label for="mw-input-testfield-b" class="cdx-checkbox__label"><b>Bold</b></label>
				</div>
			HTML
		];

		yield 'options-messages labels are escaped' => [
			[ 'options-messages' => [ '<b>bold-key</b>' => 'b' ] ],
			[],
			false,
			<<<HTML
				<div class="cdx-checkbox">
					<input id="mw-input-testfield-b" class="cdx-checkbox__input" type="checkbox" value="b" name="testfield[]">
					<span class="cdx-checkbox__icon">\u{00A0}</span>
					<label for="mw-input-testfield-b" class="cdx-checkbox__label">&lt;b&gt;bold-key&lt;/b&gt;</label>
				</div>
			HTML
		];
	}

	public static function provideCodex(): iterable {
		yield 'basic field' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ] ],
			[],
			<<<HTML
			<div class="mw-htmlform-field-HTMLMultiSelectField cdx-field">
				<div class="cdx-field__control">
					<div class="cdx-checkbox">
						<input id="mw-input-testfield-a" class="cdx-checkbox__input" type="checkbox" value="a" name="testfield[]">
						<span class="cdx-checkbox__icon"> </span>
						<label for="mw-input-testfield-a" class="cdx-checkbox__label">Apple</label>
					</div>
					<div class="cdx-checkbox">
						<input id="mw-input-testfield-b" class="cdx-checkbox__input" type="checkbox" value="b" name="testfield[]">
						<span class="cdx-checkbox__icon"> </span>
						<label for="mw-input-testfield-b" class="cdx-checkbox__label">Banana</label>
					</div>
				</div>
			</div>
			HTML
		];
	}
}
