// The real 2.0.0 activated on the main site only, not for the network (`make e2e-upgrade-ms`). After the update this
// version asks a network admin to network-activate it, in the admin and in Site Health, and sends nothing until then.
// Network-activating it copies the main site's settings and channels to the network (#85, ADR 0021).
const { test, expect } = require( '@playwright/test' );
const h = require( '../../specs/helpers' );
const n = require( './network-helpers' );

const TITLE = 'WP Updates Notifier is not network-activated';

test( 'a 2.0.0 activated on one site is updated: it asks for network activation, sends nothing, and moves its data when activated', async ( { page, request } ) => {
	const before = await n.freshNetwork( request, { networkWide: false } );

	await n.updateWithCli( request );
	expect( await h.wp( request, 'plugin', 'get', 'wp-updates-notifier', '--field=status' ) ).toBe( 'active' );

	// The main site's admin tells a super admin.
	await page.goto( '/wp-admin/' );
	const notice = page.locator( '.sc-wpun-network-notice' );
	await expect( notice ).toHaveCount( 1 );
	await expect( notice ).toContainText( TITLE );
	await expect( notice.locator( 'a' ) ).toHaveAttribute( 'href', /\/wp-admin\/network\/plugins\.php$/ );

	// Site Health has a critical result.
	await page.goto( '/wp-admin/site-health.php' );
	const critical = page.locator( '#health-check-issues-critical' );
	await expect( critical ).toContainText( TITLE );
	const result = JSON.parse(
		await h.wp( request, 'eval', 'echo wp_json_encode( ( new WPUN\\Admin\\Network_Activation_Notice() )->site_health_result() );' )
	);
	expect( result.status ).toBe( 'critical' );
	expect( result.test ).toBe( 'sc_wpun_network' );

	// A check sends nothing, and the network has none of the plugin's options (the dormant copy touches no options).
	await h.runCheck( request );
	await h.expectNoMail( request );
	for ( const name of [ 'sc_wpun_settings', 'sc_wpun_channels', 'sc_wpun_state' ] ) {
		expect( await n.stored( request, 'network', name ), `the network has no ${ name }` ).toBeNull();
	}
	expect( await n.stored( request, 'site', 'sc_wpun_channels' ), 'the site keeps its channels' ).toEqual( before.sc_wpun_channels );

	// Network-activating it copies what the main site had.
	await h.wp( request, 'plugin', 'activate', 'wp-updates-notifier', '--network' );
	expect( await h.wp( request, 'plugin', 'get', 'wp-updates-notifier', '--field=status' ) ).toBe( 'active-network' );
	await n.expectCopiedToNetwork( request, before );

	// The notice is gone, and the next check sends nothing 2.0.0 had not sent.
	await page.goto( '/wp-admin/' );
	await expect( page.locator( '.sc-wpun-network-notice' ) ).toHaveCount( 0 );
	await h.runCheck( request );
	await h.expectNoMail( request );
	await n.expectNoFatal( request );
} );
