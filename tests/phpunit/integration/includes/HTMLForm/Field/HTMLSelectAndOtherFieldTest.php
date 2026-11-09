<?php

namespace MediaWiki\Tests\Integration\HTMLForm\Field;

use MediaWiki\HTMLForm\Field\HTMLSelectAndOtherField;
use MediaWiki\Tests\Integration\HTMLForm\HTMLFormFieldTestCase;

/**
 * @covers \MediaWiki\HTMLForm\Field\HTMLSelectAndOtherField
 */
class HTMLSelectAndOtherFieldTest extends HTMLFormFieldTestCase {
	/** @inheritDoc */
	protected $className = HTMLSelectAndOtherField::class;

	public static function provideInputHtml(): iterable {
		yield 'basic field' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ] ],
			[ '', 'other', '' ],
			<<<HTML
			<div id="mw-input-testfield" class="mw-htmlform-select-and-other-field">
				<select name="testfield" id="mw-input-testfield-select">
					<option value="other" selected="">htmlform-selectorother-other</option>
					<option value="a">Apple</option>
					<option value="b">Banana</option>
				</select>
				<br />
				<input size="45" name="testfield-other">
			</div>
			HTML
		];
		yield 'field with values and attributes' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ], 'cssclass' => 'my-field', 'maxlength' => 100, 'maxlength-unit' => 'codepoints' ],
			[ 'b: Ripe', 'b', 'Ripe' ],
			<<<HTML
			<div id="mw-input-testfield" class="mw-htmlform-select-and-other-field my-field">
				<select name="testfield" id="mw-input-testfield-select" class="my-field">
					<option value="other">htmlform-selectorother-other</option>
					<option value="a">Apple</option>
					<option value="b" selected="">Banana</option>
				</select>
				<br />
				<input size="45" data-mw-maxlength-unit="codepoints" maxlength="100" value="Ripe" name="testfield-other">
			</div>
			HTML
		];
	}

	public static function provideInputOOUI(): iterable {
		yield 'basic field' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ] ],
			[ '', 'other', '' ],
			<<<HTML
			<div id='mw-input-testfield' class='mw-htmlform-select-and-other-field oo-ui-widget oo-ui-widget-enabled mw-widget-selectWithInputWidget'>
				<div class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-dropdownInputWidget oo-ui-dropdownInputWidget-php'>
					<select tabindex='0' name='testfield' class='oo-ui-inputWidget-input'>
						<option value='other' selected='selected'>htmlform-selectorother-other</option>
						<option value='a'>Apple</option>
						<option value='b'>Banana</option>
					</select>
					<span class='oo-ui-widget oo-ui-widget-enabled oo-ui-indicatorElement-indicator oo-ui-indicator-down oo-ui-indicatorElement oo-ui-labelElement-invisible oo-ui-indicatorWidget'></span>
				</div>
				<div class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-textInputWidget oo-ui-textInputWidget-type-text oo-ui-textInputWidget-php'>
					<input type='text' tabindex='0' name='testfield-other' value='' class='oo-ui-inputWidget-input' />
					<span class='oo-ui-iconElement-icon oo-ui-iconElement-noIcon'></span>
					<span class='oo-ui-indicatorElement-indicator oo-ui-indicatorElement-noIndicator'></span>
				</div>
			</div>
			HTML
		];
	}

	public function testLabelPointsToSelect() {
		$field = $this->constructField( [ 'options' => [ 'Apple' => 'a' ], 'label' => 'Fruit' ] );
		$this->assertStringContainsString( 'for="mw-input-testfield-select"', $field->getLabelHtml() );
	}

	public static function provideInputCodex(): iterable {
		yield 'basic field' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ] ],
			[ '', 'other', '' ],
			false,
			<<<HTML
				<div id="mw-input-testfield" class="mw-htmlform-select-and-other-field">
					<select name="testfield" id="mw-input-testfield-select" class="cdx-select">
						<option value="other" selected="">htmlform-selectorother-other</option>
						<option value="a">Apple</option>
						<option value="b">Banana</option>
					</select>
					<br />
					<div class="cdx-text-input">
						<input size="45" name="testfield-other" class="cdx-text-input__input">
					</div>
				</div>
			HTML
		];

		yield 'field with values and attributes' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ], 'cssclass' => 'my-field', 'maxlength' => 100, 'maxlength-unit' => 'codepoints', 'required' => true ],
			[ 'b: Ripe', 'b', 'Ripe' ],
			false,
			<<<HTML
				<div id="mw-input-testfield" class="mw-htmlform-select-and-other-field my-field">
					<select name="testfield" id="mw-input-testfield-select" class="cdx-select my-field">
						<option value="other">htmlform-selectorother-other</option>
						<option value="a">Apple</option>
						<option value="b" selected="">Banana</option>
					</select>
					<br />
					<div class="cdx-text-input">
						<input size="45" name="testfield-other" data-mw-maxlength-unit="codepoints" required="" maxlength="100" class="cdx-text-input__input" value="Ripe">
					</div>
				</div>
			HTML
		];

		yield 'disabled field with error state' => [
			[ 'options' => [ 'Apple' => 'a' ], 'disabled' => true ],
			[ 'Text', 'other', 'Text' ],
			true,
			<<<HTML
				<div id="mw-input-testfield" class="mw-htmlform-select-and-other-field">
					<select name="testfield" id="mw-input-testfield-select" disabled="" class="cdx-select">
						<option value="other" selected="">htmlform-selectorother-other</option>
						<option value="a">Apple</option>
					</select>
					<br />
					<div class="cdx-text-input cdx-text-input--status-error">
						<input size="45" name="testfield-other" disabled="" class="cdx-text-input__input" value="Text">
					</div>
				</div>
			HTML
		];
	}

	public static function provideCodex(): iterable {
		yield 'basic field' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ] ],
			[ '', 'other', '' ],
			<<<HTML
			<div class="mw-htmlform-field-HTMLSelectAndOtherField cdx-field">
				<div class="cdx-field__control">
					<div id="mw-input-testfield" class="mw-htmlform-select-and-other-field">
						<select name="testfield" id="mw-input-testfield-select" class="cdx-select">
							<option value="other" selected="">htmlform-selectorother-other</option>
							<option value="a">Apple</option>
							<option value="b">Banana</option>
						</select>
						<br />
						<div class="cdx-text-input">
							<input size="45" name="testfield-other" class="cdx-text-input__input">
						</div>
					</div>
				</div>
			</div>
			HTML
		];
	}
}
