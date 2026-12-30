/**
 * Jest config for JS unit tests.
 *
 * Extends the @wordpress/scripts unit preset and additionally transforms two
 * ESM-only modules, `uuid` and `@wordpress/theme`, which the components and
 * dataviews packages pull in and the default transformIgnorePatterns would
 * otherwise skip. `@wordpress/theme` ships `.mjs` files, which the preset's
 * transform pattern does not match.
 */

const defaultConfig = require( '@wordpress/scripts/config/jest-unit.config.js' );

const [ babelTransform ] = Object.values( defaultConfig.transform );

module.exports = {
	...defaultConfig,
	transform: { '\\.m?[jt]sx?$': babelTransform },
	transformIgnorePatterns: [
		'node_modules/(?!(.*/)?(uuid|@wordpress/theme)/)',
	],
};
