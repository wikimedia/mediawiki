<?php
namespace MediaWiki\Tests\Integration\HTMLForm\Field;

use MediaWiki\HTMLForm\Field\HTMLRadioField;
use MediaWiki\Tests\Integration\HTMLForm\HTMLFormFieldTestCase;

/**
 * @covers \MediaWiki\HTMLForm\Field\HTMLRadioField
 */
class HTMLRadioFieldTest extends HTMLFormFieldTestCase {
	/** @inheritDoc */
	protected $className = HTMLRadioField::class;

	public static function provideInputHtml(): iterable {
		yield 'Radios with none selected' => [
			[
				'options' => [
					'One' => '1',
					'Two' => '2',
					'Three' => '3'
				]
			],
			null,
			<<<HTML
			 <div class="mw-htmlform-flatlist-item">
				<input id="mw-input-testfield-1" type="radio" value="1" name="testfield">
				 <label for="mw-input-testfield-1">One</label>
			</div>
			 <div class="mw-htmlform-flatlist-item">
				<input id="mw-input-testfield-2" type="radio" value="2" name="testfield">
				 <label for="mw-input-testfield-2">Two</label>
			</div>
			 <div class="mw-htmlform-flatlist-item">
				<input id="mw-input-testfield-3" type="radio" value="3" name="testfield">
				 <label for="mw-input-testfield-3">Three</label>
			</div>
			HTML
		];
	}

	public static function provideInputOOUI(): iterable {
		yield 'Radios with none selected' => [
			[
				'options' => [
					'One' => '1',
					'Two' => '2',
					'Three' => '3'
				]
			],
			null,
			<<<HTML
			<div id='mw-input-testfield' class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-radioSelectInputWidget'>
				<div class='oo-ui-layout oo-ui-labelElement oo-ui-fieldLayout oo-ui-fieldLayout-align-inline'>
					<div class='oo-ui-fieldLayout-body'>
						<span class='oo-ui-fieldLayout-field'>
							<span class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-radioInputWidget'>
								<input type='radio' tabindex='0' name='testfield' value='1' id='ooui-php-3' checked='checked' class='oo-ui-inputWidget-input' />
								<span></span>
							</span>
						</span>
						<span class='oo-ui-fieldLayout-header'>
							<label for='ooui-php-3' class='oo-ui-labelElement-label'>One</label>
						</span>
					</div>
				</div>
				<div class='oo-ui-layout oo-ui-labelElement oo-ui-fieldLayout oo-ui-fieldLayout-align-inline'>
					<div class='oo-ui-fieldLayout-body'>
						<span class='oo-ui-fieldLayout-field'>
							<span class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-radioInputWidget'>
								<input type='radio' tabindex='0' name='testfield' value='2' id='ooui-php-4' class='oo-ui-inputWidget-input' />
								<span></span>
							</span>
						</span>
						<span class='oo-ui-fieldLayout-header'>
							<label for='ooui-php-4' class='oo-ui-labelElement-label'>Two</label>
						</span>
					</div>
				</div>
				<div class='oo-ui-layout oo-ui-labelElement oo-ui-fieldLayout oo-ui-fieldLayout-align-inline'>
					<div class='oo-ui-fieldLayout-body'>
						<span class='oo-ui-fieldLayout-field'>
							<span class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-radioInputWidget'>
								<input type='radio' tabindex='0' name='testfield' value='3' id='ooui-php-5' class='oo-ui-inputWidget-input' />
								<span></span>
							</span>
						</span>
						<span class='oo-ui-fieldLayout-header'>
							<label for='ooui-php-5' class='oo-ui-labelElement-label'>Three</label>
						</span>
					</div>
				</div>
			</div>
			HTML
		];
	}

	public static function provideInputCodex(): iterable {
		yield 'Radios with none selected' => [
			[
				'options' => [
					'One' => '1',
					'Two' => '2',
					'Three' => '3'
				]
			],
			null,
			false,
			<<<HTML
				<div class="cdx-radio">
					<input id="mw-input-testfield-1" type="radio" name="testfield" class="cdx-radio__input" value="1">
					<span class="cdx-radio__icon"></span>
					<div class="cdx-radio__label cdx-label"><label class="cdx-label__label" for="mw-input-testfield-1">One</label></div>
				</div>
				<div class="cdx-radio">
					<input id="mw-input-testfield-2" type="radio" name="testfield" class="cdx-radio__input" value="2">
					<span class="cdx-radio__icon"></span>
					<div class="cdx-radio__label cdx-label"><label class="cdx-label__label" for="mw-input-testfield-2">Two</label></div>
				</div>
				<div class="cdx-radio">
					<input id="mw-input-testfield-3" type="radio" name="testfield" class="cdx-radio__input" value="3">
					<span class="cdx-radio__icon"></span>
					<div class="cdx-radio__label cdx-label"><label class="cdx-label__label" for="mw-input-testfield-3">Three</label></div>
				</div>
			HTML
		];

		yield 'Radios with one selected' => [
			[
				'options' => [
					'One' => '1',
					'Two' => '2',
					'Three' => '3'
				]
			],
			'2',
			false,
			<<<HTML
				<div class="cdx-radio">
					<input id="mw-input-testfield-1" type="radio" name="testfield" class="cdx-radio__input" value="1">
					<span class="cdx-radio__icon"></span>
					<div class="cdx-radio__label cdx-label"><label class="cdx-label__label" for="mw-input-testfield-1">One</label></div>
				</div>
				<div class="cdx-radio">
					<input id="mw-input-testfield-2" type="radio" name="testfield" class="cdx-radio__input" value="2" checked="">
					<span class="cdx-radio__icon"></span>
					<div class="cdx-radio__label cdx-label"><label class="cdx-label__label" for="mw-input-testfield-2">Two</label></div>
				</div>
				<div class="cdx-radio">
					<input id="mw-input-testfield-3" type="radio" name="testfield" class="cdx-radio__input" value="3">
					<span class="cdx-radio__icon"></span>
					<div class="cdx-radio__label cdx-label"><label class="cdx-label__label" for="mw-input-testfield-3">Three</label></div>
				</div>
			HTML
		];

		yield 'Radios with descriptions' => [
			[
				'options' => [
					'One' => '1',
					'Two' => '2',
					'Three' => '3'
				],
				'option-descriptions' => [
					'1' => 'First',
					'2' => 'Second',
					'3' => 'Third'
				]
			],
			'2',
			false,
			<<<HTML
				<div class="cdx-radio">
					<input id="mw-input-testfield-1" type="radio" name="testfield" class="cdx-radio__input" value="1" aria-describedby="mw-input-testfield-1-description">
					<span class="cdx-radio__icon"></span>
					<div class="cdx-radio__label cdx-label">
						<label class="cdx-label__label" for="mw-input-testfield-1">One</label>
						<span id="mw-input-testfield-1-description" class="cdx-label__description">First</span>
					</div>
				</div>
				<div class="cdx-radio">
					<input id="mw-input-testfield-2" type="radio" name="testfield" class="cdx-radio__input" value="2" aria-describedby="mw-input-testfield-2-description" checked="">
					<span class="cdx-radio__icon"></span>
					<div class="cdx-radio__label cdx-label">
						<label class="cdx-label__label" for="mw-input-testfield-2">Two</label>
						<span id="mw-input-testfield-2-description" class="cdx-label__description">Second</span>
					</div>
				</div>
				<div class="cdx-radio">
					<input id="mw-input-testfield-3" type="radio" name="testfield" class="cdx-radio__input" value="3" aria-describedby="mw-input-testfield-3-description">
					<span class="cdx-radio__icon"></span>
					<div class="cdx-radio__label cdx-label">
						<label class="cdx-label__label" for="mw-input-testfield-3">Three</label>
						<span id="mw-input-testfield-3-description" class="cdx-label__description">Third</span>
					</div>
				</div>
			HTML
		];
	}

	public static function provideCodex(): iterable {
		yield 'Radios with none selected' => [
			[
				'options' => [
					'One' => '1',
					'Two' => '2',
					'Three' => '3'
				]
			],
			null,
			<<<HTML
			<div class="mw-htmlform-field-HTMLRadioField cdx-field">
				<div class="cdx-field__control">
					<div class="cdx-radio">
						<input id="mw-input-testfield-1" type="radio" name="testfield" class="cdx-radio__input" value="1">
						<span class="cdx-radio__icon"></span>
						<div class="cdx-radio__label cdx-label">
							<label class="cdx-label__label" for="mw-input-testfield-1">One</label>
						</div>
					</div>
					<div class="cdx-radio">
						<input id="mw-input-testfield-2" type="radio" name="testfield" class="cdx-radio__input" value="2">
						<span class="cdx-radio__icon"></span>
						<div class="cdx-radio__label cdx-label">
							<label class="cdx-label__label" for="mw-input-testfield-2">Two</label>
						</div>
					</div>
					<div class="cdx-radio">
						<input id="mw-input-testfield-3" type="radio" name="testfield" class="cdx-radio__input" value="3">
						<span class="cdx-radio__icon"></span>
						<div class="cdx-radio__label cdx-label">
							<label class="cdx-label__label" for="mw-input-testfield-3">Three</label>
						</div>
					</div>
				</div>
			</div>
			HTML
		];
	}
}
