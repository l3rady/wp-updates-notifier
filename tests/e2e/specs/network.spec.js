// axe and keyboard checks of the network settings screen (#360), on a multisite with the plugin network-activated
// (`make a11y-ms`, A11Y_MULTISITE=1). It sits in the network admin's own chrome and prints its notices itself.
// Run only there.
const { test, expect } = require( '@playwright/test' );
const { NETWORK_SETTINGS, scan, describe, watchConsole } = require( './helpers' );

const FREQUENCY = 'input[name="sc_wpun_settings[frequency]"]';

async function expectClean( page, what, errors ) {
	const violations = await scan( page );
	expect( violations, `${ violations.length } axe violation(s) on ${ what }\n\n${ describe( violations ) }\n` ).toEqual( [] );
	expect( errors, `console errors on ${ what }` ).toEqual( [] );
}

// Submit the General tab with the browser's own checks off, so only the server answers.
async function submit( page ) {
	await page.locator( 'form.sc-wpun-settings-form, .wrap form:has(button[type=submit])' ).first().evaluate( ( form ) => ( form.noValidate = true ) );
	await Promise.all( [ page.waitForURL( /settings-updated=true/ ), page.getByRole( 'button', { name: 'Save settings' } ).click() ] );
}

test( 'axe: network General tab', async ( { page } ) => {
	const errors = watchConsole( page );
	await page.goto( NETWORK_SETTINGS );
	await expect( page.locator( '.wrap' ) ).toBeVisible();
	await expect( page.locator( FREQUENCY ).first() ).toBeVisible();
	await expectClean( page, 'the network General tab', errors );
} );

test( 'keyboard: network General tab', async ( { page } ) => {
	await page.goto( NETWORK_SETTINGS );
	await expect( page.locator( FREQUENCY ).first() ).toBeVisible();

	// Start at the top of .wrap: Chromium continues from the last focused place.
	await page.evaluate( () => {
		const wrap = document.querySelector( '.wrap' );
		wrap.setAttribute( 'tabindex', '-1' );
		wrap.focus();
		wrap.removeAttribute( 'tabindex' );
	} );

	const reached = [];
	for ( let i = 0; i < 60; i++ ) {
		await page.keyboard.press( 'Tab' );
		const focus = await page.evaluate( () => {
			const e = document.activeElement;
			const wrap = document.querySelector( '.wrap' );
			if ( ! e || ! wrap.contains( e ) ) {
				return null;
			}
			const s = getComputedStyle( e );
			const alpha = ( c ) => ( c.startsWith( 'rgba' ) ? Number( c.split( ',' )[ 3 ].replace( ')', '' ) ) : 1 );
			const rect = e.getBoundingClientRect();
			return {
				name: e.localName + ( e.name ? `[name="${ e.name }"]` : '' ) + ( e.type === 'radio' ? ` (${ e.value })` : '' ),
				top: Math.round( rect.top + window.scrollY ),
				indicator: ( s.outlineStyle !== 'none' && parseFloat( s.outlineWidth ) > 0 && alpha( s.outlineColor ) > 0 ) || s.boxShadow !== 'none',
				style: `outline: ${ s.outlineStyle } ${ s.outlineWidth } ${ s.outlineColor }; box-shadow: ${ s.boxShadow }`,
				submit: e.type === 'submit',
			};
		} );
		if ( null === focus ) {
			if ( reached.length ) {
				break; // Focus left .wrap at the end.
			}
			continue;
		}
		reached.push( focus );
	}

	const names = reached.map( ( f ) => f.name );
	const problems = [];
	// Every field is reached (a group of radio buttons once, as Tab does), and the save button comes last.
	for ( const field of [ 'frequency', 'notify_core', 'notify_plugins', 'notify_themes', 'hide_updates', 'download_links' ] ) {
		if ( ! names.some( ( n ) => n.startsWith( `input[name="sc_wpun_settings[${ field }]"]` ) ) ) {
			problems.push( `not reached by Tab: ${ field }` );
		}
	}
	if ( ! reached.length || ! reached[ reached.length - 1 ].submit ) {
		problems.push( 'the save button is not the last stop' );
	}
	for ( let i = 1; i < reached.length; i++ ) {
		if ( reached[ i ].top < reached[ i - 1 ].top - 8 ) {
			problems.push( `out of visual order: ${ reached[ i ].name } comes after ${ reached[ i - 1 ].name }` );
		}
	}
	for ( const f of reached ) {
		if ( ! f.indicator ) {
			problems.push( `no visible focus indicator: ${ f.name } (${ f.style })` );
		}
	}
	expect( problems, `${ problems.length } keyboard problem(s)\nTab order: ${ names.join( ' > ' ) }\n` ).toEqual( [] );
} );

test( 'axe: network General tab with a validation error', async ( { page } ) => {
	const errors = watchConsole( page );
	await page.goto( NETWORK_SETTINGS );
	// A value the server rejects: no real choice has it.
	await page.locator( FREQUENCY ).first().evaluate( ( radio ) => ( radio.value = 'not-a-frequency' ) );
	await page.locator( FREQUENCY ).first().check();
	await submit( page );

	await expect( page.locator( '.sc-wpun-form-errors' ).first() ).toBeVisible();
	await expect( page.locator( '.sc-wpun-field-error' ).first() ).toBeVisible();
	await expectClean( page, 'the network General tab after a failed save', errors );
} );

test( 'axe: network General tab with "Settings saved"', async ( { page } ) => {
	const errors = watchConsole( page );
	await page.goto( NETWORK_SETTINGS );
	await submit( page );

	await expect( page.locator( '.notice-success, #setting-error-settings_updated' ).filter( { hasText: 'Settings saved' } ).first() ).toBeVisible();
	await expectClean( page, 'the network General tab after a save', errors );
} );
