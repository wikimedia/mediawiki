<template>
	<cdx-lookup
		ref="lookupRef"
		v-model:selected="selection"
		v-model:input-value="currentSearchTerm"
		v-bind="$attrs"
		class="mw-user-lookup"
		:menu-items="menuItems"
		@input="onInput"
		@change="onChange"
		@clear="onClear"
		@update:selected="onSelect"
		@keydown.enter.prevent="true/* See T391085 */"
	></cdx-lookup>
</template>

<script>
const { defineComponent, nextTick, ref, watch, useTemplateRef, Ref, TemplateRef } = require( 'vue' );
const { CdxLookup } = require( '../../codex.js' );
const { sanitizeRange } = require( './utils.js' );

/**
 * Shared user lookup Vue component for use in MediaWiki.
 *
 * Use this component where a feature must accept a username, and optionally an
 * IP address or IP range. Special:Block is a full usage example; see
 * resources/src/mediawiki.special.block/components/UserLookup.vue
 */
module.exports = exports = defineComponent( {
	name: 'MwUserLookup',
	components: { CdxLookup },
	/**
	 * We want the CdxLookup to inherit attributes, not the root element.
	 */
	inheritAttrs: false,
	props: {
		/**
		 * Currently selected value of the input.
		 *
		 * Provided by `v-model` binding in the parent component.
		 *
		 * The property should be initialized to `null` rather than using a falsy value.
		 */
		modelValue: { type: [ String, null ], default: null },
		/**
		 * API object to use, creates a default mw.Api instance if not specified.
		 */
		api: { type: Object, default: null },
		/**
		 * Additional options for the list=allusers action API.
		 */
		apiOptions: { type: Object, default: () => ( {} ) },
		/**
		 * Whether to allow IP addresses and ranges as valid input.
		 */
		includeIps: { type: Boolean, default: false },
		/**
		 * Whether to reject IP ranges as invalid input.
		 * This has an effect only when includeIps is true.
		 */
		excludeIpRanges: { type: Boolean, default: false },
		/**
		 * Minimum CIDR prefix length for IPv4 ranges.
		 * If the input is a valid IP range but has a prefix length smaller than this,
		 * it will be rejected as invalid.
		 */
		cidrLimitIpv4: { type: [ Number, null ], default: null },
		/**
		 * Minimum CIDR prefix length for IPv6 ranges.
		 * If the input is a valid IP range but has a prefix length smaller than this,
		 * it will be rejected as invalid.
		 */
		cidrLimitIpv6: { type: [ Number, null ], default: null }
	},
	emits: [
		'update:modelValue',
		'validate',
		'clear'
	],
	setup( props, { emit } ) {
		/**
		 * Codex Lookup component requires a v-modeled `selected` prop.
		 * Until a selection is made, the value may be set to null.
		 * We instead want to only update the modelValue for non-null values
		 * (made either via selection, or the 'change' event).
		 *
		 * @type {Ref<string|null>}
		 */
		const selection = ref( props.modelValue || null );
		/**
		 * Current input value. This is helpful to track so we can fetch results
		 * for the current search term, and is bound to the Lookup via v-model.
		 * Note that, on selection, the input updates to match the selected item.
		 *
		 * The value must never be null, because the Lookup then keeps its own
		 * input state and stops reporting what the user types.
		 *
		 * @type {Ref<string>}
		 */
		const currentSearchTerm = ref( props.modelValue || '' );
		/**
		 * Menu items for the Lookup component.
		 *
		 * @type {Ref<MenuItemData[]>}
		 */
		const menuItems = ref( [] );
		/**
		 * Template reference to the Lookup component.
		 *
		 * @type {TemplateRef<CdxLookup>}
		 */
		const lookupRef = useTemplateRef( 'lookupRef' );

		const api = props.api || new mw.Api();

		/**
		 * The API request started by fetchResults(), if it is still pending.
		 * mw.Api methods return abortable promises.
		 *
		 * @type {jQuery.Promise|null}
		 */
		let pendingRequest = null;

		// Keep the input in sync when the parent changes the model value.
		// An empty value is ignored, because the parent can reset the model
		// value while the user types an invalid target. To empty the input,
		// use the 'clearable' prop of the Lookup.
		watch( () => props.modelValue, ( newValue ) => {
			if ( newValue ) {
				currentSearchTerm.value = newValue;
			}
		} );

		/**
		 * Get search results.
		 *
		 * @param {string} searchTerm
		 * @return {Promise<Object[]>}
		 */
		async function fetchResults( searchTerm ) {
			if ( !searchTerm || (
				// Disable autocompletion if this widget only accepts IPs or IP ranges,
				// since the allusers API won't yield results in this case.
				props.apiOptions.excludenamed && props.apiOptions.excludetemp
			) ) {
				return [];
			}

			const params = Object.assign( {
				action: 'query',
				format: 'json',
				formatversion: 2,
				list: 'allusers',
				aulimit: '10',
				auprefix: searchTerm
			}, props.apiOptions );

			pendingRequest = api.get( params );
			const response = await pendingRequest;
			return response.query ? response.query.allusers || [] : [];
		}

		/**
		 * The value that the request on its way is for, and the update that
		 * waits for it.
		 */
		let pendingValue = null;
		let pendingUpdate = null;

		/**
		 * Fetch results for the given search term and update the menu items.
		 *
		 * An update for a value that is already on its way joins that one. It
		 * must not abort it and ask for the same results again: the aborted
		 * update empties the menu items, and setTarget(), which waits for it,
		 * then looks for the value in an empty menu.
		 *
		 * @param {string} value
		 * @return {Promise}
		 */
		function updateMenuItems( value ) {
			if ( pendingUpdate && pendingValue === value ) {
				return pendingUpdate;
			}

			pendingValue = value;
			pendingUpdate = doUpdateMenuItems( value );
			pendingUpdate.then( () => {
				if ( pendingValue === value ) {
					pendingValue = null;
					pendingUpdate = null;
				}
			} );
			return pendingUpdate;
		}

		/**
		 * Fetch results for the given search term and update the menu items.
		 *
		 * @param {string} value
		 */
		async function doUpdateMenuItems( value ) {
			// The search term may have changed while waiting for the debounce
			// timer, in which case another update is already on its way.
			if ( currentSearchTerm.value !== value ) {
				return;
			}

			// Abort our own request if one is still pending. We must not use
			// api.abort(), because the caller can share the API instance with
			// the rest of the application. A custom API instance may return a
			// promise that cannot be aborted.
			if ( pendingRequest && typeof pendingRequest.abort === 'function' ) {
				pendingRequest.abort();
			}
			pendingRequest = null;

			try {
				const results = await fetchResults( value );

				// Make sure this data is still relevant first.
				if ( currentSearchTerm.value !== value ) {
					return;
				}

				// Reset the menu items if there are no results.
				if ( results.length === 0 ) {
					menuItems.value = [];
					return;
				}

				// Build an array of menu items.
				menuItems.value = results.map( ( result ) => ( {
					label: result.name,
					value: result.name
				} ) );
			} catch ( e ) {
				// On error, set results to empty.
				if ( currentSearchTerm.value === value ) {
					menuItems.value = [];
				}
			}
		}

		/**
		 * Debounced version of updateMenuItems(), to reduce the number of
		 * API requests made while the user is typing.
		 */
		const updateMenuItemsDebounced = mw.util.debounce( updateMenuItems, 200 );

		/**
		 * Handle lookup input. The v-model binding already updated
		 * currentSearchTerm before this handler runs.
		 *
		 * @param {string} value
		 */
		function onInput( value ) {
			// Do nothing if we have no input.
			if ( !value ) {
				menuItems.value = [];
				return;
			}

			updateMenuItemsDebounced( value );
		}

		/**
		 * Handle lookup change.
		 */
		function onChange() {
			setTarget( currentSearchTerm.value );
		}

		/**
		 * Handle lookup selection.
		 */
		function onSelect() {
			if ( selection.value !== null ) {
				currentSearchTerm.value = selection.value;
				setTarget( selection.value );
			}
		}

		/**
		 * Handle the clear button of the Lookup. The Lookup empties the input
		 * and the selection itself, but the parent must also learn that the
		 * model value is gone.
		 */
		function onClear() {
			menuItems.value = [];
			emit( 'update:modelValue', null );
			emit( 'clear' );
			// Focus after the input is emptied. The browser notes the value when the
			// field takes focus, and fires no 'change' event if the value is the same
			// when the field is left. Focusing too early notes the old value, and
			// typing the same name again then fires nothing.
			nextTick( focus );
		}

		/**
		 * Validate the target user and emit a 'validate' event with an error message if it fails.
		 */
		function validate() {
			const inResults = menuItems.value.some(
				( item ) => item.value === currentSearchTerm.value
			);
			let error = null;
			// IPs and ranges are only acceptable input when includeIps is true.
			const isIpAddress = props.includeIps &&
				mw.util.isIPAddress( currentSearchTerm.value, true );
			const input = lookupRef.value.$el.querySelector( 'input' );

			if ( !input.checkValidity() ) {
				// Validation constraints on the HTMLInputElement failed.
				error = input.validationMessage;
			} else if ( currentSearchTerm.value && !inResults ) {
				if ( isIpAddress ) {
					// Valid IP, we need to check if it's a valid range.
					const range = currentSearchTerm.value.split( '/', 2 );
					const isRange = range[ 1 ] !== undefined;
					const minLength = mw.util.isIPv4Address( currentSearchTerm.value, true ) ?
						props.cidrLimitIpv4 :
						props.cidrLimitIpv6;

					if ( isRange && props.excludeIpRanges ) {
						// IP ranges are not acceptable input.
						error = mw.message( 'ip_range_invalid' ).text();
					} else if ( isRange && minLength && range[ 1 ] < minLength ) {
						// Not a valid IP range.
						error = mw.message( 'ip_range_toolarge', minLength ).text();
					}
				} else {
					// Not a known username, nor an acceptable IP or range.
					error = mw.message( 'nosuchusershort', currentSearchTerm.value ).text();
				}
			}
			// An empty value that passed native validation (i.e. there is no
			// 'required' constraint) is acceptable, so error stays null.

			emit( 'validate', error );
		}

		/**
		 * Set the target user and trigger validation. Validation waits for the
		 * results for the value, unless the menu already holds them.
		 *
		 * @param {string} value
		 * @return {Promise}
		 */
		async function setTarget( value ) {
			if ( props.includeIps && mw.util.isIPAddress( value, true ) ) {
				// Sanitize IP & IP ranges
				value = sanitizeRange( value );
			}

			currentSearchTerm.value = value;
			const inResults = menuItems.value.some( ( item ) => item.value === value );
			// Update the menu items without debouncing, since this is an
			// explicit action rather than the user typing.
			const update = updateMenuItems( value );
			if ( !inResults ) {
				// The menu can still hold the results for an earlier prefix,
				// because the debounced request for this value has not run yet.
				// Wait for the results, which validate() looks in.
				await update;
				if ( currentSearchTerm.value !== value ) {
					// The user changed the input while the request was pending.
					return;
				}
			}
			validate();
			emit( 'update:modelValue', value );
		}

		/**
		 * Focus the input field of the lookup component.
		 */
		function focus() {
			lookupRef.value.focus();
		}

		return {
			lookupRef,
			menuItems,
			onChange,
			onClear,
			onInput,
			onSelect,
			currentSearchTerm,
			selection,
			// Public methods exposed outside this component.
			/* eslint-disable vue/no-unused-properties */
			focus,
			validate
		};
	}
} );
</script>
