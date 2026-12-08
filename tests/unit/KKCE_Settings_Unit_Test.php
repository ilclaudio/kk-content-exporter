<?php
/**
 * Unit tests of the plugin settings: defaults, safe reading and processing of the form (no WordPress).
 *
 * @package KKCE
 */

use KKCE\Settings;

/**
 * Global settings of the plugin.
 */
class KKCE_Settings_Unit_Test extends KKCE_Unit_Test_Case {

	/**
	 * The defaults of the settings table of the plan.
	 */
	public function test_defaults() {
		$this->assertSame(
			array(
				'enabled'                => true,
				'require_auth'           => false,
				'max_per_page'           => 100,
				'remove_data'            => false,
				'show_in_index'          => true,
				'filter_modified_after'  => true,
				'filter_modified_before' => true,
				'filter_published_after' => true,
			),
			Settings::defaults()
		);
		$this->assertSame( 'kkce_settings', Settings::OPTION );
	}

	/**
	 * An option that is not stored (Settings::get() reads it with an empty array as default) or is empty gives
	 * the defaults of a new installation.
	 */
	public function test_normalize_gives_the_defaults_for_a_missing_option() {
		$this->assertSame( Settings::defaults(), Settings::normalize( array() ) );
	}

	/**
	 * An option that is stored but is not an array (damaged in the database, or written by other code) gives the
	 * safe settings, never the permissive defaults: feeds not served, authentication required, no data removal.
	 *
	 * @dataProvider damaged_option_provider
	 *
	 * @param mixed $stored Stored value.
	 */
	public function test_normalize_gives_the_safe_settings_for_a_damaged_option( $stored ) {
		$this->assertSame(
			array(
				'enabled'                => false,
				'require_auth'           => true,
				'max_per_page'           => Settings::DEFAULT_MAX_PER_PAGE,
				'remove_data'            => false,
				'show_in_index'          => true,
				'filter_modified_after'  => true,
				'filter_modified_before' => true,
				'filter_published_after' => true,
			),
			Settings::normalize( $stored )
		);
	}

	/**
	 * Data for test_normalize_gives_the_safe_settings_for_a_damaged_option().
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function damaged_option_provider(): array {
		return array(
			'false'  => array( false ),
			'null'   => array( null ),
			'string' => array( 'enabled' ),
			'empty'  => array( '' ),
			'number' => array( 5 ),
			'true'   => array( true ),
			'object' => array( new stdClass() ),
		);
	}

	/**
	 * Valid stored values are kept.
	 */
	public function test_normalize_keeps_valid_values() {
		$stored = array(
			'enabled'                => false,
			'require_auth'           => true,
			'max_per_page'           => 250,
			'remove_data'            => true,
			'show_in_index'          => false,
			'filter_modified_after'  => false,
			'filter_modified_before' => true,
			'filter_published_after' => false,
		);

		$this->assertSame( $stored, Settings::normalize( $stored ) );
		$this->assertSame( 250, Settings::normalize( array( 'max_per_page' => '250' ) )['max_per_page'] );
		$this->assertTrue( Settings::normalize( array( 'remove_data' => '1' ) )['remove_data'] );
	}

	/**
	 * A damaged switch goes to the safe side: endpoints off, authentication required, no data removal.
	 *
	 * @dataProvider damaged_switch_provider
	 *
	 * @param string $key      Setting.
	 * @param mixed  $damaged  Damaged value.
	 * @param bool   $expected Safe value.
	 */
	public function test_a_damaged_switch_goes_to_the_safe_side( string $key, $damaged, bool $expected ) {
		$this->assertSame( $expected, Settings::normalize( array( $key => $damaged ) )[ $key ] );
	}

	/**
	 * Data for test_a_damaged_switch_goes_to_the_safe_side().
	 *
	 * @return array<string, array{0: string, 1: mixed, 2: bool}>
	 */
	public function damaged_switch_provider(): array {
		return array(
			'enabled text'       => array( 'enabled', 'maybe', false ),
			'enabled array'      => array( 'enabled', array( 1 ), false ),
			'auth text'          => array( 'require_auth', 'maybe', true ),
			'auth null'          => array( 'require_auth', null, true ),
			'remove data text'   => array( 'remove_data', 'yes please', false ),
			'remove data number' => array( 'remove_data', 7, false ),
			'index text'         => array( 'show_in_index', 'maybe', true ),
			'index null'         => array( 'show_in_index', null, true ),
			'date filter text'   => array( 'filter_modified_after', 'maybe', true ),
			'date filter array'  => array( 'filter_published_after', array( 0 ), true ),
		);
	}

	/**
	 * A damaged maximum goes back to the default; the other values are kept.
	 *
	 * @dataProvider damaged_maximum_provider
	 *
	 * @param mixed $damaged Damaged value.
	 */
	public function test_a_damaged_maximum_goes_back_to_the_default( $damaged ) {
		$result = Settings::normalize( array( 'max_per_page' => $damaged, 'require_auth' => true ) );

		$this->assertSame( 100, $result['max_per_page'] );
		$this->assertTrue( $result['require_auth'] );
	}

	/**
	 * Data for test_a_damaged_maximum_goes_back_to_the_default().
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function damaged_maximum_provider(): array {
		return array(
			'zero'     => array( 0 ),
			'negative' => array( -5 ),
			'text'     => array( 'many' ),
			'decimal'  => array( 2.5 ),
			'array'    => array( array( 50 ) ),
			'null'     => array( null ),
		);
	}

	/**
	 * Previous values used by the form tests.
	 *
	 * @return array{enabled: bool, require_auth: bool, max_per_page: int, remove_data: bool, show_in_index: bool, filter_modified_after: bool, filter_modified_before: bool, filter_published_after: bool}
	 */
	private function previous(): array {
		return array(
			'enabled'                => true,
			'require_auth'           => false,
			'max_per_page'           => 150,
			'remove_data'            => false,
			'show_in_index'          => true,
			'filter_modified_after'  => true,
			'filter_modified_before' => true,
			'filter_published_after' => true,
		);
	}

	/**
	 * A checked box is "1", an unchecked box is not sent: the form is turned into booleans.
	 */
	public function test_process_reads_the_checkboxes_and_the_maximum() {
		$result = Settings::process(
			array(
				'require_auth'           => '1',
				'max_per_page'           => '250',
				'filter_modified_before' => '1',
			),
			$this->previous()
		);

		$this->assertSame( array(), $result['errors'] );
		$this->assertSame(
			array(
				'enabled'                => false,
				'require_auth'           => true,
				'max_per_page'           => 250,
				'remove_data'            => false,
				'show_in_index'          => false,
				'filter_modified_after'  => false,
				'filter_modified_before' => true,
				'filter_published_after' => false,
			),
			$result['values']
		);
	}

	/**
	 * A maximum that is not valid keeps the previous one, reports the error and still saves the rest.
	 *
	 * @dataProvider invalid_maximum_input_provider
	 *
	 * @param string $input    Submitted maximum.
	 * @param string $expected Error code.
	 */
	public function test_process_refuses_an_invalid_maximum( string $input, string $expected ) {
		$result = Settings::process( array( 'enabled' => '1', 'max_per_page' => $input, 'remove_data' => '1' ), $this->previous() );

		$this->assertSame( array( 'max_per_page' => $expected ), $result['errors'] );
		$this->assertSame( 150, $result['values']['max_per_page'] );
		$this->assertTrue( $result['values']['enabled'] );
		$this->assertTrue( $result['values']['remove_data'] );
	}

	/**
	 * Data for test_process_refuses_an_invalid_maximum().
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function invalid_maximum_input_provider(): array {
		return array(
			'zero'     => array( '0', 'too_small' ),
			'negative' => array( '-3', 'too_small' ),
			'text'     => array( 'many', 'not_integer' ),
			'decimal'  => array( '2.5', 'not_integer' ),
			'empty'    => array( '', 'not_integer' ),
		);
	}

	/**
	 * There is no upper limit for the maximum: the administrator takes the responsibility.
	 */
	public function test_process_accepts_a_very_high_maximum() {
		$result = Settings::process( array( 'max_per_page' => '100000' ), $this->previous() );

		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 100000, $result['values']['max_per_page'] );
	}

	/**
	 * A request without the maximum keeps the previous one, with no error.
	 */
	public function test_process_keeps_the_maximum_when_it_is_not_sent() {
		$result = Settings::process( array( 'enabled' => '1' ), $this->previous() );

		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 150, $result['values']['max_per_page'] );
	}

	/**
	 * Unknown keys are ignored, and a value that is not an array changes nothing.
	 */
	public function test_process_ignores_unknown_keys_and_non_arrays() {
		$result = Settings::process( array( 'enabled' => '1', 'surprise' => 'x' ), $this->previous() );
		$this->assertSame( array( 'enabled', 'require_auth', 'max_per_page', 'remove_data', 'show_in_index', 'filter_modified_after', 'filter_modified_before', 'filter_published_after' ), array_keys( $result['values'] ) );

		foreach ( array( 'text', null, 5 ) as $input ) {
			$result = Settings::process( $input, $this->previous() );
			$this->assertSame( $this->previous(), $result['values'] );
			$this->assertSame( array( 'form' => 'not_allowed' ), $result['errors'], 'A form that is not a list of settings is refused and reported.' );
		}
	}

	/**
	 * A switch is on for "1" (the value of the box; `true` and `1` for code that calls update_option()), off when
	 * it is not sent or sent as an off value (`false`, `0`, "0", ""), with no error.
	 */
	public function test_process_accepts_the_values_of_a_switch() {
		foreach ( array( '1', 1, true ) as $on ) {
			$result = Settings::process( array( 'require_auth' => $on ), $this->previous() );
			$this->assertTrue( $result['values']['require_auth'], var_export( $on, true ) );
			$this->assertSame( array(), $result['errors'], var_export( $on, true ) );
		}

		foreach ( array( false, 0, '0', '' ) as $off ) {
			$result = Settings::process( array( 'enabled' => $off ), $this->previous() );
			$this->assertFalse( $result['values']['enabled'], var_export( $off, true ) );
			$this->assertSame( array(), $result['errors'], var_export( $off, true ) );
		}

		$result = Settings::process( array(), $this->previous() );
		$this->assertFalse( $result['values']['enabled'], 'A box that is not sent is off.' );
	}

	/**
	 * A switch sent with any other value is refused, never read as on or off: the previous value stays and the
	 * error is reported. Authentication required stays required.
	 *
	 * @dataProvider invalid_switch_provider
	 *
	 * @param mixed $value Submitted value.
	 */
	public function test_process_refuses_a_switch_with_another_value( $value ) {
		$previous = array( 'require_auth' => true ) + $this->previous();

		$result = Settings::process( array( 'require_auth' => $value, 'enabled' => $value, 'remove_data' => '1' ), $previous );

		$this->assertTrue( $result['values']['require_auth'], 'Authentication stays required.' );
		$this->assertTrue( $result['values']['enabled'], 'The previous value is kept.' );
		$this->assertTrue( $result['values']['remove_data'], 'The valid values are still saved.' );
		$this->assertSame( array( 'enabled' => 'not_allowed', 'require_auth' => 'not_allowed' ), $result['errors'] );
	}

	/**
	 * Values that are not those of a switch.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function invalid_switch_provider(): array {
		return array(
			'on'           => array( 'on' ),
			'yes'          => array( 'yes' ),
			'text true'    => array( 'true' ),
			'two'          => array( '2' ),
			'number two'   => array( 2 ),
			'space and 1'  => array( ' 1' ),
			'1 with a tag' => array( '1<b>' ),
			'list'         => array( array( '1' ) ),
			'null'         => array( null ),
		);
	}
}
