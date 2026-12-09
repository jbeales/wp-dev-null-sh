<?php
/**
 * Removes everything the plugin stored when it is deleted.
 *
 * The site's key is deleted here but stays approved on dev-null.sh until it
 * is revoked there, or with the Disconnect button before uninstalling.
 *
 * @package WP_Dev_Null_SH
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'wp_dev_null_sh_keypair' );
delete_option( 'wp_dev_null_sh_account' );
delete_option( 'wp_dev_null_sh_post_types' );
delete_option( 'wp_dev_null_sh_last_error' );
delete_transient( 'wp_dev_null_sh_pending_auth' );

foreach ( array( '_wp_dev_null_sh_commit_id', '_wp_dev_null_sh_url', '_wp_dev_null_sh_error', '_wp_dev_null_sh_lock' ) as $wp_dev_null_sh_meta_key ) {
	delete_post_meta_by_key( $wp_dev_null_sh_meta_key );
}
