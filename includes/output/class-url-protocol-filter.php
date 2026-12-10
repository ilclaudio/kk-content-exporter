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
 * administrator. The attributes are read and written with `WP_HTML_Tag_Processor`, which decodes the
 * entities first, so a protocol typed as entities is recognized too. Allowed, relative and fragment URLs
 * stay as they are.
 */
final class Url_Protocol_Filter {

	/**
	 * Attributes that hold one URL.
	 */
	private const URL_ATTRIBUTES = array( 'href', 'src', 'action', 'formaction', 'cite', 'poster', 'background', 'xlink:href' );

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

		$protocols = wp_allowed_protocols();
		$processor = new WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag() ) {
			foreach ( self::URL_ATTRIBUTES as $attribute ) {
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
}
