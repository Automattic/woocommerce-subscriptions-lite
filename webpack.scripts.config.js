/**
 * Classic-scripts build (admin bundles).
 *
 * Settings and management share one DataViews runtime and stylesheet.
 * Management loads its list, detail and action dialog on demand.
 *
 * This config owns `build/scripts/` outright: Interactivity API view modules
 * (ESM script modules) are NOT built here - ALL of them live in
 * `webpack.modules.config.js` and emit into `build/modules/`. With one
 * compilation per output directory, the default output-clean semantics apply
 * as-is (wp-scripts keeps `fonts/` and `images/`), with no cross-bundle
 * `keep` carve-outs.
 */

const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const WooCommerceDependencyExtractionWebpackPlugin = require( '@woocommerce/dependency-extraction-webpack-plugin' );
const path = require( 'path' );

const sharedPlugins = defaultConfig.plugins.filter(
	( plugin ) =>
		plugin.constructor.name !== 'DependencyExtractionWebpackPlugin' &&
		plugin.constructor.name !== 'CopyPlugin'
);

module.exports = {
	...defaultConfig,
	entry: {
		'admin-dataviews': {
			import: [
				'@wordpress/dataviews/wp',
				'./client/admin-react/dataviews/style.scss',
			],
			// Changing a page chunk should only invalidate its small URL map.
			runtime: 'admin-runtime',
		},
		'admin-settings': {
			import: './client/admin-react/index.js',
			dependOn: 'admin-dataviews',
		},
		'admin-management': {
			import: './client/admin-react/management/index.js',
			dependOn: 'admin-dataviews',
		},
		'admin-php': path.resolve(
			process.cwd(),
			'client',
			'admin-php',
			'index.js'
		),
		'checkout-filters': path.resolve(
			process.cwd(),
			'client',
			'frontend',
			'checkout',
			'index.js'
		),
	},
	output: {
		...defaultConfig.output,
		uniqueName: 'woocommerce-subscriptions-lite',
		path: path.resolve( process.cwd(), 'build', 'scripts' ),
	},
	plugins: [
		...sharedPlugins,
		new WooCommerceDependencyExtractionWebpackPlugin(),
	],
};
