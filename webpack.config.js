/**
 * Extends the @wordpress/scripts config: React and @wordpress/* packages are
 * externals (WordPress already ships them), so our bundle only carries our code.
 */
const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

// Screen stylesheets (e.g. the setup wizard's) also get a hash so updates bust caches.
const plugins = defaultConfig.plugins.map( ( plugin ) => {
	if ( plugin.constructor && plugin.constructor.name === 'MiniCssExtractPlugin' ) {
		plugin.options.chunkFilename = 'chunks/[name].[contenthash:8].css';
	}
	return plugin;
} );

module.exports = {
	...defaultConfig,
	plugins,
	entry: {
		admin: path.resolve( __dirname, 'assets/src/admin/index.js' ),
		editor: path.resolve( __dirname, 'assets/src/blocks/editor.js' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'assets/build' ),
		// Each admin screen is its own chunk, loaded only on that screen. The hash busts caches on updates.
		chunkFilename: 'chunks/[name].[contenthash:8].js',
	},
};
