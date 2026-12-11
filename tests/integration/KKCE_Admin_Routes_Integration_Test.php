<?php
/**
 * Integration tests of the admin REST routes (catalog and preview).
 *
 * @package KKCE
 */

use KKCE\Feed_Post_Type;
use KKCE\Output\Item_Exporter;
use KKCE\Output\Mapping;
use KKCE\Output\Mapping_Validator;
use KKCE\Rest\Admin_Routes;
use KKCE\Sources\Catalog_Factory;

/**
 * Only feed administrators reach the routes; the preview shows only published, public data of the chosen post types.
 */
class KKCE_Admin_Routes_Integration_Test extends WP_UnitTestCase {

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private static int $admin;

	/**
	 * Editor (can edit posts, not feeds).
	 *
	 * @var int
	 */
	private static int $editor;

	/**
	 * Creates the users once.
	 *
	 * @param WP_UnitTest_Factory $factory Factory.
	 * @return void
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$admin  = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$editor = $factory->user->create( array( 'role' => 'editor' ) );
	}

	/**
	 * Fresh REST server with the routes of the plugin.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	/**
	 * Drops the REST server.
	 *
	 * @return void
	 */
	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * GET request to the catalog.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 * @return WP_REST_Response
	 */
	private function catalog( array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/' . Admin_Routes::NAMESPACE . '/catalog' );
		$request->set_query_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * POST request to the preview.
	 *
	 * @param array<string, mixed> $params Body parameters.
	 * @return WP_REST_Response
	 */
	private function preview( array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . Admin_Routes::NAMESPACE . '/preview' );
		$request->set_body_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * JSON text of a mapping with the given rows.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @return string
	 */
	private function mapping( array $rows ): string {
		return (string) wp_json_encode( array( 'version' => 1, 'rows' => $rows ) );
	}

	/**
	 * GET request to the list of the recent items.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 * @return WP_REST_Response
	 */
	private function items( array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/' . Admin_Routes::NAMESPACE . '/items' );
		$request->set_query_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * A mapping with the ID and the title of every item.
	 *
	 * @return string
	 */
	private function id_and_title(): string {
		return $this->mapping( array(
			array( 'key' => 'id', 'kind' => 'field', 'sources' => array( '*' => array( 'core.id' ) ) ),
			array( 'key' => 'title', 'kind' => 'field', 'sources' => array( '*' => array( 'core.title' ) ) ),
		) );
	}

	/**
	 * The routes are registered in their own namespace and kept out of the REST index.
	 */
	public function test_routes_are_registered_outside_the_index() {
		$routes = rest_get_server()->get_routes();

		$this->assertArrayHasKey( '/kkce-admin/v1/catalog', $routes );
		$this->assertArrayHasKey( '/kkce-admin/v1/preview', $routes );
		$this->assertArrayHasKey( '/kkce-admin/v1/items', $routes );
		$this->assertSame( array( 'GET' => true ), $routes['/kkce-admin/v1/items'][0]['methods'] );
		$this->assertFalse( $routes['/kkce-admin/v1/items'][0]['show_in_index'] );
		$this->assertSame( array( 'GET' => true ), $routes['/kkce-admin/v1/catalog'][0]['methods'] );
		$this->assertSame( array( 'POST' => true ), $routes['/kkce-admin/v1/preview'][0]['methods'] );
		$this->assertFalse( $routes['/kkce-admin/v1/catalog'][0]['show_in_index'] );
		$this->assertFalse( $routes['/kkce-admin/v1/preview'][0]['show_in_index'] );
	}

	/**
	 * Anonymous requests get 401, users who cannot edit feeds get 403.
	 */
	public function test_anonymous_gets_401_and_editor_gets_403() {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$params  = array( 'mapping' => $this->id_and_title(), 'post_types' => array( 'post' ), 'post_id' => $post_id );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->catalog( array( 'post_types' => array( 'post' ) ) )->get_status() );
		$this->assertSame( 401, $this->preview( $params )->get_status() );

		wp_set_current_user( self::$editor );
		$this->assertSame( 403, $this->catalog( array( 'post_types' => array( 'post' ) ) )->get_status() );
		$this->assertSame( 403, $this->preview( $params )->get_status() );
	}

	/**
	 * The permission follows the capability of the feed post type, not a fixed one.
	 */
	public function test_permission_follows_the_capability_of_the_feed_post_type() {
		wp_set_current_user( self::$editor );
		$grant = static function ( $allcaps ) {
			$allcaps['manage_options'] = true;
			return $allcaps;
		};
		add_filter( 'user_has_cap', $grant );

		try {
			$this->assertSame( 200, $this->catalog( array( 'post_types' => array( 'post' ) ) )->get_status() );
		} finally {
			remove_filter( 'user_has_cap', $grant );
		}
	}

	/**
	 * The catalog is the one of the plugin for the selectable post types; the others are reported.
	 */
	public function test_catalog_matches_the_catalog_of_the_selectable_post_types() {
		wp_set_current_user( self::$admin );

		$response = $this->catalog( array( 'post_types' => array( 'post', 'page', 'attachment', 'nope', 'post' ) ) );
		$data     = $response->get_data();
		$expected = Catalog_Factory::for_post_types( array( 'post', 'page' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'post', 'page' ), $data['post_types'] );
		$this->assertSame( array( 'attachment', 'nope' ), $data['unavailable'] );
		$this->assertSame( array( 'post' => 'Posts', 'page' => 'Pages' ), $data['labels'] );
		$this->assertSame( array_map( static fn( $source ) => $source->id, $expected->sources() ), array_column( $data['sources'], 'id' ) );
		$this->assertSame( $expected->suggested_rows(), $data['suggested_rows'] );

		$by_id = array_column( $data['sources'], null, 'id' );
		$this->assertSame(
			array(
				'id'                 => 'core.content',
				'label'              => 'Content',
				'group'              => 'core',
				'post_type'          => '',
				'type'               => 'html',
				'options'            => array( 'shortcodes', 'raw' ),
				'hidden'             => false,
				'needs_confirmation' => false,
				'suggested_key'      => 'content',
			),
			$by_id['core.content']
		);
		$this->assertTrue( $by_id['core.author.url']['needs_confirmation'] );
	}

	/**
	 * A feed with one post type gets no suggested row.
	 */
	public function test_catalog_of_one_post_type_suggests_no_row() {
		wp_set_current_user( self::$admin );

		$this->assertSame( array(), $this->catalog( array( 'post_types' => array( 'post' ) ) )->get_data()['suggested_rows'] );
	}

	/**
	 * Missing or malformed post types are refused with 400.
	 */
	public function test_catalog_refuses_invalid_post_types() {
		wp_set_current_user( self::$admin );

		$this->assertSame( 400, $this->catalog( array() )->get_status() );
		$this->assertSame( 400, $this->catalog( array( 'post_types' => array() ) )->get_status() );
		$this->assertSame( 400, $this->catalog( array( 'post_types' => array( 'Bad Type' ) ) )->get_status() );
		$this->assertSame( 400, $this->catalog( array( 'post_types' => array( str_repeat( 'a', 21 ) ) ) )->get_status() );
		$this->assertSame( 400, $this->catalog( array( 'post_types' => 'post,page' ) )->get_status(), 'comma-separated text' );
	}

	/**
	 * The preview of an item is the exported object of that item.
	 */
	public function test_preview_of_an_item_matches_the_exporter() {
		wp_set_current_user( self::$admin );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Arts & <em>crafts</em>' ) );
		$mapping = $this->id_and_title();

		$response = $this->preview( array( 'mapping' => $mapping, 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $data['items'] );
		$this->assertSame( $post_id, $data['items'][0]['post']['id'] );
		$this->assertSame( 'post', $data['items'][0]['post']['type'] );
		$this->assertSame(
			Item_Exporter::export( get_post( $post_id ), (array) Mapping_Validator::parse( $mapping ) ),
			(array) $data['items'][0]['data']
		);
		$this->assertSame( array( 'id' => $post_id, 'title' => 'Arts & crafts' ), (array) $data['items'][0]['data'] );
		$this->assertSame( array(), $data['empty_types'] );
	}

	/**
	 * Without an item, the preview uses the latest published item of every post type, never a hidden one.
	 */
	public function test_preview_without_item_uses_the_latest_public_item_of_each_type() {
		wp_set_current_user( self::$admin );
		$old    = self::factory()->post->create( array( 'post_status' => 'publish', 'post_date' => '2020-01-01 10:00:00' ) );
		$latest = self::factory()->post->create( array( 'post_status' => 'publish', 'post_date' => '2021-01-01 10:00:00' ) );
		self::factory()->post->create( array( 'post_status' => 'draft', 'post_date' => '2022-01-01 10:00:00' ) );
		self::factory()->post->create( array( 'post_status' => 'private', 'post_date' => '2022-01-01 10:00:00' ) );
		self::factory()->post->create( array( 'post_status' => 'publish', 'post_password' => 'secret', 'post_date' => '2022-01-01 10:00:00' ) );
		$this->set_modified( $old, '2020-01-01 10:00:00' );
		$this->set_modified( $latest, '2021-01-01 10:00:00' );

		$response = $this->preview( array( 'mapping' => $this->id_and_title(), 'post_types' => array( 'post', 'page' ) ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $latest ), array_map( static fn( $item ) => $item['post']['id'], $data['items'] ) );
		$this->assertSame( array( 'page' ), $data['empty_types'] );
	}

	/**
	 * Sets the modified date of a post in the database (WordPress writes the current time on insert).
	 *
	 * @param int    $post_id Post.
	 * @param string $date    Date (local and GMT, same value).
	 * @return void
	 */
	private function set_modified( int $post_id, string $date ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_modified' => $date, 'post_modified_gmt' => $date ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
	}

	/**
	 * An item that is not published, has a password, is of another post type or does not exist gives 404.
	 */
	public function test_preview_of_a_hidden_or_foreign_item_gives_404() {
		wp_set_current_user( self::$admin );
		$hidden = array(
			self::factory()->post->create( array( 'post_status' => 'draft' ) ),
			self::factory()->post->create( array( 'post_status' => 'private' ) ),
			self::factory()->post->create( array( 'post_status' => 'publish', 'post_password' => 'secret' ) ),
			self::factory()->post->create( array( 'post_status' => 'publish', 'post_type' => 'page' ) ),
			self::factory()->post->create( array( 'post_status' => 'publish', 'post_type' => Feed_Post_Type::POST_TYPE ) ),
			999999,
		);

		foreach ( $hidden as $post_id ) {
			$response = $this->preview( array( 'mapping' => $this->id_and_title(), 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
			$this->assertSame( 404, $response->get_status(), 'Item ' . $post_id );
			$this->assertSame( 'kkce_item_not_found', $response->get_data()['code'] );
		}
	}

	/**
	 * Unreadable JSON and invalid mappings give 400 with every error.
	 */
	public function test_preview_refuses_an_invalid_mapping_with_every_error() {
		wp_set_current_user( self::$admin );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$response = $this->preview( array( 'mapping' => '{not json', 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'kkce_invalid_mapping', $response->get_data()['code'] );
		$this->assertSame( array( array( 'row' => -1, 'field' => '', 'code' => 'json' ) ), $response->get_data()['data']['errors'] );

		$invalid  = $this->mapping( array(
			array( 'key' => 'a', 'kind' => 'expression' ),
			array( 'key' => 'b', 'kind' => 'field', 'sources' => array( '*' => array( 'meta.user_pass' ) ) ),
		) );
		$response = $this->preview( array( 'mapping' => $invalid, 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
		$errors   = $response->get_data()['data']['errors'];

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( Mapping_Validator::validate( json_decode( $invalid, true ) ), $errors );
		$this->assertContains( 'sensitive', array_column( $errors, 'code' ) );
		$this->assertContains( 0, array_column( $errors, 'row' ) );
		$this->assertContains( 1, array_column( $errors, 'row' ) );
	}

	/**
	 * Missing or malformed parameters of the preview give 400.
	 */
	public function test_preview_refuses_invalid_parameters() {
		wp_set_current_user( self::$admin );
		$mapping = $this->id_and_title();

		$this->assertSame( 400, $this->preview( array( 'post_types' => array( 'post' ) ) )->get_status() );
		$this->assertSame( 400, $this->preview( array( 'mapping' => $mapping ) )->get_status() );
		$this->assertSame( 400, $this->preview( array( 'mapping' => $mapping, 'post_types' => array( 'post' ), 'post_id' => 0 ) )->get_status() );
		$this->assertSame( 400, $this->preview( array( 'mapping' => $mapping, 'post_types' => array( 'post' ), 'post_id' => 'abc' ) )->get_status() );
		$this->assertSame( 400, $this->preview( array( 'mapping' => $mapping, 'post_types' => array( 'post' ), 'post_id' => '1e400' ) )->get_status() );
	}

	/**
	 * The preview checks the mapping as the save does: the free texts are sanitized (`Feed_Meta::sanitize_free_texts()`), with or without
	 * `unfiltered_html` (the preview shows what the feed would export), and a mapping that the sanitizing makes
	 * invalid is refused with the same errors.
	 */
	public function test_preview_sanitizes_free_texts_as_the_save() {
		wp_set_current_user( self::$admin );
		self::factory()->post->create( array( 'post_status' => 'publish', 'post_name' => 'a' ) );
		$text    = '<script>alert(1)</script><b>x</b>';
		$fixed   = $this->mapping( array( array( 'key' => 'v', 'kind' => 'fixed', 'type' => 'html', 'values' => array( '*' => $text ) ) ) );
		$emptied = $this->mapping( array( array( 'key' => 'v', 'kind' => 'fixed', 'type' => 'string', 'values' => array( '*' => "\0" ) ) ) );
		$lookup  = $this->mapping(
			array(
				array(
					'key'    => 'look',
					'kind'   => 'lookup',
					'type'   => 'string',
					'inputs' => array( '*' => 'core.slug' ),
					'cases'  => array(
						array( 'match' => 'a', 'output' => array( 'fixed' => 'x' ) ),
						array( 'match' => "a\x07", 'output' => array( 'fixed' => 'y' ) ),
					),
				),
			)
		);
		$preview = fn( string $mapping ) => $this->preview( array( 'mapping' => $mapping, 'post_types' => array( 'post' ) ) );
		$value   = static fn( WP_REST_Response $response ) => ( (array) $response->get_data()['items'][0]['data'] )['v'] ?? null;

		$check = function () use ( $preview, $value, $fixed, $lookup, $text, $emptied ): void {
			$this->assertSame( wp_kses_post( $text ), $value( $preview( $fixed ) ), 'Sanitized as the save.' );
			$response = $preview( $lookup );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'kkce_invalid_mapping', $response->as_error()->get_error_code() );
			$this->assertSame( 'duplicate', $response->as_error()->get_error_data()['errors'][0]['code'] );
			$response = $preview( $emptied );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( array( array( 'row' => 0, 'field' => 'values', 'code' => 'empty' ) ), $response->as_error()->get_error_data()['errors'] );
		};

		$this->assertTrue( current_user_can( 'unfiltered_html' ) );
		$check();

		add_filter( 'map_meta_cap', static fn( $caps, $cap ) => 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps, 10, 2 );
		$this->assertFalse( current_user_can( 'unfiltered_html' ) );
		$check();
	}

	/**
	 * A preview without a selectable post type is refused.
	 */
	public function test_preview_without_selectable_post_types_gives_400() {
		wp_set_current_user( self::$admin );

		$response = $this->preview( array( 'mapping' => $this->id_and_title(), 'post_types' => array( 'attachment', 'nope' ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'kkce_no_post_types', $response->get_data()['code'] );
	}

	/**
	 * An empty mapping gives an empty JSON object for every item.
	 */
	public function test_preview_of_an_empty_mapping_is_an_empty_object() {
		wp_set_current_user( self::$admin );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$response = $this->preview( array( 'mapping' => $this->mapping( array() ), 'post_types' => array( 'post' ), 'post_id' => $post_id ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '{}', wp_json_encode( $response->get_data()['items'][0]['data'] ) );
	}

	/**
	 * The current user is the same after the preview: the item is computed as a visitor, then restored.
	 */
	public function test_preview_restores_the_current_user() {
		wp_set_current_user( self::$admin );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$this->preview( array( 'mapping' => $this->id_and_title(), 'post_types' => array( 'post' ), 'post_id' => $post_id ) );

		$this->assertSame( self::$admin, get_current_user_id() );
	}

	/**
	 * The list of the recent items answers only to the users who can edit feeds.
	 */
	public function test_items_need_the_capability_of_the_feeds() {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->items( array( 'post_type' => 'post' ) )->get_status() );

		wp_set_current_user( self::$editor );
		$this->assertSame( 403, $this->items( array( 'post_type' => 'post' ) )->get_status() );
	}

	/**
	 * The recent items are the latest modified published items without a password of that post type, at
	 * most 20, with their ID, stored title and modified date.
	 */
	public function test_items_are_the_latest_public_items_of_the_post_type() {
		wp_set_current_user( self::$admin );
		$ids = array();
		for ( $i = 1; $i <= 22; $i++ ) {
			$ids[ $i ] = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Item ' . $i ) );
			$this->set_modified( $ids[ $i ], sprintf( '2026-01-%02d 10:00:00', $i ) );
		}
		$hidden = array(
			self::factory()->post->create( array( 'post_status' => 'draft' ) ),
			self::factory()->post->create( array( 'post_status' => 'private' ) ),
			self::factory()->post->create( array( 'post_status' => 'publish', 'post_password' => 'secret' ) ),
			self::factory()->post->create( array( 'post_status' => 'publish', 'post_type' => 'page' ) ),
		);
		foreach ( $hidden as $post_id ) {
			$this->set_modified( $post_id, '2026-02-01 10:00:00' );
		}

		$response = $this->items( array( 'post_type' => 'post' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 20, $data['items'] );
		$this->assertSame( $ids[22], $data['items'][0]['id'] );
		$this->assertSame( $ids[3], $data['items'][19]['id'] );
		$this->assertSame( array( 'id' => $ids[22], 'title' => 'Item 22', 'modified' => '2026-01-22T10:00:00Z' ), $data['items'][0] );
		$this->assertSame( array(), array_intersect( $hidden, array_column( $data['items'], 'id' ) ) );
	}

	/**
	 * A missing, malformed or not selectable post type is refused with 400.
	 */
	public function test_items_refuse_a_post_type_that_cannot_be_exported() {
		wp_set_current_user( self::$admin );

		$this->assertSame( 400, $this->items( array() )->get_status() );
		$this->assertSame( 400, $this->items( array( 'post_type' => 'Bad Type' ) )->get_status() );
		foreach ( array( 'attachment', 'kkce_feed', 'nope' ) as $post_type ) {
			$response = $this->items( array( 'post_type' => $post_type ) );
			$this->assertSame( 400, $response->get_status(), $post_type );
			$this->assertSame( 'kkce_no_post_types', $response->get_data()['code'], $post_type );
		}
	}

	/**
	 * A post type without published items gives an empty list.
	 */
	public function test_items_of_an_empty_post_type_are_an_empty_list() {
		wp_set_current_user( self::$admin );

		$response = $this->items( array( 'post_type' => 'page' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data()['items'] );
	}

	/**
	 * The preview warns when the exported object shows the login name of the author through the author archive
	 * URL, and only then: not without the URL in the object, not with a nicename changed from the login, not
	 * with plain permalinks (the URL carries the ID). The login itself is never in the response.
	 */
	public function test_preview_warns_when_the_author_url_shows_the_login() {
		wp_set_current_user( self::$admin );
		$this->set_permalink_structure( '/%postname%/' );
		$author  = self::factory()->user->create( array( 'role' => 'author', 'user_login' => 'Mario.Rossi', 'display_name' => 'Mario Rossi' ) );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_author' => $author ) );
		$url_row = array( 'key' => 'author', 'kind' => 'field', 'sources' => array( '*' => array( 'core.author.url' ) ), 'confirmed' => array( 'core.author.url' ) );
		$codes   = function ( array $rows ) use ( $post_id ): array {
			$response = $this->preview( array( 'mapping' => $this->mapping( $rows ), 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
			$this->assertSame( 200, $response->get_status() );
			$this->assertStringNotContainsString( 'Mario.Rossi', (string) wp_json_encode( $response->get_data() ) );

			return array_column( $response->get_data()['items'][0]['notices'], 'code' );
		};

		$this->assertSame( 'mario-rossi', get_userdata( $author )->user_nicename );
		$this->assertSame( array( 'author_login' ), $codes( array( $url_row ) ) );

		// In a template the URL is still shown.
		$template = array( 'key' => 'by', 'kind' => 'template', 'templates' => array( '*' => 'By {core.author.url}' ), 'confirmed' => array( 'core.author.url' ) );
		$this->assertSame( array( 'author_login' ), $codes( array( $template ) ) );

		// Without the URL in the object there is nothing to say.
		$this->assertSame( array(), $codes( array( array( 'key' => 'name', 'kind' => 'field', 'sources' => array( '*' => array( 'core.author.name' ) ) ) ) ) );

		// A nicename different from the login hides it.
		wp_update_user( array( 'ID' => $author, 'user_nicename' => 'the-author' ) );
		$this->assertSame( array(), $codes( array( $url_row ) ) );

		// With plain permalinks the URL carries only the ID.
		wp_update_user( array( 'ID' => $author, 'user_nicename' => 'mario-rossi' ) );
		$this->set_permalink_structure( '' );
		$this->assertSame( array(), $codes( array( $url_row ) ) );
	}

	/**
	 * Regression: WordPress sets the display name of a new user to the login, so `core.author.name` can export the
	 * login without any confirmation. The preview warns when a text of the item contains a display name that is the
	 * login of the author, and only then; the notice itself never contains the login.
	 */
	public function test_preview_warns_when_the_author_display_name_is_the_login() {
		wp_set_current_user( self::$admin );
		$author  = self::factory()->user->create( array( 'role' => 'author', 'user_login' => 'Mario.Rossi' ) );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_author' => $author ) );
		$name    = array( 'key' => 'author', 'kind' => 'field', 'sources' => array( '*' => array( 'core.author.name' ) ) );
		$notices = function ( array $rows ) use ( $post_id ): array {
			$response = $this->preview( array( 'mapping' => $this->mapping( $rows ), 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
			$this->assertSame( 200, $response->get_status() );
			$list = $response->get_data()['items'][0]['notices'];
			$this->assertStringNotContainsString( 'Mario.Rossi', (string) wp_json_encode( $list ), 'The notice never shows the login.' );

			return array_column( $list, 'code' );
		};

		$this->assertSame( 'Mario.Rossi', get_userdata( $author )->display_name, 'WordPress uses the login as display name.' );
		$this->assertSame( array( 'author_display_login' ), $notices( array( $name ) ) );

		// Also inside a template.
		$this->assertSame( array( 'author_display_login' ), $notices( array( array( 'key' => 'by', 'kind' => 'template', 'templates' => array( '*' => 'By {core.author.name}' ) ) ) ) );

		// A row that does not export the name says nothing.
		$this->assertSame( array(), $notices( array( array( 'key' => 'title', 'kind' => 'field', 'sources' => array( '*' => array( 'core.title' ) ) ) ) ) );

		// A real display name says nothing.
		wp_update_user( array( 'ID' => $author, 'display_name' => 'Mario Rossi' ) );
		$this->assertSame( array(), $notices( array( $name ) ) );
	}

	/**
	 * The preview computes template rows, and refuses a template with a syntax error.
	 */
	public function test_preview_of_a_template_row() {
		wp_set_current_user( self::$admin );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Concert' ) );
		$row     = array( 'key' => 'subtitle', 'kind' => 'template', 'templates' => array( '*' => 'Event: {core.title}' ) );

		$response = $this->preview( array( 'mapping' => $this->mapping( array( $row ) ), 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'subtitle' => 'Event: Concert' ), (array) $response->get_data()['items'][0]['data'] );

		$row['templates']['*'] = 'Event: {core.title';
		$response              = $this->preview( array( 'mapping' => $this->mapping( array( $row ) ), 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array( array( 'row' => 0, 'field' => 'templates', 'code' => 'format' ) ), $response->get_data()['data']['errors'] );
	}

	/**
	 * The preview computes lookup rows, and refuses a table with the same value twice.
	 */
	public function test_preview_of_a_lookup_row() {
		wp_set_current_user( self::$admin );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Concert' ) );
		$row     = array(
			'key'    => 'label',
			'kind'   => 'lookup',
			'inputs' => array( '*' => 'core.type' ),
			'cases'  => array( array( 'match' => 'post', 'output' => array( 'fixed' => 'News' ) ) ),
		);

		$response = $this->preview( array( 'mapping' => $this->mapping( array( $row ) ), 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'label' => 'News' ), (array) $response->get_data()['items'][0]['data'] );

		$row['cases'][] = array( 'match' => 'post', 'output' => array( 'fixed' => 'Again' ) );
		$response       = $this->preview( array( 'mapping' => $this->mapping( array( $row ) ), 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array( array( 'row' => 0, 'field' => 'cases', 'code' => 'duplicate' ) ), $response->get_data()['data']['errors'] );
	}

	/**
	 * The preview computes condition rows, and refuses an operator that needs a text without one.
	 */
	public function test_preview_of_a_condition_row() {
		wp_set_current_user( self::$admin );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Concert' ) );
		$row     = array(
			'key'      => 'is_post',
			'kind'     => 'condition',
			'inputs'   => array( '*' => 'core.type' ),
			'operator' => 'equals',
			'matches'  => array( 'post' ),
			'then'     => array( 'fixed' => 'yes' ),
		);

		$response = $this->preview( array( 'mapping' => $this->mapping( array( $row ) ), 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'is_post' => 'yes' ), (array) $response->get_data()['items'][0]['data'] );

		unset( $row['matches'] );
		$response = $this->preview( array( 'mapping' => $this->mapping( array( $row ) ), 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array( array( 'row' => 0, 'field' => 'matches', 'code' => 'required' ) ), $response->get_data()['data']['errors'] );
	}

	/**
	 * The preview checks the mapping against the catalog of the requested post types: unknown sources and lists
	 * where a text is compared are refused with the field that uses them.
	 */
	public function test_preview_checks_the_catalog() {
		wp_set_current_user( self::$admin );
		$rows = array(
			array( 'key' => 'a', 'kind' => 'field', 'sources' => array( '*' => array( 'core.nothing' ) ) ),
			array( 'key' => 'b', 'kind' => 'template', 'templates' => array( '*' => '{core.title} {core.nothing}' ) ),
		);

		$response = $this->preview( array( 'mapping' => $this->mapping( $rows ), 'post_types' => array( 'post' ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame(
			array(
				array( 'row' => 0, 'field' => 'sources', 'code' => 'unknown' ),
				array( 'row' => 1, 'field' => 'templates', 'code' => 'unknown' ),
			),
			$response->get_data()['data']['errors']
		);
	}

	/**
	 * Regression: the editor asks the preview of one post type at a time, but the mapping belongs to the whole
	 * feed. A field that only another post type of the feed offers (here the categories of the posts, in a feed of
	 * posts and pages) is checked against every post type of the feed, and the item of the asked type gets a
	 * missing value instead of an error.
	 */
	public function test_preview_of_one_post_type_checks_the_mapping_against_the_whole_feed() {
		wp_set_current_user( self::$admin );
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$rows = array( array( 'key' => 'category', 'kind' => 'field', 'sources' => array( '*' => array( 'taxonomy.category.first' ) ) ) );

		$response = $this->preview( array( 'mapping' => $this->mapping( $rows ), 'post_types' => array( 'post', 'page' ), 'post_type' => 'page' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), 'The categories are a field of the feed.' );
		$this->assertSame( array( $page ), array_map( static fn( $item ) => $item['post']['id'], $data['items'] ), 'Only the item of the asked post type.' );
		$this->assertSame( array( 'category' => null ), (array) $data['items'][0]['data'] );

		$response = $this->preview( array( 'mapping' => $this->mapping( $rows ), 'post_types' => array( 'post', 'page' ), 'post_type' => 'post' ) );
		$this->assertSame( array( $post ), array_map( static fn( $item ) => $item['post']['id'], $response->get_data()['items'] ) );
		$this->assertSame( array( 'category' => 'Uncategorized' ), (array) $response->get_data()['items'][0]['data'] );
	}

	/**
	 * The post type to preview must be one of the post types of the request.
	 */
	public function test_preview_of_a_post_type_outside_the_request_gives_400() {
		wp_set_current_user( self::$admin );

		$response = $this->preview( array( 'mapping' => $this->id_and_title(), 'post_types' => array( 'post' ), 'post_type' => 'page' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'kkce_no_post_types', $response->get_data()['code'] );
	}

	/**
	 * A mapping longer than the limit in bytes is refused as too large, also when it is shorter in characters.
	 */
	public function test_preview_of_a_mapping_too_large() {
		wp_set_current_user( self::$admin );
		$text = str_repeat( 'è', intdiv( Mapping::MAX_BYTES, 2 ) + 1 );

		$response = $this->preview( array( 'mapping' => $text, 'post_types' => array( 'post' ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array( array( 'row' => -1, 'field' => '', 'code' => 'too_large' ) ), $response->get_data()['data']['errors'] );
	}

	/**
	 * The preview leaves out an optional section without a value and cuts a text to its maximum length;
	 * a maximum length on HTML is refused.
	 */
	public function test_preview_of_optional_sections_and_max_length() {
		wp_set_current_user( self::$admin );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Concerto di musica classica al teatro', 'post_excerpt' => '' ) );
		$rows    = array(
			array( 'key' => 'label', 'kind' => 'template', 'templates' => array( '*' => '{core.title}[ – {core.excerpt}]' ) ),
			array( 'key' => 'short', 'kind' => 'field', 'type' => 'string', 'sources' => array( '*' => array( 'core.title' ) ), 'max_length' => 20 ),
		);

		$response = $this->preview( array( 'mapping' => $this->mapping( $rows ), 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'label' => 'Concerto di musica classica al teatro', 'short' => 'Concerto di musica…' ), (array) $response->get_data()['items'][0]['data'] );

		$rows[1]['type'] = 'html';
		$response        = $this->preview( array( 'mapping' => $this->mapping( $rows ), 'post_types' => array( 'post' ), 'post_id' => $post_id ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array( array( 'row' => 1, 'field' => 'max_length', 'code' => 'not_allowed' ) ), $response->get_data()['data']['errors'] );
	}

	/**
	 * Without exportable post types the preview says so, before checking the sources of the mapping against
	 * an empty catalog.
	 */
	public function test_preview_without_post_types_does_not_check_the_sources() {
		wp_set_current_user( self::$admin );
		$rows = array( array( 'key' => 'place', 'kind' => 'field', 'sources' => array( '*' => array( 'meta.place' ) ) ) );

		$response = $this->preview( array( 'mapping' => $this->mapping( $rows ), 'post_types' => array( 'attachment' ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'kkce_no_post_types', $response->get_data()['code'] );
	}

	/**
	 * Distinct well-formed post type names, the first one is `post`.
	 *
	 * @param int $count Number of names.
	 * @return list<string>
	 */
	private function post_type_names( int $count ): array {
		$names = array( 'post' );
		for ( $i = 1; $i < $count; $i++ ) {
			$names[] = 'type_' . $i;
		}

		return $names;
	}

	/**
	 * The catalog accepts up to 100 post types and refuses one more; the names that are not selectable are
	 * given back as unavailable.
	 */
	public function test_catalog_post_types_at_the_limit() {
		wp_set_current_user( self::$admin );

		$response = $this->catalog( array( 'post_types' => $this->post_type_names( 100 ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'post' ), $response->get_data()['post_types'] );
		$this->assertCount( 99, $response->get_data()['unavailable'] );

		$this->assertSame( 400, $this->catalog( array( 'post_types' => $this->post_type_names( 101 ) ) )->get_status() );
	}

	/**
	 * A post type name is refused when it is followed by a line break, or when it is not a string.
	 *
	 * @dataProvider hostile_post_type_provider
	 *
	 * @param mixed $post_type Hostile value.
	 */
	public function test_hostile_post_type_values_are_refused( $post_type ) {
		wp_set_current_user( self::$admin );
		$mapping = $this->id_and_title();

		$responses = array(
			'catalog'            => $this->catalog( array( 'post_types' => array( $post_type ) ) ),
			'items'              => $this->items( array( 'post_type' => $post_type ) ),
			'preview post_type'  => $this->preview( array( 'mapping' => $mapping, 'post_types' => array( 'post' ), 'post_type' => $post_type ) ),
			'preview post_types' => $this->preview( array( 'mapping' => $mapping, 'post_types' => array( $post_type ) ) ),
		);

		$codes = array_map( static fn( WP_REST_Response $response ) => $response->get_data()['code'] ?? '', $responses );
		$this->assertSame( array_fill_keys( array_keys( $responses ), 'rest_invalid_param' ), $codes );
	}

	/**
	 * The patterns published in the schema of the routes use only the syntax that PHP (PCRE, used by WordPress)
	 * and JSON Schema clients (ECMA-262) read the same way: no PCRE-only anchors such as `\A`, `\z`, `\Z`.
	 */
	public function test_the_published_patterns_are_portable() {
		$routes   = rest_get_server()->get_routes( Admin_Routes::NAMESPACE );
		$patterns = array();
		foreach ( array( 'catalog', 'preview', 'items' ) as $route ) {
			array_walk_recursive(
				$routes[ '/' . Admin_Routes::NAMESPACE . '/' . $route ],
				static function ( $value, $key ) use ( &$patterns, $route ) {
					if ( 'pattern' === $key ) {
						$patterns[] = array( $route, $value );
					}
				}
			);
		}

		$this->assertNotEmpty( $patterns );
		foreach ( $patterns as list( $route, $pattern ) ) {
			$this->assertDoesNotMatchRegularExpression( '/\\\\[AzZG]/', $pattern, $route );
		}
	}

	/**
	 * Post type values that must not pass the pattern.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function hostile_post_type_provider(): array {
		return array(
			'line break after the name' => array( "post\n" ),
			'line break before'         => array( "\npost" ),
			'array'                     => array( array( 'post' ) ),
			'markup'                    => array( '<b>post</b>' ),
		);
	}

	/**
	 * The catalog accepts up to 100 meta keys of up to 191 characters, and refuses more keys, a longer key or
	 * a key that is not a string.
	 */
	public function test_catalog_meta_keys_at_the_limits() {
		wp_set_current_user( self::$admin );
		$keys = array();
		for ( $i = 0; $i < 100; $i++ ) {
			$keys[] = 'key_' . $i;
		}
		$longest = str_repeat( 'k', 191 );

		$this->assertSame( 200, $this->catalog( array( 'post_types' => array( 'post' ), 'meta_keys' => $keys ) )->get_status() );
		$response = $this->catalog( array( 'post_types' => array( 'post' ), 'meta_keys' => array( $longest ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( 'meta.' . $longest, array_column( $response->get_data()['sources'], 'id' ) );
		$this->assertSame( array(), $response->get_data()['refused_meta_keys'] );

		$keys[] = 'key_100';
		$this->assertSame( 400, $this->catalog( array( 'post_types' => array( 'post' ), 'meta_keys' => $keys ) )->get_status(), 'too many keys' );
		$this->assertSame( 400, $this->catalog( array( 'post_types' => array( 'post' ), 'meta_keys' => array( $longest . 'k' ) ) )->get_status(), 'too long' );
		$this->assertSame( 400, $this->catalog( array( 'post_types' => array( 'post' ), 'meta_keys' => array( array( 'nested' ) ) ) )->get_status(), 'not a string' );
	}

	/**
	 * A meta key with markup or a line break is not a source: it is given back as refused, as plain data.
	 */
	public function test_catalog_refuses_meta_keys_with_markup_or_line_breaks() {
		wp_set_current_user( self::$admin );
		$hostile = array( '<script>alert(1)</script>', "place\n", '<img src=x onerror=alert(1)>' );

		$response = $this->catalog( array( 'post_types' => array( 'post' ), 'meta_keys' => $hostile ) );
		$data     = $response->get_data();
		$ids      = array_column( $data['sources'], 'id' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $hostile, $data['refused_meta_keys'] );
		foreach ( $hostile as $key ) {
			$this->assertNotContains( 'meta.' . $key, $ids, $key );
		}
	}
}
