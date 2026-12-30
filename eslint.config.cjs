/**
 * ESLint flat config for WooCommerce Subscriptions Lite.
 *
 * Re-uses the @wordpress/scripts default flat config and appends one settings
 * block: WordPress and WooCommerce provide these packages at runtime
 * (externalised by the build, never bundled), so they are declared as core
 * modules to satisfy the import resolver without adding them as npm
 * dependencies.
 */
const defaultConfig = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	...defaultConfig,
	{
		settings: {
			'import/core-modules': [
				'@woocommerce/block-data',
				'@woocommerce/blocks-checkout',
				'@woocommerce/blocks-components',
				'@woocommerce/blocks-registry',
				'@woocommerce/price-format',
				'@woocommerce/settings',
				'@wordpress/block-editor',
				'@wordpress/blocks',
				'@wordpress/interactivity',
				'@wordpress/plugins',
				'jquery',
			],
		},
	},
];
