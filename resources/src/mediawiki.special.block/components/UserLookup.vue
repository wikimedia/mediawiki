<template>
	<cdx-field
		:key="refreshKey"
		:is-fieldset="true"
		:status="status"
		:messages="messages"
	>
		<mw-user-lookup
			id="mw-bi-target"
			ref="mw-bi-target"
			v-model="targetUser"
			class="mw-block-target"
			name="wpTarget"
			required
			:cidr-limit-ipv4="blockCIDRLimit.IPv4"
			:cidr-limit-ipv6="blockCIDRLimit.IPv6"
			:clearable="true"
			:include-ips="true"
			:placeholder="$i18n( 'block-target-placeholder' ).text()"
			:start-icon="cdxIconSearch"
			@clear="onClear"
			@validate="onValidate"
		>
		</mw-user-lookup>
		<template #label>
			{{ $i18n( 'block-target' ).text() }}
		</template>
		<component
			:is="customComponent"
			v-for="customComponent in customComponents"
			:key="customComponent.name"
			:target-user="targetExists ? targetUser : null"
			:block-id="blockId"
		></component>
	</cdx-field>
</template>

<script>
const {
	defineComponent,
	onMounted,
	ref,
	shallowRef,
	useTemplateRef,
	DefineSetupFnComponent,
	Ref
} = require( 'vue' );
const { CdxField } = require( '@wikimedia/codex' );
const { MwUserLookup } = require( '../mwComponents.js' );
const { storeToRefs } = require( 'pinia' );
const { cdxIconSearch } = require( '../icons.json' );
const useBlockStore = require( '../stores/block.js' );

/**
 * @typedef TemplateRef
 * @see https://vuejs.org/guide/essentials/template-refs
 */

/**
 * User lookup component for Special:Block.
 */
module.exports = exports = defineComponent( {
	name: 'UserLookup',
	components: { MwUserLookup, CdxField },
	setup() {
		const store = useBlockStore();
		const { blockId, targetExists, targetUser } = storeToRefs( store );
		const blockCIDRLimit = mw.config.get( 'blockCIDRLimit' );
		/**
		 * Custom components to be added to the bottom of the field.
		 *
		 * @type {Ref<DefineSetupFnComponent>}
		 */
		const customComponents = shallowRef( [] );
		/**
		 * A key to force the component to re-render.
		 *
		 * @type {Ref<number>}
		 */
		const refreshKey = ref( 0 );
		/**
		 * Error status of the field.
		 *
		 * @type {Ref<string>}
		 */
		const status = ref( 'default' );
		/**
		 * Error messages for the field.
		 *
		 * @type {Ref<Object>}
		 */
		const messages = ref( {} );
		/**
		 * Template reference to the input element.
		 *
		 * @type {TemplateRef<MwUserLookup>}
		 */
		const lookupRef = useTemplateRef( 'mw-bi-target' );

		onMounted( () => {
			// Focus the input on mount if there's no initial value.
			if ( !targetUser.value ) {
				lookupRef.value.focus();
			}

			// Ensure error messages are displayed for missing users.
			if ( !!targetUser.value && !store.targetExists ) {
				lookupRef.value.validate();
			}

			// If loaded from bfcache, re-render the component to ensure the correct state.
			window.addEventListener( 'pageshow', ( event ) => {
				if ( event.persisted ) {
					refreshKey.value += 1;
				}
			} );

			/**
			 * Hook for custom components to be added to the UserLookup component.
			 *
			 * @event codex.userlookup
			 * @param {Ref<DefineSetupFnComponent[]>} customComponents
			 * @private
			 * @internal
			 */
			mw.hook( 'codex.userlookup' ).fire( customComponents );
		} );

		/**
		 * Validate the target user and set the status and messages.
		 *
		 * @param {string} error The validation message from the MwUserLookup component.
		 */
		function onValidate( error ) {
			if ( error ) {
				status.value = 'error';
				messages.value = { error };
				targetExists.value = false;

				// If there is a previously set targetUser then we need to clear all store data
				// since we now have an invalid target in the MwUserLookup text field.
				if ( targetUser.value ) {
					store.resetForm( true );
				}
			} else {
				status.value = 'default';
				messages.value = {};
				targetExists.value = true;
			}
		}

		/**
		 * When the clear button is clicked.
		 */
		function onClear() {
			store.resetForm( true );
			status.value = 'default';
			messages.value = {};
		}

		return {
			blockCIDRLimit,
			targetExists,
			targetUser,
			blockId,
			onClear,
			onValidate,
			cdxIconSearch,
			status,
			messages,
			customComponents,
			refreshKey
		};
	}
} );
</script>

<style lang="less">
.mw-block-conveniencelinks {
	a {
		font-size: 90%;
	}
}
</style>
