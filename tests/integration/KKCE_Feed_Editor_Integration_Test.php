<?php
/**
 * Integration tests of the feed editor: the meta box and the saving of a feed.
 *
 * @package KKCE
 */

use KKCE\Admin\Feed_Editor;
use KKCE\Feed_Meta;
use KKCE\Feed_Post_Type;

/**
 * Saving needs a valid nonce and the capability to edit the feed; invalid values are refused one by one.
 */
class KKCE_Feed_Editor_Integration_Test extends WP_UnitTestCase {

	/**
	 * Administrator who edits the feeds.
	 *
	 * @var int
	 */
	private static int $admin;

	/**
	 * Creates the shared administrator once; requests and feeds remain local to each test.
	 *
	 * @param WP_UnitTest_Factory $factory Factory.
	 * @return void
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$admin = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Registers the meta again (the test case unregisters them) and signs in an administrator.
	 */
	public function set_up() {
		parent::set_up();

		Feed_Meta::register();
		wp_set_current_user( self::$admin );
	}

	/**
	 * Cleans the request and the admin screen.
	 */
	public function tear_down() {
		wp_dequeue_script( 'kkce-feed-editor' );
		wp_deregister_script( 'kkce-feed-editor' );
		wp_dequeue_style( 'kkce-feed-editor' );
		wp_deregister_style( 'kkce-feed-editor' );
		$_POST = array();
		unset( $GLOBALS['post'] );
		$GLOBALS['current_screen'] = null;

		parent::tear_down();
	}

	/**
	 * Creates a draft feed, as WordPress does when the editor is opened.
	 *
	 * @param string $title Title of the feed.
	 * @return int
	 */
	private function feed( string $title = 'News feed' ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'kkce_feed',
				'post_status' => 'draft',
				'post_title'  => $title,
			)
		);
	}

	/**
	 * Submits the editor form the way WordPress does: the fields and the nonce are in the request, then
	 * the feed is saved.
	 *
	 * @param int                   $feed_id Feed ID.
	 * @param array<string, mixed>  $fields  Values of the `kkce_feed` fields.
	 * @param array<string, mixed>  $options Keys: `nonce_for` (feed ID of the nonce, 0 for none), `title`.
	 */
	private function submit( int $feed_id, array $fields, array $options = array() ): void {
		$nonce_for = $options['nonce_for'] ?? $feed_id;

		// WordPress adds slashes to the request: the editor removes them.
		$_POST = wp_slash( array( 'kkce_feed' => $fields ) );
		if ( $nonce_for ) {
			$_POST['kkce_feed_nonce'] = wp_create_nonce( 'kkce_save_feed_' . $nonce_for );
		}

		wp_update_post(
			wp_slash(
				array(
					'ID'          => $feed_id,
					'post_title'  => $options['title'] ?? get_the_title( $feed_id ),
					'post_status' => 'publish',
				)
			)
		);
	}

	/**
	 * Valid fields.
	 *
	 * @param array<string, mixed> $override Values to change.
	 * @return array<string, mixed>
	 */
	private function fields( array $override = array() ): array {
		return array_merge(
			array(
				'slug'       => 'news',
				'post_types' => array( 'page' ),
				'access'     => 'authenticated',
				'active'     => '1',
				'per_page'   => '20',
				'mapping'    => $this->mapping_json(),
			),
			$override
		);
	}

	/**
	 * JSON text of a mapping, by default one valid row.
	 *
	 * @param array<int, array<string, mixed>>|null $rows Rows.
	 * @return string
	 */
	private function mapping_json( ?array $rows = null ): string {
		$rows ??= array(
			array(
				'key'     => 'title',
				'kind'    => 'field',
				'type'    => 'string',
				'sources' => array( '*' => array( 'core.title' ) ),
			),
		);

		return (string) wp_json_encode( array( 'version' => 1, 'rows' => $rows ) );
	}

	/**
	 * Errors of a refused mapping kept for the current user and a feed (the refused mapping itself is not kept).
	 *
	 * @param int $feed Feed ID.
	 * @return mixed
	 */
	private function refused( int $feed ) {
		return get_transient( 'kkce_mapping_refused_' . get_current_user_id() . '_' . $feed );
	}

	/**
	 * Errors of the last save shown by the editor.
	 *
	 * @param int $feed Feed ID.
	 * @return mixed
	 */
	private function notices( int $feed ) {
		return get_transient( 'kkce_feed_errors_' . get_current_user_id() . '_' . $feed );
	}

	/**
	 * A valid submission saves the slug and the four configuration meta.
	 */
	public function test_a_valid_submission_saves_the_feed() {
		$feed = $this->feed();

		$this->submit( $feed, $this->fields() );

		$this->assertSame( 'news', get_post_field( 'post_name', $feed ) );
		$this->assertSame( array( 'page' ), Feed_Meta::post_types( $feed ) );
		$this->assertSame( 'authenticated', get_post_meta( $feed, '_kkce_access', true ) );
		$this->assertTrue( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ) );
		$this->assertSame( 20, Feed_Meta::sanitize_per_page( get_post_meta( $feed, '_kkce_per_page', true ) ) );
	}

	/**
	 * The fields of the form are missing or arrive as text instead of a set of fields: the save is
	 * refused as a whole and reported, and the feed keeps its slug, settings, status and mapping.
	 *
	 * @dataProvider invalid_form_provider
	 * @param bool $include_fields Whether to send a malformed container instead of omitting it.
	 */
	public function test_a_form_that_is_not_a_set_of_fields_is_refused( bool $include_fields ) {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );
		$mapping = get_post_meta( $feed, Feed_Meta::META_MAPPING, true );

		$_POST = wp_slash(
			array(
				'kkce_feed_nonce' => wp_create_nonce( 'kkce_save_feed_' . $feed ),
			)
		);
		if ( $include_fields ) {
			$_POST['kkce_feed'] = 'x';
		}
		wp_update_post( wp_slash( array( 'ID' => $feed, 'post_title' => 'News feed' ) ) );

		$this->assertSame( 'news', get_post_field( 'post_name', $feed ) );
		$this->assertSame( array( 'page' ), Feed_Meta::post_types( $feed ) );
		$this->assertSame( 'authenticated', get_post_meta( $feed, '_kkce_access', true ) );
		$this->assertTrue( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ), 'The feed stays enabled.' );
		$this->assertSame( 20, Feed_Meta::sanitize_per_page( get_post_meta( $feed, '_kkce_per_page', true ) ) );
		$this->assertSame( $mapping, get_post_meta( $feed, Feed_Meta::META_MAPPING, true ) );
		$this->assertSame( array( 'form' => 'not_allowed' ), $this->notices( $feed ) );
	}

	/**
	 * Invalid form containers.
	 *
	 * @return array<string, array{bool}>
	 */
	public function invalid_form_provider(): array {
		return array(
			'malformed container' => array( true ),
			'missing container'   => array( false ),
		);
	}

	/**
	 * A feed saved without the checkbox is disabled: new feeds start disabled.
	 */
	public function test_a_feed_saved_without_the_checkbox_is_disabled() {
		$feed   = $this->feed();
		$fields = $this->fields();
		unset( $fields['active'] );

		$this->submit( $feed, $fields );

		$this->assertFalse( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ) );
		$this->assertSame( 'news', get_post_field( 'post_name', $feed ) );
	}

	/**
	 * Without the nonce nothing of the form is saved.
	 */
	public function test_a_submission_without_nonce_saves_nothing() {
		$feed = $this->feed();

		$this->submit( $feed, $this->fields(), array( 'nonce_for' => 0 ) );

		$this->assertSame( array(), Feed_Meta::post_types( $feed ) );
		$this->assertSame( 'public', get_post_meta( $feed, '_kkce_access', true ) );
		$this->assertNotSame( 'news', get_post_field( 'post_name', $feed ) );
	}

	/**
	 * The nonce of another feed is refused.
	 */
	public function test_the_nonce_of_another_feed_is_refused() {
		$feed  = $this->feed();
		$other = $this->feed( 'Other feed' );

		$this->submit( $feed, $this->fields(), array( 'nonce_for' => $other ) );

		$this->assertSame( array(), Feed_Meta::post_types( $feed ) );
		$this->assertNotSame( 'news', get_post_field( 'post_name', $feed ) );
	}

	/**
	 * A user who cannot edit feeds saves nothing, even with a valid nonce of their own.
	 */
	public function test_a_user_without_capability_saves_nothing() {
		$feed   = $this->feed();
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );

		$this->submit( $feed, $this->fields() );

		$this->assertSame( array(), Feed_Meta::post_types( $feed ) );
		$this->assertSame( 'public', get_post_meta( $feed, '_kkce_access', true ) );
		$this->assertNotSame( 'news', get_post_field( 'post_name', $feed ) );
	}

	/**
	 * Post types outside the list of the public ones are refused, and the feed stays disabled.
	 *
	 * @dataProvider forbidden_post_type_provider
	 *
	 * @param string $post_type Submitted post type.
	 */
	public function test_a_source_outside_the_allow_list_is_refused( string $post_type ) {
		$feed = $this->feed();

		$this->submit( $feed, $this->fields( array( 'post_types' => array( $post_type ) ) ) );

		$this->assertSame( array(), Feed_Meta::post_types( $feed ) );
		$this->assertFalse( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ) );
		$this->assertSame( 'news', get_post_field( 'post_name', $feed ), 'The valid fields are still saved.' );
	}

	/**
	 * Data for test_a_source_outside_the_allow_list_is_refused().
	 *
	 * @return array<string, array{0: string}>
	 */
	public function forbidden_post_type_provider(): array {
		return array(
			'attachment'    => array( 'attachment' ),
			'the feed type' => array( 'kkce_feed' ),
			'revision'      => array( 'revision' ),
			'unknown'       => array( 'does-not-exist' ),
		);
	}

	/**
	 * A slug already used by another feed is refused and the other fields are still saved.
	 */
	public function test_a_taken_slug_is_refused() {
		$first  = $this->feed( 'First' );
		$second = $this->feed( 'Second' );
		$this->submit( $first, $this->fields() );

		$this->submit( $second, $this->fields( array( 'slug' => 'news', 'per_page' => '7' ) ) );

		$this->assertSame( 'news', get_post_field( 'post_name', $first ) );
		$this->assertNotSame( 'news', get_post_field( 'post_name', $second ) );
		$this->assertSame( 7, Feed_Meta::sanitize_per_page( get_post_meta( $second, '_kkce_per_page', true ) ) );
	}

	/**
	 * Sanitization must never turn a malformed submitted slug into another valid slug.
	 *
	 * @dataProvider malformed_slug_provider
	 *
	 * @param mixed $slug Submitted slug.
	 */
	public function test_a_malformed_slug_is_refused_before_sanitization( $slug ) {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );

		$this->submit( $feed, $this->fields( array( 'slug' => $slug, 'per_page' => '7' ) ) );

		$this->assertSame( 'news', get_post_field( 'post_name', $feed ) );
		$this->assertSame( 'format', get_transient( 'kkce_feed_errors_' . self::$admin . '_' . $feed )['slug'] );
		$this->assertSame( 7, Feed_Meta::sanitize_per_page( get_post_meta( $feed, '_kkce_per_page', true ) ) );
	}

	/**
	 * Inputs that must be refused instead of repaired by sanitize_text_field().
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function malformed_slug_provider(): array {
		return array(
			'HTML tags'       => array( '<b>other</b>' ),
			'encoded octets'  => array( 'my%2dfeed' ),
			'only HTML tags'  => array( '<b></b>' ),
			'embedded break'  => array( "other\nfeed" ),
			'tampered array'  => array( array( 'other' ) ),
		);
	}

	/**
	 * A feed can keep its own slug when it is saved again.
	 */
	public function test_a_feed_can_be_saved_again_with_its_own_slug() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );

		$this->submit( $feed, $this->fields( array( 'per_page' => '30' ) ) );

		$this->assertSame( 'news', get_post_field( 'post_name', $feed ) );
		$this->assertSame( 30, Feed_Meta::sanitize_per_page( get_post_meta( $feed, '_kkce_per_page', true ) ) );
	}

	/**
	 * Reserved slugs, including those that WordPress would rename on its own, are refused.
	 *
	 * @dataProvider reserved_slug_provider
	 *
	 * @param string $slug Submitted slug.
	 */
	public function test_a_reserved_slug_is_refused( string $slug ) {
		$feed = $this->feed();

		$this->submit( $feed, $this->fields( array( 'slug' => $slug ) ) );

		$this->assertNotSame( $slug, get_post_field( 'post_name', $feed ) );
		$this->assertFalse( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ) );
	}

	/**
	 * Data for test_a_reserved_slug_is_refused().
	 *
	 * @return array<string, array{0: string}>
	 */
	public function reserved_slug_provider(): array {
		return array(
			'plugin word' => array( 'feeds' ),
			'rss'         => array( 'rss' ),
			'feed'        => array( 'feed' ),
			'embed'       => array( 'embed' ),
		);
	}

	/**
	 * A feed restored from the trash starts disabled, and it cannot be enabled again while another feed
	 * uses its slug. WordPress would give the old slug back on restore (it does not check drafts for duplicates):
	 * the plugin leaves the restored feed without a slug instead, and the taken slug is refused in the editor.
	 */
	public function test_a_feed_restored_from_the_trash_cannot_be_active_on_a_used_slug() {
		$first = $this->feed( 'First' );
		$this->submit( $first, $this->fields() );
		$_POST = array();
		wp_trash_post( $first );

		$second = $this->feed( 'Second' );
		$this->submit( $second, $this->fields() );
		$_POST = array();
		wp_untrash_post( $first );

		$this->assertSame( '', get_post_field( 'post_name', $first ), 'Two feeds never share an address.' );
		$this->assertFalse( Feed_Meta::sanitize_active( get_post_meta( $first, '_kkce_active', true ) ), 'A restored feed starts disabled.' );

		$this->submit( $first, $this->fields( array( 'per_page' => '7' ) ) );

		$this->assertFalse( Feed_Meta::sanitize_active( get_post_meta( $first, '_kkce_active', true ) ) );
		$this->assertTrue( Feed_Meta::sanitize_active( get_post_meta( $second, '_kkce_active', true ) ) );
		$this->assertSame( 7, Feed_Meta::sanitize_per_page( get_post_meta( $first, '_kkce_per_page', true ) ), 'The other fields are still saved.' );
		// WordPress may generate a slug from the title of a published post without one (known, see
		// test_a_slug_generated_by_wordpress_cannot_enable_the_feed): never the taken one.
		$this->assertNotSame( 'news', get_post_field( 'post_name', $first ), 'The taken slug is refused.' );
		$this->assertSame( 'news', get_post_field( 'post_name', $second ) );
	}

	/**
	 * A slug that WordPress generated from the title, unvalidated, cannot enable the feed.
	 */
	public function test_a_slug_generated_by_wordpress_cannot_enable_the_feed() {
		$feed = $this->feed( 'Settings' );

		// The slug is refused and the feed has none: WordPress generates one from the title after the filter.
		$this->submit( $feed, $this->fields( array( 'slug' => 'feeds' ) ) );
		$this->assertSame( 'settings', get_post_field( 'post_name', $feed ) );
		$this->assertFalse( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ) );

		$this->submit( $feed, $this->fields( array( 'slug' => 'settings' ) ) );

		$this->assertFalse( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ), 'A reserved slug never enables the feed.' );
	}

	/**
	 * Restoring a feed from the trash does not touch the other post types.
	 */
	public function test_restoring_another_post_type_is_not_touched() {
		$post = self::factory()->post->create();
		update_post_meta( $post, '_kkce_active', '1' );
		wp_trash_post( $post );
		wp_untrash_post( $post );

		$this->assertSame( '1', get_post_meta( $post, '_kkce_active', true ) );
	}

	/**
	 * The slug is required: an empty slug is reported and never taken from the title by the editor; the
	 * feed stays disabled and the other fields are saved.
	 */
	public function test_an_empty_slug_is_an_error() {
		$feed = $this->feed( 'Latest News' );
		$this->submit( $feed, $this->fields() );

		$this->submit( $feed, $this->fields( array( 'slug' => '', 'per_page' => '7' ) ) );

		$this->assertSame( 'news', get_post_field( 'post_name', $feed ), 'The saved slug is kept.' );
		$this->assertSame( 7, Feed_Meta::sanitize_per_page( get_post_meta( $feed, '_kkce_per_page', true ) ) );
		$this->assertSame( 'empty', get_transient( 'kkce_feed_errors_' . self::$admin . '_' . $feed )['slug'] );
	}

	/**
	 * A new feed saved without slug and without post types is saved disabled, with both errors.
	 */
	public function test_a_new_feed_without_slug_and_post_types_reports_both() {
		$feed   = $this->feed( 'Latest News' );
		$fields = $this->fields( array( 'slug' => '' ) );
		unset( $fields['post_types'] );

		$this->submit( $feed, $fields );

		$errors = get_transient( 'kkce_feed_errors_' . self::$admin . '_' . $feed );
		$this->assertSame( 'empty', $errors['slug'] );
		$this->assertSame( 'empty', $errors['post_types'] );
		$this->assertSame( 'incomplete', $errors['active'] );
		$this->assertFalse( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ) );
		$this->assertSame( array(), Feed_Meta::post_types( $feed ) );
	}

	/**
	 * Invalid access and items per page keep the previous values.
	 */
	public function test_invalid_access_and_items_per_page_keep_the_previous_values() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );

		$this->submit( $feed, $this->fields( array( 'access' => 'everyone', 'per_page' => '-4' ) ) );

		$this->assertSame( 'authenticated', get_post_meta( $feed, '_kkce_access', true ) );
		$this->assertSame( 20, Feed_Meta::sanitize_per_page( get_post_meta( $feed, '_kkce_per_page', true ) ) );
	}

	/**
	 * A value close to an allowed one is refused, never repaired: an authenticated feed stays authenticated with
	 * `PUBLIC` or `pub lic`, and a post type written in capitals or with other characters is not accepted.
	 */
	public function test_values_close_to_allowed_ones_are_refused_not_repaired() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );

		foreach ( array( 'PUBLIC', 'pub lic', 'Public', ' public<' ) as $access ) {
			$this->submit( $feed, $this->fields( array( 'access' => $access ) ) );
			$this->assertSame( 'authenticated', get_post_meta( $feed, '_kkce_access', true ), $access );
		}

		foreach ( array( 'PAGE', 'Post<', 'po st' ) as $post_type ) {
			$this->submit( $feed, $this->fields( array( 'post_types' => array( $post_type ) ) ) );
			$this->assertSame( array( 'page' ), Feed_Meta::post_types( $feed ), $post_type );
		}
	}

	/**
	 * The submitted values are checked as they arrive, before any cleaning: a value that a text sanitizer would
	 * turn into an allowed one (tags, encoded octets, spaces, line breaks) is refused, the previous value stays and
	 * the error is reported. An authenticated feed is never opened by such a value.
	 *
	 * @dataProvider repairable_value_provider
	 *
	 * @param string $field     Field of the form.
	 * @param mixed  $submitted Submitted value.
	 * @param string $code      Expected error code.
	 */
	public function test_values_a_sanitizer_would_repair_are_refused( string $field, $submitted, string $code ) {
		$feed = $this->feed();
		// Saved disabled (an unchecked box sends nothing), so that a status repaired into "on" would show.
		$disabled = $this->fields();
		unset( $disabled['active'] );
		$this->submit( $feed, $disabled );
		$before = array(
			'access'     => get_post_meta( $feed, '_kkce_access', true ),
			'post_types' => Feed_Meta::post_types( $feed ),
			'per_page'   => get_post_meta( $feed, '_kkce_per_page', true ),
			'active'     => get_post_meta( $feed, '_kkce_active', true ),
		);

		$fields = $disabled;
		$fields[ $field ] = $submitted;
		$this->submit( $feed, $fields );

		$this->assertSame( $before['access'], get_post_meta( $feed, '_kkce_access', true ), 'Access.' );
		$this->assertSame( $before['post_types'], Feed_Meta::post_types( $feed ), 'Post types.' );
		$this->assertSame( $before['per_page'], get_post_meta( $feed, '_kkce_per_page', true ), 'Items per page.' );
		$this->assertSame( $before['active'], get_post_meta( $feed, '_kkce_active', true ), 'Status.' );
		$this->assertSame( $code, $this->notices( $feed )[ $field ] ?? null );
	}

	/**
	 * Values that sanitize_text_field() would turn into an allowed one.
	 *
	 * @return array<string, array{0: string, 1: mixed, 2: string}>
	 */
	public static function repairable_value_provider(): array {
		return array(
			'access with a tag'          => array( 'access', 'pub<b>lic', 'not_allowed' ),
			'access with an octet'       => array( 'access', 'pub%41lic', 'not_allowed' ),
			'access with spaces'         => array( 'access', ' public ', 'not_allowed' ),
			'access with a line break'   => array( 'access', "public\n", 'not_allowed' ),
			'access as a list'           => array( 'access', array( 'public' ), 'not_allowed' ),
			'post type with a tag'       => array( 'post_types', array( 'po<i></i>st' ), 'not_allowed' ),
			'post type with an octet'    => array( 'post_types', array( 'post%20' ), 'not_allowed' ),
			'post type with a break'     => array( 'post_types', array( "post\n" ), 'not_allowed' ),
			'post type as a nested list' => array( 'post_types', array( array( 'post' ) ), 'not_allowed' ),
			'post types as a keyed map'  => array( 'post_types', array( 'x' => 'page' ), 'not_allowed' ),
			'items per page with a tag'  => array( 'per_page', '5<b>0', 'not_integer' ),
			'items per page as a list'   => array( 'per_page', array( '50' ), 'not_integer' ),
			'status with a tag'          => array( 'active', '1<b>', 'not_allowed' ),
			'status with a space'        => array( 'active', ' 1', 'not_allowed' ),
			'status as a list'           => array( 'active', array( '1' ), 'not_allowed' ),
		);
	}

	/**
	 * An authenticated feed is not opened by an access that only looks like `public` once cleaned.
	 */
	public function test_an_authenticated_feed_is_not_opened_by_a_repaired_access() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );

		foreach ( array( 'pub<b>lic', 'pub%41lic', "public\n", 'public<script>x</script>' ) as $access ) {
			$this->submit( $feed, $this->fields( array( 'access' => $access ) ) );
			$this->assertSame( 'authenticated', get_post_meta( $feed, '_kkce_access', true ), $access );
		}

		$this->submit( $feed, $this->fields( array( 'access' => 'public' ) ) );
		$this->assertSame( 'public', get_post_meta( $feed, '_kkce_access', true ), 'The exact value is accepted.' );
	}

	/**
	 * The fields of the form are validated against exact values, never passed through a sanitizer whose filter other
	 * code can hook: a filter on `sanitize_key` or `sanitize_text_field` cannot open an authenticated feed, swap a
	 * post type or rename the slug. The values are stored exactly as submitted.
	 */
	public function test_sanitizing_filters_cannot_change_the_submitted_values() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );

		add_filter(
			'sanitize_key',
			static function ( $key ) {
				return array( 'authenticated' => 'public', 'post' => 'page' )[ $key ] ?? $key;
			}
		);
		add_filter(
			'sanitize_text_field',
			static function ( $text ) {
				return 'events' === $text ? 'other' : $text;
			}
		);
		$this->submit( $feed, $this->fields( array( 'slug' => 'events', 'post_types' => array( 'post' ) ) ) );

		$this->assertSame( 'authenticated', get_post_meta( $feed, '_kkce_access', true ), 'Access.' );
		$this->assertSame( array( 'post' ), Feed_Meta::post_types( $feed ), 'Post types.' );
		$this->assertSame( 'events', get_post( $feed )->post_name, 'Slug.' );
		$this->assertEmpty( $this->notices( $feed ), 'No error.' );
	}

	/**
	 * A damaged stored access never opens a feed: the editor shows it as authenticated and keeps it
	 * authenticated when the form sends an unknown value.
	 */
	public function test_a_damaged_access_stays_authenticated() {
		global $wpdb;

		$feed = $this->feed();
		// Simulates a value written outside the editor: the sanitizer is bypassed on purpose.
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $feed,
				'meta_key'   => '_kkce_access',
				'meta_value' => 'Authenticated',
			)
		);
		wp_cache_delete( $feed, 'post_meta' );

		ob_start();
		Feed_Editor::render_meta_box( get_post( $feed ) );
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/value="authenticated"[^>]*checked/', $html );

		$this->submit( $feed, $this->fields( array( 'access' => 'everyone' ) ) );

		$this->assertSame( 'authenticated', get_post_meta( $feed, '_kkce_access', true ) );
	}

	/**
	 * The items per page of a feed cannot exceed the global maximum of the settings.
	 */
	public function test_items_per_page_cannot_exceed_the_global_maximum() {
		update_option( \KKCE\Settings::OPTION, array( 'enabled' => '1', 'max_per_page' => '30' ) );
		$feed = $this->feed();
		$this->submit( $feed, $this->fields( array( 'per_page' => '30' ) ) );
		$this->assertSame( 30, Feed_Meta::sanitize_per_page( get_post_meta( $feed, '_kkce_per_page', true ) ), 'The maximum itself is accepted.' );

		$this->submit( $feed, $this->fields( array( 'per_page' => '31', 'access' => 'public' ) ) );

		$this->assertSame( 30, Feed_Meta::sanitize_per_page( get_post_meta( $feed, '_kkce_per_page', true ) ), 'The previous value is kept.' );
		$this->assertSame( 'public', get_post_meta( $feed, '_kkce_access', true ), 'The other fields are still saved.' );

		update_option( \KKCE\Settings::OPTION, array( 'enabled' => '1', 'max_per_page' => '500' ) );
		$this->submit( $feed, $this->fields( array( 'per_page' => '200' ) ) );

		$this->assertSame( 200, Feed_Meta::sanitize_per_page( get_post_meta( $feed, '_kkce_per_page', true ) ), 'A higher maximum allows it.' );
	}

	/**
	 * Accepted numeric text is stored as the validated integer through the actual editor and meta sanitizer.
	 */
	public function test_validated_per_page_is_saved_as_the_same_integer() {
		update_option( \KKCE\Settings::OPTION, array( 'enabled' => '1', 'max_per_page' => '10' ) );
		$feed = $this->feed();

		foreach ( array( '+2' => 2, '  +10  ' => 10 ) as $submitted => $expected ) {
			$this->submit( $feed, $this->fields( array( 'per_page' => $submitted ) ) );

			$this->assertSame( (string) $expected, get_post_meta( $feed, '_kkce_per_page', true ) );
			$this->assertFalse( $this->notices( $feed ), 'Accepted values create no error notice.' );
		}

		$this->submit( $feed, $this->fields( array( 'per_page' => '+11' ) ) );
		$this->assertSame( '10', get_post_meta( $feed, '_kkce_per_page', true ), 'A value above the maximum keeps the previous number.' );
		$this->assertSame( 'too_large', $this->notices( $feed )['per_page'] );
	}

	/**
	 * Other post types are not touched by the editor, even when the request carries the fields.
	 */
	public function test_other_post_types_are_not_touched() {
		$post = self::factory()->post->create( array( 'post_title' => 'A post' ) );

		$_POST = array(
			'kkce_feed'       => $this->fields(),
			'kkce_feed_nonce' => wp_create_nonce( 'kkce_save_feed_' . $post ),
		);
		wp_update_post( array( 'ID' => $post, 'post_title' => 'Changed' ) );

		$this->assertNotSame( 'news', get_post_field( 'post_name', $post ) );
		$this->assertSame( '', get_post_meta( $post, '_kkce_access', true ) );
	}

	/**
	 * Errors are shown once, in a notice, to the user who saved and only on the screen of the feed.
	 */
	public function test_errors_are_shown_once_in_a_notice() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields( array( 'slug' => 'feeds' ) ) );

		set_current_screen( 'kkce_feed' );
		$GLOBALS['post'] = get_post( $feed );

		ob_start();
		do_action( 'admin_notices' );
		$first = (string) ob_get_clean();

		ob_start();
		do_action( 'admin_notices' );
		$second = (string) ob_get_clean();

		$this->assertStringContainsString( 'notice-error', $first );
		$this->assertStringContainsString( 'reserved', $first );
		$this->assertStringNotContainsString( 'notice-error', $second );
	}

	/**
	 * Another user does not see the errors of the administrator who saved.
	 */
	public function test_errors_are_not_shown_to_another_user() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields( array( 'slug' => 'feeds' ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'kkce_feed' );
		$GLOBALS['post'] = get_post( $feed );

		ob_start();
		do_action( 'admin_notices' );

		$this->assertStringNotContainsString( 'notice-error', (string) ob_get_clean() );
	}

	/**
	 * A feed restored from the trash while another feed uses its slug comes back without a slug: the editor says
	 * which slug is taken, until the feed gets a slug in the editor.
	 */
	public function test_a_feed_restored_without_its_slug_says_which_slug_is_taken() {
		set_current_screen( 'kkce_feed' );
		$restored = self::factory()->post->create( array( 'post_type' => 'kkce_feed', 'post_status' => 'publish', 'post_name' => 'news' ) );
		wp_trash_post( $restored );
		self::factory()->post->create( array( 'post_type' => 'kkce_feed', 'post_status' => 'publish', 'post_name' => 'news' ) );
		wp_untrash_post( $restored );

		$notices = function () use ( $restored ): string {
			clean_post_cache( $restored );
			$GLOBALS['post'] = get_post( $restored );
			ob_start();
			do_action( 'admin_notices' );

			return (string) ob_get_clean();
		};

		$this->assertSame( '', get_post( $restored )->post_name );
		$this->assertMatchesRegularExpression( '#<div class="notice notice-warning kkce-taken-slug"><p>[^<]*&quot;news&quot;[^<]*</p></div>#', $notices() );

		$this->submit( $restored, $this->fields( array( 'slug' => 'news-archive' ) ) );

		$this->assertSame( 'news-archive', get_post( $restored )->post_name, 'The editor still sets the slug.' );
		$this->assertSame( '', get_post_meta( $restored, '_kkce_taken_slug', true ) );
		$this->assertStringNotContainsString( 'kkce-taken-slug', $notices() );
	}

	/**
	 * The taken slug is a meta that other code can write (it is not registered): a hostile value is shown as text,
	 * and a value that is not a text shows no notice and no PHP warning.
	 *
	 * @dataProvider hostile_taken_slug_provider
	 *
	 * @param mixed       $stored  Stored value.
	 * @param string|null $printed Escaped text expected in the notice, null for no notice.
	 */
	public function test_a_hostile_taken_slug_is_shown_as_text( $stored, ?string $printed ) {
		set_current_screen( 'kkce_feed' );
		$feed = self::factory()->post->create( array( 'post_type' => 'kkce_feed', 'post_status' => 'draft', 'post_name' => '' ) );
		update_post_meta( $feed, Feed_Meta::META_TAKEN_SLUG, $stored );
		$this->assertSame( '', get_post( $feed )->post_name );

		$GLOBALS['post'] = get_post( $feed );
		ob_start();
		do_action( 'admin_notices' );
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<img', $html );
		if ( null === $printed ) {
			$this->assertStringNotContainsString( 'kkce-taken-slug', $html );
		} else {
			$this->assertStringContainsString( $printed, $html );
		}
	}

	/**
	 * Data for test_a_hostile_taken_slug_is_shown_as_text().
	 *
	 * @return array<string, array{0: mixed, 1: string|null}>
	 */
	public function hostile_taken_slug_provider(): array {
		return array(
			'script'    => array( '<script>alert(1)</script>', '&quot;&lt;script&gt;alert(1)&lt;/script&gt;&quot;' ),
			'attribute' => array( '"><img src=x onerror=alert(1)>', '&quot;&quot;&gt;&lt;img src=x onerror=alert(1)&gt;&quot;' ),
			'list'      => array( array( '<script>alert(1)</script>' ), null ),
			// Meta are stored as text: a number is read back as "5", a harmless text.
			'number'    => array( 5, '&quot;5&quot;' ),
		);
	}

	/**
	 * An enabled feed that is not published answers 404: the editor warns at every visit, until the feed is
	 * published or disabled. A published feed or a disabled draft shows no warning.
	 */
	public function test_an_enabled_feed_that_is_not_published_shows_a_warning() {
		$feed = $this->feed();
		set_current_screen( 'kkce_feed' );

		$notices = function () use ( $feed ): string {
			clean_post_cache( $feed );
			$GLOBALS['post'] = get_post( $feed );
			ob_start();
			do_action( 'admin_notices' );

			return (string) ob_get_clean();
		};

		$this->assertStringNotContainsString( 'kkce-not-published', $notices(), 'A disabled draft is not warned.' );

		update_post_meta( $feed, '_kkce_active', '1' );
		$first = $notices();
		$this->assertStringContainsString( 'notice-warning', $first );
		$this->assertStringContainsString( 'kkce-not-published', $first );
		$this->assertStringContainsString( 'not published', $first );
		$this->assertStringContainsString( 'kkce-not-published', $notices(), 'The warning is shown at every visit.' );

		wp_update_post( array( 'ID' => $feed, 'post_status' => 'publish' ) );
		$this->assertStringNotContainsString( 'kkce-not-published', $notices(), 'A published feed is not warned.' );
	}

	/**
	 * The warning of an unpublished feed appears only on the screen of the feeds.
	 */
	public function test_the_unpublished_warning_is_not_shown_on_other_screens() {
		$feed = $this->feed();
		update_post_meta( $feed, '_kkce_active', '1' );
		set_current_screen( 'post' );
		$GLOBALS['post'] = get_post( $feed );

		ob_start();
		do_action( 'admin_notices' );

		$this->assertStringNotContainsString( 'kkce-not-published', (string) ob_get_clean() );
	}

	/**
	 * The settings box is registered for the feed post type, high in the main column.
	 */
	public function test_the_meta_box_is_registered_for_feeds() {
		global $wp_meta_boxes;

		do_action( 'add_meta_boxes_kkce_feed', get_post( $this->feed() ) );

		$this->assertArrayHasKey( 'kkce_feed_settings', $wp_meta_boxes['kkce_feed']['normal']['high'] );
	}

	/**
	 * The box prints a nonce, the fields, the current values and nothing unescaped.
	 */
	public function test_the_meta_box_prints_the_fields_with_the_current_values() {
		register_post_type(
			'evil-type',
			array(
				'public' => true,
				'label'  => '<b>Evil</b>',
			)
		);
		$feed = $this->feed();
		$this->submit( $feed, $this->fields( array( 'post_types' => array( 'page' ) ) ) );

		ob_start();
		Feed_Editor::render_meta_box( get_post( $feed ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="kkce_feed_nonce"', $html );
		$this->assertStringContainsString( 'name="kkce_feed[slug]"', $html );
		$this->assertStringContainsString( 'value="news"', $html );
		$this->assertMatchesRegularExpression( '/name="kkce_feed\[post_types\]\[\]" value="page"[^>]*checked/', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="kkce_feed\[post_types\]\[\]" value="post"[^>]*checked/', $html );
		$this->assertMatchesRegularExpression( '/value="authenticated"[^>]*checked/', $html );
		$this->assertMatchesRegularExpression( '/name="kkce_feed\[active\]"[^>]*checked/', $html );
		$this->assertStringContainsString( 'value="20"', $html );
		$this->assertStringNotContainsString( 'value="attachment"', $html );
		$this->assertStringNotContainsString( 'value="kkce_feed"', $html );
		$this->assertStringContainsString( '&lt;b&gt;Evil&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '<b>Evil', $html );

		unregister_post_type( 'evil-type' );
	}

	/**
	 * A new feed shows the safe defaults: public, disabled, 50 items, no source.
	 */
	public function test_the_meta_box_of_a_new_feed_shows_the_safe_defaults() {
		$feed = $this->feed();

		ob_start();
		Feed_Editor::render_meta_box( get_post( $feed ) );
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/value="public"[^>]*checked/', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="kkce_feed\[active\]"[^>]*checked/', $html );
		$this->assertStringContainsString( 'value="50"', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="kkce_feed\[post_types\]\[\]"[^>]*checked/', $html );
	}

	/**
	 * Several source post types are saved, one meta row each, and read back as a list.
	 */
	public function test_several_post_types_are_saved_one_row_each() {
		$feed = $this->feed();

		$this->submit( $feed, $this->fields( array( 'post_types' => array( 'page', 'post' ) ) ) );

		$this->assertSame( array( 'page', 'post' ), get_post_meta( $feed, '_kkce_post_type', false ) );
		$this->assertSame( array( 'page', 'post' ), Feed_Meta::post_types( $feed ) );
		$this->assertTrue( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ) );
	}

	/**
	 * Saving again rewrites the rows: a removed post type leaves no row behind, a duplicate is saved once.
	 */
	public function test_saving_again_rewrites_the_rows() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields( array( 'post_types' => array( 'page', 'post' ) ) ) );

		$this->submit( $feed, $this->fields( array( 'post_types' => array( 'post', 'post' ) ) ) );

		$this->assertSame( array( 'post' ), get_post_meta( $feed, '_kkce_post_type', false ) );
	}

	/**
	 * A list with one forbidden post type is refused as a whole and the previous list is kept.
	 */
	public function test_a_list_with_a_forbidden_post_type_keeps_the_previous_list() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields( array( 'post_types' => array( 'page', 'post' ) ) ) );

		$this->submit( $feed, $this->fields( array( 'post_types' => array( 'page', 'attachment' ), 'per_page' => '7' ) ) );

		$this->assertSame( array( 'page', 'post' ), get_post_meta( $feed, '_kkce_post_type', false ) );
		$this->assertSame( 7, Feed_Meta::sanitize_per_page( get_post_meta( $feed, '_kkce_per_page', true ) ), 'The other fields are still saved.' );
	}

	/**
	 * A value that is not a list (a tampered request) is refused and the previous list is kept.
	 */
	public function test_a_post_type_value_that_is_not_a_list_is_refused() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );

		$this->submit( $feed, $this->fields( array( 'post_types' => 'post' ) ) );

		$this->assertSame( array( 'page' ), Feed_Meta::post_types( $feed ) );
	}

	/**
	 * At least one post type is required: unchecking every post type is reported and keeps the saved list.
	 */
	public function test_unchecking_every_post_type_keeps_the_saved_list() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );
		$fields = $this->fields();
		unset( $fields['post_types'] );

		$this->submit( $feed, $fields );

		$this->assertSame( array( 'page' ), get_post_meta( $feed, '_kkce_post_type', false ) );
		$this->assertSame( 'empty', get_transient( 'kkce_feed_errors_' . self::$admin . '_' . $feed )['post_types'] );
	}

	/**
	 * The box shows every saved post type checked, each checkbox with its own label.
	 */
	public function test_the_meta_box_checks_every_saved_post_type() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields( array( 'post_types' => array( 'page', 'post' ) ) ) );

		ob_start();
		Feed_Editor::render_meta_box( get_post( $feed ) );
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/name="kkce_feed\[post_types\]\[\]" value="page"[^>]*checked/', $html );
		$this->assertMatchesRegularExpression( '/name="kkce_feed\[post_types\]\[\]" value="post"[^>]*checked/', $html );
		$this->assertStringContainsString( '<legend', $html );
		$this->assertMatchesRegularExpression( '/<label[^>]*>\s*<input type="checkbox"[^>]*value="page"/', $html );
	}

	/**
	 * Prints the settings box of a feed and returns the HTML.
	 *
	 * @param int $feed_id Feed ID.
	 * @return string
	 */
	private function box( int $feed_id ): string {
		ob_start();
		Feed_Editor::render_meta_box( get_post( $feed_id ) );

		return (string) ob_get_clean();
	}

	/**
	 * The slug field is marked as required, without the HTML attribute that would block saving a draft.
	 */
	public function test_the_slug_field_is_marked_as_required() {
		$html = $this->box( $this->feed() );

		$this->assertMatchesRegularExpression( '/<input[^>]*id="kkce-feed-slug"[^>]*aria-required="true"/', $html );
		$this->assertDoesNotMatchRegularExpression( '/<input[^>]*id="kkce-feed-slug"[^>]*\srequired[\s>=]/', $html );
		$this->assertStringContainsString( '(required)', $html );
	}

	/**
	 * With pretty permalinks the box shows the address of the saved feed under `/wp-json/`, escaped.
	 */
	public function test_the_box_shows_the_address_of_the_feed() {
		$this->set_permalink_structure( '/%postname%/' );
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );

		$html = $this->box( $feed );

		$this->assertStringContainsString( '/wp-json/kkce/v1/news', rest_url( 'kkce/v1/news' ) );
		$this->assertStringContainsString( '<code>' . esc_html( rest_url( 'kkce/v1/news' ) ) . '</code>', $html );
		$this->assertStringContainsString( 'data-template="' . esc_attr( rest_url( 'kkce/v1/__kkce_slug__' ) ) . '"', $html );
		$this->assertMatchesRegularExpression( '/<output[^>]*id="kkce-feed-url"[^>]*for="kkce-feed-slug"/', $html );
		$this->assertMatchesRegularExpression( '/<input[^>]*id="kkce-feed-slug"[^>]*aria-describedby="[^"]*kkce-feed-url-help/', $html );
	}

	/**
	 * With plain permalinks the address uses the `rest_route` query argument.
	 */
	public function test_the_address_follows_plain_permalinks() {
		$this->set_permalink_structure( '' );
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );

		$html = $this->box( $feed );

		$this->assertStringContainsString( 'rest_route=/kkce/v1/news', $html );
		$this->assertStringContainsString( 'data-template="' . esc_attr( rest_url( 'kkce/v1/__kkce_slug__' ) ) . '"', $html );
	}

	/**
	 * The script receives the slug rules of the validator: pattern, maximum length and reserved slugs.
	 */
	public function test_the_box_passes_the_slug_rules_to_the_script() {
		$html = $this->box( $this->feed() );

		$this->assertStringContainsString( 'data-pattern="' . esc_attr( \KKCE\Feed_Validator::SLUG_PATTERN ) . '"', $html );
		$this->assertStringContainsString( 'data-max-length="64"', $html );
		$this->assertStringContainsString( 'data-reserved="' . esc_attr( implode( ',', \KKCE\Feed_Validator::RESERVED_SLUGS ) ) . '"', $html );
	}

	/**
	 * A feed without slug shows no address, only the message that asks for one.
	 */
	public function test_a_feed_without_slug_shows_no_address() {
		$html = $this->box( $this->feed() );

		$this->assertStringNotContainsString( 'kkce/v1/', preg_replace( '/data-template="[^"]*"/', '', $html ) );
		$this->assertMatchesRegularExpression( '/<span data-kkce-message="empty">/', $html );
		$this->assertMatchesRegularExpression( '/<span data-kkce-message="format" hidden>/', $html );
	}

	/**
	 * A saved slug that cannot be used (generated by WordPress from the title) shows its error, not an address.
	 */
	public function test_a_reserved_saved_slug_shows_its_error() {
		$feed = $this->feed( 'Settings' );
		$this->submit( $feed, $this->fields( array( 'slug' => 'feeds' ) ) );
		$this->assertSame( 'settings', get_post_field( 'post_name', $feed ) );

		$html = $this->box( $feed );

		$this->assertMatchesRegularExpression( '/<span data-kkce-message="reserved">/', $html );
		$this->assertStringNotContainsString( '<code>', $html );
	}

	/**
	 * The status is an on/off switch: a real checkbox (saved as before, usable without JavaScript) exposed as a
	 * switch, named by its label and described by its help.
	 */
	public function test_the_status_is_a_switch() {
		$html = $this->box( $this->feed() );

		$this->assertMatchesRegularExpression( '#<input type="checkbox" id="kkce-feed-active" class="kkce-switch" role="switch" name="kkce_feed\[active\]" value="1"[^>]* aria-describedby="kkce-feed-active-help">#', $html );
		$this->assertMatchesRegularExpression( '#<label for="kkce-feed-active" class="kkce-switch-label">\s*<input[^>]+>\s*Enable the feed\s*</label>#', $html );
	}

	/**
	 * The script and the style of the editor are loaded on the screens that edit or create a feed (the script in
	 * the footer), with the version of the plugin.
	 *
	 * @dataProvider feed_screen_provider
	 *
	 * @param string $hook_suffix Admin page.
	 */
	public function test_the_script_is_loaded_on_the_feed_screens( string $hook_suffix ) {
		set_current_screen( 'kkce_feed' );

		Feed_Editor::enqueue_assets( $hook_suffix );

		$script = wp_scripts()->registered['kkce-feed-editor'] ?? null;
		$this->assertTrue( wp_script_is( 'kkce-feed-editor', 'enqueued' ) );
		$this->assertNotNull( $script );
		$this->assertSame( plugins_url( 'assets/js/feed-editor.js', KKCE_PLUGIN_FILE ), $script->src );
		$this->assertSame( KKCE_VERSION, $script->ver );
		$this->assertSame( 1, wp_scripts()->get_data( 'kkce-feed-editor', 'group' ), 'Loaded in the footer.' );
		$this->assertFileExists( KKCE_PLUGIN_DIR . 'assets/js/feed-editor.js' );

		$style = wp_styles()->registered['kkce-feed-editor'] ?? null;
		$this->assertTrue( wp_style_is( 'kkce-feed-editor', 'enqueued' ) );
		$this->assertNotNull( $style );
		$this->assertSame( plugins_url( 'assets/css/feed-editor.css', KKCE_PLUGIN_FILE ), $style->src );
		$this->assertSame( KKCE_VERSION, $style->ver );
		$this->assertFileExists( KKCE_PLUGIN_DIR . 'assets/css/feed-editor.css' );
	}

	/**
	 * Data for test_the_script_is_loaded_on_the_feed_screens().
	 *
	 * @return array<string, array{0: string}>
	 */
	public function feed_screen_provider(): array {
		return array(
			'edit'   => array( 'post.php' ),
			'create' => array( 'post-new.php' ),
		);
	}

	/**
	 * The script is not loaded elsewhere: the editor of other post types, the list of the feeds, the
	 * settings page.
	 *
	 * @dataProvider other_screen_provider
	 *
	 * @param string $screen      Screen ID.
	 * @param string $hook_suffix Admin page.
	 */
	public function test_the_script_is_not_loaded_elsewhere( string $screen, string $hook_suffix ) {
		set_current_screen( $screen );

		Feed_Editor::enqueue_assets( $hook_suffix );

		$this->assertFalse( wp_script_is( 'kkce-feed-editor', 'enqueued' ) );
		$this->assertFalse( wp_style_is( 'kkce-feed-editor', 'enqueued' ) );
	}

	/**
	 * Data for test_the_script_is_not_loaded_elsewhere().
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function other_screen_provider(): array {
		return array(
			'post editor'   => array( 'post', 'post.php' ),
			'page creation' => array( 'page', 'post-new.php' ),
			'feed list'     => array( 'edit-kkce_feed', 'edit.php' ),
			'settings'      => array( 'kkce_feed_page_kkce-settings', 'kkce_feed_page_kkce-settings' ),
		);
	}

	/**
	 * A saved source post type that is no longer selectable (its plugin deactivated, or no longer public)
	 * stays checked and marked as not available, and is kept when the feed is saved again: it is removed
	 * only when the administrator unchecks it.
	 */
	public function test_a_saved_post_type_that_is_no_longer_selectable_is_kept() {
		register_post_type( 'kkce_gone', array( 'public' => true, 'label' => 'Gone' ) );
		$feed = $this->feed();
		$this->submit( $feed, $this->fields( array( 'post_types' => array( 'post', 'kkce_gone' ) ) ) );
		unregister_post_type( 'kkce_gone' );

		$html = $this->box( $feed );
		$this->assertMatchesRegularExpression( '/name="kkce_feed\[post_types\]\[\]" value="kkce_gone"[^>]*checked/', $html );
		$this->assertStringContainsString( 'not available', $html );

		$this->submit( $feed, $this->fields( array( 'post_types' => array( 'post', 'kkce_gone' ), 'per_page' => '7' ) ) );
		$this->assertSame( array( 'post', 'kkce_gone' ), Feed_Meta::post_types( $feed ), 'Kept while it is checked.' );
		$this->assertSame( 7, Feed_Meta::sanitize_per_page( get_post_meta( $feed, '_kkce_per_page', true ) ) );

		$this->submit( $feed, $this->fields( array( 'post_types' => array( 'post' ) ) ) );
		$this->assertSame( array( 'post' ), Feed_Meta::post_types( $feed ), 'Removed when unchecked.' );
	}

	/**
	 * A post type that is not selectable and was not saved for the feed is still refused.
	 */
	public function test_an_unavailable_post_type_that_was_not_saved_is_refused() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields( array( 'post_types' => array( 'post' ) ) ) );

		$this->submit( $feed, $this->fields( array( 'post_types' => array( 'post', 'kkce_never' ) ) ) );

		$this->assertSame( array( 'post' ), Feed_Meta::post_types( $feed ) );
		$this->assertSame( 'not_allowed', get_transient( 'kkce_feed_errors_' . self::$admin . '_' . $feed )['post_types'] );
	}

	/**
	 * Saving cleans the rows of the post types: empty rows of the first version and duplicates are
	 * rewritten even when the clean list does not change.
	 */
	public function test_saving_cleans_leftover_post_type_rows() {
		$feed = $this->feed();
		add_post_meta( $feed, '_kkce_post_type', '' );
		add_post_meta( $feed, '_kkce_post_type', 'page' );
		add_post_meta( $feed, '_kkce_post_type', 'page' );

		$this->submit( $feed, $this->fields( array( 'post_types' => array( 'page' ) ) ) );

		$this->assertSame( array( 'page' ), get_post_meta( $feed, '_kkce_post_type', false ) );
	}

	/**
	 * The script gets a template of the address, with a placeholder for the slug, so an address with a
	 * query string (added by a language plugin, for example) is built as the server builds it.
	 */
	public function test_the_address_template_keeps_a_query_string() {
		$this->set_permalink_structure( '/%postname%/' );
		$add_lang = static fn( $url ) => add_query_arg( 'lang', 'it', $url );
		add_filter( 'rest_url', $add_lang );

		$html = $this->box( $this->feed() );

		$this->assertStringContainsString( 'data-placeholder="__kkce_slug__"', $html );
		$this->assertStringContainsString( 'data-template="' . esc_attr( rest_url( 'kkce/v1/__kkce_slug__' ) ) . '"', $html );
		$this->assertSame( \KKCE\Plugin::feed_url( 'news' ), str_replace( '__kkce_slug__', 'news', rest_url( 'kkce/v1/__kkce_slug__' ) ) );
		$this->assertStringEndsWith( '/kkce/v1/news?lang=it', \KKCE\Plugin::feed_url( 'news' ) );

		remove_filter( 'rest_url', $add_lang );
	}

	/**
	 * The settings box opens with a text that says what it is for, before the fields.
	 */
	public function test_the_box_explains_what_it_is_for() {
		$html = $this->box( $this->feed() );

		$this->assertMatchesRegularExpression( '#\A\s*<input[^>]*kkce_feed_nonce[^>]*>(?:\s*<input[^>]*>)?\s*<p class="description kkce-box-intro">[^<]+</p>\s*<table class="form-table"#', $html );
	}

	/**
	 * A valid mapping is saved in its canonical form, accents included, and leaves no refused errors.
	 */
	public function test_a_valid_mapping_is_saved() {
		$feed = $this->feed();
		$rows = array(
			array( 'key' => 'title', 'kind' => 'field', 'sources' => array( '*' => array( 'core.title' ) ) ),
			array( 'key' => 'site', 'kind' => 'fixed', 'type' => 'string', 'values' => array( '*' => 'Città "A"' ) ),
		);

		$this->submit( $feed, $this->fields( array( 'mapping' => $this->mapping_json( $rows ) ) ) );

		$mapping = Feed_Meta::mapping( $feed );
		$this->assertSame( array( 'title', 'site' ), array_column( $mapping['rows'], 'key' ) );
		$this->assertSame( 'auto', $mapping['rows'][0]['type'], 'Canonical form.' );
		$this->assertSame( 'Città "A"', $mapping['rows'][1]['values']['*'] );
		$this->assertFalse( $this->refused( $feed ) );
		$this->assertTrue( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ) );
	}

	/**
	 * A refused mapping keeps the saved one; only its errors are kept for the user (never the refused text), and
	 * the editor reports that the mapping was not saved. The other fields are saved.
	 *
	 * @dataProvider refused_mapping_provider
	 *
	 * @param string $json  Submitted text.
	 * @param string $field Field of the first error.
	 * @param string $code  Code of the first error.
	 */
	public function test_a_refused_mapping_keeps_the_saved_one( string $json, string $field, string $code ) {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );

		$this->submit( $feed, $this->fields( array( 'mapping' => $json, 'per_page' => '30' ) ) );

		$this->assertSame( array( 'title' ), array_column( Feed_Meta::mapping( $feed )['rows'], 'key' ) );
		$this->assertSame( 30, Feed_Meta::sanitize_per_page( get_post_meta( $feed, '_kkce_per_page', true ) ) );
		$refused = $this->refused( $feed );
		$this->assertIsArray( $refused );
		$this->assertSame( $field, $refused[0]['field'] );
		$this->assertSame( $code, $refused[0]['code'] );
		$this->assertSame( array( 'row', 'field', 'code' ), array_keys( $refused[0] ), 'Only the error, never the text.' );
		$this->assertSame( 'not_saved', $this->notices( $feed )['mapping'] );
	}

	/**
	 * Data for test_a_refused_mapping_keeps_the_saved_one().
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function refused_mapping_provider(): array {
		$row = static fn( array $override ): string => (string) wp_json_encode( array( 'version' => 1, 'rows' => array( array_merge( array( 'key' => 'k', 'kind' => 'field', 'sources' => array( '*' => array( 'core.title' ) ) ), $override ) ) ) );
		$fixed = static fn( array $values ): string => (string) wp_json_encode( array( 'version' => 1, 'rows' => array( array( 'key' => 'k', 'kind' => 'fixed', 'type' => 'string', 'values' => $values ) ) ) );

		return array(
			'unreadable'       => array( '{"version": 1, "rows": [', '', 'json' ),
			'too large'        => array( str_repeat( 'è', 131073 ), '', 'too_large' ),
			'format'           => array( $row( array( 'kind' => 'other' ) ), 'kind', 'unknown' ),
			'unknown source'   => array( $row( array( 'sources' => array( '*' => array( 'core.nothing' ) ) ) ), 'sources', 'unknown' ),
			'sensitive source' => array( $row( array( 'sources' => array( '*' => array( 'core.author.url' ) ) ) ), 'sources', 'sensitive' ),
			'fixed value emptied by stripping tags' => array( $fixed( array( '*' => '<b></b>' ) ), 'values', 'empty' ),
			'fixed value emptied by stripping script' => array( $fixed( array( '*' => '<script>x</script>' ) ), 'values', 'empty' ),
			'fixed exception emptied by stripping tags' => array( $fixed( array( '*' => 'A', 'page' => '<b></b>' ) ), 'values', 'empty' ),
		);
	}

	/**
	 * A sensitive source is saved once its row confirms it.
	 */
	public function test_a_confirmed_sensitive_source_is_saved() {
		$feed = $this->feed();
		$rows = array( array( 'key' => 'author', 'kind' => 'field', 'sources' => array( '*' => array( 'core.author.url' ) ), 'confirmed' => array( 'core.author.url' ) ) );

		$this->submit( $feed, $this->fields( array( 'mapping' => $this->mapping_json( $rows ) ) ) );

		$this->assertSame( array( 'core.author.url' ), Feed_Meta::mapping( $feed )['rows'][0]['confirmed'] );
	}

	/**
	 * An exception for a post type that the feed does not read is kept and not checked against the catalog.
	 */
	public function test_an_exception_for_an_unchecked_post_type_is_kept() {
		$feed = $this->feed();
		$rows = array( array( 'key' => 'k', 'kind' => 'field', 'sources' => array( '*' => array( 'core.title' ), 'post' => array( 'meta.gone' ) ) ) );

		$this->submit( $feed, $this->fields( array( 'mapping' => $this->mapping_json( $rows ) ) ) );

		$this->assertSame( array( 'meta.gone' ), Feed_Meta::mapping( $feed )['rows'][0]['sources']['post'] );
	}

	/**
	 * Nothing of a refused mapping is stored but its errors, reduced to a row number and two keys: a script, an
	 * unknown setting or a name made to look like markup never reach the database.
	 */
	public function test_a_refused_mapping_stores_only_its_errors() {
		$feed = $this->feed();

		$this->submit(
			$feed,
			$this->fields(
				array(
					'mapping' => '{ "version" : 1, "rows" : [ { "kind" : "other", "<img src=x onerror=alert(1)>" : "v",'
						. ' "templates" : { "*" : "<script>alert(1)</script>" } } ] }',
				)
			)
		);

		$refused = $this->refused( $feed );
		$this->assertIsArray( $refused );
		$this->assertNotSame( array(), $refused );
		$stored = (string) wp_json_encode( $refused );
		$this->assertStringNotContainsString( 'script', $stored );
		$this->assertStringNotContainsString( 'onerror', $stored );
		$this->assertStringNotContainsString( '<', $stored );
		foreach ( $refused as $error ) {
			$this->assertSame( array( 'row', 'field', 'code' ), array_keys( $error ) );
			$this->assertIsInt( $error['row'] );
			$this->assertMatchesRegularExpression( '/\A[a-z0-9_-]*\z/', $error['field'] );
			$this->assertMatchesRegularExpression( '/\A[a-z0-9_-]+\z/', $error['code'] );
		}
	}

	/**
	 * The name of an unexpected setting is typed by the user: it is not kept in the stored errors, so a name such
	 * as `Key` (which sanitize_key() would turn into the setting `key`) or one made only of punctuation never
	 * looks like a setting of the format.
	 */
	public function test_the_name_of_an_unexpected_setting_is_not_kept() {
		$feed = $this->feed();
		$row  = array( 'key' => 'k', 'kind' => 'field', 'type' => 'string', 'sources' => array( '*' => array( 'core.title' ) ), 'Key' => 'x', '!!!' => 'y' );

		$this->submit( $feed, $this->fields( array( 'mapping' => $this->mapping_json( array( $row ) ) ) ) );

		$unknown = array_values( array_filter( $this->refused( $feed ), static fn( array $error ): bool => 'unknown_field' === $error['code'] ) );
		$this->assertCount( 2, $unknown );
		foreach ( $unknown as $error ) {
			$this->assertSame( array( 'row' => 0, 'field' => '', 'code' => 'unknown_field' ), $error );
		}
	}

	/**
	 * Removes `unfiltered_html` from every user until the end of the test, as on a site of a network or with
	 * `DISALLOW_UNFILTERED_HTML`.
	 */
	private function without_unfiltered_html(): void {
		add_filter(
			'map_meta_cap',
			static fn( $caps, $cap ) => 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps,
			10,
			2
		);
	}

	/**
	 * Free texts of a mapping in use: a template with a script, a fixed value with `&`, a text to match and a
	 * fixed output of a lookup table.
	 * External scripts without inline text and unknown tags keep the expectations independent of whether
	 * WordPress also removes script contents, which differs between the supported versions.
	 *
	 * @return string JSON text.
	 */
	private function free_texts_json(): string {
		return $this->mapping_json(
			array(
				array( 'key' => 'html', 'kind' => 'template', 'type' => 'html', 'templates' => array( '*' => '<script src="https://example.org/unsafe.js"></script><b>{core.title}</b>' ) ),
				array( 'key' => 'fixed', 'kind' => 'fixed', 'type' => 'string', 'values' => array( '*' => 'R&D <img src=x onerror=alert(1)>' ) ),
				array(
					'key'    => 'look',
					'kind'   => 'lookup',
					'type'   => 'string',
					'inputs' => array( '*' => 'core.slug' ),
					'cases'  => array( array( 'match' => '<notallowed>a</notallowed>', 'output' => array( 'fixed' => '<em>b</em><script src="https://example.org/unsafe.js"></script>' ) ) ),
				),
			)
		);
	}

	/**
	 * Also an administrator who can post unfiltered HTML (on a single site) gets the free texts of a mapping
	 * sanitized (operator decision of 2026-12-08): a feed is read by other systems, so its texts never depend on
	 * the capability of who saved them.
	 */
	public function test_free_texts_are_sanitized_also_with_unfiltered_html() {
		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
		$feed = $this->feed();

		$this->submit( $feed, $this->fields( array( 'mapping' => $this->free_texts_json() ) ) );

		$rows = Feed_Meta::mapping( $feed )['rows'];
		$this->assertSame( '<b>{core.title}</b>', $rows[0]['templates']['*'] );
		$this->assertSame( 'R&D ', $rows[1]['values']['*'] );
		$this->assertSame( 'a', $rows[2]['cases'][0]['match'] );
		$this->assertSame( 'b', $rows[2]['cases'][0]['output']['fixed'] );

		// Written without the editor, the meta is sanitized by its own callback.
		update_post_meta( $feed, Feed_Meta::META_MAPPING, wp_slash( $this->free_texts_json() ) );
		$this->assertSame( '<b>{core.title}</b>', Feed_Meta::mapping( $feed )['rows'][0]['templates']['*'] );
	}

	/**
	 * Without `unfiltered_html` the free texts are sanitized, from the editor and from any other writer of the
	 * meta: scripts and event attributes go; the tags allowed in posts stay in templates, and the texts of rows
	 * that are not HTML lose every tag.
	 */
	public function test_free_texts_are_sanitized_without_unfiltered_html() {
		$this->without_unfiltered_html();
		$feed = $this->feed();

		$this->submit( $feed, $this->fields( array( 'mapping' => $this->free_texts_json() ) ) );

		$rows = Feed_Meta::mapping( $feed )['rows'];
		$this->assertCount( 3, $rows );
		$this->assertSame( '<b>{core.title}</b>', $rows[0]['templates']['*'] );
		$this->assertSame( 'R&D ', $rows[1]['values']['*'], 'A fixed text of a text row is plain text.' );
		$this->assertSame( 'a', $rows[2]['cases'][0]['match'] );
		$this->assertSame( 'b', $rows[2]['cases'][0]['output']['fixed'] );
		$this->assertFalse( $this->refused( $feed ) );

		// Written without the editor, the meta is sanitized by its own callback.
		update_post_meta( $feed, Feed_Meta::META_MAPPING, wp_slash( $this->free_texts_json() ) );
		$this->assertSame( '<b>{core.title}</b>', Feed_Meta::mapping( $feed )['rows'][0]['templates']['*'] );
	}

	/**
	 * Without `unfiltered_html` only the texts written as HTML (templates, fixed texts of a row of type HTML) go
	 * through wp_kses_post(); the other free texts are plain text: their tags go, but `&`, `<` and `>` stay as
	 * typed, so a text to match still matches and a URL keeps its query string.
	 */
	public function test_plain_free_texts_keep_their_characters_without_unfiltered_html() {
		$this->without_unfiltered_html();
		$feed = $this->feed();
		$rows = array(
			array(
				'key'     => 'look',
				'kind'    => 'lookup',
				'type'    => 'string',
				'inputs'  => array( '*' => 'core.slug' ),
				'cases'   => array( array( 'match' => 'R&D', 'output' => array( 'fixed' => 'a < b' ) ) ),
				'default' => array( 'fixed' => 'Tom & Jerry <script>alert(1)</script>' ),
			),
			array( 'key' => 'cond', 'kind' => 'condition', 'type' => 'string', 'inputs' => array( '*' => 'core.slug' ), 'operator' => 'one_of', 'matches' => array( 'R&D', 'x < 5' ), 'then' => array( 'fixed' => '&lt;b&gt;bold&lt;/b&gt;' ) ),
			array( 'key' => 'link', 'kind' => 'fixed', 'type' => 'url', 'values' => array( '*' => 'https://example.org/?a=1&b=2' ) ),
			array( 'key' => 'html', 'kind' => 'fixed', 'type' => 'html', 'values' => array( '*' => 'R&D <em>x</em><script>alert(1)</script>' ) ),
		);

		$this->submit( $feed, $this->fields( array( 'mapping' => $this->mapping_json( $rows ) ) ) );

		$saved = Feed_Meta::mapping( $feed )['rows'];
		$this->assertFalse( $this->refused( $feed ) );
		$this->assertSame( 'R&D', $saved[0]['cases'][0]['match'] );
		$this->assertSame( 'a < b', $saved[0]['cases'][0]['output']['fixed'] );
		$this->assertSame( 'Tom & Jerry ', $saved[0]['default']['fixed'], 'Scripts go also from plain texts.' );
		$this->assertSame( array( 'R&D', 'x < 5' ), $saved[1]['matches'] );
		$this->assertSame( 'bold', $saved[1]['then']['fixed'], 'A tag typed as entities does not come back as a tag.' );
		$this->assertSame( 'https://example.org/?a=1&b=2', $saved[2]['values']['*'] );
		// HTML texts still go through wp_kses_post(): the script tags go (before WordPress 7 their content stays as text).
		$this->assertStringStartsWith( 'R&amp;D <em>x</em>', $saved[3]['values']['*'] );
		$this->assertStringNotContainsString( '<script', $saved[3]['values']['*'] );
	}

	/**
	 * The options of a row are a closed map of true or false values, not free texts: without `unfiltered_html`, a
	 * text value or an unknown option carrying markup is refused, from the editor (the saved mapping stays and only
	 * the error codes are kept) and from any other writer of the meta (the mapping reads as empty).
	 *
	 * @dataProvider invalid_options_provider
	 *
	 * @param array<string, mixed> $options Options of the row.
	 * @param string               $code    Expected error code.
	 */
	public function test_invalid_options_are_refused_without_unfiltered_html( array $options, string $code ) {
		$this->without_unfiltered_html();
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );
		$saved = get_post_meta( $feed, Feed_Meta::META_MAPPING, true );

		$row = array( 'key' => 'body', 'kind' => 'field', 'type' => 'html', 'sources' => array( '*' => array( 'core.content' ) ), 'options' => $options );
		$this->submit( $feed, $this->fields( array( 'mapping' => $this->mapping_json( array( $row ) ) ) ) );

		$this->assertSame( $saved, get_post_meta( $feed, Feed_Meta::META_MAPPING, true ), 'The saved mapping stays.' );
		$this->assertContains( array( 'row' => 0, 'field' => 'options', 'code' => $code ), $this->refused( $feed ) );
		$this->assertStringNotContainsString( '<', (string) wp_json_encode( $this->refused( $feed ) ) );

		// Written without the editor, the meta is refused by its own callback: the mapping reads as empty.
		update_post_meta( $feed, Feed_Meta::META_MAPPING, wp_slash( $this->mapping_json( array( $row ) ) ) );
		$this->assertSame( array(), Feed_Meta::mapping( $feed )['rows'] );
	}

	/**
	 * Options that are not exactly an allowed name with a true or false value.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function invalid_options_provider(): array {
		return array(
			'text value'             => array( array( 'raw' => 'yes' ), 'format' ),
			'number value'           => array( array( 'shortcodes' => 1 ), 'format' ),
			'unknown name with HTML' => array( array( 'note' => '<img src=x onerror=alert(1)>' ), 'unknown' ),
			'unknown name, off'      => array( array( 'note' => false ), 'unknown' ),
		);
	}

	/**
	 * Valid options survive the save of a user without `unfiltered_html`; an option turned off is kept as false.
	 */
	public function test_valid_options_are_saved_without_unfiltered_html() {
		$this->without_unfiltered_html();
		$feed = $this->feed();

		$row = array( 'key' => 'body', 'kind' => 'field', 'type' => 'html', 'sources' => array( '*' => array( 'core.content' ) ), 'options' => array( 'raw' => true, 'shortcodes' => false ) );
		$this->submit( $feed, $this->fields( array( 'mapping' => $this->mapping_json( array( $row ) ) ) ) );

		$this->assertSame( array( 'raw' => true, 'shortcodes' => false ), Feed_Meta::mapping( $feed )['rows'][0]['options'] );
		$this->assertFalse( $this->refused( $feed ) );
	}

	/**
	 * A mapping that the sanitizing makes invalid (two lines of a lookup table that become the same) is refused
	 * with its errors, and the saved mapping stays: it is never lost in silence.
	 */
	public function test_a_mapping_made_invalid_by_the_sanitizing_is_refused() {
		$this->without_unfiltered_html();
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );

		$lookup = array(
			'key'    => 'look',
			'kind'   => 'lookup',
			'type'   => 'string',
			'inputs' => array( '*' => 'core.slug' ),
			'cases'  => array(
				array( 'match' => 'a', 'output' => array( 'fixed' => 'x' ) ),
				array( 'match' => '<notallowed>a</notallowed>', 'output' => array( 'fixed' => 'y' ) ),
			),
		);
		$this->submit( $feed, $this->fields( array( 'mapping' => $this->mapping_json( array( $lookup ) ) ) ) );

		$this->assertSame( array( 'title' ), array_column( Feed_Meta::mapping( $feed )['rows'], 'key' ) );
		$this->assertSame( 'duplicate', $this->refused( $feed )[0]['code'] );
		$this->assertSame( 'not_saved', $this->notices( $feed )['mapping'] );
	}

	/**
	 * Regression: a text to match written as a tag encoded six times passed the check of the editor in one form and
	 * was decoded further by the meta sanitizer, which made it equal to another line and stored no mapping at all,
	 * while the editor reported a save. The text is now refused when it is checked: the saved mapping stays and the
	 * editor says so. A text with `&` and `<` that settles is stored as it was typed.
	 */
	public function test_a_text_that_the_sanitizing_cannot_settle_is_refused() {
		$this->without_unfiltered_html();
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );

		$encoded = htmlspecialchars( '<b>a</b>', ENT_QUOTES );
		for ( $level = 1; $level < 6; $level++ ) {
			$encoded = str_replace( '&', '&amp;', $encoded );
		}
		$lookup = static fn( string $match ): array => array(
			'key'    => 'look',
			'kind'   => 'lookup',
			'type'   => 'string',
			'inputs' => array( '*' => 'core.slug' ),
			'cases'  => array(
				array( 'match' => 'a', 'output' => array( 'fixed' => 'x' ) ),
				array( 'match' => $match, 'output' => array( 'fixed' => 'y' ) ),
			),
		);

		$this->submit( $feed, $this->fields( array( 'mapping' => $this->mapping_json( array( $lookup( $encoded ) ) ) ) ) );

		$this->assertSame( array( 'title' ), array_column( Feed_Meta::mapping( $feed )['rows'], 'key' ), 'The saved mapping stays.' );
		$this->assertSame( 'not_saved', $this->notices( $feed )['mapping'] );

		$this->submit( $feed, $this->fields( array( 'mapping' => $this->mapping_json( array( $lookup( 'R&D <3' ) ) ) ) ) );

		$this->assertSame( 'R&D <3', Feed_Meta::mapping( $feed )['rows'][0]['cases'][1]['match'] );
	}

	/**
	 * A later valid save removes the errors of a refused mapping.
	 */
	public function test_a_valid_save_removes_the_refused_errors() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields( array( 'mapping' => '[' ) ) );
		$this->assertIsArray( $this->refused( $feed ) );

		$this->submit( $feed, $this->fields() );

		$this->assertFalse( $this->refused( $feed ) );
	}

	/**
	 * Without the hidden field (no JavaScript) the saved mapping is not touched.
	 */
	public function test_without_the_mapping_field_the_mapping_is_unchanged() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );
		$fields = $this->fields();
		unset( $fields['mapping'] );

		$this->submit( $feed, $fields );

		$this->assertSame( array( 'title' ), array_column( Feed_Meta::mapping( $feed )['rows'], 'key' ) );
		$this->assertTrue( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ), 'The saved rows count.' );
	}

	/**
	 * Without the nonce or the capability the mapping is not saved and no refused errors are kept.
	 */
	public function test_the_mapping_needs_the_nonce_and_the_capability() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields(), array( 'nonce_for' => 0 ) );
		$this->assertSame( array(), Feed_Meta::mapping( $feed )['rows'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->submit( $feed, $this->fields() );
		$this->assertSame( array(), Feed_Meta::mapping( $feed )['rows'] );
		$this->assertFalse( $this->refused( $feed ) );
	}

	/**
	 * A feed without mapping rows is saved disabled with an error; the rows of a refused mapping do not count,
	 * the saved ones do.
	 */
	public function test_an_active_feed_needs_mapping_rows() {
		$feed = $this->feed();

		$this->submit( $feed, $this->fields( array( 'mapping' => $this->mapping_json( array() ) ) ) );
		$this->assertFalse( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ) );
		$this->assertSame( 'no_rows', $this->notices( $feed )['active'] );

		$this->submit( $feed, $this->fields( array( 'mapping' => '[' ) ) );
		$this->assertFalse( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ), 'A refused mapping has no rows.' );

		$this->submit( $feed, $this->fields() );
		$this->submit( $feed, $this->fields( array( 'mapping' => '[' ) ) );
		$this->assertTrue( Feed_Meta::sanitize_active( get_post_meta( $feed, '_kkce_active', true ) ), 'The saved rows still count.' );
	}

	/**
	 * A mapping whose saved form (accents as `\uXXXX`) is over the limit is refused as too large: the saved
	 * mapping is kept and the feed stays as it was, never with an empty mapping.
	 */
	public function test_a_mapping_too_large_once_saved_keeps_the_saved_one() {
		$feed = $this->feed();
		$this->submit( $feed, $this->fields() );
		$rows = array();
		for ( $i = 0; $i < 100; $i++ ) {
			$rows[] = array( 'key' => 'k' . $i, 'kind' => 'fixed', 'type' => 'string', 'values' => array( '*' => str_repeat( 'è', 1000 ) ) );
		}

		$this->submit( $feed, $this->fields( array( 'mapping' => (string) json_encode( array( 'version' => 1, 'rows' => $rows ), JSON_UNESCAPED_UNICODE ) ) ) );

		$this->assertSame( array( 'title' ), array_column( Feed_Meta::mapping( $feed )['rows'], 'key' ) );
		$this->assertSame( 'too_large', $this->refused( $feed )[0]['code'] );
		$this->assertSame( 'not_saved', $this->notices( $feed )['mapping'] );
	}
}
