<?php
/**
 * Unit tests of the check of a mapping against the catalog of a feed (pure logic, no mocks).
 *
 * @package KKCE
 */

use KKCE\Output\Catalog_Validator;
use KKCE\Output\Mapping;
use KKCE\Sources\Catalog;
use KKCE\Sources\Source;

/**
 * A valid mapping is also checked against the sources of the post types of its feed.
 */
class KKCE_Catalog_Validator_Unit_Test extends KKCE_Unit_Test_Case {

	/**
	 * Catalog of a feed with posts and events: common core fields, a list of the posts, a text of the events.
	 *
	 * @return Catalog
	 */
	private function catalog(): Catalog {
		return new Catalog(
			array(
				new Source( 'core.title', 'Title', '', 'string' ),
				new Source( 'core.id', 'ID', '', 'number' ),
				new Source( 'core.content', 'Content', '', 'html', array( 'raw', 'shortcodes' ) ),
				new Source( 'taxonomy.tags', 'Tags', 'post', 'list' ),
				new Source( 'taxonomy.place', 'Place', 'event', 'string' ),
			),
			array( 'post', 'event' )
		);
	}

	/**
	 * Errors of a mapping with the given rows, as `row:field:code` strings.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @return list<string>
	 */
	private function errors( array $rows ): array {
		return array_map(
			static fn( array $error ): string => $error['row'] . ':' . $error['field'] . ':' . $error['code'],
			Catalog_Validator::validate( array( 'version' => 1, 'rows' => $rows ), $this->catalog() )
		);
	}

	/**
	 * A row of the given kind with its fields.
	 *
	 * @param string               $kind   Kind.
	 * @param array<string, mixed> $fields Fields of the kind.
	 * @return array<string, mixed>
	 */
	private function row( string $kind, array $fields ): array {
		static $count = 0;
		++$count;

		return array_merge( array( 'key' => 'k' . $count, 'kind' => $kind ), $fields );
	}

	/**
	 * Submitted fixed values must not be empty; numeric zero and boolean false remain values.
	 */
	public function test_submitted_fixed_values_must_not_be_empty() {
		foreach ( array( array( '*' => '' ), array( '*' => 'A', 'post' => '' ) ) as $values ) {
			$this->assertSame( array( '0:values:empty' ), $this->errors( array( $this->row( 'fixed', array( 'values' => $values ) ) ) ) );
		}
		foreach ( array( 'A', 0, false ) as $value ) {
			$this->assertSame( array(), $this->errors( array( $this->row( 'fixed', array( 'values' => array( '*' => $value ) ) ) ) ) );
		}
	}

	/**
	 * Sources of the catalog give no error in every kind of row, also a source of one post type of the feed
	 * used for every post type.
	 */
	public function test_known_sources_are_accepted() {
		$rows = array(
			$this->row( 'field', array( 'sources' => array( '*' => array( 'taxonomy.place', 'core.title' ), 'post' => array( 'taxonomy.tags' ) ) ) ),
			$this->row( 'field', array( 'sources' => array( '*' => array( 'core.content' ) ), 'options' => array( 'raw' => true ) ) ),
			$this->row( 'fixed', array( 'values' => array( '*' => 'it' ) ) ),
			$this->row( 'template', array( 'templates' => array( '*' => '{core.title}[ – {taxonomy.place}] {taxonomy.tags}' ) ) ),
			$this->row( 'lookup', array( 'inputs' => array( '*' => 'core.title', 'event' => 'taxonomy.place' ), 'cases' => array( array( 'match' => 'a', 'output' => array( 'source' => 'taxonomy.tags' ) ) ), 'default' => array( 'source' => 'core.id' ) ) ),
			$this->row( 'condition', array( 'inputs' => array( '*' => 'taxonomy.tags' ), 'operator' => 'contains', 'matches' => array( 'x' ), 'then' => array( 'source' => 'taxonomy.place' ), 'else' => array( 'input' => true ) ) ),
		);

		$this->assertSame( array(), $this->errors( $rows ) );
	}

	/**
	 * A source that the catalog does not have is reported on the field that uses it, once per field.
	 */
	public function test_unknown_sources_are_refused() {
		$rows = array(
			$this->row( 'field', array( 'sources' => array( '*' => array( 'core.title', 'core.nothing', 'core.other' ) ) ) ),
			$this->row( 'template', array( 'templates' => array( '*' => '{core.title|core.nothing}' ) ) ),
			$this->row( 'lookup', array( 'inputs' => array( '*' => 'core.nothing' ), 'cases' => array( array( 'match' => 'a', 'output' => array( 'source' => 'core.nothing' ) ) ), 'default' => array( 'source' => 'core.nothing' ) ) ),
			$this->row( 'condition', array( 'inputs' => array( '*' => 'core.title' ), 'operator' => 'not_empty', 'then' => array( 'source' => 'core.nothing' ), 'else' => array( 'source' => 'core.nothing' ) ) ),
		);

		$this->assertSame(
			array( '0:sources:unknown', '1:templates:unknown', '2:inputs:unknown', '2:cases:unknown', '2:default:unknown', '3:then:unknown', '3:else:unknown' ),
			$this->errors( $rows )
		);
	}

	/**
	 * The exception of a post type uses the sources of that post type (and the common ones); an exception for
	 * a post type that the feed no longer reads is kept and not checked.
	 */
	public function test_exceptions_use_the_sources_of_their_post_type() {
		$this->assertSame( array( '0:sources:unknown' ), $this->errors( array( $this->row( 'field', array( 'sources' => array( '*' => array( 'core.title' ), 'post' => array( 'taxonomy.place' ) ) ) ) ) ) );
		$this->assertSame( array( '0:inputs:unknown' ), $this->errors( array( $this->row( 'lookup', array( 'inputs' => array( '*' => 'core.title', 'post' => 'taxonomy.place' ), 'cases' => array( array( 'match' => 'a', 'output' => array( 'fixed' => 'b' ) ) ) ) ) ) ) );
		$this->assertSame( array( '0:templates:unknown' ), $this->errors( array( $this->row( 'template', array( 'templates' => array( '*' => 'x', 'event' => '{taxonomy.tags}' ) ) ) ) ) );
		$this->assertSame( array(), $this->errors( array( $this->row( 'field', array( 'sources' => array( '*' => array( 'core.title' ), 'page' => array( 'meta.gone' ) ) ) ) ) ), 'Post type not in the feed.' );
	}

	/**
	 * A post meta key that is not in the catalog is valid when it is well formed and not internal: the list is
	 * only a sample of the keys in use. It is text, so a lookup table or a comparison can read it.
	 */
	public function test_a_meta_key_typed_by_hand_is_valid() {
		$this->assertSame( array(), $this->errors( array( $this->row( 'field', array( 'sources' => array( '*' => array( 'meta.venue', 'meta._hidden_note' ), 'event' => array( 'meta.stage' ) ) ) ) ) ) );
		$this->assertSame( array(), $this->errors( array( $this->row( 'lookup', array( 'inputs' => array( '*' => 'meta.venue' ), 'cases' => array( array( 'match' => 'a', 'output' => array( 'source' => 'meta.stage' ) ) ) ) ) ) ) );
		$this->assertSame( array(), $this->errors( array( $this->row( 'template', array( 'templates' => array( '*' => '{core.title} – {meta.venue}' ) ) ) ) ) );
	}

	/**
	 * Internal keys of WordPress, of ACF and of this plugin are never valid, nor are keys with an invalid form.
	 */
	public function test_internal_meta_keys_are_unknown() {
		foreach ( array( 'meta._edit_lock', 'meta._wp_page_template', 'meta._oembed_abc', 'meta._thumbnail_id', 'meta._kkce_mapping' ) as $source ) {
			$this->assertSame( array( '0:sources:unknown' ), $this->errors( array( $this->row( 'field', array( 'sources' => array( '*' => array( $source ) ) ) ) ) ), $source );
		}

		$this->assertSame( array( '0:sources:format' ), $this->errors( array( $this->row( 'field', array( 'sources' => array( '*' => array( 'meta.two words' ) ) ) ) ) ) );
	}

	/**
	 * A key typed by hand with a sensitive name needs the confirmation, like a listed one.
	 */
	public function test_a_sensitive_meta_key_typed_by_hand_needs_the_confirmation() {
		$this->assertNotSame( array(), $this->errors( array( $this->row( 'field', array( 'sources' => array( '*' => array( 'meta.api_key' ) ) ) ) ) ) );
		$this->assertSame( array(), $this->errors( array( $this->row( 'field', array( 'sources' => array( '*' => array( 'meta.api_key' ) ), 'confirmed' => array( 'meta.api_key' ) ) ) ) ) );
	}

	/**
	 * A list cannot be the input of a lookup table, nor of a condition that compares texts.
	 */
	public function test_lists_where_a_text_is_compared_are_refused() {
		$this->assertSame( array( '0:inputs:list' ), $this->errors( array( $this->row( 'lookup', array( 'inputs' => array( '*' => 'core.title', 'post' => 'taxonomy.tags' ), 'cases' => array( array( 'match' => 'a', 'output' => array( 'fixed' => 'b' ) ) ) ) ) ) ) );

		foreach ( array( 'equals', 'not_equals', 'one_of' ) as $operator ) {
			$this->assertSame( array( '0:inputs:list' ), $this->errors( array( $this->row( 'condition', array( 'inputs' => array( '*' => 'taxonomy.tags' ), 'operator' => $operator, 'matches' => array( 'x' ) ) ) ) ), $operator );
		}
		foreach ( array( 'empty', 'not_empty' ) as $operator ) {
			$this->assertSame( array(), $this->errors( array( $this->row( 'condition', array( 'inputs' => array( '*' => 'taxonomy.tags' ), 'operator' => $operator ) ) ) ), $operator );
		}
	}

	/**
	 * An option turned on must be accepted by a source of the row.
	 */
	public function test_options_must_be_accepted_by_a_source() {
		$this->assertSame( array( '0:options:not_allowed' ), $this->errors( array( $this->row( 'field', array( 'sources' => array( '*' => array( 'core.title' ) ), 'options' => array( 'raw' => true ) ) ) ) ) );
		$this->assertSame( array(), $this->errors( array( $this->row( 'field', array( 'sources' => array( '*' => array( 'core.title', 'core.content' ) ), 'options' => array( 'shortcodes' => true ) ) ) ) ) );
	}

	/**
	 * Unread scopes neither bypass the check nor supply support for an option of the active sources.
	 */
	public function test_unread_scopes_do_not_bypass_option_checks() {
		foreach ( array( 'raw', 'shortcodes' ) as $option ) {
			foreach ( array( 'meta.gone', 'core.content' ) as $unread_source ) {
				foreach ( array( false, true ) as $unread_first ) {
					$active  = array( '*' => array( 'core.title' ) );
					$unread  = array( 'page' => array( $unread_source ) );
					$sources = $unread_first ? $unread + $active : $active + $unread;
					$this->assertSame(
						array( '0:options:not_allowed' ),
						$this->errors( array( $this->row( 'field', array( 'sources' => $sources, 'options' => array( $option => true ) ) ) ) ),
						$option . ': ' . $unread_source . ( $unread_first ? ' first' : ' last' )
					);
				}
			}
		}
	}

	/**
	 * Supported active options and options turned off remain valid regardless of unread scopes.
	 */
	public function test_unread_scopes_preserve_valid_options() {
		foreach ( array( 'raw', 'shortcodes' ) as $option ) {
			foreach ( array( false, true ) as $unread_first ) {
				$active  = array( '*' => array( 'core.content' ) );
				$unread  = array( 'page' => array( 'meta.gone' ) );
				$sources = $unread_first ? $unread + $active : $active + $unread;
				$this->assertSame( array(), $this->errors( array( $this->row( 'field', array( 'sources' => $sources, 'options' => array( $option => true ) ) ) ) ) );
				$sources['*'] = array( 'core.title' );
				$this->assertSame( array(), $this->errors( array( $this->row( 'field', array( 'sources' => $sources, 'options' => array( $option => false ) ) ) ) ) );
			}
		}
	}

	/**
	 * The format is checked first: a mapping with format errors gets only those, the catalog is not used.
	 */
	public function test_format_errors_come_first() {
		$this->assertSame( array( '0:kind:unknown' ), $this->errors( array( array( 'key' => 'a', 'kind' => 'other', 'sources' => array( '*' => array( 'core.nothing' ) ) ) ) ) );
		$this->assertSame( array( '-1::not_object' ), array_map( static fn( array $error ): string => $error['row'] . ':' . $error['field'] . ':' . $error['code'], Catalog_Validator::validate( 'x', $this->catalog() ) ) );
	}

	/**
	 * A text of a mapping: unreadable gives `json`, longer than the limit in bytes gives `too_large`; a valid
	 * one gives its canonical form and no error.
	 */
	public function test_validate_text() {
		$this->assertSame( array( 'mapping' => null, 'errors' => array( array( 'row' => -1, 'field' => '', 'code' => 'json' ) ) ), Catalog_Validator::validate_text( '{"version":1,', $this->catalog(), 'json_encode' ) );
		$this->assertSame( array( 'mapping' => null, 'errors' => array( array( 'row' => -1, 'field' => '', 'code' => 'json' ) ) ), Catalog_Validator::validate_text( 5, $this->catalog(), 'json_encode' ) );
		$this->assertSame( 'too_large', Catalog_Validator::validate_text( str_repeat( ' ', Mapping::MAX_BYTES + 1 ), $this->catalog(), 'json_encode' )['errors'][0]['code'] );

		$result = Catalog_Validator::validate_text( '{"version":1,"rows":[{"key":"t","kind":"field","sources":{"*":["core.title"]}}]}', $this->catalog(), 'json_encode' );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 'auto', $result['mapping']['rows'][0]['type'], 'Canonical form.' );

		$this->assertSame( array( array( 'row' => 0, 'field' => 'sources', 'code' => 'unknown' ) ), Catalog_Validator::validate_text( '{"version":1,"rows":[{"key":"t","kind":"field","sources":{"*":["core.nothing"]}}]}', $this->catalog(), 'json_encode' )['errors'] );
	}

	/**
	 * The saved form of a mapping writes accents as `\uXXXX`, so it can be larger than the text that was sent:
	 * a mapping whose saved form is over the limit is refused as too large, never saved as empty.
	 */
	public function test_a_mapping_too_large_once_saved_is_refused() {
		$rows = array();
		for ( $i = 0; $i < 100; $i++ ) {
			$rows[] = array( 'key' => 'k' . $i, 'kind' => 'fixed', 'type' => 'string', 'values' => array( '*' => str_repeat( 'è', 1000 ) ) );
		}
		$text = json_encode( array( 'version' => 1, 'rows' => $rows ), JSON_UNESCAPED_UNICODE );
		$this->assertLessThan( Mapping::MAX_BYTES, strlen( $text ), 'The text sent is within the limit.' );

		$this->assertSame( array( 'mapping' => null, 'errors' => array( array( 'row' => -1, 'field' => '', 'code' => 'too_large' ) ) ), Catalog_Validator::validate_text( $text, $this->catalog(), 'json_encode' ) );
	}

	/**
	 * An entry for a post type that the feed no longer reads is kept and not checked against the catalog, but
	 * the names and values of the options are still a closed map: an unknown name or a value that is not true or
	 * false is refused there too. Only false turns an option off.
	 */
	public function test_options_of_unchecked_entries_and_options_turned_off() {
		$unchecked = array( '*' => array( 'core.title' ), 'page' => array( 'meta.gone' ) );
		$this->assertSame( array( '0:options:unknown' ), $this->errors( array( $this->row( 'field', array( 'sources' => $unchecked, 'options' => array( 'decimals' => true ) ) ) ) ) );
		$this->assertSame( array( '0:options:unknown' ), $this->errors( array( $this->row( 'field', array( 'sources' => $unchecked, 'options' => array( 'note' => '<img src=x onerror=alert(1)>' ) ) ) ) ) );
		$this->assertSame( array( '0:options:format' ), $this->errors( array( $this->row( 'field', array( 'sources' => $unchecked, 'options' => array( 'raw' => 'yes' ) ) ) ) ) );
		$this->assertSame( array(), $this->errors( array( $this->row( 'field', array( 'sources' => array( '*' => array( 'core.content' ), 'page' => array( 'meta.gone' ) ), 'options' => array( 'raw' => true ) ) ) ) ) );

		$this->assertSame( array(), $this->errors( array( $this->row( 'field', array( 'sources' => array( '*' => array( 'core.title' ) ), 'options' => array( 'raw' => false ) ) ) ) ), 'False is off.' );
		foreach ( array( 0, '0', '' ) as $off ) {
			$this->assertSame( array( '0:options:format' ), $this->errors( array( $this->row( 'field', array( 'sources' => array( '*' => array( 'core.title' ) ), 'options' => array( 'raw' => $off ) ) ) ) ), var_export( $off, true ) );
		}
	}
}
