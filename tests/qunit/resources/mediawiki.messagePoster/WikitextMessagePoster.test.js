QUnit.module( 'mediawiki.messagePoster.WikitextMessagePoster', QUnit.newMwEnvironment(), () => {
	// Post through a real mw.Api and return the parameters of the edit request
	async function post( sandbox, subject, body, options ) {
		const api = new mw.Api();
		const stub = sandbox.stub( api, 'postWithEditToken' )
			.returns( $.Deferred().resolve( { edit: { result: 'Success' } } ).promise() );
		const poster = new mw.messagePoster.WikitextMessagePoster( new mw.Title( 'User talk:Example' ), api );
		await poster.post( subject, body, options );
		return stub.firstCall.args[ 0 ];
	}

	QUnit.test( 'post() uses the subject as the summary by default', async function ( assert ) {
		const params = await post( this.sandbox, 'Hello', 'Body', { tags: 'example' } );
		assert.strictEqual( params.summary, 'Hello', 'summary' );
		assert.strictEqual( params.sectiontitle, undefined, 'no separate section title' );
		assert.strictEqual( params.tags, 'example', 'tags' );
		assert.strictEqual( params.text, 'Body\n\n~~~~', 'signature added' );
	} );

	QUnit.test( 'post() with a summary and no subject', async function ( assert ) {
		const params = await post( this.sandbox, '', '== Notice ==\nBody ~~~~', { summary: 'Notification' } );
		assert.strictEqual( params.summary, 'Notification', 'summary' );
		assert.strictEqual( params.sectiontitle, '', 'empty section title, so no extra heading' );
		assert.strictEqual( params.text, '== Notice ==\nBody ~~~~', 'body unchanged' );
	} );

	QUnit.test( 'post() with a summary and a subject', async function ( assert ) {
		const params = await post( this.sandbox, 'Hello', 'Body', { summary: 'Notification' } );
		assert.strictEqual( params.summary, 'Notification', 'summary' );
		assert.strictEqual( params.sectiontitle, 'Hello', 'subject kept as the section title' );
	} );
} );
