<?php
/**
 * Unit tests of the normalization of the exported values (pure logic, no WordPress, no mocks).
 *
 * @package KKCE
 */

use KKCE\Output\Normalizer;

/**
 * Every output type with valid, borderline and invalid values.
 */
class KKCE_Normalizer_Unit_Test extends KKCE_Unit_Test_Case {

	/**
	 * Origin of the site used to make root-relative URLs absolute.
	 */
	private const ORIGIN = 'https://example.org';

	/**
	 * Normalizes a value and returns the value, or a marker for "no value".
	 *
	 * @param mixed  $value Value.
	 * @param string $type  Output type.
	 * @return mixed The value, `'<absent>'` or `'<not_convertible>'`.
	 */
	private function out( $value, string $type ) {
		$result = Normalizer::normalize( $value, $type, self::ORIGIN );

		if ( $result['present'] ) {
			$this->assertSame( '', $result['error'] );
			return $result['value'];
		}

		return '' === $result['error'] ? '<absent>' : '<' . $result['error'] . '>';
	}

	/**
	 * Cases of one type.
	 *
	 * @param string             $type  Output type.
	 * @param array<int, array{0: mixed, 1: mixed}> $cases Input => expected output.
	 */
	private function check( string $type, array $cases ): void {
		foreach ( $cases as $index => $case ) {
			$this->assertSame( $case[1], $this->out( $case[0], $type ), $type . ' case ' . $index . ': ' . var_export( $case[0], true ) );
		}
	}

	/**
	 * Text: plain text without tags, entities decoded; numbers as text, booleans as words, lists joined.
	 */
	public function test_string() {
		$this->check(
			'string',
			array(
				array( 'Plain', 'Plain' ),
				array( 'Concert &amp; more &#8220;live&#8221;', 'Concert & more “live”' ),
				array( '<em>Big</em> news', 'Big news' ),
				array( '&lt;b&gt; is a tag', '<b> is a tag' ),
				array( 'caffè', 'caffè' ),
				array( 0, '0' ),
				array( 15, '15' ),
				array( 1.5, '1.5' ),
				array( true, 'true' ),
				array( false, 'false' ),
				array( array( 'Arts', 'News' ), 'Arts, News' ),
				array( array( 'a' => 'x' ), '<not_convertible>' ),
				array( array( array( 'x' ) ), '<not_convertible>' ),
				array( '', '' ),
				array( array(), '' ),
				array( null, '<absent>' ),
			)
		);
	}

	/**
	 * Literal comparison signs survive alongside real tags and quoted tag attributes.
	 */
	public function test_literal_comparisons_are_preserved() {
		$this->assertSame( 'Use x < y and z > 0', $this->out( 'Use x < y and z > 0', 'string' ) );
		$this->assertSame( 'x < 3; 4 > 2', $this->out( '<b title="a > b">x < 3</b>; 4 > 2', 'string' ) );
		$this->assertSame( 'Safe', $this->out( '<script>hidden</script><!-- comment --><style>hidden</style>Safe', 'string' ) );
	}

	/**
	 * Removing tags never leaves a tag: one built by removing the tags inside it goes too.
	 */
	public function test_removing_tags_never_rebuilds_a_tag() {
		$this->assertSame( '', $this->out( '<<b></b>img src=x onerror=alert(1)>', 'string' ) );
		$this->assertSame( 'a  b', $this->out( 'a <<<i></i>b></b>script> b', 'string' ) );
	}

	/**
	 * A long value is never lost: a `<` that is never closed is text, and the whole value comes out. When the
	 * removal of the tags fails anyway (here the backtracking limit of PCRE is set to almost nothing), the
	 * value cannot be converted: it is never an empty text.
	 */
	public function test_a_long_value_is_never_emptied() {
		$text = 'Important text <a ' . str_repeat( 'x ', 100000 );
		$this->assertSame( $text, $this->out( $text, 'string' ) );

		$limit = ini_get( 'pcre.backtrack_limit' );
		$jit   = ini_get( 'pcre.jit' );
		ini_set( 'pcre.jit', '0' );
		ini_set( 'pcre.backtrack_limit', '1' );
		try {
			$this->assertSame( '<not_convertible>', $this->out( '<b title="x">' . str_repeat( 'y', 100 ) . '</b>', 'string' ) );
		} finally {
			ini_set( 'pcre.backtrack_limit', (string) $limit );
			ini_set( 'pcre.jit', (string) $jit );
		}
	}

	/**
	 * Integer text outside the platform range is refused, never silently clamped.
	 */
	public function test_integer_bounds_and_leading_zeros() {
		foreach ( array( (string) PHP_INT_MAX . '0', (string) PHP_INT_MIN . '0', '9223372036854775808', '-9223372036854775809' ) as $value ) {
			$this->assertSame( '<not_convertible>', $this->out( $value, 'number' ) );
		}
		foreach ( array( PHP_INT_MAX, PHP_INT_MIN, 0, 7, -7 ) as $value ) {
			$this->assertSame( $value, $this->out( (string) $value, 'number' ) );
			$text = $value < 0 ? '-000' . substr( (string) $value, 1 ) : '+000' . $value;
			$this->assertSame( $value, $this->out( $text, 'number' ) );
		}
	}

	/**
	 * Null bytes anywhere in a date cause a conversion failure, not an exception or truncation.
	 */
	public function test_dates_with_null_bytes_are_not_convertible() {
		foreach ( array( "2026-07\0-01", "\02026-07-01", "2026-07-01\0" ) as $value ) {
			$this->assertSame( '<not_convertible>', $this->out( $value, 'datetime' ) );
		}
	}

	/**
	 * HTML: text and numbers as they are; booleans and lists refused.
	 */
	public function test_html() {
		$this->check(
			'html',
			array(
				array( '<p>Hello &amp; welcome</p>', '<p>Hello &amp; welcome</p>' ),
				array( 3, '3' ),
				array( '', '' ),
				array( true, '<not_convertible>' ),
				array( array( 'a' ), '<not_convertible>' ),
			)
		);
	}

	/**
	 * Numbers: integers and decimals, numeric text converted; `0` kept; anything else refused.
	 */
	public function test_number() {
		$this->check(
			'number',
			array(
				array( 0, 0 ),
				array( 15, 15 ),
				array( -3, -3 ),
				array( 1.5, 1.5 ),
				array( '42', 42 ),
				array( ' 42 ', 42 ),
				array( '3.25', 3.25 ),
				array( '007', 7 ),
				array( '1e3', 1000.0 ),
				array( '15,50', '<not_convertible>' ),
				array( '12 euro', '<not_convertible>' ),
				array( '1e999', '<not_convertible>' ),
				array( true, '<not_convertible>' ),
				array( array( 1 ), '<not_convertible>' ),
				array( '', '<absent>' ),
				array( array(), '<absent>' ),
			)
		);
	}

	/**
	 * Booleans: real booleans, `1`/`0`, and the usual words in any case; `false` kept.
	 */
	public function test_boolean() {
		$this->check(
			'boolean',
			array(
				array( true, true ),
				array( false, false ),
				array( 1, true ),
				array( 0, false ),
				array( '1', true ),
				array( '0', false ),
				array( 'TRUE', true ),
				array( 'false', false ),
				array( ' Yes ', true ),
				array( 'no', false ),
				array( 'on', true ),
				array( 'Off', false ),
				array( 2, '<not_convertible>' ),
				array( 'maybe', '<not_convertible>' ),
				array( array( true ), '<not_convertible>' ),
				array( '', '<absent>' ),
			)
		);
	}

	/**
	 * Dates: date only kept, date and time in UTC ISO 8601, offsets converted to UTC, Unix timestamps.
	 */
	public function test_datetime() {
		$this->check(
			'datetime',
			array(
				array( '2026-07-01', '2026-07-01' ),
				array( '2026-07-01 08:30:00', '2026-07-01T08:30:00Z' ),
				array( '2026-07-01T08:30:00Z', '2026-07-01T08:30:00Z' ),
				array( '2026-07-01T10:30:00+02:00', '2026-07-01T08:30:00Z' ),
				array( '2026-03-29T03:30:00+02:00', '2026-03-29T01:30:00Z' ),
				array( '2026-12-31T23:30:00-05:00', '2027-01-01T04:30:00Z' ),
				array( 0, '1970-01-01T00:00:00Z' ),
				array( 1782894600, '2026-07-01T08:30:00Z' ),
				array( -62135596800, '0001-01-01T00:00:00Z' ),
				array( 253402300799, '9999-12-31T23:59:59Z' ),
				array( -62135596801, '<not_convertible>' ),
				array( 253402300800, '<not_convertible>' ),
				array( PHP_INT_MAX, '<not_convertible>' ),
				array( '2026-02-30', '<not_convertible>' ),
				array( '2026-07-01 25:00:00', '<not_convertible>' ),
				array( '0000-00-00 00:00:00', '<not_convertible>' ),
				array( '0000-00-00', '<not_convertible>' ),
				array( '01/07/2026', '<not_convertible>' ),
				array( 'tomorrow', '<not_convertible>' ),
				array( '1782894600', '<not_convertible>' ),
				array( true, '<not_convertible>' ),
				array( 1.5, '<not_convertible>' ),
				array( '', '<absent>' ),
			)
		);
	}

	/**
	 * URLs: absolute http and https; root-relative paths made absolute with the origin of the site; any
	 * other scheme or relative address refused.
	 */
	public function test_url() {
		$this->check(
			'url',
			array(
				array( 'https://example.org/a/b?c=1#d', 'https://example.org/a/b?c=1#d' ),
				array( 'http://other.test/x', 'http://other.test/x' ),
				array( '  https://example.org/a  ', 'https://example.org/a' ),
				// Regression: a URL saved from a text area or an import keeps a line break at the end.
				array( "https://example.org/page\n", 'https://example.org/page' ),
				array( "\thttps://example.org/a\r\n", 'https://example.org/a' ),
				array( "https://example.org/a\0", '<not_convertible>' ),
				array( '/wp-content/uploads/a.jpg', 'https://example.org/wp-content/uploads/a.jpg' ),
				array( '//cdn.test/a.js', '<not_convertible>' ),
				array( 'javascript:alert(1)', '<not_convertible>' ),
				array( 'mailto:a@example.org', '<not_convertible>' ),
				array( 'ftp://example.org/a', '<not_convertible>' ),
				array( 'images/a.jpg', '<not_convertible>' ),
				array( 'https://exa mple.org', '<not_convertible>' ),
				array( 5, '<not_convertible>' ),
				array( '', '<absent>' ),
			)
		);
	}

	/**
	 * A root-relative path cannot be made absolute without the origin of the site.
	 */
	public function test_url_without_origin() {
		$result = Normalizer::normalize( '/a.jpg', 'url', '' );

		$this->assertFalse( $result['present'] );
		$this->assertSame( 'not_convertible', $result['error'] );
	}

	/**
	 * International hosts survive; UTF-8 paths, queries and fragments become percent-encoded.
	 */
	public function test_international_urls() {
		$this->check(
			'url',
			array(
				array( 'https://example.org/wp-content/uploads/фото.jpg', 'https://example.org/wp-content/uploads/%D1%84%D0%BE%D1%82%D0%BE.jpg' ),
				array( 'https://bücher.example/città?q=caffè#più', 'https://bücher.example/citt%C3%A0?q=caff%C3%A8#pi%C3%B9' ),
				array( 'https://例え.テスト/記事', 'https://例え.テスト/%E8%A8%98%E4%BA%8B' ),
				array( '/città e mare?x=1&y=2', 'https://example.org/citt%C3%A0%20e%20mare?x=1&y=2' ),
				array( 'https://xn--bcher-kva.example/a%20b?q=%C3%A8', 'https://xn--bcher-kva.example/a%20b?q=%C3%A8' ),
				array( 'https://example.org/a{b}|c^d`e', 'https://example.org/a%7Bb%7D%7Cc%5Ed%60e' ),
				array( 'https://[::1]:8080/a?x=1&y=2#z', 'https://[::1]:8080/a?x=1&y=2#z' ),
				array( 'https://user@bücher.example:8443/città', 'https://user@bücher.example:8443/citt%C3%A0' ),
			)
		);
		$this->assertSame( 'https://bücher.example/citt%C3%A0', Normalizer::normalize( '/città', 'url', 'https://bücher.example' )['value'] );
	}

	/**
	 * Invalid URL characters and malformed encodings are refused rather than silently repaired.
	 */
	public function test_malformed_url_characters_are_refused() {
		foreach ( array(
			'https://example.org/"><script>x</script>',
			"https://example.org/a\0b",
			"https://example.org/a\rb",
			"https://example.org/a\nb",
			"https://example.org/a\tb",
			"https://example.org/\x7f",
			"https://example.org/a\u{0085}b",
			"https://example.org/a\u{200B}b",
			'https://example.org/a\\b',
			'https://example.org/%',
			'https://example.org/%2',
			'https://example.org/%GG',
			"https://example.org/\xff",
			'https://bü cher.example/a',
			"https://bücher\u{2028}.example/a",
			"https://bücher\u{200B}.example/a",
			'https://bücher.example:99999/a',
			'https:///città',
			'javascript://bücher.example/a',
		) as $url ) {
			$this->assertSame( '<not_convertible>', $this->out( $url, 'url' ), bin2hex( $url ) );
		}
	}

	/**
	 * Lists: a list of plain values as it is, a plain value becomes a list of one; maps and nested lists refused.
	 */
	public function test_list() {
		$this->check(
			'list',
			array(
				array( array( 'Arts, culture', 'News' ), array( 'Arts, culture', 'News' ) ),
				array( array( 1, false, 'x' ), array( 1, false, 'x' ) ),
				array( 'One', array( 'One' ) ),
				array( 0, array( 0 ) ),
				array( array( 'a' => 'x' ), '<not_convertible>' ),
				array( array( array( 'x' ) ), '<not_convertible>' ),
				array( array( null ), '<not_convertible>' ),
				array( array(), array() ),
				array( '', array() ),
			)
		);
	}

	/**
	 * An unknown type, or `auto` that was not resolved, is a mistake of the caller: the value is refused.
	 */
	public function test_unknown_types_are_refused() {
		$this->assertSame( '<not_convertible>', $this->out( 'x', 'auto' ) );
		$this->assertSame( '<not_convertible>', $this->out( 'x', 'date' ) );
	}

	/**
	 * The type of a row with `auto`: the common declared type of its sources, otherwise text; an unknown
	 * declared type counts as text.
	 */
	public function test_common_type() {
		$this->assertSame( 'datetime', Normalizer::common_type( array( 'datetime', 'datetime' ) ) );
		$this->assertSame( 'number', Normalizer::common_type( array( 'number' ) ) );
		$this->assertSame( 'string', Normalizer::common_type( array( 'html', 'string' ) ) );
		$this->assertSame( 'string', Normalizer::common_type( array( 'number', null ) ) );
		$this->assertSame( 'string', Normalizer::common_type( array( null ) ) );
		$this->assertSame( 'string', Normalizer::common_type( array() ) );
	}

	/**
	 * The type of a fixed value: its JSON type.
	 */
	public function test_type_of_a_fixed_value() {
		$this->assertSame( 'string', Normalizer::type_of_value( 'it' ) );
		$this->assertSame( 'number', Normalizer::type_of_value( 0 ) );
		$this->assertSame( 'number', Normalizer::type_of_value( 2.5 ) );
		$this->assertSame( 'boolean', Normalizer::type_of_value( false ) );
	}

	/**
	 * A text longer than the limit is cut at the last space of the second half, without the spaces and
	 * punctuation at its end, and gets `…`: the result, `…` included, is never longer than the limit. A text
	 * without such a space is cut exactly. Characters, not bytes, are counted.
	 *
	 * @dataProvider truncate_provider
	 *
	 * @param string $text     Text.
	 * @param int    $limit    Most characters.
	 * @param string $expected Result.
	 */
	public function test_truncate( string $text, int $limit, string $expected ) {
		$this->assertSame( $expected, Normalizer::truncate( $text, $limit ) );
		$this->assertLessThanOrEqual( $limit, mb_strlen( Normalizer::truncate( $text, $limit ), 'UTF-8' ) );
	}

	/**
	 * Data for test_truncate().
	 *
	 * @return array<string, array{0: string, 1: int, 2: string}>
	 */
	public function truncate_provider(): array {
		return array(
			'within the limit'        => array( 'Concerto', 8, 'Concerto' ),
			'whole words'             => array( 'Concerto di musica classica al teatro', 20, 'Concerto di musica…' ),
			'cut on a space'          => array( 'Concerto di musica classica', 19, 'Concerto di musica…' ),
			'punctuation removed'     => array( 'Roma, Milano e Torino', 7, 'Roma…' ),
			'one long word'           => array( 'Supercalifragilistic', 10, 'Supercali…' ),
			'space in the first half' => array( 'A verylongwordwithoutspaces', 12, 'A verylongw…' ),
			'limit of one'            => array( 'Concerto', 1, '…' ),
			'accented characters'     => array( 'Città è là più giù', 10, 'Città è…' ),
			'line breaks are spaces'  => array( "Prima riga\nseconda riga", 14, 'Prima riga…' ),
		);
	}
}
