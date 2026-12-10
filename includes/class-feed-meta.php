<?php
/**
 * Configuration meta of a feed: keys, registration, sanitizers and readers.
 *
 * @package KKCE
 */

namespace KKCE;

defined( 'ABSPATH' ) || exit;

/**
 * Keys and sanitizers of the post meta that store the configuration of a `kkce_feed`.
 *
 * Separate from `Feed_Post_Type` (the registration of the post type itself) because the meta of a feed
 * are many and grow with the mapping. The meta are registered on `init` by `register()`.
 */
final class Feed_Meta {

	/**
	 * Meta key: post types the feed reads its contents from. Multiple meta: one row per post type.
	 */
	public const META_POST_TYPE = '_kkce_post_type';

	/**
	 * Meta key: mapping of the feed, as JSON text (see `Output\Mapping`). Empty when the feed has none.
	 */
	public const META_MAPPING = '_kkce_mapping';

	/**
	 * Meta key: who can read the feed (`public` or `authenticated`).
	 */
	public const META_ACCESS = '_kkce_access';

	/**
	 * Meta key: whether the endpoint of the feed answers.
	 */
	public const META_ACTIVE = '_kkce_active';

	/**
	 * Meta key: items per page.
	 */
	public const META_PER_PAGE = '_kkce_per_page';

	/**
	 * Meta key: the slug that a feed restored from the trash could not get back, because another feed uses it.
	 * The editor shows it until the feed gets a slug. Not registered: it is never edited, only written by
	 * `Feed_Post_Type::protect_slug()` and removed by the editor.
	 */
	public const META_TAKEN_SLUG = '_kkce_taken_slug';

	/**
	 * Access value: anyone can read the feed.
	 */
	public const ACCESS_PUBLIC = 'public';

	/**
	 * Access value: only an authenticated user with the export capability can read the feed.
	 */
	public const ACCESS_AUTHENTICATED = 'authenticated';

	/**
	 * Default number of items per page.
	 */
	public const DEFAULT_PER_PAGE = 50;

	/**
	 * Registers the configuration meta of a feed. Hooked on `init` by `Plugin::boot()`.
	 *
	 * The meta are never exposed in REST, are sanitized on every write and can be edited only by
	 * users who can edit the feed.
	 *
	 * The source post types are a multiple meta (one row per post type, sanitized row by row, no
	 * serialization), so feeds can be searched by post type with a meta query. It has no default: for a
	 * multiple meta WordPress would return the default as a list of one value. Read it with `post_types()`.
	 *
	 * @return void
	 */
	public static function register(): void {
		$common = array(
			'single'        => true,
			'show_in_rest'  => false,
			'auth_callback' => array( self::class, 'can_edit_meta' ),
		);

		register_post_meta(
			Feed_Post_Type::POST_TYPE,
			self::META_POST_TYPE,
			array(
				'single'            => false,
				'type'              => 'string',
				'sanitize_callback' => array( self::class, 'sanitize_post_type' ),
			) + $common
		);
		register_post_meta(
			Feed_Post_Type::POST_TYPE,
			self::META_MAPPING,
			$common + array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( self::class, 'sanitize_mapping' ),
			)
		);
		register_post_meta(
			Feed_Post_Type::POST_TYPE,
			self::META_ACCESS,
			$common + array(
				'type'              => 'string',
				'default'           => self::ACCESS_PUBLIC,
				'sanitize_callback' => array( self::class, 'sanitize_access' ),
			)
		);
		register_post_meta(
			Feed_Post_Type::POST_TYPE,
			self::META_ACTIVE,
			$common + array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => array( self::class, 'sanitize_active' ),
			)
		);
		register_post_meta(
			Feed_Post_Type::POST_TYPE,
			self::META_PER_PAGE,
			$common + array(
				'type'              => 'integer',
				'default'           => self::DEFAULT_PER_PAGE,
				'sanitize_callback' => array( self::class, 'sanitize_per_page' ),
			)
		);
	}

	/**
	 * Source post types of a feed, as a clean list in the saved order.
	 *
	 * A feed saved with one row (also an empty one, as the first version did) gives a list of one post
	 * type, or an empty list.
	 *
	 * @param int $feed_id ID of the feed.
	 * @return list<string>
	 */
	public static function post_types( int $feed_id ): array {
		return self::sanitize_post_types( get_post_meta( $feed_id, self::META_POST_TYPE, false ) );
	}

	/**
	 * Mapping of a feed, read back and checked again.
	 *
	 * The text is checked on every read, not only on write: a value stored outside the sanitizer (damaged
	 * database, direct write) gives an empty mapping, never a half-read one.
	 *
	 * @param int $feed_id ID of the feed.
	 * @return array{version: int, rows: list<array<string, mixed>>}
	 */
	public static function mapping( int $feed_id ): array {
		return Output\Mapping_Validator::parse( get_post_meta( $feed_id, self::META_MAPPING, true ) ) ?? Output\Mapping::blank();
	}

	/**
	 * Saves the mapping of a feed from its JSON text.
	 *
	 * WordPress removes the backslashes of a meta value, and a JSON text has many (`\"`, `è`): the text
	 * goes through `wp_slash()` so that it is stored as it is. The sanitizer still checks it, and stores an
	 * empty string when the mapping is not valid: callers that must report the errors validate first.
	 *
	 * @param int    $feed_id ID of the feed.
	 * @param string $json    JSON text of the mapping.
	 * @return void
	 */
	public static function save_mapping( int $feed_id, string $json ): void {
		update_post_meta( $feed_id, self::META_MAPPING, wp_slash( $json ) );
	}

	/**
	 * Whether a user can edit the configuration meta of a feed.
	 *
	 * Used as `auth_callback` of the protected meta: it follows the capabilities of the post type.
	 *
	 * @param mixed $allowed  Result of the default check (ignored).
	 * @param mixed $meta_key Meta key (ignored).
	 * @param mixed $post_id  ID of the feed.
	 * @param mixed $user_id  ID of the user.
	 * @return bool
	 */
	public static function can_edit_meta( $allowed, $meta_key, $post_id, $user_id ): bool {
		unset( $allowed, $meta_key );

		return user_can( (int) $user_id, 'edit_post', (int) $post_id );
	}

	/**
	 * Keeps the key of a source post type only when it is exactly a post type key (`Feed_Validator::POST_TYPE_PATTERN`).
	 *
	 * A value in another form (capitals, spaces, markup, too long) is damaged or written by other code: it gives an
	 * empty string, so the row is dropped, never repaired into a real post type that would widen the export.
	 * Checking that the post type exists and is public belongs to the validation of the feed.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_post_type( $value ): string {
		return is_string( $value ) && 1 === preg_match( Feed_Validator::POST_TYPE_PATTERN, $value ) ? $value : '';
	}

	/**
	 * Cleans a list of source post types: every value through `sanitize_post_type()`, then without the
	 * dropped values and duplicates, in the original order. Anything that is not an array gives an
	 * empty list.
	 *
	 * @param mixed $values Raw values.
	 * @return list<string>
	 */
	public static function sanitize_post_types( $values ): array {
		if ( ! is_array( $values ) ) {
			return array();
		}

		$keys = array_map( array( self::class, 'sanitize_post_type' ), $values );

		return array_values( array_unique( array_filter( $keys, static fn( string $key ): bool => '' !== $key ) ) );
	}

	/**
	 * Sanitizes the free texts of a canonical mapping (values, templates, texts to match, fixed outputs), for
	 * every user: also with `unfiltered_html` (operator decision of 2026-12-08), because a feed is read by other
	 * systems and its texts must not depend on the capability of who saved them. Texts written as HTML
	 * (`Output\Mapping::map_free_texts()`) go through `wp_kses_post()`, as the content of a post; the other ones
	 * are plain text (`sanitize_plain_text()`).
	 *
	 * The other parts of a mapping (keys, rules, types, sources, options) are checked against closed lists by
	 * `Mapping_Validator`, so they are never arbitrary.
	 *
	 * @param array<mixed> $mapping Canonical mapping.
	 * @return array<mixed> The mapping, with its free texts sanitized.
	 */
	public static function sanitize_free_texts( array $mapping ): array {
		return Output\Mapping::map_free_texts( $mapping, static fn( string $text, bool $html ): string => $html ? wp_kses_post( $text ) : self::sanitize_plain_text( $text ) );
	}

	/**
	 * A free text that is not HTML: every tag goes (`wp_kses()`
	 * with no allowed tag), then the characters that kses turned into entities come back (`&`, `<`, `>` and
	 * quotes), so a text to match or a URL keeps what was typed. Such a text is never written as HTML: it is
	 * compared, or converted to its type on output.
	 *
	 * The step is repeated until the text no longer changes, so a tag typed as entities (`&lt;script&gt;`)
	 * does not come back as a tag. The result is stable: sanitizing it again gives it back unchanged, so the meta
	 * sanitizer, which runs this a second time when the mapping is stored, keeps the text that was checked and
	 * previewed. A text that does not settle within the rounds (a tag written as entities many times) cannot be
	 * made stable: it becomes empty, which the validation refuses where a text is required.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function sanitize_plain_text( string $text ): string {
		// Scripts and styles go with their content, as in wp_strip_all_tags(): kses keeps it as text before
		// WordPress 7, so the result would depend on the version.
		$text = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', '', $text );

		for ( $round = 0; $round < 5; $round++ ) {
			$plain = wp_specialchars_decode( wp_kses( $text, 'strip' ), ENT_QUOTES );
			if ( $plain === $text ) {
				return $plain;
			}
			$text = $plain;
		}

		// The tags left by the last round go; the result is kept only when another round would not change it.
		$text = wp_kses( $text, 'strip' );

		return wp_specialchars_decode( wp_kses( $text, 'strip' ), ENT_QUOTES ) === $text ? $text : '';
	}

	/**
	 * Checks the JSON text of a mapping sent by the editor, the one check of the save and of the preview, so the
	 * preview shows what the feed would export and refuses what the save refuses: validated against the catalog,
	 * its free texts sanitized by `sanitize_free_texts()`, then validated again, so a mapping that the sanitizing
	 * makes invalid is refused with its errors.
	 *
	 * @param mixed           $text    JSON text received.
	 * @param Sources\Catalog $catalog Catalog of the post types of the feed.
	 * @return array{mapping: array{version: int, rows: list<array<string, mixed>>}|null, errors: list<array{row: int, field: string, code: string}>}
	 *         The canonical, sanitized mapping with no errors, or no mapping and every error found.
	 */
	public static function check_submitted_mapping( $text, Sources\Catalog $catalog ): array {
		$result = Output\Catalog_Validator::validate_text( $text, $catalog, 'wp_json_encode' );
		if ( null !== $result['mapping'] ) {
			$result = Output\Catalog_Validator::validate_text( wp_json_encode( self::sanitize_free_texts( $result['mapping'] ) ), $catalog, 'wp_json_encode' );
		}

		return $result;
	}

	/**
	 * Checks a mapping before it is stored and gives the canonical JSON text of a valid one.
	 *
	 * A sanitizer cannot refuse a value, so a text that is not a valid mapping (damaged JSON, unknown
	 * version or kind, a rule that breaks the format) gives an empty string: no mapping, which is always
	 * safe because nothing is exported without a mapping. The editor reports the errors before saving.
	 * The text is encoded as WordPress does (ASCII only, `\uXXXX` for accents), so it does not depend on the
	 * character set of the database. A canonical text larger than `Mapping::MAX_BYTES` is not stored either.
	 * The free texts go through `sanitize_free_texts()`; a mapping that this makes invalid is not stored.
	 *
	 * @param mixed $value Raw value.
	 * @return string Canonical JSON text, or an empty string.
	 */
	public static function sanitize_mapping( $value ): string {
		$mapping = Output\Mapping_Validator::parse( $value );
		if ( null === $mapping ) {
			return '';
		}

		$mapping = Output\Mapping_Validator::parse( wp_json_encode( self::sanitize_free_texts( $mapping ) ) );
		if ( null === $mapping ) {
			return '';
		}

		// The canonical text can be larger than the submitted one (accents become `\uXXXX`): a text above
		// the limit would be refused when read, and the feed would lose its mapping without notice.
		$json = wp_json_encode( $mapping );

		return is_string( $json ) && strlen( $json ) <= Output\Mapping::MAX_BYTES ? $json : '';
	}

	/**
	 * Restricts the access to the two known values, failing closed: only the exact value `public`
	 * opens a feed, anything else (unknown, empty, wrong case, damaged) gives `authenticated`.
	 *
	 * A feed without the meta is still public: WordPress returns the registered default `public`
	 * when no value is stored, so this function only judges values that are actually present.
	 *
	 * @param mixed $value Raw value.
	 * @return string `public` or `authenticated`.
	 */
	public static function sanitize_access( $value ): string {
		return self::ACCESS_PUBLIC === $value ? self::ACCESS_PUBLIC : self::ACCESS_AUTHENTICATED;
	}

	/**
	 * Converts the active flag to a strict boolean: only `true`, `1` and `'1'` enable the feed.
	 *
	 * @param mixed $value Raw value.
	 * @return bool
	 */
	public static function sanitize_active( $value ): bool {
		return true === $value || 1 === $value || '1' === $value;
	}

	/**
	 * Converts the items per page to an integer of at least 1; anything else gives the default.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public static function sanitize_per_page( $value ): int {
		if ( is_string( $value ) && ctype_digit( $value ) ) {
			$value = (int) $value;
		}

		if ( ! is_int( $value ) || $value < 1 ) {
			return self::DEFAULT_PER_PAGE;
		}

		return $value;
	}
}
