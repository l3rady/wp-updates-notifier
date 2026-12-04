// Playwright settings for `make a11y` (tests/e2e/run.sh). Runs inside the Playwright image, on the compose network.
const { defineConfig } = require( '@playwright/test' );

// `make a11y-ms` (A11Y_MULTISITE=1) runs only the network spec, on a multisite; `make a11y` runs all the others.
const multisite = !! process.env.A11Y_MULTISITE;

module.exports = defineConfig( {
	testDir: './specs',
	testMatch: '*.spec.js',
	testIgnore: multisite ? [ '**/!(network).spec.js' ] : [ '**/network.spec.js' ],
	outputDir: './reports/results',
	globalSetup: require.resolve( './specs/global-setup.js' ),
	// The checks only read, apart from the failed save, which stores one transient for the user. One worker keeps the
	// output in a fixed order.
	workers: 1,
	retries: 0,
	reporter: [ [ 'list' ], [ 'html', { outputFolder: './reports/html', open: 'never' } ] ],
	use: {
		baseURL: process.env.E2E_BASE_URL || 'http://wordpress:8080',
		storageState: './reports/auth.json',
		// A desktop width: core's list tables hide their secondary columns and show a toggle button below 782px.
		viewport: { width: 1280, height: 900 },
		trace: 'off',
	},
} );
