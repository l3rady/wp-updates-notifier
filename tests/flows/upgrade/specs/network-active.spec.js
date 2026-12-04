// The real 2.0.0 network-activated on a multisite (`make e2e-upgrade-ms`): it stored its settings, channels and run state
// as options of the main site. After the update to this version they are copied to the network (#85, ADR 0021), the
// channel ids are kept and the first check sends nothing it did not send before.
const { test, expect } = require( '@playwright/test' );
const h = require( '../../specs/helpers' );
const n = require( './network-helpers' );

test( 'a network-activated 2.0.0 is updated: its data moves to the network and the next check sends nothing new', async ( { request } ) => {
	// The setup asserts that 2.0.0 sent one email on its own check, so "nothing" below means something.
	const before = await n.freshNetwork( request, { networkWide: true } );

	await n.updateWithCli( request );
	expect( await h.wp( request, 'plugin', 'get', 'wp-updates-notifier', '--field=status' ) ).toBe( 'active-network' );

	// The first request of the new version copies the data (a WP-CLI call is one). Read it before anything else runs,
	// then check.
	await n.expectCopiedToNetwork( request, before );
	await h.runCheck( request );
	await h.expectNoMail( request );

	// Again, to be sure the second run is as quiet as the first.
	await h.runCheck( request );
	await h.expectNoMail( request );
	expect( Object.keys( await n.stored( request, 'network', 'sc_wpun_channels' ) ) ).toEqual( n.CHANNEL_IDS );
	await n.expectNoFatal( request );
} );
