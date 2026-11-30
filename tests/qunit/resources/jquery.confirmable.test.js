QUnit.module( 'jquery.confirmable', () => {

	QUnit.test( 'keeps the keyboard focus in the confirmation (T357669)', async ( assert ) => {
		const $link = $( '<a>' ).attr( 'href', '#' ).text( 'Do it' ).appendTo( '#qunit-fixture' );
		$link.confirmable( { handler: ( e ) => e.preventDefault() } );

		$link.trigger( 'focus' ).trigger( 'click' );
		await new Promise( ( resolve ) => {
			setTimeout( resolve, 10 );
		} );
		assert.strictEqual(
			document.activeElement,
			$( '#qunit-fixture .jquery-confirmable-button-yes' )[ 0 ],
			'focus moves to the "Yes" button'
		);

		$( '#qunit-fixture .jquery-confirmable-button-no' ).trigger( 'click' );
		assert.strictEqual( document.activeElement, $link[ 0 ], 'focus returns to the element after "No"' );
	} );

} );
