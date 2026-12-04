// Shared by the network update specs (`make e2e-upgrade-ms`): a network with the real 2.0.0, configured and having run a
// check, then updated to the package of `make dist` (offered as 3.0.0) with WP-CLI.
const { expect } = require( '@playwright/test' );
const h = require( '../../specs/helpers' );

const FILE = 'wp-updates-notifier/wp-updates-notifier.php';
// What reset-ms.php stores on the main site, as 2.0.0 keeps it.
const CHANNEL_IDS = [ 'office_team', 'ops_oncall' ];
const OPTIONS = [ 'sc_wpun_settings', 'sc_wpun_settings_ver', 'sc_wpun_channels', 'sc_wpun_state' ];

// A stored value as JSON, null when the option does not exist. `where` is 'site' (the main site's options) or
// 'network' (the network's options).
async function stored( request, where, name ) {
	const fn = 'network' === where ? 'get_site_option' : 'get_option';
	return JSON.parse( await h.wp( request, 'eval', `echo wp_json_encode( ${ fn }( ${ JSON.stringify( name ) }, null ) );` ) );
}

// The real 2.0.0 on the network, configured, in the state `networkWide` says: active for the whole network, or only on the
// main site. It runs one real check with the fake updates, so its state records what it sent, and the mailbox is empty
// again afterwards. Returns what 2.0.0 stored on the main site.
async function freshNetwork( request, { networkWide } ) {
	await h.wp( request, '--skip-plugins', 'eval-file', '/upgrade/reset-ms.php' );
	await h.wp( request, 'plugin', 'activate', 'wp-updates-notifier', ...( networkWide ? [ '--network' ] : [] ) );
	expect( await h.wp( request, 'plugin', 'get', 'wp-updates-notifier', '--field=version' ) ).toBe( '2.0.0' );
	expect( await h.wp( request, 'plugin', 'get', 'wp-updates-notifier', '--field=status' ) ).toBe( networkWide ? 'active-network' : 'active' );
	// A real site has the event; activating from WP-CLI does not always schedule it.
	await h.wp( request, 'eval', 'if ( ! wp_next_scheduled( "sc_wpun_update_check" ) ) { wp_schedule_event( time(), "daily", "sc_wpun_update_check" ); }' );
	await h.clearMail( request );

	// 2.0.0's own check: it sends one email per channel, which is what the checks after the update must not repeat.
	await h.runCheck( request );
	const mails = await h.waitForMail( request, 2 );
	for ( const mail of mails ) {
		expect( mail.Text ).toContain( 'Example Contact Forms from version 3.4.1 to 3.5.0' );
	}
	expect( mails.flatMap( h.recipients ).sort() ).toEqual( [ 'office@example.com', 'oncall@example.com' ] );
	await h.clearMail( request );

	const before = {};
	for ( const name of OPTIONS ) {
		before[ name ] = await stored( request, 'site', name );
	}
	expect( Object.keys( before.sc_wpun_channels ) ).toEqual( CHANNEL_IDS );
	expect( before.sc_wpun_settings_ver ).toBe( '13.0' );
	expect( Object.keys( before.sc_wpun_state.channels ), '2.0.0 recorded what it sent, per channel' ).toEqual( CHANNEL_IDS );
	for ( const id of CHANNEL_IDS ) {
		expect( before.sc_wpun_state.channels[ id ].notified.plugin ).toMatchObject( { 'example-contact-forms/example-contact-forms.php': '3.5.0' } );
	}
	for ( const name of OPTIONS ) {
		expect( await stored( request, 'network', name ), `the network has no ${ name } yet` ).toBeNull();
	}
	return before;
}

// `wp plugin update`, as WP-CLI does for the offer of the stage mu-plugin: the same main file, 2.0.0 to 3.0.0. A plugin that
// was active stays active, so nothing needs to activate it again.
async function updateWithCli( request ) {
	const update = await h.wpResult( request, 'plugin', 'update', 'wp-updates-notifier' );
	expect( update.code, update.stderr ).toBe( 0 );
	expect( update.stdout ).toContain( 'wp-updates-notifier\t2.0.0\t3.0.0\tUpdated' );
	expect( await h.wp( request, 'plugin', 'get', 'wp-updates-notifier', '--field=version' ) ).toBe( '3.0.0' );
}

// What the network has: the main site's settings, channels (same ids, same content) and run state, copied under the
// same names; the main site's own copy untouched; and no mutes (2.0.0 had none).
async function expectCopiedToNetwork( request, before ) {
	const channels = await stored( request, 'network', 'sc_wpun_channels' );
	expect( Object.keys( channels ), 'the channel ids are kept' ).toEqual( CHANNEL_IDS );
	expect( channels ).toEqual( before.sc_wpun_channels );
	const settings = await stored( request, 'network', 'sc_wpun_settings' );
	expect( settings ).toMatchObject( before.sc_wpun_settings );
	expect( await stored( request, 'network', 'sc_wpun_settings_ver' ), 'the settings version is current' ).not.toBeNull();
	const state = await stored( request, 'network', 'sc_wpun_state' );
	expect( state.channels, 'the state of 2.0.0 is the network state' ).toEqual( before.sc_wpun_state.channels );
	const muted = await stored( request, 'network', 'sc_wpun_muted' );
	expect( muted === null || 0 === Object.keys( muted ).length, 'no mutes' ).toBe( true );
	// The main site keeps its options, so going back to 2.0.0 loses nothing.
	expect( await stored( request, 'site', 'sc_wpun_channels' ) ).toEqual( before.sc_wpun_channels );
	expect( await stored( request, 'site', 'sc_wpun_settings' ) ).toEqual( before.sc_wpun_settings );
}

// Updating must not cause a PHP fatal error, in the update or in the requests after it.
async function expectNoFatal( request ) {
	const log = await h.wp( request, 'eval', 'echo file_exists( WP_CONTENT_DIR . "/debug.log" ) ? file_get_contents( WP_CONTENT_DIR . "/debug.log" ) : "";' );
	expect( log, 'PHP fatal error in the log' ).not.toMatch( /PHP (Fatal|Parse) error|Uncaught/ );
}

module.exports = { FILE, CHANNEL_IDS, stored, freshNetwork, updateWithCli, expectCopiedToNetwork, expectNoFatal };
