<template>
	<cdx-field
		:status="status"
		:messages="messages"
	>
		<template #label>
			{{ label }}
		</template>
		<cdx-multiselect-lookup
			v-model:input-chips="chips"
			v-model:selected="selectedNamespaces"
			:input-value="inputValue"
			:class="lookupClass"
			:menu-items="menuItems"
			:menu-config="menuConfig"
			:aria-label="label"
			:placeholder="placeholder"
			@input="onInput"
			@update:input-chips="onUpdateChips"
			@update:input-value="$emit( 'update:inputValue', $event )"
		></cdx-multiselect-lookup>
	</cdx-field>
</template>

<script>
const { computed, defineComponent, ref, watch } = require( 'vue' );
const { CdxField, ChipInputItem, CdxMultiselectLookup } = require( '@wikimedia/codex' );

/**
 * Namespace lookup field component for use by Special:Block.
 *
 * @todo Abstract for general use in MediaWiki (T375220)
 */
module.exports = exports = defineComponent( {
	name: 'NamespacesField',
	components: {
		CdxField,
		CdxMultiselectLookup
	},
	props: {
		modelValue: {
			type: Array,
			required: true
		},
		lookupClass: {
			type: String,
			required: true
		},
		labelMessage: {
			type: String,
			required: true
		},
		placeholderMessage: {
			type: String,
			required: true
		},
		/**
		 * Text typed into the field that was not chosen from the suggestions.
		 */
		inputValue: {
			type: String,
			default: undefined
		},
		/**
		 * Whether the form was submitted, to show an error for text in inputValue.
		 */
		formSubmitted: {
			type: Boolean,
			default: false
		}
	},
	emits: [ 'update:modelValue', 'update:inputValue' ],
	setup( props, { emit } ) {
		const status = ref( 'default' );
		const messages = ref( {} );

		// Text that was typed but not chosen from the suggestions is not part of the block,
		// so say so when the form is submitted, instead of dropping it (T442411).
		watch( () => props.formSubmitted, ( submitted ) => {
			const text = ( props.inputValue || '' ).trim();
			if ( submitted && text ) {
				status.value = 'error';
				messages.value = { error: mw.message( 'block-namespaces-not-chosen', text ).text() };
			}
		} );
		watch( () => props.inputValue, () => {
			status.value = 'default';
			messages.value = {};
		} );

		const label = computed( () => mw.message( props.labelMessage ).text() );
		const placeholder = computed( () => mw.message( props.placeholderMessage ).text() );
		const selectedNamespaces = computed( {
			get: () => props.modelValue,
			set: ( value ) => emit( 'update:modelValue', value )
		} );
		const mwNamespaces = mw.config.get( 'wgFormattedNamespaces' );
		mwNamespaces[ '0' ] = mw.msg( 'blanknamespace' );
		const initialMenuItems = Object.keys( mwNamespaces )
			// Exclude virtual namespaces
			.filter( ( id ) => Number( id ) >= 0 )
			.map( ( id ) => ( {
				value: Number( id ),
				label: mwNamespaces[ id ]
			} ) );
		const chips = ref(
			props.modelValue.map( ( nsId ) => ( { value: nsId, label: mwNamespaces[ nsId ] } ) )
		);
		const menuItems = ref( initialMenuItems );
		const menuConfig = { visibleItemLimit: 10 };

		/**
		 * On input, filter the menu items.
		 *
		 * @param {string} value
		 */
		function onInput( value ) {
			if ( value ) {
				// eslint-disable-next-line arrow-body-style
				menuItems.value = initialMenuItems.filter( ( item ) => {
					return item.label.toLowerCase().includes( value.toLowerCase() );
				} );
			} else {
				menuItems.value = initialMenuItems;
			}
		}

		/**
		 * Update the store with the new chip values.
		 *
		 * @param {ChipInputItem[]} newChips
		 */
		function onUpdateChips( newChips ) {
			// Avoid recursive updates since selectedNamespaces is bound to MultiselectLookup with v-model
			const uniqueChipValues = newChips.map( ( item ) => item.value );
			const uniqueNewValues = uniqueChipValues.filter(
				( chipValue ) => !props.modelValue.includes( chipValue )
			);
			if ( uniqueNewValues.length !== 0 || props.modelValue.length > uniqueChipValues.length ) {
				emit( 'update:modelValue', uniqueChipValues );
			}
		}

		return {
			chips,
			label,
			selectedNamespaces,
			status,
			messages,
			menuItems,
			menuConfig,
			onInput,
			onUpdateChips,
			placeholder
		};
	}
} );
</script>
