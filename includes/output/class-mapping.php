<?php
/**
 * Format of the mapping of a feed: vocabulary, limits and reading.
 *
 * @package KKCE
 */

namespace KKCE\Output;

defined( 'ABSPATH' ) || exit;

/**
 * The mapping says which JSON keys a feed exports and where each value comes from.
 *
 * It is stored as JSON text with a version number:
 *
 *     { "version": 1, "rows": [ { "key": "title", "kind": "field", "type": "string",
 *                                  "sources": { "*": [ "core.title" ] } } ] }
 *
 * A row is "output key + value rule": `kind` says which rule it is and `type` the expected type of the
 * output. The mapping is a contract: every row writes its key in every item, with `null` when the rule
 * gives no value (decision of 2026-11-11: there is no missing-value policy). This class holds the
 * vocabulary and reads the text; `Mapping_Validator` checks a mapping and gives its canonical form. Pure logic: no
 * WordPress function is called, so everything here is tested without WordPress.
 */
final class Mapping {

	/**
	 * Version of the format written today. A mapping with another version is refused.
	 */
	public const VERSION = 1;

	/**
	 * Maximum number of rows of a mapping.
	 */
	public const MAX_ROWS = 100;

	/**
	 * Maximum length of the output key of a row.
	 */
	public const KEY_MAX_LENGTH = 64;

	/**
	 * Maximum size of the JSON text of a mapping, in bytes: of the submitted text and of the stored one.
	 */
	public const MAX_BYTES = 262144;

	/**
	 * Maximum nesting of the JSON text: the real mapping needs six levels.
	 */
	public const MAX_DEPTH = 8;

	/**
	 * Rule kinds that exist today.
	 */
	public const KINDS = array( 'field', 'fixed', 'template', 'lookup', 'condition' );

	/**
	 * Operators of a `condition` row. The first two take no text, `one_of` takes a list of texts, the
	 * others one text.
	 */
	public const OPERATORS = array( 'empty', 'not_empty', 'equals', 'not_equals', 'one_of', 'contains' );

	/**
	 * Output types of a `template` row: its result is always a text, plain or HTML (`auto` is plain text).
	 */
	public const TEMPLATE_TYPES = array( 'auto', 'string', 'html' );

	/**
	 * Expected types of the output of a row. `auto` uses the declared type of the source.
	 */
	public const TYPES = array( 'auto', 'string', 'html', 'number', 'boolean', 'datetime', 'url', 'list' );

	/**
	 * Options of a `field` row: the only names a row can set, each exactly true or false. Which sources accept
	 * them is said by the catalog.
	 */
	public const OPTIONS = array( 'shortcodes', 'raw' );

	/**
	 * Groups of source identifiers (`group.name`): the first part says who provides the value.
	 */
	public const SOURCE_GROUPS = array( 'core', 'meta', 'taxonomy', 'image', 'language', 'acf', 'cmb2' );

	/**
	 * Format of a source identifier: a group, a dot and a name. Whether the group is known is checked apart.
	 */
	public const SOURCE_PATTERN = '/\A([a-z][a-z0-9]*)\.([A-Za-z0-9_.:-]{1,191})\z/';

	/**
	 * A mapping with no rows, in the current version.
	 *
	 * @return array{version: int, rows: list<array<string, mixed>>}
	 */
	public static function blank(): array {
		return array(
			'version' => self::VERSION,
			'rows'    => array(),
		);
	}

	/**
	 * Reads the JSON text of a mapping.
	 *
	 * Only the text is read: whether the content is a valid mapping is decided by
	 * `Mapping_Validator`. A JSON object `{}` and a list `[]` both give an empty array.
	 *
	 * @param mixed $json Stored or submitted text.
	 * @return array<mixed>|null The decoded JSON object or list, or null when the value is not a string,
	 *                           is empty, is larger than the limit, is nested too deep, is not valid
	 *                           JSON or is a scalar.
	 */
	public static function decode( $json ): ?array {
		if ( ! is_string( $json ) || '' === $json || strlen( $json ) > self::MAX_BYTES ) {
			return null;
		}

		$data = json_decode( $json, true, self::MAX_DEPTH );

		return is_array( $data ) ? $data : null;
	}

	/**
	 * Applies a function to the free texts of a canonical mapping: the texts that the administrator types, as
	 * opposed to keys, rules, types, sources and options, which the validator checks against closed lists.
	 *
	 * The free texts are the values of a Fixed value row, the templates, the texts to match of a lookup table
	 * and of a condition, and the fixed text of an output (a line of a lookup table, its default, "then" and
	 * "else" of a condition). Values that are not strings (numbers, `true`, `false`) are left as they are.
	 *
	 * The function also learns whether a text is written as HTML: the templates (a text template loses its
	 * tags on output anyway) and the fixed texts of a row of type HTML. The texts to match are compared with
	 * the values of the sources and the fixed texts of the other types are converted to text, a URL, a number
	 * and so on: they are plain text.
	 *
	 * @param array<mixed> $mapping Canonical mapping (`Mapping_Validator::parse()`).
	 * @param callable     $change  Function applied to each free text and whether it is HTML (`Feed_Meta`).
	 * @return array<mixed> The mapping with its free texts changed.
	 *
	 * @phpstan-param callable(string, bool): string $change
	 */
	public static function map_free_texts( array $mapping, callable $change ): array {
		foreach ( (array) ( $mapping['rows'] ?? array() ) as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$html   = 'html' === ( $row['type'] ?? null );
			$plain  = static fn( $value ) => is_string( $value ) ? $change( $value, false ) : $value;
			$fixed  = static fn( $value ) => is_string( $value ) ? $change( $value, $html ) : $value;
			$output = static function ( $value ) use ( $fixed ) {
				if ( is_array( $value ) && array_key_exists( 'fixed', $value ) ) {
					$value['fixed'] = $fixed( $value['fixed'] );
				}
				return $value;
			};

			if ( isset( $row['values'] ) && is_array( $row['values'] ) ) {
				$row['values'] = array_map( $fixed, $row['values'] );
			}
			if ( isset( $row['templates'] ) && is_array( $row['templates'] ) ) {
				$row['templates'] = array_map( static fn( $value ) => is_string( $value ) ? $change( $value, true ) : $value, $row['templates'] );
			}
			if ( isset( $row['cases'] ) && is_array( $row['cases'] ) ) {
				foreach ( $row['cases'] as $position => $case ) {
					if ( is_array( $case ) ) {
						$case['match']             = $plain( $case['match'] ?? '' );
						$case['output']            = $output( $case['output'] ?? array() );
						$row['cases'][ $position ] = $case;
					}
				}
			}
			if ( array_key_exists( 'matches', $row ) ) {
				$row['matches'] = is_array( $row['matches'] ) ? array_map( $plain, $row['matches'] ) : $plain( $row['matches'] );
			}
			foreach ( array( 'default', 'then', 'else' ) as $field ) {
				if ( array_key_exists( $field, $row ) ) {
					$row[ $field ] = $output( $row[ $field ] );
				}
			}
			$mapping['rows'][ $index ] = $row;
		}

		return $mapping;
	}

	/**
	 * Proposes an output key for a source: the name of the source, made valid.
	 *
	 * `core.title` gives `title`, `meta._price` gives `price`. Characters that are not allowed in a key
	 * become `_`, underscores, dots and dashes at the ends are removed, and the result is cut to the
	 * maximum length.
	 *
	 * @param string $source Source identifier (`group.name`).
	 * @return string The proposed key, or an empty string when none can be proposed (no group, no name,
	 *                or a name made only of digits).
	 */
	public static function suggest_key( string $source ): string {
		$parts = explode( '.', $source, 2 );
		if ( 2 !== count( $parts ) ) {
			return '';
		}

		$key = preg_replace( '/[^A-Za-z0-9_.-]/', '_', $parts[1] );
		$key = trim( substr( trim( (string) $key, '_.-' ), 0, self::KEY_MAX_LENGTH ), '_.-' );

		if ( '' === $key || ctype_digit( $key ) ) {
			return '';
		}

		return $key;
	}

	/**
	 * Every source a well-formed row reads, in the order of the row: the places of the chains of a `field` row,
	 * the placeholders of the templates of a `template` row (alternatives included), the inputs of a `lookup` or
	 * `condition` row, then the sources of its outputs (cases and default of a table, `then` and `else` of a
	 * condition). The one traversal of the sources of a row: the validators derive their views from it.
	 *
	 * @param array<mixed> $row A well-formed row (its maps and outputs have the shapes of the format).
	 * @return list<array{0: string, 1: string, 2: string}> Field that holds the source, post type of the entry
	 *                                                      (`*` for the general entry and for the outputs,
	 *                                                      which apply to every post type) and source.
	 */
	public static function row_sources( array $row ): array {
		$sources = array();

		$maps = array(
			'field'     => 'sources',
			'template'  => 'templates',
			'lookup'    => 'inputs',
			'condition' => 'inputs',
		);
		$kind = $row['kind'] ?? '';
		$name = $maps[ $kind ] ?? '';
		foreach ( '' === $name ? array() : (array) ( $row[ $name ] ?? array() ) as $scope => $entry ) {
			$entries = match ( $kind ) {
				'field'    => (array) $entry,
				'template' => Template::sources( Template::parse( $entry )['parts'] ),
				default    => array( $entry ),
			};
			foreach ( $entries as $source ) {
				$sources[] = array( $name, (string) $scope, (string) $source );
			}
		}

		$outputs = array();
		if ( 'lookup' === $kind ) {
			foreach ( (array) ( $row['cases'] ?? array() ) as $case ) {
				$outputs[] = array( 'cases', is_array( $case ) ? $case['output'] ?? null : null );
			}
			$outputs[] = array( 'default', $row['default'] ?? null );
		} elseif ( 'condition' === $kind ) {
			$outputs[] = array( 'then', $row['then'] ?? null );
			$outputs[] = array( 'else', $row['else'] ?? null );
		}
		foreach ( $outputs as list( $field, $output ) ) {
			if ( is_array( $output ) && is_string( $output['source'] ?? null ) ) {
				$sources[] = array( $field, '*', $output['source'] );
			}
		}

		return $sources;
	}
}
