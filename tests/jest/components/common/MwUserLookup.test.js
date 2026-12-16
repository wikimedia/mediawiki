'use strict';

const { mount, flushPromises, VueWrapper } = require( '@vue/test-utils' );
const MwUserLookup = require( '../../../../resources/src/components/common/MwUserLookup.vue' );

describe( 'MwUserLookup', () => {
	beforeEach( () => {
		// Reset any mw.util mocks set by individual tests.
		mw.util.isIPAddress = jest.fn();
		mw.util.isIPv4Address = jest.fn();
		mw.util.isIPv6Address = jest.fn();
		mw.util.sanitizeIP = jest.fn();
	} );

	afterEach( () => {
		document.body.innerHTML = '';
	} );

	/**
	 * Mount the MwUserLookup component, attached to the document body
	 * so that focus assertions work.
	 *
	 * @param {Object} [props]
	 * @return {VueWrapper}
	 */
	const getWrapper = ( props = {} ) => mount( MwUserLookup, {
		props,
		attachTo: document.body
	} );

	/**
	 * Get the payload of the last emission of the given event.
	 *
	 * @param {VueWrapper} wrapper
	 * @param {string} event
	 * @return {Array}
	 */
	const lastEmitted = ( wrapper, event ) => {
		const events = wrapper.emitted( event );
		return events[ events.length - 1 ];
	};

	/**
	 * Mock mw.Api.prototype.get() to resolve with the given `allusers` list.
	 *
	 * @param {Array<Object>} allusers
	 */
	const mockAllUsersApi = ( allusers ) => {
		mw.Api.prototype.get.mockResolvedValue( { query: { allusers } } );
	};

	describe( 'rendering', () => {
		it( 'should use the modelValue as the initial input value', () => {
			const wrapper = getWrapper( { modelValue: 'ExampleUser' } );
			expect( wrapper.find( '.cdx-text-input__input' ).element.value )
				.toBe( 'ExampleUser' );
		} );

		it( 'should pass extra attributes through to the input', () => {
			const wrapper = getWrapper( { placeholder: 'Search users' } );
			expect( wrapper.find( '.cdx-text-input__input' ).attributes( 'placeholder' ) )
				.toBe( 'Search users' );
		} );
	} );

	describe( 'menu items', () => {
		it( 'should populate the menu items from the allusers API', async () => {
			mockAllUsersApi( [ { name: 'ExampleUser' }, { name: 'ExampleUser2' } ] );
			const wrapper = getWrapper();
			await wrapper.find( '.cdx-text-input__input' ).setValue( 'Example' );
			await flushPromises();
			expect( mw.Api.prototype.get ).toHaveBeenCalledWith( expect.objectContaining( {
				list: 'allusers',
				auprefix: 'Example'
			} ) );
			expect( wrapper.vm.menuItems ).toStrictEqual( [
				{ label: 'ExampleUser', value: 'ExampleUser' },
				{ label: 'ExampleUser2', value: 'ExampleUser2' }
			] );
		} );

		it( 'should clear the menu items and not query the API for empty input', async () => {
			mockAllUsersApi( [ { name: 'ExampleUser' } ] );
			const wrapper = getWrapper();
			const input = wrapper.find( '.cdx-text-input__input' );
			await input.setValue( 'Example' );
			await flushPromises();
			expect( wrapper.vm.menuItems ).toHaveLength( 1 );
			mw.Api.prototype.get.mockClear();
			await input.setValue( '' );
			await flushPromises();
			expect( mw.Api.prototype.get ).not.toHaveBeenCalled();
			expect( wrapper.vm.menuItems ).toStrictEqual( [] );
		} );

		it( 'should merge apiOptions into the request parameters', async () => {
			mockAllUsersApi( [] );
			const wrapper = getWrapper( { apiOptions: { auwitheditsonly: true } } );
			await wrapper.find( '.cdx-text-input__input' ).setValue( 'Example' );
			await flushPromises();
			expect( mw.Api.prototype.get ).toHaveBeenCalledWith(
				expect.objectContaining( { auwitheditsonly: true } )
			);
		} );

		it( 'should not query the API when named and temp users are both excluded', async () => {
			const wrapper = getWrapper( {
				apiOptions: { excludenamed: true, excludetemp: true }
			} );
			await wrapper.find( '.cdx-text-input__input' ).setValue( '1.2.3.' );
			await flushPromises();
			expect( mw.Api.prototype.get ).not.toHaveBeenCalled();
			expect( wrapper.vm.menuItems ).toStrictEqual( [] );
		} );

		it( 'should use the API instance given by the api prop', async () => {
			const api = {
				abort: jest.fn(),
				get: jest.fn().mockResolvedValue( {
					query: { allusers: [ { name: 'ExampleUser' } ] }
				} )
			};
			const wrapper = getWrapper( { api } );
			await wrapper.find( '.cdx-text-input__input' ).setValue( 'Example' );
			await flushPromises();
			expect( api.get ).toHaveBeenCalled();
			expect( mw.Api.prototype.get ).not.toHaveBeenCalled();
			expect( wrapper.vm.menuItems ).toHaveLength( 1 );
		} );

		it( 'should abort only its own pending request', async () => {
			// mw.Api methods return abortable promises. The API instance may be
			// shared, so api.abort() must not be used.
			const abort = jest.fn();
			const request = Promise.resolve( { query: { allusers: [] } } );
			request.abort = abort;
			const api = { abort: jest.fn(), get: jest.fn().mockReturnValue( request ) };
			const wrapper = getWrapper( { api } );
			const input = wrapper.find( '.cdx-text-input__input' );
			await input.setValue( 'Ex' );
			await flushPromises();
			await input.setValue( 'Exa' );
			await flushPromises();
			expect( abort ).toHaveBeenCalled();
			expect( api.abort ).not.toHaveBeenCalled();
		} );

		it( 'should debounce API requests while typing', () => {
			// mw.util.debounce is mocked in jest.setup.js to execute
			// immediately, so we can only assert it is used as intended.
			getWrapper();
			expect( mw.util.debounce ).toHaveBeenCalledWith( expect.any( Function ), 200 );
		} );

		it( 'should discard responses for outdated search terms', async () => {
			let resolveFirst;
			mw.Api.prototype.get.mockImplementation( ( params ) => {
				if ( params.auprefix === 'S' ) {
					// Leave the first search term's request pending.
					return new Promise( ( resolve ) => {
						resolveFirst = resolve;
					} );
				}
				return Promise.resolve( { query: { allusers: [ { name: 'Second' } ] } } );
			} );
			const wrapper = getWrapper();
			const input = wrapper.find( '.cdx-text-input__input' );
			await input.setValue( 'S' );
			await input.setValue( 'Se' );
			await flushPromises();
			// Resolve the first (now outdated) request last.
			resolveFirst( { query: { allusers: [ { name: 'First' } ] } } );
			await flushPromises();
			expect( wrapper.vm.menuItems ).toStrictEqual( [
				{ label: 'Second', value: 'Second' }
			] );
		} );

		it( 'should clear the menu items on API failure', async () => {
			mw.Api.prototype.get.mockRejectedValue( new Error( 'HTTP 500' ) );
			const wrapper = getWrapper();
			await wrapper.find( '.cdx-text-input__input' ).setValue( 'Example' );
			await flushPromises();
			expect( wrapper.vm.menuItems ).toStrictEqual( [] );
		} );

		it( 'should clear the menu items for a malformed API response', async () => {
			mw.Api.prototype.get.mockResolvedValue( {} );
			const wrapper = getWrapper();
			await wrapper.find( '.cdx-text-input__input' ).setValue( 'Example' );
			await flushPromises();
			expect( wrapper.vm.menuItems ).toStrictEqual( [] );
		} );
	} );

	describe( 'selection and change', () => {
		it( 'should emit update:modelValue and validate on selection', async () => {
			mockAllUsersApi( [ { name: 'ExampleUser' }, { name: 'ExampleUser2' } ] );
			const wrapper = getWrapper();
			const input = wrapper.find( '.cdx-text-input__input' );
			await input.setValue( 'Example' );
			await flushPromises();
			const listBox = wrapper.find( '.cdx-menu__listbox' );
			await listBox.element.children[ 1 ].click();
			await flushPromises();
			expect( input.element.value ).toBe( 'ExampleUser2' );
			expect( lastEmitted( wrapper, 'update:modelValue' ) )
				.toStrictEqual( [ 'ExampleUser2' ] );
			// The selection is in the menu items, so there should be no error.
			expect( lastEmitted( wrapper, 'validate' ) ).toStrictEqual( [ null ] );
		} );

		it( 'should sanitize IPv6 or Range after target is selected', async () => {
			const target = '2001:0db8:85a3:0000:0000:8a2e:0370:7334';
			const expected = '2001:DB8:85A3:0:0:8A2E:370:7334';

			mw.util.isIPAddress = jest.fn().mockReturnValue( true );
			mw.util.isIPv4Address = jest.fn().mockReturnValue( false );
			mw.util.isIPv6Address = jest.fn().mockReturnValue( true );
			mw.util.sanitizeIP = jest.fn().mockReturnValue( expected );
			mockAllUsersApi( [] );

			const wrapper = getWrapper( { includeIps: true } );
			const input = wrapper.find( '.cdx-text-input__input' );
			await input.setValue( target );
			await flushPromises();
			await input.trigger( 'change' );
			await flushPromises();
			expect( lastEmitted( wrapper, 'update:modelValue' ) )
				.toStrictEqual( [ expected ] );
			expect( input.element.value ).toBe( expected );
		} );

		it( 'should emit update:modelValue with the search term on change', async () => {
			mockAllUsersApi( [ { name: 'ExampleUser' } ] );
			const wrapper = getWrapper();
			await wrapper.find( '.cdx-text-input__input' ).setValue( 'ExampleUser' );
			await flushPromises();
			await wrapper.find( '.cdx-text-input__input' ).trigger( 'change' );
			await flushPromises();
			expect( lastEmitted( wrapper, 'update:modelValue' ) )
				.toStrictEqual( [ 'ExampleUser' ] );
		} );
	} );

	describe( 'validation', () => {
		it( 'should emit a null error for a term matching a menu item', async () => {
			mockAllUsersApi( [ { name: 'ExampleUser' } ] );
			const wrapper = getWrapper();
			await wrapper.find( '.cdx-text-input__input' ).setValue( 'ExampleUser' );
			await flushPromises();
			wrapper.vm.validate();
			expect( lastEmitted( wrapper, 'validate' ) ).toStrictEqual( [ null ] );
		} );

		// A pasted value is committed before the request for it has settled,
		// so the menu still holds nothing, or the results for a shorter prefix.
		it( 'should wait for the results before it reports an unknown user', async () => {
			let settle;
			mw.Api.prototype.get.mockReturnValue( new Promise( ( resolve ) => {
				settle = resolve;
			} ) );
			const wrapper = getWrapper();
			const input = wrapper.find( '.cdx-text-input__input' );
			await input.setValue( 'ExampleUser' );
			// The request for the pasted value has not settled yet.
			await input.trigger( 'change' );
			expect( wrapper.emitted( 'validate' ) ).toBeUndefined();

			settle( { query: { allusers: [ { name: 'ExampleUser' } ] } } );
			await flushPromises();
			expect( lastEmitted( wrapper, 'validate' ) ).toStrictEqual( [ null ] );
		} );

		it( 'should emit an error for an unknown term that is not an IP', async () => {
			mockAllUsersApi( [] );
			const wrapper = getWrapper();
			await wrapper.find( '.cdx-text-input__input' ).setValue( 'NonexistentUser' );
			await flushPromises();
			wrapper.vm.validate();
			expect( lastEmitted( wrapper, 'validate' ) )
				.toStrictEqual( [ 'nosuchusershort' ] );
		} );

		it( 'should emit an error for a range wider than the CIDR limit', async () => {
			mockAllUsersApi( [] );
			mw.util.isIPAddress = jest.fn().mockReturnValue( true );
			mw.util.isIPv4Address = jest.fn().mockReturnValue( true );
			const wrapper = getWrapper( { includeIps: true, cidrLimitIpv4: 16, cidrLimitIpv6: 19 } );
			await wrapper.find( '.cdx-text-input__input' ).setValue( '1.2.3.0/8' );
			await flushPromises();
			wrapper.vm.validate();
			expect( lastEmitted( wrapper, 'validate' ) )
				.toStrictEqual( [ 'ip_range_toolarge' ] );
		} );

		it( 'should emit a null error for a range within the CIDR limit', async () => {
			mockAllUsersApi( [] );
			mw.util.isIPAddress = jest.fn().mockReturnValue( true );
			mw.util.isIPv4Address = jest.fn().mockReturnValue( true );
			const wrapper = getWrapper( { includeIps: true, cidrLimitIpv4: 16, cidrLimitIpv6: 19 } );
			await wrapper.find( '.cdx-text-input__input' ).setValue( '1.2.3.0/24' );
			await flushPromises();
			wrapper.vm.validate();
			expect( lastEmitted( wrapper, 'validate' ) ).toStrictEqual( [ null ] );
		} );

		it( 'should emit the validation message when HTML constraints fail', async () => {
			mockAllUsersApi( [] );
			const wrapper = getWrapper();
			const input = wrapper.find( '.cdx-text-input__input' );
			await input.setValue( 'ExampleUser' );
			await flushPromises();
			input.element.setCustomValidity( 'Custom constraint message' );
			wrapper.vm.validate();
			expect( lastEmitted( wrapper, 'validate' ) )
				.toStrictEqual( [ 'Custom constraint message' ] );
		} );

		it( 'should emit a null error for an IP when no CIDR limits are given', async () => {
			mockAllUsersApi( [] );
			mw.util.isIPAddress = jest.fn().mockReturnValue( true );
			mw.util.isIPv4Address = jest.fn().mockReturnValue( true );
			const wrapper = getWrapper( { includeIps: true } );
			await wrapper.find( '.cdx-text-input__input' ).setValue( '1.2.3.0/8' );
			await flushPromises();
			wrapper.vm.validate();
			expect( lastEmitted( wrapper, 'validate' ) ).toStrictEqual( [ null ] );
		} );

		it( 'should emit an error for an IP when includeIps is false', async () => {
			mockAllUsersApi( [] );
			mw.util.isIPAddress = jest.fn().mockReturnValue( true );
			mw.util.isIPv4Address = jest.fn().mockReturnValue( true );
			const wrapper = getWrapper( { cidrLimitIpv4: 16 } );
			await wrapper.find( '.cdx-text-input__input' ).setValue( '1.2.3.0/8' );
			await flushPromises();
			wrapper.vm.validate();
			expect( lastEmitted( wrapper, 'validate' ) )
				.toStrictEqual( [ 'nosuchusershort' ] );
		} );

		it( 'should emit an error for a range when excludeIpRanges is true', async () => {
			mockAllUsersApi( [] );
			mw.util.isIPAddress = jest.fn().mockReturnValue( true );
			mw.util.isIPv4Address = jest.fn().mockReturnValue( true );
			const wrapper = getWrapper( { includeIps: true, excludeIpRanges: true } );
			await wrapper.find( '.cdx-text-input__input' ).setValue( '1.2.3.0/24' );
			await flushPromises();
			wrapper.vm.validate();
			expect( lastEmitted( wrapper, 'validate' ) )
				.toStrictEqual( [ 'ip_range_invalid' ] );
		} );

		it( 'should emit a null error for a single IP when excludeIpRanges is true', async () => {
			mockAllUsersApi( [] );
			mw.util.isIPAddress = jest.fn().mockReturnValue( true );
			mw.util.isIPv4Address = jest.fn().mockReturnValue( true );
			const wrapper = getWrapper( { includeIps: true, excludeIpRanges: true } );
			await wrapper.find( '.cdx-text-input__input' ).setValue( '1.2.3.4' );
			await flushPromises();
			wrapper.vm.validate();
			expect( lastEmitted( wrapper, 'validate' ) ).toStrictEqual( [ null ] );
		} );

		it( 'should emit a null error for an empty value', () => {
			const wrapper = getWrapper();
			wrapper.vm.validate();
			expect( lastEmitted( wrapper, 'validate' ) ).toStrictEqual( [ null ] );
			expect( mw.message ).not.toHaveBeenCalledWith( 'nosuchusershort', '' );
		} );
	} );

	// The debounce and the abortable request exist only in a browser: the
	// shared mocks run a debounced call at once and return a plain promise.
	// The race needs both, so this block puts them back.
	describe( 'a value committed before the debounce fires', () => {
		let realDebounce, realGet;

		beforeEach( () => {
			jest.useFakeTimers();
			realDebounce = mw.util.debounce;
			realGet = mw.Api.prototype.get;
			mw.util.debounce = ( fn, wait ) => {
				let timer;
				return ( ...args ) => {
					clearTimeout( timer );
					timer = setTimeout( () => fn( ...args ), wait );
				};
			};
			mw.Api.prototype.get = jest.fn( () => {
				let reject;
				const promise = new Promise( ( resolve, rejectFn ) => {
					reject = rejectFn;
					setTimeout(
						() => resolve( { query: { allusers: [ { name: 'ExampleUser' } ] } } ),
						50
					);
				} );
				promise.abort = () => reject( new Error( 'aborted' ) );
				return promise;
			} );
		} );

		afterEach( () => {
			jest.useRealTimers();
			mw.util.debounce = realDebounce;
			mw.Api.prototype.get = realGet;
		} );

		// Pasting a name and leaving the field at once: the debounced request
		// is still due when the value is committed.
		it( 'should not report an unknown user for a name that is there', async () => {
			const wrapper = getWrapper();
			const input = wrapper.find( '.cdx-text-input__input' );
			await input.setValue( 'ExampleUser' );
			await input.trigger( 'change' );
			jest.advanceTimersByTime( 60 );
			await flushPromises();
			// The debounced call now runs, for the value that is on its way.
			jest.advanceTimersByTime( 300 );
			await flushPromises();

			expect( wrapper.emitted( 'validate' ).flat() )
				.not.toContain( 'nosuchusershort' );
		} );

		it( 'should ask for the results of a value only once', async () => {
			const wrapper = getWrapper();
			const input = wrapper.find( '.cdx-text-input__input' );
			await input.setValue( 'ExampleUser' );
			await input.trigger( 'change' );
			jest.advanceTimersByTime( 60 );
			await flushPromises();

			// The explicit update joins the debounced one, rather than
			// aborting it and asking for the same results again.
			expect( mw.Api.prototype.get ).toHaveBeenCalledTimes( 1 );
		} );
	} );

	describe( 'model value', () => {
		it( 'should update the input when the parent changes the model value', async () => {
			const wrapper = getWrapper( { modelValue: 'ExampleUser' } );
			await wrapper.setProps( { modelValue: '1.2.3.0/24' } );
			expect( wrapper.vm.currentSearchTerm ).toBe( '1.2.3.0/24' );
		} );

		it( 'should keep the input when the parent clears the model value', async () => {
			// The parent may reset the model value while the user types an
			// invalid target, which must not wipe out what they typed.
			const wrapper = getWrapper( { modelValue: 'ExampleUser' } );
			await wrapper.setProps( { modelValue: '' } );
			expect( wrapper.vm.currentSearchTerm ).toBe( 'ExampleUser' );
		} );
	} );

	describe( 'focus', () => {
		it( 'should focus the input via the exposed focus() method', () => {
			const wrapper = getWrapper();
			wrapper.vm.focus();
			expect( document.activeElement )
				.toBe( wrapper.find( '.cdx-text-input__input' ).element );
		} );

		it( 'should re-focus the input when the clear button is clicked', async () => {
			const wrapper = getWrapper( { modelValue: 'ExampleUser', clearable: true } );
			await wrapper.find( '.cdx-text-input__clear-icon' ).trigger( 'click' );
			expect( document.activeElement )
				.toBe( wrapper.find( '.cdx-text-input__input' ).element );
		} );
	} );

	describe( 'clearing', () => {
		it( 'should reset the state and tell the parent when cleared', async () => {
			mockAllUsersApi( [ { name: 'ExampleUser' } ] );
			const wrapper = getWrapper( { modelValue: 'ExampleUser', clearable: true } );
			await wrapper.find( '.cdx-text-input__input' ).setValue( 'Example' );
			await flushPromises();
			expect( wrapper.vm.menuItems ).toHaveLength( 1 );

			await wrapper.find( '.cdx-text-input__clear-icon' ).trigger( 'click' );
			await flushPromises();
			expect( wrapper.find( '.cdx-text-input__input' ).element.value ).toBe( '' );
			expect( wrapper.vm.currentSearchTerm ).toBe( '' );
			expect( wrapper.vm.selection ).toBeNull();
			expect( wrapper.vm.menuItems ).toStrictEqual( [] );
			expect( lastEmitted( wrapper, 'update:modelValue' ) ).toStrictEqual( [ null ] );
			expect( wrapper.emitted( 'clear' ) ).toHaveLength( 1 );
		} );
	} );
} );
