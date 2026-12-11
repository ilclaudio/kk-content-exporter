<?php
/**
 * Protocols allowed in the URL attributes of generated HTML.
 *
 * @package KKCE
 */

namespace KKCE\Output;

use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

/**
 * Removes the protocols that WordPress does not allow from the URL attributes of an HTML fragment, as
 * WordPress does for the content of a post (`wp_kses_bad_protocol()` with `wp_allowed_protocols()`).
 *
 * Used on the result of a template of type HTML: the values of its placeholders are escaped as text, which
 * keeps them from becoming markup but not from bringing `javascript:` into an `href` written by the
 * administrator. The attributes checked are those WordPress checks in post content, `wp_kses_uri_attributes()`
 * (read at every call, so its filter applies), plus `xlink:href`. They are read and written with
 * `WP_HTML_Tag_Processor`, which decodes the entities first, so a protocol typed as entities is recognized
 * too. Allowed, relative and fragment URLs stay as they are.
 */
final class Url_Protocol_Filter {

	/**
	 * URL attributes checked besides those of `wp_kses_uri_attributes()`.
	 */
	private const EXTRA_URL_ATTRIBUTES = array( 'xlink:href' );

	/**
	 * HTML whose URL attributes use only allowed protocols.
	 *
	 * @param string $html HTML fragment.
	 * @return string
	 */
	public static function filter( string $html ): string {
		if ( '' === $html || ! str_contains( $html, '<' ) ) {
			return $html;
		}

		$protocols  = wp_allowed_protocols();
		$attributes = self::url_attributes();
		$processor  = new WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag() ) {
			foreach ( $attributes as $attribute ) {
				$value = $processor->get_attribute( $attribute );
				if ( ! is_string( $value ) ) {
					continue;
				}

				$clean = wp_kses_bad_protocol( $value, $protocols );
				if ( $clean !== $value ) {
					$processor->set_attribute( $attribute, $clean );
				}
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Names of the attributes that hold one URL: those of `wp_kses_uri_attributes()` and the extra ones.
	 *
	 * @return list<string>
	 */
	private static function url_attributes(): array {
		return self::attribute_names( wp_kses_uri_attributes(), self::EXTRA_URL_ATTRIBUTES );
	}

	/**
	 * Attribute names from the result of the filter of WordPress, which other code can change, and the extra
	 * ones: lowercase, without duplicates. A result that is not an array is ignored, and so is every name that
	 * is not a non-empty string; the extra names are always checked.
	 *
	 * @param mixed    $filtered Names given by `wp_kses_uri_attributes()`.
	 * @param string[] $extra    Names always checked.
	 * @return list<string>
	 */
	private static function attribute_names( mixed $filtered, array $extra ): array {
		$names = array();
		foreach ( array_merge( is_array( $filtered ) ? $filtered : array(), $extra ) as $name ) {
			if ( is_string( $name ) && '' !== $name ) {
				$names[ strtolower( $name ) ] = true;
			}
		}

		return array_keys( $names );
	}
}
