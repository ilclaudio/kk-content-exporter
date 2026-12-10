<?php
/**
 * Integration tests of the "Mapping" box of the feed editor.
 *
 * @package KKCE
 */

use KKCE\Admin\Feed_Editor;
use KKCE\Admin\Guide_Page;
use KKCE\Admin\Mapping_Box;
use KKCE\Feed_Meta;
use KKCE\Rest\Admin_Routes;

/**
 * The box gives the mapping editor its initial data, and its script and style are loaded only on the feed screens.
 */
class KKCE_Mapping_Box_Integration_Test extends WP_UnitTestCase {

	/**
	 * Administrator who edits the mapping.
	 *
	 * @var int
	 */
	private static int $admin;

	/**
	 * Creates the shared administrator once; mapping data remain local to each test.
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
	 * Cleans the assets, the meta boxes and the admin screen.
	 */
	public function tear_down() {
		foreach ( array( Mapping_Box::SCRIPT_HANDLE, Feed_Editor::SCRIPT_HANDLE ) as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
		}
		wp_dequeue_style( Mapping_Box::STYLE_HANDLE );
		wp_deregister_style( Mapping_Box::STYLE_HANDLE );
		unset( $GLOBALS['wp_meta_boxes'] );
		$GLOBALS['current_screen'] = null;

		parent::tear_down();
	}

	/**
	 * A feed with the given post types and mapping.
	 *
	 * @param string[]                         $post_types Post types.
	 * @param array<int, array<string, mixed>> $rows       Rows of the mapping.
	 * @return int
	 */
	private function feed( array $post_types = array(), array $rows = array() ): int {
		$feed = self::factory()->post->create( array( 'post_type' => 'kkce_feed', 'post_status' => 'draft' ) );
		foreach ( $post_types as $post_type ) {
			add_post_meta( $feed, Feed_Meta::META_POST_TYPE, $post_type );
		}
		if ( array() !== $rows ) {
			Feed_Meta::save_mapping( $feed, (string) wp_json_encode( array( 'version' => 1, 'rows' => $rows ) ) );
		}

		return $feed;
	}

	/**
	 * HTML of the box for a feed.
	 *
	 * @param int $feed Feed.
	 * @return string
	 */
	private function box( int $feed ): string {
		ob_start();
		Mapping_Box::render_meta_box( get_post( $feed ) );

		return (string) ob_get_clean();
	}

	/**
	 * Initial data of the editor, read back from the escaped attribute of the container.
	 *
	 * @param string $html HTML of the box.
	 * @return array<string, mixed>
	 */
	private function data( string $html ): array {
		$this->assertSame( 1, preg_match( '/<div id="kkce-feed-mapping"[^>]* data-kkce-mapping="([^"]*)"/', $html, $match ) );

		return json_decode( html_entity_decode( $match[1], ENT_QUOTES ), true );
	}

	/**
	 * The box is added to the editor of the feeds, after the settings box.
	 */
	public function test_the_box_is_added_to_the_feed_editor() {
		set_current_screen( 'kkce_feed' );

		Feed_Editor::add_meta_box();
		Mapping_Box::add_meta_box();

		$boxes = $GLOBALS['wp_meta_boxes']['kkce_feed']['normal'];
		$this->assertArrayHasKey( Mapping_Box::META_BOX_ID, $boxes['default'] );
		$this->assertSame( 'Mapping', $boxes['default'][ Mapping_Box::META_BOX_ID ]['title'] );
		$this->assertArrayHasKey( Feed_Editor::META_BOX_ID, $boxes['high'] );
	}

	/**
	 * The box carries the saved mapping and the catalog of the saved post types, in the form of the catalog route.
	 */
	public function test_the_box_carries_the_saved_mapping_and_the_catalog() {
		$rows = array(
			array( 'key' => 'title', 'kind' => 'field', 'sources' => array( '*' => array( 'core.title' ) ) ),
		);
		$feed = $this->feed( array( 'post', 'page', 'gone' ), $rows );

		$data = $this->data( $this->box( $feed ) );

		$this->assertSame( Feed_Meta::mapping( $feed ), $data['mapping'] );
		$this->assertSame( Admin_Routes::describe_catalog( array( 'post', 'page', 'gone' ) ), $data['catalog'] );
		$this->assertSame( array( 'gone' ), $data['catalog']['unavailable'] );
		$this->assertSame( array( 'post' => 'Posts', 'page' => 'Pages' ), $data['catalog']['labels'] );
		$this->assertSame( '/kkce-admin/v1/catalog', $data['catalogPath'] );
		$this->assertSame( '/kkce-admin/v1/preview', $data['previewPath'] );
		$this->assertSame( '/kkce-admin/v1/items', $data['itemsPath'] );
		$this->assertSame( 'kkce_feed[mapping]', $data['field'] );
		$this->assertSame( 100, $data['maxRows'] );
		$this->assertSame( 64, $data['keyMaxLength'] );
		$this->assertSame( KKCE\Output\Mapping_Validator::MAX_CHAIN, $data['maxChain'] );
		$this->assertSame( KKCE\Output\Mapping_Validator::VALUE_MAX_LENGTH, $data['valueMaxLength'] );
		$this->assertSame( KKCE\Output\Template::MAX_LENGTH, $data['templateMaxLength'] );
		$this->assertSame( KKCE\Output\Mapping_Validator::MAX_CASES, $data['maxCases'] );
		$this->assertSame( KKCE\Output\Mapping_Validator::MAX_LENGTH_LIMIT, $data['maxLengthLimit'] );
	}

	/**
	 * The rule of the output keys comes from the server, in a form that PCRE and JavaScript read the same
	 * way: the script copies no rule of the validator.
	 */
	public function test_the_key_rule_is_given_by_the_server() {
		$data    = $this->data( $this->box( $this->feed() ) );
		$pattern = '/' . $data['keyPattern'] . '/';

		foreach ( array( 'title', 'a.b-c_9', 'X' ) as $key ) {
			$this->assertSame( 1, preg_match( $pattern, $key ), $key );
			$this->assertSame( array(), KKCE\Output\Mapping_Validator::validate( array( 'version' => 1, 'rows' => array( array( 'key' => $key, 'kind' => 'fixed', 'values' => array( '*' => 'x' ) ) ) ) ), $key );
		}
		foreach ( array( 'a b', 'è', 'a/b', '' ) as $key ) {
			$this->assertSame( 0, preg_match( $pattern, $key ), $key );
		}
	}

	/**
	 * Every rule the editor offers comes with a short sentence and the address of its tab of the guide, both
	 * from the server: the script writes no address.
	 */
	public function test_every_rule_has_its_help_and_its_tab_of_the_guide() {
		$data = $this->data( $this->box( $this->feed() ) );

		$this->assertSame( array( 'field', 'fixed', 'template', 'lookup', 'condition' ), array_keys( $data['rules'] ) );
		foreach ( $data['rules'] as $kind => $rule ) {
			$this->assertSame( array( 'help', 'guide' ), array_keys( $rule ), $kind );
			$this->assertNotSame( '', trim( $rule['help'] ), $kind );
			$this->assertLessThanOrEqual( 140, strlen( $rule['help'] ), $kind . ': one short sentence, the details are in the guide.' );
			$this->assertSame( Guide_Page::url( $kind ), $rule['guide'], $kind );
		}
	}

	/**
	 * The notice about the language of the items links to the section of the guide that explains it.
	 */
	public function test_the_language_notice_links_to_the_guide() {
		$data = $this->data( $this->box( $this->feed() ) );

		$this->assertSame( Guide_Page::url( 'overview' ) . '#kkce-guide-multilingual', $data['languageGuide'] );
	}

	/**
	 * The mapping is saved with the feed: the box no longer warns that it is not.
	 */
	public function test_the_box_no_longer_says_that_the_mapping_is_not_saved() {
		$html = $this->box( $this->feed() );

		$this->assertStringNotContainsString( 'kkce-mapping-unsaved', $html );
		$this->assertArrayNotHasKey( 'refused', $this->data( $html ), 'No errors without a refused save.' );
	}

	/**
	 * A stored value without any usable error (damaged, or written by other code) gives no refused notice, and is
	 * deleted like the others.
	 *
	 * @dataProvider unusable_refused_value_provider
	 *
	 * @param mixed $stored Stored value.
	 */
	public function test_no_notice_for_refused_errors_that_cannot_be_used( $stored ) {
		$feed = $this->feed( array( 'post' ), array( array( 'key' => 'saved', 'kind' => 'fixed', 'values' => array( '*' => 'x' ) ) ) );
		set_transient( Feed_Editor::refused_key( $feed ), $stored, 600 );

		$this->assertArrayNotHasKey( 'refused', $this->data( $this->box( $feed ) ) );
		$this->assertFalse( get_transient( Feed_Editor::refused_key( $feed ) ) );
	}

	/**
	 * Data for test_no_notice_for_refused_errors_that_cannot_be_used().
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function unusable_refused_value_provider(): array {
		return array(
			'text'          => array( 'damaged' ),
			'empty list'    => array( array() ),
			'no error item' => array( array( 'x', 5, null ) ),
		);
	}

	/**
	 * After a refused save the box shows the saved mapping and gives the errors of the refused one, once; the
	 * stored errors are given back reduced to a row number and two keys.
	 */
	public function test_the_box_gives_the_errors_of_a_refused_mapping_once() {
		$feed  = $this->feed( array( 'post' ), array( array( 'key' => 'saved', 'kind' => 'fixed', 'values' => array( '*' => 'x' ) ) ) );
		$error = array( 'row' => 0, 'field' => 'values', 'code' => 'empty' );
		set_transient( Feed_Editor::refused_key( $feed ), array( $error, array( 'row' => '2', 'field' => '<b>Bad</b>', 'code' => 'unknown_field', 'mapping' => '{}' ), 'x' ), 600 );

		$data = $this->data( $this->box( $feed ) );

		$this->assertSame( array( 'saved' ), array_column( $data['mapping']['rows'], 'key' ), 'The saved mapping is shown.' );
		$this->assertSame(
			array( 'errors' => array( $error, array( 'row' => 2, 'field' => '', 'code' => 'unknown_field' ) ) ),
			$data['refused']
		);
		$this->assertFalse( get_transient( Feed_Editor::refused_key( $feed ) ), 'Shown once.' );
		$this->assertArrayNotHasKey( 'refused', $this->data( $this->box( $feed ) ) );
	}

	/**
	 * A new feed gets an empty mapping and the common sources.
	 */
	public function test_a_new_feed_gets_an_empty_mapping() {
		$data = $this->data( $this->box( $this->feed() ) );

		$this->assertSame( array( 'version' => 1, 'rows' => array() ), $data['mapping'] );
		$this->assertSame( array(), $data['catalog']['post_types'] );
		$this->assertContains( 'core.title', array_column( $data['catalog']['sources'], 'id' ) );
	}

	/**
	 * Texts that contain HTML entities reach the editor exactly as they are stored: the browser decodes the
	 * attribute once, and must not decode the entities of the values too (a `&quot;` broke the JSON and the editor
	 * was not drawn; a `&amp;` was turned into `&` and saved changed by the next update).
	 */
	public function test_entities_in_stored_texts_and_labels_reach_the_editor_unchanged() {
		register_post_type( 'kkce_entities', array( 'public' => true, 'label' => 'R&amp;D &lt;Docs&gt; &#039;x&#039;' ) );

		try {
			$values = array(
				'quote' => 'He said &quot;hi&quot;',
				'amp'   => '<p>Tom &amp; Jerry</p>',
				// Named entities only: wp_kses_post(), run on every save, keeps them on every WordPress version, while
				// it writes a numeric one differently (`&#039;` on WordPress 6.4, `&#39;` on 7.2). The label below keeps one.
				'tags'  => '&lt;main&gt; &amp;lt;b&amp;gt;',
				'plain' => 'No entity, "quotes" and <b>tags</b>',
			);
			$rows   = array();
			foreach ( $values as $key => $value ) {
				$rows[] = array( 'key' => $key, 'kind' => 'fixed', 'type' => 'html', 'values' => array( '*' => $value ) );
			}
			$feed = $this->feed( array( 'post', 'kkce_entities' ), $rows );
			$this->assertSame( array_values( $values ), array_map( static fn( $row ) => $row['values']['*'], Feed_Meta::mapping( $feed )['rows'] ), 'Stored as they are.' );

			$data = $this->data( $this->box( $feed ) );

			$this->assertSame( Feed_Meta::mapping( $feed ), $data['mapping'] );
			$this->assertSame( Admin_Routes::describe_catalog( array( 'post', 'kkce_entities' ) ), $data['catalog'] );
			$this->assertSame( 'R&amp;D &lt;Docs&gt; &#039;x&#039;', $data['catalog']['labels']['kkce_entities'] );
		} finally {
			unregister_post_type( 'kkce_entities' );
		}
	}

	/**
	 * The data attribute is escaped, the box explains what happens without JavaScript, and it prints no
	 * mapping field: without the script, the saved mapping is never sent, so it cannot be changed.
	 */
	public function test_the_box_is_escaped_and_sends_nothing_without_javascript() {
		$html = $this->box( $this->feed( array( 'post' ) ) );

		$this->assertStringContainsString( '&quot;', $html );
		$this->assertStringNotContainsString( '"version":', $html );
		$this->assertMatchesRegularExpression( '#<noscript>.*JavaScript.*</noscript>#s', $html );
		$this->assertStringNotContainsString( 'name="kkce_feed[mapping]"', $html );
	}

	/**
	 * Script and style are loaded on the screens that edit or create a feed, with their dependencies and
	 * translations.
	 *
	 * @dataProvider feed_screen_provider
	 *
	 * @param string $hook_suffix Admin page.
	 */
	public function test_the_assets_are_loaded_on_the_feed_screens( string $hook_suffix ) {
		set_current_screen( 'kkce_feed' );

		Mapping_Box::enqueue_assets( $hook_suffix );

		$script = wp_scripts()->registered[ Mapping_Box::SCRIPT_HANDLE ] ?? null;
		$style  = wp_styles()->registered[ Mapping_Box::STYLE_HANDLE ] ?? null;
		$this->assertTrue( wp_script_is( Mapping_Box::SCRIPT_HANDLE, 'enqueued' ) );
		$this->assertTrue( wp_style_is( Mapping_Box::STYLE_HANDLE, 'enqueued' ) );
		$this->assertSame( plugins_url( 'assets/js/feed-mapping.js', KKCE_PLUGIN_FILE ), $script->src );
		$this->assertSame( plugins_url( 'assets/css/feed-mapping.css', KKCE_PLUGIN_FILE ), $style->src );
		$this->assertSame( KKCE_VERSION, $script->ver );
		$this->assertSame( KKCE_VERSION, $style->ver );
		$this->assertSame( array( 'wp-api-fetch', 'wp-i18n' ), $script->deps );
		$this->assertSame( 1, wp_scripts()->get_data( Mapping_Box::SCRIPT_HANDLE, 'group' ), 'Loaded in the footer.' );
		$this->assertSame( 'kk-content-exporter', $script->textdomain );
		$this->assertSame( '', $script->translations_path, 'No path: the JSON translations come from the language packs.' );
		$this->assertFileExists( KKCE_PLUGIN_DIR . 'assets/js/feed-mapping.js' );
		$this->assertFileExists( KKCE_PLUGIN_DIR . 'assets/css/feed-mapping.css' );
	}

	/**
	 * Data for test_the_assets_are_loaded_on_the_feed_screens().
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
	 * Script and style are not loaded on other screens.
	 *
	 * @dataProvider other_screen_provider
	 *
	 * @param string $screen      Screen.
	 * @param string $hook_suffix Admin page.
	 */
	public function test_the_assets_are_not_loaded_elsewhere( string $screen, string $hook_suffix ) {
		set_current_screen( $screen );

		Mapping_Box::enqueue_assets( $hook_suffix );

		$this->assertFalse( wp_script_is( Mapping_Box::SCRIPT_HANDLE, 'enqueued' ) );
		$this->assertFalse( wp_style_is( Mapping_Box::STYLE_HANDLE, 'enqueued' ) );
	}

	/**
	 * Data for test_the_assets_are_not_loaded_elsewhere().
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function other_screen_provider(): array {
		return array(
			'post editor'   => array( 'post', 'post.php' ),
			'list of feeds' => array( 'edit-kkce_feed', 'edit.php' ),
			'settings page' => array( 'settings_page_kkce', 'kkce_feed_page_kkce-settings' ),
		);
	}

	/**
	 * The mapping box opens with a short introduction that points to the preview, then to the guide page, which
	 * explains how the rows work and opens in a new tab (the editor often has unsaved changes).
	 */
	public function test_the_box_explains_the_mapping() {
		$html = $this->box( $this->feed() );
		$link = '<a href="' . esc_url( Guide_Page::url( 'overview' ) ) . '" target="_blank">';

		$this->assertMatchesRegularExpression( '#<p class="description kkce-box-intro">[^<]{1,140}preview[^<]*' . preg_quote( $link, '#' ) . '#', $html, 'A short introduction that points to the preview, then to the guide.' );
		$this->assertMatchesRegularExpression( '#' . preg_quote( $link, '#' ) . 'How the rows work<span class="screen-reader-text"> \(opens in a new tab\)</span><span aria-hidden="true" class="dashicons dashicons-external"></span></a>#', $html, 'The guide opens in a new tab, and says so.' );
		$this->assertStringNotContainsString( 'kkce-mapping-help', $html, 'The explanation is in the guide, not in the box.' );
		$this->assertLessThan( strpos( $html, 'id="kkce-feed-mapping"' ), strpos( $html, $link ), 'The link comes before the rows.' );
	}
}
