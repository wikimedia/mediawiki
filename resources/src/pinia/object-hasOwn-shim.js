/* eslint-disable es-x/no-object-hasown */
if ( !Object.hasOwn ) {
	// An arrow function, so it has no prototype and cannot be called with new
	const hasOwn = ( obj, key ) => {
		// Check obj before converting key, like the spec
		if ( obj === null || obj === undefined ) {
			throw new TypeError( 'Cannot convert undefined or null to object' );
		}
		return Object.prototype.hasOwnProperty.call( obj, key );
	};
	Object.defineProperty( Object, 'hasOwn', { configurable: true, writable: true, value: hasOwn } );
}
