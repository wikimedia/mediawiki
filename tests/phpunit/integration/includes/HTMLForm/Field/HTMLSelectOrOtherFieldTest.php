<?php

namespace MediaWiki\Tests\Integration\HTMLForm\Field;

use MediaWiki\HTMLForm\Field\HTMLSelectOrOtherField;
use MediaWiki\Tests\Integration\HTMLForm\HTMLFormFieldTestCase;

/**
 * @covers \MediaWiki\HTMLForm\Field\HTMLSelectOrOtherField
 */
class HTMLSelectOrOtherFieldTest extends HTMLFormFieldTestCase {
	/** @inheritDoc */
	protected $className = HTMLSelectOrOtherField::class;

	public static function provideInputHtml(): iterable {
		yield 'value in options' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ] ],
			'a',
			<<<HTML
			<div id="mw-input-testfield" class="mw-htmlform-select-or-other">
				<select name="testfield" id="mw-input-testfield-select">
					<option value="other">htmlform-selectorother-other</option>
					<option value="a" selected="">Apple</option>
					<option value="b">Banana</option>
				</select>
				<br />
				<input size="45" name="testfield-other">
			</div>
			HTML
		];
	}

	public static function provideInputOOUI(): iterable {
		yield 'value in options' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ] ],
			'a',
			<<<HTML
			<div id='mw-input-testfield' class='mw-htmlform-select-or-other oo-ui-widget oo-ui-widget-enabled mw-widget-selectWithInputWidget mw-widget-selectWithInputWidget-hideTextInput'>
				<div class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-dropdownInputWidget oo-ui-dropdownInputWidget-php'>
					<select tabindex='0' name='testfield' class='oo-ui-inputWidget-input'>
						<option value='other'>htmlform-selectorother-other</option>
						<option value='a' selected='selected'>Apple</option>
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
		yield 'value in options' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ] ],
			'a',
			false,
			<<<HTML
				<div id="mw-input-testfield" class="mw-htmlform-select-or-other">
					<select name="testfield" id="mw-input-testfield-select" class="cdx-select">
						<option value="other">htmlform-selectorother-other</option>
						<option value="a" selected="">Apple</option>
						<option value="b">Banana</option>
					</select>
					<div class="cdx-text-input">
						<input size="45" name="testfield-other" class="cdx-text-input__input">
					</div>
				</div>
			HTML
		];

		yield 'value not in options' => [
			[ 'options' => [ 'Apple' => 'a' ], 'cssclass' => 'my-field' ],
			'Cherry',
			false,
			<<<HTML
				<div id="mw-input-testfield" class="mw-htmlform-select-or-other my-field">
					<select name="testfield" id="mw-input-testfield-select" class="cdx-select">
						<option value="other" selected="">htmlform-selectorother-other</option>
						<option value="a">Apple</option>
					</select>
					<div class="cdx-text-input">
						<input size="45" name="testfield-other" class="cdx-text-input__input" value="Cherry">
					</div>
				</div>
			HTML
		];

		yield 'disabled with attributes and error state' => [
			[ 'options' => [ 'Apple' => 'a' ], 'disabled' => true, 'tabindex' => 3, 'maxlength' => 10, 'minlength' => 2 ],
			'Cherry',
			true,
			<<<HTML
				<div id="mw-input-testfield" class="mw-htmlform-select-or-other">
					<select name="testfield" id="mw-input-testfield-select" class="cdx-select" disabled="" tabindex="3">
						<option value="other" selected="">htmlform-selectorother-other</option>
						<option value="a">Apple</option>
					</select>
					<div class="cdx-text-input cdx-text-input--status-error">
						<input size="45" name="testfield-other" disabled="" tabindex="3" maxlength="10" minlength="2" class="cdx-text-input__input" value="Cherry">
					</div>
				</div>
			HTML
		];
	}

	public static function provideCodex(): iterable {
		yield 'value in options' => [
			[ 'options' => [ 'Apple' => 'a', 'Banana' => 'b' ] ],
			'a',
			<<<HTML
			<div class="mw-htmlform-field-HTMLSelectOrOtherField cdx-field">
				<div class="cdx-field__control">
					<div id="mw-input-testfield" class="mw-htmlform-select-or-other">
						<select name="testfield" id="mw-input-testfield-select" class="cdx-select">
							<option value="other">htmlform-selectorother-other</option>
							<option value="a" selected="">Apple</option>
							<option value="b">Banana</option>
						</select>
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
