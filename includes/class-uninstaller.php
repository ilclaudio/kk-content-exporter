<?php
/**
 * Removal of the plugin data when the plugin is deleted.
 *
 * @package KKCE
 */

namespace KKCE;

use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes what the plugin stores, but only when the administrator turned on "Delete all the data of
 * the plugin when the plugin is deleted" in the settings.
 *
 * Called by `uninstall.php`, the only place where data is removed. The plugin is not loaded at that
 * time, so the post type of the feeds is not registered: the feeds are found and deleted by their
 * post type name. A setting that is missing or damaged means "keep the data".
 */
final class Uninstaller {

	/**
	 * Feeds deleted in one round, so that a site with many feeds does not load them all at once.
	 */
	private const BATCH = 100;

	/**
	 * Removes the feeds with their meta, editor error transients, settings and capability when requested.
	 *
	 * @return void
	 */
	public static function run(): void {
		if ( ! Settings::get()['remove_data'] ) {
			return;
		}

		self::delete_feeds();
		self::delete_editor_transients();
		delete_option( Settings::OPTION );
		self::remove_capability();
	}

	/**
	 * Deletes every feed, in every status (the trash included), with its meta.
	 *
	 * @return void
	 */
	private static function delete_feeds(): void {
		do {
			$feeds = get_posts(
				array(
					'post_type'     => Feed_Post_Type::POST_TYPE,
					'post_status'   => get_post_stati(),
					'numberposts'   => self::BATCH,
					'fields'        => 'ids',
					'no_found_rows' => true,
				)
			);

			$deleted = 0;
			foreach ( $feeds as $feed_id ) {
				// Returns the deleted post, or false or null when it could not be deleted.
				if ( wp_delete_post( $feed_id, true ) ) {
					++$deleted;
				}
			}
			// A round that deleted nothing would repeat forever.
		} while ( array() !== $feeds && $deleted > 0 );
	}

	/**
	 * Deletes database-backed editor errors and their timeouts, including expired and orphaned rows.
	 *
	 * WordPress has no API to enumerate transient names. Only the two editor prefixes are queried,
	 * then the exact user/feed ID suffix is checked before deletion through the option/transient APIs.
	 * External caches cannot be enumerated portably: entries without database rows expire normally.
	 *
	 * @return void
	 */
	private static function delete_editor_transients(): void {
		global $wpdb;

		// Uninstall-only discovery has no core API and must read current rows without caching.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No core API enumerates transients; uninstall only, prepared query of the two editor prefixes.
		$option_names = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( '_transient_kkce_feed_errors_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_kkce_feed_errors_' ) . '%',
				$wpdb->esc_like( '_transient_kkce_mapping_refused_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_kkce_mapping_refused_' ) . '%'
			)
		);

		$keys = array();
		foreach ( $option_names as $option_name ) {
			if ( is_string( $option_name ) && 1 === preg_match( '/\A_transient_(?:timeout_)?(kkce_(?:feed_errors|mapping_refused)_[0-9]+_[0-9]+)\z/', $option_name, $matches ) ) {
				$keys[ $matches[1] ] = true;
			}
		}

		foreach ( array_keys( $keys ) as $key ) {
			delete_transient( $key );
			// Also remove orphaned timeouts and database rows left behind after switching to an external cache.
			delete_option( '_transient_timeout_' . $key );
			delete_option( '_transient_' . $key );
		}
	}

	/**
	 * Removes the export capability from every role and from every user who received it directly.
	 *
	 * @return void
	 */
	private static function remove_capability(): void {
		foreach ( wp_roles()->role_objects as $role ) {
			$role->remove_cap( Plugin::READ_EXPORT_CAPABILITY );
		}

		$user_ids = get_users(
			array(
				'capability' => Plugin::READ_EXPORT_CAPABILITY,
				'fields'     => 'ID',
			)
		);

		foreach ( $user_ids as $user_id ) {
			( new WP_User( (int) $user_id ) )->remove_cap( Plugin::READ_EXPORT_CAPABILITY );
		}
	}
}
