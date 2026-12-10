<?php
/**
 * Check of a mapping against the catalog of its feed.
 *
 * @package KKCE
 */

namespace KKCE\Output;

use KKCE\Sources\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Full check of a mapping for a feed: the format (`Mapping_Validator`), then the sources against the catalog
 * of the post types of the feed. The preview and the save use this one function, `validate_text()`, on the
 * JSON text they receive.
 *
 * Catalog rules (decisions of 2026-11-13):
 * - every source must exist: in a map of post types, the entry of a post type of the feed uses the sources of
 *   that post type and the common ones; the general entry `*` and the outputs, which apply to every post type,
 *   use any source of the feed. An entry for a post type that the feed no longer reads is kept and not checked;
 * - a list cannot be the input of a lookup table, nor of a condition that compares texts (`equals`,
 *   `not_equals`, `one_of`);
 * - an option turned on (`true`; names and boolean values are checked by Mapping_Validator) must be accepted
 *   by a source in an active scope of the row; entries for unread post types do not contribute options.
 * - the saved form of the mapping (`\uXXXX` for the characters that are not ASCII, as `wp_json_encode()`
 *   writes it) must stay within `Mapping::MAX_BYTES`, otherwise the meta sanitizer would store nothing.
 * - fixed row values must not be empty strings: the editor omits them when serializing. Check this on
 *   submission, also after sanitizing, while keeping existing stored mappings readable.
 *
 * Errors use the shape of `Mapping_Validator::validate()`: codes `unknown` (source not in the catalog), `list`
 * and `not_allowed` (option), on the field that uses the source, once per field; `empty` for fixed values.
 *
 * Pure logic: no WordPress function is called.
 */
final class Catalog_Validator {

	/**
	 * Operators of a condition that compare texts, so they cannot read a list.
	 */
	private const TEXT_OPERATORS = array( 'equals', 'not_equals', 'one_of' );

	/**
	 * Checks the JSON text of a mapping for a feed: the preview and the save of the feed editor.
	 *
	 * @param mixed    $text    JSON text received.
	 * @param Catalog  $catalog Catalog of the post types of the feed.
	 * @param callable $encode  Encoder of the saved form (`wp_json_encode`), so this class calls no WordPress
	 *                          function.
	 * @return array{mapping: array{version: int, rows: list<array<string, mixed>>}|null, errors: list<array{row: int, field: string, code: string}>}
	 *         The canonical mapping with no errors, or no mapping and every error found (`json` for a text
	 *         that cannot be read, `too_large` for a text or a saved form over the limit).
	 *
	 * @phpstan-param callable(mixed): (string|false) $encode
	 */
	public static function validate_text( $text, Catalog $catalog, callable $encode ): array {
		$too_large = is_string( $text ) && strlen( $text ) > Mapping::MAX_BYTES;
		$decoded   = Mapping::decode( $text );
		if ( null === $decoded ) {
			return self::failure( array( self::mapping_error( $too_large ? 'too_large' : 'json' ) ) );
		}

		$checked = self::check( $decoded, $catalog );
		$mapping = $checked['mapping'];
		if ( null === $mapping ) {
			return self::failure( $checked['errors'] );
		}

		$saved = $encode( $mapping );
		if ( ! is_string( $saved ) || strlen( $saved ) > Mapping::MAX_BYTES ) {
			return self::failure( array( self::mapping_error( 'too_large' ) ) );
		}

		return array(
			'mapping' => $mapping,
			'errors'  => array(),
		);
	}

	/**
	 * Result of a refused text.
	 *
	 * @param list<array{row: int, field: string, code: string}> $errors Errors.
	 * @return array{mapping: null, errors: list<array{row: int, field: string, code: string}>}
	 */
	private static function failure( array $errors ): array {
		return array(
			'mapping' => null,
			'errors'  => $errors,
		);
	}

	/**
	 * Error of the whole mapping.
	 *
	 * @param string $code Error code.
	 * @return array{row: int, field: string, code: string}
	 */
	private static function mapping_error( string $code ): array {
		return array(
			'row'   => Mapping_Validator::MAPPING_ROW,
			'field' => '',
			'code'  => $code,
		);
	}

	/**
	 * Checks a decoded mapping for a feed.
	 *
	 * @param mixed   $mapping Decoded mapping (see `Mapping::decode()`).
	 * @param Catalog $catalog Catalog of the post types of the feed.
	 * @return list<array{row: int, field: string, code: string}> Every error found, in order of row; an
	 *                                                              empty list for a valid mapping.
	 */
	public static function validate( $mapping, Catalog $catalog ): array {
		return self::check( $mapping, $catalog )['errors'];
	}

	/**
	 * Checks a decoded mapping and gives its canonical form, normalized once: the format first, then, on a
	 * valid mapping, the sources against the catalog.
	 *
	 * @param mixed   $mapping Decoded mapping.
	 * @param Catalog $catalog Catalog of the feed.
	 * @return array{mapping: array{version: int, rows: list<array<string, mixed>>}|null, errors: list<array{row: int, field: string, code: string}>}
	 *         The canonical mapping (null when there is an error) and every error.
	 */
	private static function check( $mapping, Catalog $catalog ): array {
		$errors = Mapping_Validator::validate( $mapping );
		if ( array() !== $errors || ! is_array( $mapping ) ) {
			return array(
				'mapping' => null,
				'errors'  => $errors,
			);
		}

		$normalized = Mapping_Validator::normalize( $mapping );
		foreach ( $normalized['rows'] as $index => $row ) {
			$found = array();
			foreach ( self::row_errors( $row, $catalog ) as $error ) {
				$found[ $error[0] . ':' . $error[1] ] = $error;
			}
			foreach ( $found as $error ) {
				$errors[] = array(
					'row'   => $index,
					'field' => $error[0],
					'code'  => $error[1],
				);
			}
		}

		return array(
			'mapping' => array() === $errors ? $normalized : null,
			'errors'  => $errors,
		);
	}

	/**
	 * Errors of one row of a valid mapping.
	 *
	 * @param array<string, mixed> $row     Row in canonical form.
	 * @param Catalog              $catalog Catalog of the feed.
	 * @return list<array{0: string, 1: string}> Field and code of every error, in order.
	 */
	private static function row_errors( array $row, Catalog $catalog ): array {
		$errors = array();
		if ( 'fixed' === $row['kind'] && in_array( '', (array) $row['values'], true ) ) {
			$errors[] = array( 'values', 'empty' );
		}

		foreach ( Mapping::row_sources( $row ) as list( $field, $scope, $source ) ) {
			$types = $catalog->types_for( $source, $scope );
			if ( null === $types ) {
				continue;
			}

			if ( array() === $types ) {
				$errors[] = array( $field, 'unknown' );
			} elseif ( 'inputs' === $field && in_array( 'list', $types, true ) && self::compares_texts( $row ) ) {
				$errors[] = array( $field, 'list' );
			}
		}

		if ( 'field' === $row['kind'] && ! self::options_accepted( $row, $catalog ) ) {
			$errors[] = array( 'options', 'not_allowed' );
		}

		return $errors;
	}

	/**
	 * Whether the inputs of a row are compared with texts: a lookup table, or a condition with a text check.
	 *
	 * @param array<string, mixed> $row Row in canonical form.
	 * @return bool
	 */
	private static function compares_texts( array $row ): bool {
		return 'lookup' === $row['kind'] || ( 'condition' === $row['kind'] && in_array( $row['operator'], self::TEXT_OPERATORS, true ) );
	}

	/**
	 * Whether every option turned on in a `field` row is accepted by a source in an active scope.
	 *
	 * @param array<string, mixed> $row     Row in canonical form.
	 * @param Catalog              $catalog Catalog of the feed.
	 * @return bool
	 */
	private static function options_accepted( array $row, Catalog $catalog ): bool {
		$accepted = array();
		foreach ( Mapping::row_sources( $row ) as list( , $scope, $source ) ) {
			if ( null === $catalog->types_for( $source, $scope ) ) {
				// Ignore the unread scope without skipping the checks of the active sources.
				continue;
			}
			$accepted = array_merge( $accepted, $catalog->options_for( $source ) );
		}

		foreach ( (array) ( $row['options'] ?? array() ) as $name => $value ) {
			if ( ! empty( $value ) && ! in_array( (string) $name, $accepted, true ) ) {
				return false;
			}
		}

		return true;
	}
}
