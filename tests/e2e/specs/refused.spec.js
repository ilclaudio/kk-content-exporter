/**
 * A mapping refused by the server is not kept: after the save the editor shows the saved mapping and lists the
 * errors of the mapping that was sent.
 *
 * @package KKCE
 */

const { test, expect } = require( '@playwright/test' );
const { createFixtures, cleanupFixtures } = require( '../support/wp' );
const { openFeed } = require( '../support/editor' );

test.afterEach( () => {
	cleanupFixtures();
} );

test( 'a refused mapping keeps the saved one and lists its errors', async ( { page } ) => {
	const pageErrors = [];
	page.on( 'pageerror', error => pageErrors.push( error.message ) );
	const data = createFixtures( 'refused', {
		post_types: [ 'post' ],
		posts: [ { title: 'E2E refused' } ],
		rows: [ { key: 'saved', kind: 'fixed', type: 'string', values: { '*': 'x' } } ],
	} );
	const box = await openFeed( page, data.feed );

	// A mapping that the editor would not build, sent as a tampered request would: an output key in a wrong
	// format, an unknown setting and a script in a template.
	const refused = {
		version: 1,
		rows: [ { key: 'bad key', kind: 'template', type: 'string', templates: { '*': '<script>alert(1)</script>' }, note: 'x' } ],
	};
	await box.locator( 'input[name="kkce_feed[mapping]"]' ).evaluate( ( input, value ) => {
		input.value = value;
	}, JSON.stringify( refused ) );
	await page.getByRole( 'button', { name: 'Update' } ).click();

	const notice = box.locator( '.kkce-mapping-refused' );
	await expect( notice ).toContainText( 'The mapping you sent was not saved' );
	await expect( notice ).toContainText( 'Row 1, JSON key: not valid' );
	await expect( notice ).toContainText( 'Row 1: a setting that is not expected' );
	await expect( notice ).not.toContainText( 'note' );
	// The saved mapping is shown, and nothing of the refused one.
	await expect( box.getByRole( 'group', { name: /^Row \d+/ } ) ).toHaveCount( 1 );
	await expect( box.getByRole( 'group', { name: 'Row 1: saved' } ) ).toBeVisible();
	await expect( box ).not.toContainText( 'bad key' );
	expect( JSON.parse( await box.locator( 'input[name="kkce_feed[mapping]"]' ).inputValue() ).rows ).toEqual( [ { key: 'saved', kind: 'fixed', type: 'string', values: { '*': 'x' } } ] );

	// The errors are shown once: opening the feed again shows no notice.
	await openFeed( page, data.feed );
	await expect( box.locator( '.kkce-mapping-refused' ) ).toHaveCount( 0 );
	expect( pageErrors ).toEqual( [] );
} );

test( 'after a refused save an empty saved mapping is not replaced by the proposed rows', async ( { page } ) => {
	const data = createFixtures( 'refused-empty', {
		post_types: [ 'post', 'page' ],
		posts: [ { title: 'E2E refused empty' } ],
		pages: [ { title: 'E2E refused empty page' } ],
	} );
	const box = await openFeed( page, data.feed );
	const field = box.locator( 'input[name="kkce_feed[mapping]"]' );

	// With two post types the catalog proposes the row `type` for an empty mapping that is not touched.
	await expect( box.getByRole( 'group', { name: 'Row 1: type' } ) ).toBeVisible();

	await field.evaluate( ( input, value ) => {
		input.value = value;
	}, JSON.stringify( { version: 1, rows: [ { key: 'bad key', kind: 'field', type: 'string', sources: { '*': [ 'core.title' ] } } ] } ) );
	await page.getByRole( 'button', { name: /^(Update|Publish|Save Draft)$/ } ).first().click();

	// The notice says that the saved mapping is shown: the saved mapping is empty, and stays empty.
	await expect( box.locator( '.kkce-mapping-refused' ) ).toContainText( 'The mapping you sent was not saved' );
	await expect( box.getByRole( 'group', { name: /^Row \d+/ } ) ).toHaveCount( 0 );
	expect( JSON.parse( await field.inputValue() ).rows ).toEqual( [] );
} );
