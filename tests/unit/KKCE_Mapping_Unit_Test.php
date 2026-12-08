<?php
/**
 * Unit tests of the format of the mapping (pure logic, no WordPress, no mocks).
 *
 * @package KKCE
 */

use KKCE\Output\Mapping;
use KKCE\Output\Mapping_Validator;

/**
 * Reading of the mapping JSON and the key proposed for a source.
 */
class KKCE_Mapping_Unit_Test extends KKCE_Unit_Test_Case {

	/**
	 * The format has a version and limits.
	 */
	public function test_format_constants() {
		$this->assertSame( 1, Mapping::VERSION );
		$this->assertSame( 100, Mapping::MAX_ROWS );
		$this->assertSame( 64, Mapping::KEY_MAX_LENGTH );
	}

	/**
	 * A blank mapping has the current version and no rows.
	 */
	public function test_blank_mapping() {
		$this->assertSame(
			array(
				'version' => 1,
				'rows'    => array(),
			),
			Mapping::blank()
		);
	}

	/**
	 * The function reaches every free text of a mapping (values, templates, texts to match, fixed outputs) and
	 * nothing else: keys, rules, types, sources, operators, confirmations, options, numbers and booleans stay.
	 */
	public function test_map_free_texts_changes_only_the_free_texts() {
		$mapping = array(
			'version' => 1,
			'rows'    => array(
				array( 'key' => 'f', 'kind' => 'field', 'type' => 'string', 'sources' => array( '*' => array( 'core.title' ) ), 'confirmed' => array( 'core.title' ), 'options' => array( 'raw' => true ), 'max_length' => 10 ),
				array( 'key' => 'v', 'kind' => 'fixed', 'type' => 'auto', 'values' => array( '*' => 'x', 'page' => 3, 'post' => true ) ),
				array( 'key' => 't', 'kind' => 'template', 'type' => 'html', 'templates' => array( '*' => '<b>{core.title}</b>' ) ),
				array(
					'key'     => 'l',
					'kind'    => 'lookup',
					'type'    => 'string',
					'inputs'  => array( '*' => 'core.slug' ),
					'cases'   => array(
						array( 'match' => 'a', 'output' => array( 'fixed' => 'b' ) ),
						array( 'match' => 'c', 'output' => array( 'source' => 'core.title' ) ),
					),
					'default' => array( 'fixed' => 'd' ),
				),
				array( 'key' => 'c', 'kind' => 'condition', 'type' => 'string', 'inputs' => array( '*' => 'core.slug' ), 'operator' => 'one_of', 'matches' => array( 'm', 'n' ), 'then' => array( 'fixed' => 'y' ), 'else' => array( 'input' => true ) ),
				array( 'key' => 'e', 'kind' => 'condition', 'type' => 'string', 'inputs' => array( '*' => 'core.slug' ), 'operator' => 'equals', 'matches' => 'z', 'then' => array( 'source' => 'core.title' ), 'else' => array( 'fixed' => 'otherwise' ) ),
				array( 'key' => 'h', 'kind' => 'fixed', 'type' => 'html', 'values' => array( '*' => 'w' ) ),
				array( 'key' => 'hc', 'kind' => 'condition', 'type' => 'html', 'inputs' => array( '*' => 'core.slug' ), 'operator' => 'equals', 'matches' => array( 'q' ), 'then' => array( 'fixed' => 'r' ) ),
			),
		);

		// Texts written as HTML are marked with H: templates, and fixed texts of rows of type HTML only.
		$mapped = Mapping::map_free_texts( $mapping, static fn( string $text, bool $html ): string => ( $html ? 'H[' : '[' ) . $text . ']' );

		$expected = $mapping;

		$expected['rows'][1]['values']['*']                 = '[x]';
		$expected['rows'][2]['templates']['*']              = 'H[<b>{core.title}</b>]';
		$expected['rows'][3]['cases'][0]['match']           = '[a]';
		$expected['rows'][3]['cases'][0]['output']['fixed'] = '[b]';
		$expected['rows'][3]['cases'][1]['match']           = '[c]';
		$expected['rows'][3]['default']['fixed']            = '[d]';
		$expected['rows'][4]['matches']                     = array( '[m]', '[n]' );
		$expected['rows'][4]['then']['fixed']               = '[y]';
		$expected['rows'][5]['matches']                     = '[z]';
		$expected['rows'][5]['else']['fixed']               = '[otherwise]';
		$expected['rows'][6]['values']['*']                 = 'H[w]';
		$expected['rows'][7]['matches']                     = array( '[q]' );
		$expected['rows'][7]['then']['fixed']               = 'H[r]';
		$this->assertSame( $expected, $mapped );
	}

	/**
	 * A JSON object is read as an array, without losing anything.
	 */
	public function test_decode_reads_a_json_object() {
		$json = '{"version":1,"rows":[{"key":"title","kind":"field","sources":{"*":["core.title"]},"note":"caffè \"x\" \\\\ /"}]}';

		$decoded = Mapping::decode( $json );

		$this->assertIsArray( $decoded );
		$this->assertSame( 1, $decoded['version'] );
		$this->assertSame( array( 'core.title' ), $decoded['rows'][0]['sources']['*'] );
		$this->assertSame( 'caffè "x" \\ /', $decoded['rows'][0]['note'] );
	}

	/**
	 * Encoding and parsing a complete mapping preserves nested values and their exact scalar types.
	 */
	public function test_all_rule_fields_survive_a_json_round_trip() {
		$mapping = array(
			'version' => 1,
			'rows'    => array(
				array(
					'key'        => 'field',
					'kind'       => 'field',
					'type'       => 'string',
					'sources'    => array( '*' => array( 'core.content', 'core.title' ), 'page' => array( 'core.title' ) ),
					'confirmed'  => array( 'core.content' ),
					'options'    => array( 'raw' => false, 'shortcodes' => true ),
					'max_length' => 12,
				),
				array(
					'key'    => 'fixed',
					'kind'   => 'fixed',
					'type'   => 'auto',
					'values' => array( '*' => false, 'page' => 0, 'event' => 1.5, 'post' => 'caffè "x" a/b c\\d' ),
				),
				array(
					'key'       => 'template',
					'kind'      => 'template',
					'type'      => 'html',
					'templates' => array( '*' => '<b>{core.title}</b>', 'page' => '{core.title|"n.d."}' ),
					'confirmed' => array( 'core.title' ),
				),
				array(
					'key'       => 'lookup',
					'kind'      => 'lookup',
					'type'      => 'string',
					'inputs'    => array( '*' => 'core.type', 'page' => 'core.title' ),
					'cases'     => array(
						array( 'match' => 'post', 'output' => array( 'source' => 'core.title' ) ),
						array( 'match' => 'page', 'output' => array( 'fixed' => '' ) ),
					),
					'default'   => array( 'input' => true ),
					'confirmed' => array( 'core.type' ),
				),
				array(
					'key'       => 'condition',
					'kind'      => 'condition',
					'type'      => 'boolean',
					'inputs'    => array( '*' => 'meta.status' ),
					'operator'  => 'equals',
					'matches'   => array( 'a' ),
					'then'      => array( 'fixed' => true ),
					'else'      => array( 'source' => 'meta.fallback' ),
					'confirmed' => array( 'meta.fallback' ),
				),
			),
		);

		$this->assertSame( $mapping, Mapping_Validator::parse( (string) json_encode( $mapping ) ) );
	}

	/**
	 * Anything that is not a JSON object (or a list) gives null: damaged text, scalars, empty values,
	 * values that are not strings, texts above the size limit and nesting that is too deep.
	 *
	 * @dataProvider unreadable_provider
	 *
	 * @param mixed $value Raw value.
	 */
	public function test_decode_gives_null_when_the_value_cannot_be_read( $value ) {
		$this->assertNull( Mapping::decode( $value ) );
	}

	/**
	 * Data for test_decode_gives_null_when_the_value_cannot_be_read().
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function unreadable_provider(): array {
		return array(
			'empty string' => array( '' ),
			'damaged'      => array( '{"version":1,' ),
			'null text'    => array( 'null' ),
			'number'       => array( '5' ),
			'string'       => array( '"text"' ),
			'true'         => array( 'true' ),
			'null'         => array( null ),
			'array'        => array( array( 'version' => 1 ) ),
			'integer'      => array( 1 ),
			'too large'    => array( '{"version":1,"rows":[],"x":"' . str_repeat( 'a', Mapping::MAX_BYTES ) . '"}' ),
			'too deep'     => array( str_repeat( '[', 20 ) . str_repeat( ']', 20 ) ),
			'invalid UTF-8' => array( '{"version":1,"rows":[],"x":"' . "\xC3" . '"}' ),
			'lone surrogate' => array( '{"version":1,"rows":[],"x":"\ud800"}' ),
		);
	}

	/**
	 * The byte limit includes the original JSON whitespace, with exactly the limit still accepted.
	 */
	public function test_decode_enforces_the_exact_byte_limit() {
		$json     = '{"version":1,"rows":[]}';
		$at_limit = $json . str_repeat( ' ', Mapping::MAX_BYTES - strlen( $json ) );

		$this->assertSame( Mapping::blank(), Mapping::decode( $at_limit ) );
		$this->assertNull( Mapping::decode( $at_limit . ' ' ) );
	}

	/**
	 * A property written twice in the same JSON object is read once, with its last value, as the editor
	 * reads it (`JSON.parse`); the canonical form keeps only that value.
	 */
	public function test_a_property_written_twice_keeps_its_last_value() {
		$row  = '{"key":"first","kind":"fixed","type":"string","values":{"*":"a"},"key":"second","values":{"*":"b"}}';
		$json = '{"version":1,"rows":[],"rows":[' . $row . ']}';

		$decoded = Mapping::decode( $json );
		$this->assertIsArray( $decoded );
		$this->assertCount( 1, $decoded['rows'] );

		$parsed = Mapping_Validator::parse( $json );
		$this->assertSame(
			array(
				'version' => 1,
				'rows'    => array( array( 'key' => 'second', 'kind' => 'fixed', 'type' => 'string', 'values' => array( '*' => 'b' ) ) ),
			),
			$parsed
		);
		$this->assertSame( 1, substr_count( (string) json_encode( $parsed ), '"values"' ) );
	}

	/**
	 * The key proposed for a source is its name, made valid.
	 *
	 * @dataProvider suggested_key_provider
	 *
	 * @param string $source   Source identifier.
	 * @param string $expected Proposed key, empty when none can be proposed.
	 */
	public function test_suggest_key( string $source, string $expected ) {
		$this->assertSame( $expected, Mapping::suggest_key( $source ) );
	}

	/**
	 * Data for test_suggest_key().
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function suggested_key_provider(): array {
		return array(
			'core field'            => array( 'core.title', 'title' ),
			'core with underscores' => array( 'core.post_date_gmt', 'post_date_gmt' ),
			'meta'                  => array( 'meta.event_date', 'event_date' ),
			'meta with underscore'  => array( 'meta._price', 'price' ),
			'taxonomy'              => array( 'taxonomy.category', 'category' ),
			'dash kept'             => array( 'acf.field-name', 'field-name' ),
			'case kept'             => array( 'meta.eventDate', 'eventDate' ),
			'colon replaced'        => array( 'cmb2.group:field', 'group_field' ),
			'dot inside the name'   => array( 'meta.a.b', 'a.b' ),
			'only digits'           => array( 'meta.123', '' ),
			'only underscores'      => array( 'meta.___', '' ),
			'no group'              => array( 'title', '' ),
			'empty name'            => array( 'meta.', '' ),
			'empty'                 => array( '', '' ),
			'cut to the limit'      => array( 'meta.' . str_repeat( 'a', 80 ), str_repeat( 'a', 64 ) ),
		);
	}

	/**
	 * The sources of a row, with the field that holds each one and its post type (`*` for the outputs), in the
	 * order of the row: every place of every chain, every placeholder of every template, inputs and outputs.
	 *
	 * @dataProvider row_sources_provider
	 *
	 * @param array<string, mixed>                          $row      A well-formed row.
	 * @param list<array{0: string, 1: string, 2: string}> $expected Field, post type and source.
	 */
	public function test_row_sources( array $row, array $expected ) {
		$this->assertSame( $expected, Mapping::row_sources( $row ) );
	}

	/**
	 * Data for test_row_sources().
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: list<array{0: string, 1: string, 2: string}>}>
	 */
	public function row_sources_provider(): array {
		return array(
			'field: chains of every post type'         => array(
				array(
					'kind'    => 'field',
					'sources' => array(
						'*'     => array( 'core.excerpt', 'core.title' ),
						'event' => array( 'meta.summary' ),
					),
				),
				array(
					array( 'sources', '*', 'core.excerpt' ),
					array( 'sources', '*', 'core.title' ),
					array( 'sources', 'event', 'meta.summary' ),
				),
			),
			'template: placeholders, alternatives too' => array(
				array(
					'kind'      => 'template',
					'templates' => array(
						'*'    => '{core.title} – {meta.place|"online"}',
						'page' => '{core.title}',
					),
				),
				array(
					array( 'templates', '*', 'core.title' ),
					array( 'templates', '*', 'meta.place' ),
					array( 'templates', 'page', 'core.title' ),
				),
			),
			'lookup: inputs, then sources of the outputs' => array(
				array(
					'kind'    => 'lookup',
					'inputs'  => array( '*' => 'core.type' ),
					'cases'   => array(
						array( 'match' => 'post', 'output' => array( 'fixed' => 'News' ) ),
						array( 'match' => 'event', 'output' => array( 'source' => 'meta.label' ) ),
					),
					'default' => array( 'source' => 'core.type_label' ),
				),
				array(
					array( 'inputs', '*', 'core.type' ),
					array( 'cases', '*', 'meta.label' ),
					array( 'default', '*', 'core.type_label' ),
				),
			),
			'lookup: default that writes the input'    => array(
				array(
					'kind'    => 'lookup',
					'inputs'  => array( 'post' => 'meta.code' ),
					'cases'   => array( array( 'match' => 'a', 'output' => array( 'fixed' => 'A' ) ) ),
					'default' => array( 'input' => true ),
				),
				array( array( 'inputs', 'post', 'meta.code' ) ),
			),
			'condition: input, then and else'         => array(
				array(
					'kind'     => 'condition',
					'inputs'   => array( '*' => 'core.excerpt' ),
					'operator' => 'empty',
					'then'     => array( 'source' => 'core.title' ),
					'else'     => array( 'source' => 'core.excerpt' ),
				),
				array(
					array( 'inputs', '*', 'core.excerpt' ),
					array( 'then', '*', 'core.title' ),
					array( 'else', '*', 'core.excerpt' ),
				),
			),
			'condition: fixed outputs'                 => array(
				array(
					'kind'     => 'condition',
					'inputs'   => array( '*' => 'meta.free' ),
					'operator' => 'equals',
					'matches'  => '1',
					'then'     => array( 'fixed' => 'Free' ),
				),
				array( array( 'inputs', '*', 'meta.free' ) ),
			),
			'fixed: no source'                         => array(
				array(
					'kind'   => 'fixed',
					'values' => array( '*' => 'Site' ),
				),
				array(),
			),
		);
	}
}
