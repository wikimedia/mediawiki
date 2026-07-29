const util = require( '../../../resources/src/mediawiki.special.block/util.js' );

describe( 'util', () => {
	const formatTimestampCases = [
		{
			title: 'infinity',
			input: 'infinity',
			expected: 'infiniteblock'
		},
		{
			title: 'finite',
			input: '2029-09-20T14:31:51Z',
			expected: '2029-09-20T14:31:51.000Z'
		}
	];

	it.each( formatTimestampCases )( 'formatTimestamp', ( { input, expected } ) => {
		mw.util.isInfinity = jest.fn().mockReturnValue( input === 'infinity' );
		expect( util.formatTimestamp( input ) ).toBe( expected );
	} );
} );
