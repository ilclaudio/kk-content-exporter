<?php
/**
 * Unit tests of the configuration meta of a feed, with WordPress mocked by Brain Monkey.
 *
 * @package KKCE
 */

use Brain\Monkey\Functions;
use KKCE\Feed_Meta;

/**
 * Registration, sanitizers and readers of the post meta of a `kkce_feed`.
 */
class KKCE_Feed_Meta_Unit_Test extends KKCE_Unit_Test_Case {

	/**
	 * The access is either `public` or `authenticated`; anything else falls back to `public`.
	 *
	 * @dataProvider access_provider
	 *
	 * @param mixed  $value    Raw value.
	 * @param string $expected Expected access.
	 */
	public function test_sanitize_access( $value, string $expected ) {
		$this->assertSame( $expected, Feed_Meta::sanitize_access( $value ) );
	}

	/**
	 * Data for test_sanitize_access().
	 *
	 * @return array<string, array{0: mixed, 1: string}>
	 */
	public function access_provider(): array {
		return array(
			'public'        => array( 'public', 'public' ),
			'authenticated' => array( 'authenticated', 'authenticated' ),
			'unknown'       => array( 'private', 'authenticated' ),
			'empty'         => array( '', 'authenticated' ),
			'wrong case'    => array( 'Public', 'authenticated' ),
			'trailing space' => array( 'public ', 'authenticated' ),
			'array'         => array( array( 'public' ), 'authenticated' ),
			'null'          => array( null, 'authenticated' ),
		);
	}

	/**
	 * The active flag is a strict boolean; only clear truthy values enable the feed.
	 *
	 * @dataProvider active_provider
	 *
	 * @param mixed $value    Raw value.
	 * @param bool  $expected Expected flag.
	 */
	public function test_sanitize_active( $value, bool $expected ) {
		$this->assertSame( $expected, Feed_Meta::sanitize_active( $value ) );
	}

	/**
	 * Data for test_sanitize_active().
	 *
	 * @return array<string, array{0: mixed, 1: bool}>
	 */
	public function active_provider(): array {
		return array(
			'true'          => array( true, true ),
			'string one'    => array( '1', true ),
			'int one'       => array( 1, true ),
			'false'         => array( false, false ),
			'string zero'   => array( '0', false ),
			'empty string'  => array( '', false ),
			'null'          => array( null, false ),
			'random string' => array( 'yes please', false ),
			'array'         => array( array( 1 ), false ),
		);
	}

	/**
	 * The items per page is an integer of at least 1; anything else falls back to the default of 50.
	 *
	 * @dataProvider per_page_provider
	 *
	 * @param mixed $value    Raw value.
	 * @param int   $expected Expected number.
	 */
	public function test_sanitize_per_page( $value, int $expected ) {
		$this->assertSame( $expected, Feed_Meta::sanitize_per_page( $value ) );
	}

	/**
	 * Data for test_sanitize_per_page().
	 *
	 * @return array<string, array{0: mixed, 1: int}>
	 */
	public function per_page_provider(): array {
		return array(
			'integer'        => array( 25, 25 ),
			'numeric string' => array( '25', 25 ),
			'one'            => array( 1, 1 ),
			'large'          => array( 5000, 5000 ),
			'zero'           => array( 0, 50 ),
			'negative'       => array( -5, 50 ),
			'text'           => array( 'many', 50 ),
			'float string'   => array( '2.5', 50 ),
			'empty'          => array( '', 50 ),
			'null'           => array( null, 50 ),
			'array'          => array( array( 10 ), 50 ),
		);
	}

	/**
	 * The source post type is kept only when it is already a post type key (at most 20 lowercase letters, digits,
	 * `_`, `-`); anything else gives an empty string, never a repaired key.
	 *
	 * @dataProvider post_type_provider
	 *
	 * @param mixed  $value    Raw value.
	 * @param string $expected Expected key.
	 */
	public function test_sanitize_post_type( $value, string $expected ) {
		$this->assertSame( $expected, Feed_Meta::sanitize_post_type( $value ) );
	}

	/**
	 * Data for test_sanitize_post_type().
	 *
	 * @return array<string, array{0: mixed, 1: string}>
	 */
	public function post_type_provider(): array {
		return array(
			'plain'         => array( 'post', 'post' ),
			'with dash'     => array( 'my-type_2', 'my-type_2' ),
			'longest'       => array( str_repeat( 'a', 20 ), str_repeat( 'a', 20 ) ),
			'uppercase'     => array( 'Page', '' ),
			'markup'        => array( '<b>post</b>', '' ),
			'spaces'        => array( ' po st ', '' ),
			'final newline' => array( "post\n", '' ),
			'encoded octet' => array( 'post%20', '' ),
			'too long'      => array( str_repeat( 'a', 21 ), '' ),
			'empty'         => array( '', '' ),
			'null'          => array( null, '' ),
			'array'         => array( array( 'post' ), '' ),
		);
	}

	/**
	 * A list of source post types keeps the values that are post type keys, without the others and without
	 * duplicates, as a list in the original order.
	 *
	 * @dataProvider post_types_provider
	 *
	 * @param mixed        $value    Raw value.
	 * @param list<string> $expected Expected list.
	 */
	public function test_sanitize_post_types( $value, array $expected ) {
		$this->assertSame( $expected, Feed_Meta::sanitize_post_types( $value ) );
	}

	/**
	 * Data for test_sanitize_post_types().
	 *
	 * @return array<string, array{0: mixed, 1: list<string>}>
	 */
	public function post_types_provider(): array {
		return array(
			'one'                   => array( array( 'post' ), array( 'post' ) ),
			'several in order'      => array( array( 'page', 'post', 'event' ), array( 'page', 'post', 'event' ) ),
			'duplicates'            => array( array( 'post', 'page', 'post' ), array( 'post', 'page' ) ),
			'not exact dropped'     => array( array( 'Page', 'page', ' post', '<b>post</b>' ), array( 'page' ) ),
			'empty values dropped'  => array( array( '', 'post', '<>' ), array( 'post' ) ),
			'non strings dropped'   => array( array( null, 3, array( 'page' ), 'post' ), array( 'post' ) ),
			'keys renumbered'       => array( array( 5 => 'post', 'x' => 'page' ), array( 'post', 'page' ) ),
			'empty list'            => array( array(), array() ),
			'string not a list'     => array( 'post', array() ),
			'null'                  => array( null, array() ),
		);
	}

	/**
	 * Uses json_encode() in place of wp_json_encode(), gives the current user `unfiltered_html` or not, and
	 * mocks the kses functions of the sanitizing of the free texts (here strip_tags()).
	 *
	 * @param bool $unfiltered_html Whether the user can post unfiltered HTML (an administrator of a single site).
	 */
	private function use_json_encode( bool $unfiltered_html = true ): void {
		Functions\when( 'wp_json_encode' )->alias(
			static fn( $value, int $flags = 0 ) => json_encode( $value, $flags )
		);
		Functions\when( 'current_user_can' )->justReturn( $unfiltered_html );
		Functions\when( 'wp_kses_post' )->alias( static fn( string $text ): string => strip_tags( $text ) );
		Functions\when( 'wp_kses' )->alias( static fn( string $text ): string => strip_tags( $text ) );
		Functions\when( 'wp_specialchars_decode' )->alias( static fn( string $text ): string => htmlspecialchars_decode( $text, ENT_QUOTES ) );
	}

	/**
	 * A valid mapping is saved in its canonical form, as JSON text.
	 */
	public function test_sanitize_mapping_saves_the_canonical_form() {
		$this->use_json_encode();

		$saved = Feed_Meta::sanitize_mapping( '{"rows":[{"kind":"fixed","key":"lang","values":{"*":"it"}}],"version":1}' );

		$this->assertSame(
			'{"version":1,"rows":[{"key":"lang","kind":"fixed","type":"auto","values":{"*":"it"}}]}',
			$saved
		);
		$this->assertSame( $saved, Feed_Meta::sanitize_mapping( $saved ), 'The canonical form does not change when sanitized again.' );
	}

	/**
	 * Accents, quotes, slashes and backslashes survive the sanitizer.
	 */
	public function test_sanitize_mapping_keeps_special_characters() {
		$this->use_json_encode();
		$text = "caff\u{e8} \"x\" a/b c\\d";
		$json = (string) json_encode( array( 'version' => 1, 'rows' => array( array( 'key' => 'k', 'kind' => 'fixed', 'values' => array( '*' => $text ) ) ) ) );

		$decoded = json_decode( Feed_Meta::sanitize_mapping( $json ), true );

		$this->assertSame( $text, $decoded['rows'][0]['values']['*'] );
	}

	/**
	 * The free texts go through wp_kses_post() (here strip_tags(), the WordPress function is mocked) with or
	 * without `unfiltered_html` (operator decision of 2026-12-08). A mapping that the sanitizing makes invalid is
	 * not stored.
	 */
	public function test_sanitize_mapping_sanitizes_free_texts_with_and_without_unfiltered_html() {
		$json = '{"version":1,"rows":[{"key":"t","kind":"template","type":"html","templates":{"*":"<script>x</script>ok"}}]}';

		$this->use_json_encode( true );
		$this->assertSame( 'xok', json_decode( Feed_Meta::sanitize_mapping( $json ), true )['rows'][0]['templates']['*'], 'Sanitized with unfiltered_html.' );

		$this->use_json_encode( false );
		$this->assertSame( 'xok', json_decode( Feed_Meta::sanitize_mapping( $json ), true )['rows'][0]['templates']['*'] );

		$duplicate = '{"version":1,"rows":[{"key":"l","kind":"lookup","type":"string","inputs":{"*":"core.slug"},'
			. '"cases":[{"match":"a","output":{"fixed":"x"}},{"match":"<b>a</b>","output":{"fixed":"y"}}]}]}';
		$this->assertSame( '', Feed_Meta::sanitize_mapping( $duplicate ), 'Two lines that become the same: not stored.' );
	}

	/**
	 * Regression: the sanitizing of a plain free text is stable, so the meta sanitizer, which runs it a second time
	 * when the mapping is stored, keeps the text that was checked and previewed. A text that does not settle within
	 * the rounds of the sanitizer (a tag written as entities many times) becomes empty, which the validation refuses
	 * where a text is required; texts that settle keep their value.
	 *
	 * @dataProvider unstable_text_provider
	 *
	 * @param string $text     Text of a fixed value.
	 * @param string $expected Text after the sanitizing.
	 */
	public function test_the_sanitizing_of_a_plain_text_is_stable( string $text, string $expected ) {
		$this->use_json_encode();
		$mapping = array(
			'version' => 1,
			'rows'    => array( array( 'key' => 'k', 'kind' => 'fixed', 'type' => 'string', 'values' => array( '*' => $text ) ) ),
		);

		$once  = Feed_Meta::sanitize_free_texts( $mapping );
		$twice = Feed_Meta::sanitize_free_texts( $once );

		$this->assertSame( $expected, $once['rows'][0]['values']['*'] );
		$this->assertSame( $once, $twice, 'A second sanitizing changes nothing.' );
	}

	/**
	 * Data for test_the_sanitizing_of_a_plain_text_is_stable().
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function unstable_text_provider(): array {
		$encoded = static function ( string $text, int $levels ): string {
			$text = htmlspecialchars( $text, ENT_QUOTES );
			for ( $level = 1; $level < $levels; $level++ ) {
				$text = str_replace( '&', '&amp;', $text );
			}
			return $text;
		};

		return array(
			'tag encoded 3 times'  => array( $encoded( '<b>x</b>', 3 ), 'x' ),
			'tag encoded 5 times'  => array( $encoded( '<b>x</b>', 5 ), 'x' ),
			'tag encoded 6 times'  => array( $encoded( '<b>x</b>', 6 ), '' ),
			'tag encoded 10 times' => array( $encoded( '<b>x</b>', 10 ), '' ),
			'nested tags only'     => array( $encoded( '<b><i></i></b>', 6 ), '' ),
			'ampersand kept'       => array( 'R&D & co', 'R&D & co' ),
			'quotes kept'          => array( 'say "hi"', 'say "hi"' ),
		);
	}

	/**
	 * Anything that is not a valid mapping is saved as an empty string (no mapping), never half-saved.
	 *
	 * @dataProvider invalid_mapping_provider
	 *
	 * @param mixed $value Raw value.
	 */
	public function test_sanitize_mapping_gives_an_empty_string_for_an_invalid_mapping( $value ) {
		$this->use_json_encode();

		$this->assertSame( '', Feed_Meta::sanitize_mapping( $value ) );
	}

	/**
	 * Data for test_sanitize_mapping_gives_an_empty_string_for_an_invalid_mapping().
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function invalid_mapping_provider(): array {
		return array(
			'empty'           => array( '' ),
			'damaged json'    => array( '{"version":1,' ),
			'array'           => array( array( 'version' => 1, 'rows' => array() ) ),
			'null'            => array( null ),
			'unknown version' => array( '{"version":2,"rows":[]}' ),
			'unknown kind'    => array( '{"version":1,"rows":[{"key":"a","kind":"expression"}]}' ),
			'duplicate key'   => array( '{"version":1,"rows":[{"key":"a","kind":"fixed","values":{"*":1}},{"key":"a","kind":"fixed","values":{"*":2}}]}' ),
			'unconfirmed sensitive source' => array( '{"version":1,"rows":[{"key":"a","kind":"field","sources":{"*":["meta.api_key"]}}]}' ),
		);
	}

	/**
	 * The size limit applies to the stored text too: a mapping that grows above the limit once encoded
	 * (accents become `\uXXXX`) is not stored, so it can never be read back as an empty mapping.
	 */
	public function test_sanitize_mapping_refuses_a_text_that_grows_above_the_limit() {
		$this->use_json_encode();
		$rows = array();
		for ( $i = 1; $i <= 100; $i++ ) {
			$rows[] = array( 'key' => 'k' . $i, 'kind' => 'fixed', 'values' => array( '*' => str_repeat( "\u{e8}", 500 ) ) );
		}
		$json = (string) json_encode( array( 'version' => 1, 'rows' => $rows ), JSON_UNESCAPED_UNICODE );
		$this->assertLessThan( \KKCE\Output\Mapping::MAX_BYTES, strlen( $json ), 'The submitted text is within the limit.' );

		$this->assertSame( '', Feed_Meta::sanitize_mapping( $json ) );
	}
}
