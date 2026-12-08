<?php
/**
 * Unit tests of the recognition of sensitive names (pure logic, no WordPress, no mocks).
 *
 * @package KKCE
 */

use KKCE\Output\Sensitive_Keys;

/**
 * A name is sensitive when one of its words, or two adjacent words, are in the list.
 */
class KKCE_Sensitive_Keys_Unit_Test extends KKCE_Unit_Test_Case {

	/**
	 * Names that look like secrets or personal data.
	 *
	 * @dataProvider sensitive_provider
	 *
	 * @param string $name Name.
	 */
	public function test_sensitive_names( string $name ) {
		$this->assertTrue( Sensitive_Keys::is_sensitive( $name ), $name );
	}

	/**
	 * Data for test_sensitive_names().
	 *
	 * @return array<string, array{0: string}>
	 */
	public function sensitive_provider(): array {
		$names = array(
			'password',
			'user_pass',
			'api_key',
			'apiKey',
			'APIKey',
			'API_KEY',
			'apikey',
			'auth_token',
			'session_tokens',
			'wp_capabilities',
			'user_level',
			'user_email',
			'user_login',
			'secret',
			'private_key',
			'nonce',
			'salt',
			'_ticket_api_key',
			'stripe-secret-key',
			'access.key',
			'activation_key',
			'pwd',
			'passwd',
			'password_hash',
			'credentials',
			'organizer_email',
			// Plural and split forms (Trigger E audit, 2026-12-08).
			'api_keys',
			'apiKeys',
			'apikeys',
			'private_keys',
			'secret_keys',
			'access_keys',
			'activation_keys',
			'user_levels',
			'secrets',
			'passwords',
			'passwds',
			'pwds',
			'nonces',
			'salts',
			'hashes',
			'logins',
			'emails',
			'user_emails',
			'e_mail',
			'e-mail',
			'eMail',
			'e_mails',
			// Borderline names, sensitive on purpose (decision of 2026-11-09): only a warning follows.
			'token_count',
			'email_subject',
			'max_tokens',
			'login_count',
		);

		return array_combine( $names, array_map( static fn( $name ) => array( $name ), $names ) );
	}

	/**
	 * Names whose words are not in the list, even if a sensitive word is inside a longer one.
	 *
	 * @dataProvider plain_provider
	 *
	 * @param string $name Name.
	 */
	public function test_plain_names( string $name ) {
		$this->assertFalse( Sensitive_Keys::is_sensitive( $name ), $name );
	}

	/**
	 * Data for test_plain_names().
	 *
	 * @return array<string, array{0: string}>
	 */
	public function plain_provider(): array {
		$names = array(
			'keyword',
			'passage',
			'description',
			'sort_key',
			'event_key',
			'difficulty_level',
			'title',
			'_price',
			'api',
			'key',
			'compass',
			'passenger_count',
			'saltwater',
			'tokenizer',
			'sort_keys',
			'event_keys',
			'mailbox',
			'e_shop',
			'',
		);

		return array_combine(
			array_map( static fn( $name ) => '' === $name ? '(empty)' : $name, $names ),
			array_map( static fn( $name ) => array( $name ), $names )
		);
	}

	/**
	 * A source identifier is judged by its name, never by its group.
	 */
	public function test_sources_are_judged_by_their_name() {
		$this->assertTrue( Sensitive_Keys::is_sensitive_source( 'meta._ticket_api_key' ) );
		$this->assertTrue( Sensitive_Keys::is_sensitive_source( 'acf.organizer_email' ) );
		$this->assertTrue( Sensitive_Keys::is_sensitive_source( 'cmb2.group:password' ) );
		$this->assertFalse( Sensitive_Keys::is_sensitive_source( 'core.title' ) );
		$this->assertFalse( Sensitive_Keys::is_sensitive_source( 'meta._price' ) );
		$this->assertFalse( Sensitive_Keys::is_sensitive_source( 'taxonomy.category' ) );
		$this->assertFalse( Sensitive_Keys::is_sensitive_source( 'no-group' ) );
		$this->assertTrue( Sensitive_Keys::is_sensitive_source( 'core.author.url' ), 'The author archive URL contains the user nicename (decision of 2026-11-10).' );
		$this->assertFalse( Sensitive_Keys::is_sensitive_source( 'core.author.name' ) );
	}

	/**
	 * The sensitive sources that a mapping confirms, once each, in order: a confirmed source that is not
	 * sensitive, and a damaged mapping, give nothing.
	 */
	public function test_confirmed_sources_of_a_mapping() {
		$mapping = array(
			'version' => 1,
			'rows'    => array(
				array( 'key' => 'a', 'kind' => 'field', 'confirmed' => array( 'meta.api_key', 'core.title' ) ),
				array( 'key' => 'b', 'kind' => 'template', 'confirmed' => array( 'core.author.url', 'meta.api_key' ) ),
				array( 'key' => 'c', 'kind' => 'fixed' ),
				'damaged',
			),
		);

		$this->assertSame( array( 'meta.api_key', 'core.author.url' ), Sensitive_Keys::confirmed_sources( $mapping ) );
		$this->assertSame( array(), Sensitive_Keys::confirmed_sources( array( 'version' => 1, 'rows' => array() ) ) );
		$this->assertSame( array(), Sensitive_Keys::confirmed_sources( array( 'rows' => 'x' ) ) );
	}
}
