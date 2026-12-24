<?php
/**
 * Uninstall. Store data is kept unless the store owner opted in to removal
 * (Settings → General → "Delete all store data when ZestCart is deleted").
 *
 * With that on, this removes ZestCart's tables, every zestcart_* option and transient, its
 * scheduled tasks, its customer role and capability, and the protected download files.
 * Scheduled tasks are always cleared, data or not. On multisite, every site is cleaned up.
 * Users who had only a ZestCart role get the site's default role instead, so none is left
 * without a role. Add-on drafts in uploads/zestcart/addons are developers' own code and stay.
 *
 * @package ZestCart
 */

declare( strict_types = 1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once plugin_dir_path( __FILE__ ) . 'includes/Database/Schema.php';

/**
 * Cleans up the current site.
 */
function zestcart_uninstall_site(): void {
	// Scheduled tasks: always cleared (they'd call code that's gone).
	foreach ( (array) _get_cron_array() as $zestcart_events ) {
		foreach ( array_keys( (array) $zestcart_events ) as $zestcart_hook ) {
			if ( str_starts_with( (string) $zestcart_hook, 'zestcart_' ) ) {
				wp_clear_scheduled_hook( (string) $zestcart_hook );
			}
		}
	}

	$zestcart_settings = (array) get_option( 'zestcart_settings', array() );
	if ( empty( $zestcart_settings['remove_data_on_uninstall'] ) && ! get_option( 'zestcart_remove_data_on_uninstall' ) ) {
		return;
	}

	global $wpdb;

	foreach ( \ZestCart\Database\Schema::table_names() as $zestcart_table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $zestcart_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		// The same table under the name versions before 0.1.16 used, if it was never renamed.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'zc_' . substr( $zestcart_table, strlen( \ZestCart\Database\Schema::PREFIX ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	// Every option and transient ZestCart wrote (settings, gateways, emails, currencies, extensions, licence…).
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	foreach ( array( 'zestcart\_%', '\_transient\_zestcart\_%', '\_transient\_timeout\_zestcart\_%', '\_site\_transient\_zestcart\_%', '\_site\_transient\_timeout\_zestcart\_%' ) as $zestcart_like ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $zestcart_like ) );
	}
	// phpcs:enable
	wp_cache_flush();

	// Users with a ZestCart role keep an account: they get the site's default role when ZestCart's goes.
	$zestcart_roles   = array( 'zestcart_customer', 'zestcart_shop_manager', 'zestcart_shop_staff' );
	$zestcart_default = (string) get_option( 'default_role', 'subscriber' );
	$zestcart_default = in_array( $zestcart_default, $zestcart_roles, true ) || ! get_role( $zestcart_default ) ? 'subscriber' : $zestcart_default;
	foreach ( get_users(
		array(
			'role__in' => $zestcart_roles,
			'fields'   => 'ID',
			'blog_id'  => get_current_blog_id(),
		)
	) as $zestcart_user_id ) {
		$zestcart_user = new WP_User( (int) $zestcart_user_id );
		foreach ( $zestcart_roles as $zestcart_role_name ) {
			$zestcart_user->remove_role( $zestcart_role_name );
		}
		if ( ! $zestcart_user->roles ) {
			$zestcart_user->add_role( $zestcart_default );
		}
	}

	// Role and capability.
	foreach ( wp_roles()->role_objects as $zestcart_role ) {
		$zestcart_role->remove_cap( 'manage_zestcart' );
		$zestcart_role->remove_cap( 'zestcart_manage_orders' );
	}
	remove_role( 'zestcart_customer' );
	remove_role( 'zestcart_shop_manager' );
	remove_role( 'zestcart_shop_staff' );

	// Protected download files, and the PDF documents' working folder (font cache and temporary files).
	// uploads/zestcart/addons holds developers' own add-on drafts and stays.
	foreach ( array( 'zestcart/downloads', 'zestcart/documents', 'zestcart_uploads', 'zestcart-documents' ) as $zestcart_folder ) {
		$zestcart_dir = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . $zestcart_folder;
		if ( ! is_dir( $zestcart_dir ) ) {
			continue;
		}
		$zestcart_files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $zestcart_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $zestcart_files as $zestcart_file ) {
			$zestcart_file->isDir() ? rmdir( $zestcart_file->getPathname() ) : wp_delete_file( $zestcart_file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		rmdir( $zestcart_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
	// uploads/zestcart itself, unless add-on drafts are still in it.
	$zestcart_root = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'zestcart';
	if ( is_dir( $zestcart_root ) && ! array_diff( (array) scandir( $zestcart_root ), array( '.', '..', '.htaccess', 'index.html' ) ) ) {
		wp_delete_file( $zestcart_root . '/.htaccess' );
		wp_delete_file( $zestcart_root . '/index.html' );
		rmdir( $zestcart_root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $zestcart_site_id ) {
		switch_to_blog( (int) $zestcart_site_id );
		zestcart_uninstall_site();
		restore_current_blog();
	}
} else {
	zestcart_uninstall_site();
}
