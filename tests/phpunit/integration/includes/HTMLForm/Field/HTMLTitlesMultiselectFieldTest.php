<?php

namespace MediaWiki\Tests\Integration\HTMLForm\Field;

use MediaWiki\HTMLForm\Field\HTMLTitlesMultiselectField;
use MediaWiki\Tests\Integration\HTMLForm\HTMLFormFieldTestCase;

/**
 * @covers \MediaWiki\HTMLForm\Field\HTMLTitlesMultiselectField
 */
class HTMLTitlesMultiselectFieldTest extends HTMLFormFieldTestCase {
	/** @inheritDoc */
	protected $className = HTMLTitlesMultiselectField::class;

	public static function provideInputHtml(): iterable {
		yield 'basic field' => [
			[],
			'',
			<<<HTML
			<div id='mw-input-testfield' data-mw-modules='mediawiki.widgets.TitlesMultiselectWidget' class='mw-htmlform-autoinfuse oo-ui-widget oo-ui-widget-enabled mw-widgets-tagMultiselectWidget mw-widgets-titlesMultiselectWidget' data-ooui='{"_":"mw.widgets.TitlesMultiselectWidget","relative":false,"creatable":false,"selected":[],"name":"testfield","placeholder":"mw-widgets-titlesmultiselect-placeholder","input":[],"allowArbitrary":false,"allowReordering":true,"\$overlay":true,"classes":["mw-htmlform-autoinfuse"]}'>
				<div class='mw-widgets-tagMultiselectWidget-nojs'>
					<div class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-textInputWidget oo-ui-textInputWidget-type-text oo-ui-textInputWidget-php'>
						<textarea tabindex='0' name='testfield' rows='10' class='oo-ui-inputWidget-input'></textarea>
						<span class='oo-ui-iconElement-icon oo-ui-iconElement-noIcon'></span>
						<span class='oo-ui-indicatorElement-indicator oo-ui-indicatorElement-noIndicator'></span>
					</div>
				</div>
				<div aria-disabled='true' class='oo-ui-widget oo-ui-widget-disabled oo-ui-inputWidget oo-ui-textInputWidget oo-ui-textInputWidget-type-text oo-ui-textInputWidget-php'>
					<input type='text' tabindex='-1' aria-disabled='true' disabled='disabled' value='' class='oo-ui-inputWidget-input mw-widgets-pendingTextInputWidget oo-ui-pendingElement-pending' />
					<span class='oo-ui-iconElement-icon oo-ui-iconElement-noIcon'></span>
					<span class='oo-ui-indicatorElement-indicator oo-ui-indicatorElement-noIndicator'></span>
				</div>
			</div>
			HTML
		];
	}

	public static function provideInputOOUI(): iterable {
		yield 'basic field' => [
			[],
			'',
			<<<HTML
			<div id='mw-input-testfield' data-mw-modules='mediawiki.widgets.TitlesMultiselectWidget' class='mw-htmlform-autoinfuse oo-ui-widget oo-ui-widget-enabled mw-widgets-tagMultiselectWidget mw-widgets-titlesMultiselectWidget' data-ooui='{"_":"mw.widgets.TitlesMultiselectWidget","relative":false,"creatable":false,"selected":[],"name":"testfield","placeholder":"mw-widgets-titlesmultiselect-placeholder","input":[],"allowArbitrary":false,"allowReordering":true,"\$overlay":true,"classes":["mw-htmlform-autoinfuse"]}'>
				<div class='mw-widgets-tagMultiselectWidget-nojs'>
					<div class='oo-ui-widget oo-ui-widget-enabled oo-ui-inputWidget oo-ui-textInputWidget oo-ui-textInputWidget-type-text oo-ui-textInputWidget-php'>
						<textarea tabindex='0' name='testfield' rows='10' class='oo-ui-inputWidget-input'></textarea>
						<span class='oo-ui-iconElement-icon oo-ui-iconElement-noIcon'></span>
						<span class='oo-ui-indicatorElement-indicator oo-ui-indicatorElement-noIndicator'></span>
					</div>
				</div>
				<div aria-disabled='true' class='oo-ui-widget oo-ui-widget-disabled oo-ui-inputWidget oo-ui-textInputWidget oo-ui-textInputWidget-type-text oo-ui-textInputWidget-php'>
					<input type='text' tabindex='-1' aria-disabled='true' disabled='disabled' value='' class='oo-ui-inputWidget-input mw-widgets-pendingTextInputWidget oo-ui-pendingElement-pending' />
					<span class='oo-ui-iconElement-icon oo-ui-iconElement-noIcon'></span>
					<span class='oo-ui-indicatorElement-indicator oo-ui-indicatorElement-noIndicator'></span>
				</div>
			</div>
			HTML
		];
	}

	public static function provideInputCodex(): iterable {
		yield 'basic field' => [
			[],
			'',
			false,
			<<<HTML
				<div class="cdx-text-area">
					<textarea id="mw-input-testfield" cols="80" rows="10" class="cdx-text-area__textarea" name="testfield"></textarea>
				</div>
			HTML
		];

		yield 'field with value and placeholder' => [
			[ 'placeholder' => 'Add titles' ],
			'Foo',
			false,
			<<<HTML
				<div class="cdx-text-area">
					<textarea id="mw-input-testfield" cols="80" rows="10" class="cdx-text-area__textarea" placeholder="Add titles" name="testfield">Foo</textarea>
				</div>
			HTML
		];

		yield 'field with error state' => [
			[],
			'Foo',
			true,
			<<<HTML
				<div class="cdx-text-area cdx-text-area--status-error">
					<textarea id="mw-input-testfield" cols="80" rows="10" class="cdx-text-area__textarea" name="testfield">Foo</textarea>
				</div>
			HTML
		];
	}

	public static function provideCodex(): iterable {
		yield 'basic field' => [
			[],
			'',
			<<<HTML
			<div class="mw-htmlform-field-HTMLTitlesMultiselectField cdx-field">
				<div class="cdx-field__control">
					<div class="cdx-text-area">
						<textarea id="mw-input-testfield" cols="80" rows="10" class="cdx-text-area__textarea" name="testfield"></textarea>
					</div>
				</
				div>
			</div>
			HTML
		];
	}
}
