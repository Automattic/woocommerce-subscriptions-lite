/**
 * Blocks build: the scripts and styles that each `src/blocks/<block>/block.json` names, into
 * `build/blocks/<block>/`, next to a copy of the block.json that PHP registers.
 *
 * This is the default build of `wp-scripts build --experimental-modules`, except that
 * `@woocommerce/*` imports become dependencies on WooCommerce's scripts.
 */

const defaultConfigs = require( '@wordpress/scripts/config/webpack.config' );
const WooCommerceDependencyExtractionWebpackPlugin = require( '@woocommerce/dependency-extraction-webpack-plugin' );

if ( ! Array.isArray( defaultConfigs ) ) {
	throw new Error(
		'The blocks build needs the --experimental-modules flag so @wordpress/scripts exposes its module configuration.'
	);
}

const [ scriptConfig, moduleConfig ] = defaultConfigs;

module.exports = [
	{
		...scriptConfig,
		plugins: [
			...scriptConfig.plugins.filter(
				( plugin ) =>
					plugin.constructor.name !==
					'DependencyExtractionWebpackPlugin'
			),
			new WooCommerceDependencyExtractionWebpackPlugin(),
		],
	},
	moduleConfig,
];
