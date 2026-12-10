<?php
/**
 * Export of one item with the mapping of a feed.
 *
 * @package KKCE
 */

namespace KKCE\Output;

use KKCE\Sources\Core_Provider;
use KKCE\Sources\Language_Provider;
use KKCE\Sources\Meta_Provider;
use KKCE\Sources\Taxonomy_Provider;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Computes the exported object of one item: the link between the rules (`Rule_Evaluator`) and WordPress.
 *
 * The values are computed as an anonymous visitor: the current user becomes nobody for the whole item
 * and is always restored, also when the computation fails. Dynamic blocks, shortcodes and filters
 * run with the target post and its loop globals; the previous post context is restored in `finally`.
 * Those that depend on the user give what a visitor sees, and an authenticated feed or the preview of an
 * administrator export the same data as a public feed. Every source is read at most once per item and per set of options, and
 * the values are normalized to the types of the rows (declared types of the sources for `auto`).
 */
final class Item_Exporter {

	/**
	 * Object exported for an item.
	 *
	 * @param WP_Post      $post       Item.
	 * @param array<mixed> $mapping    Mapping of the feed (canonical form).
	 * @param string[]     $post_types Post types of the feed, to decide the type `auto` on the whole feed; empty for
	 *                                 the post type of the item only.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param list<string> $post_types
	 */
	public static function export( WP_Post $post, array $mapping, array $post_types = array() ): array {
		$context_names = array( 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages' );
		$context       = array_intersect_key( $GLOBALS, array_flip( $context_names ) );
		$previous      = get_current_user_id();
		$values        = array();
		$read          = static function ( string $source, array $options = array() ) use ( $post, &$values ) {
			$key = $source . '|' . wp_json_encode( $options );
			if ( ! array_key_exists( $key, $values ) ) {
				$values[ $key ] = self::read( $post, $source, $options );
			}

			return $values[ $key ];
		};

		wp_set_current_user( 0 );

		try {
			$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Block context and template tags require the target post; restored in finally.
			setup_postdata( $post );

			$item = Rule_Evaluator::evaluate_mapping( $mapping, $post->post_type, $read, self::declared_types( array() === $post_types ? array( $post->post_type ) : $post_types ), self::origin() );

			return self::filter_template_urls( $item, $mapping );
		} finally {
			// Restore the exact previous loop state, including unset globals and explicit nulls.
			foreach ( $context_names as $kkce_context_name ) {
				unset( $GLOBALS[ $kkce_context_name ] );
				if ( array_key_exists( $kkce_context_name, $context ) ) {
					// These names belong to WordPress's loop globals and must retain their core names.
					// PHPCS flags the dynamic assignment, although the loop variable is already prefixed.
					$GLOBALS[ $kkce_context_name ] = $context[ $kkce_context_name ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restores only the saved WordPress loop globals, not plugin globals.
				}
			}
			wp_set_current_user( $previous );
		}
	}

	/**
	 * The values of the templates of type HTML with only allowed protocols in their URL attributes
	 * (`Url_Protocol_Filter`): a placeholder can write a value into an `href` written by the administrator.
	 * Other rows write a whole value, never inside an attribute of the administrator, and are not changed.
	 *
	 * @param array<string, mixed> $item    Exported object of the item.
	 * @param array<mixed>         $mapping Mapping of the feed (canonical form).
	 * @return array<string, mixed>
	 */
	private static function filter_template_urls( array $item, array $mapping ): array {
		foreach ( is_array( $mapping['rows'] ?? null ) ? $mapping['rows'] : array() as $row ) {
			if ( ! is_array( $row ) || 'template' !== ( $row['kind'] ?? null ) || 'html' !== ( $row['type'] ?? null ) ) {
				continue;
			}

			$key = $row['key'] ?? null;
			if ( is_string( $key ) && is_string( $item[ $key ] ?? null ) ) {
				$item[ $key ] = Url_Protocol_Filter::filter( $item[ $key ] );
			}
		}

		return $item;
	}

	/**
	 * Declared type of the known sources of a feed, for the rows with the type `auto`: the core ones, the language
	 * ones, the taxonomies (list, text for the first term) and the post meta. A post meta can be registered with a
	 * different type in each post type: its type is the common one over the post types of the feed (text when they
	 * differ), so a key has the same JSON type in every item of the feed.
	 *
	 * @param string[] $post_types Post types of the feed.
	 * @return callable(string): ?string Gives null for a source of unknown type (it counts as text).
	 *
	 * @phpstan-param list<string> $post_types
	 */
	private static function declared_types( array $post_types ): callable {
		$core = Core_Provider::types() + Language_Provider::types();
		$meta = array_map( array( Meta_Provider::class, 'declared_types' ), $post_types );

		return static function ( string $source ) use ( $core, $meta ): ?string {
			$known = $core[ $source ] ?? Taxonomy_Provider::declared_type( $source );
			if ( null !== $known ) {
				return $known;
			}

			$types = array_map( static fn( callable $declared ): ?string => $declared( $source ), $meta );

			return array() === array_filter( $types, static fn( ?string $type ): bool => null !== $type ) ? null : Normalizer::common_type( $types );
		};
	}

	/**
	 * Origin of the site (scheme, host and port of the home URL), to make root-relative URLs absolute.
	 *
	 * @return string Empty when the home URL cannot be read.
	 */
	private static function origin(): string {
		$parts = wp_parse_url( home_url() );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return '';
		}

		return $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}

	/**
	 * Value of a source for an item, from the provider of its group.
	 *
	 * @param WP_Post      $post    Item.
	 * @param string       $source  Source identifier.
	 * @param array<mixed> $options Options of the mapping row.
	 * @return mixed The value, or null when the source does not exist (its provider is not available yet,
	 *               or it has no value for this item).
	 */
	private static function read( WP_Post $post, string $source, array $options ) {
		return match ( explode( '.', $source, 2 )[0] ) {
			'core'     => Core_Provider::value( $post, $source, $options ),
			'language' => Language_Provider::value( $post, $source ),
			'meta'     => Meta_Provider::value( $post, $source ),
			'taxonomy' => Taxonomy_Provider::value( $post, $source ),
			default    => null,
		};
	}
}
