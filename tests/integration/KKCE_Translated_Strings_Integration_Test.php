<?php
/**
 * Integration tests of the translated strings that WordPress prints without escaping.
 *
 * @package KKCE
 */

use KKCE\Admin\Feed_Editor;
use KKCE\Admin\Feed_List;
use KKCE\Admin\Guide_Page;
use KKCE\Admin\Mapping_Box;
use KKCE\Admin\Settings_Page;
use KKCE\Feed_Post_Type;
use KKCE\Settings;

/**
 * Some functions of WordPress print the strings they receive as they are (`settings_errors()`,
 * `do_settings_fields()`, the titles of the meta boxes, the headers of the list columns, the titles of the
 * submenus): the plugin escapes its translated strings before giving them, so a translation that contains
 * markup is shown as text.
 */
class KKCE_Translated_Strings_Integration_Test extends WP_UnitTestCase {

	/**
	 * Translation that wraps every string of the plugin in markup.
	 */
	private const MARKUP = '<img src=x onerror=alert(1)>';

	/**
	 * Every string of the plugin is translated with markup; an administrator is signed in.
	 */
	public function set_up() {
		parent::set_up();

		add_filter(
			'gettext',
			static fn( $translation, $text, $domain ) => 'kk-content-exporter' === $domain ? self::MARKUP . $text : $translation,
			10,
			3
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Cleans the globals filled by the Settings API, the meta boxes and the menus.
	 */
	public function tear_down() {
		global $wp_settings_errors, $wp_settings_fields, $wp_meta_boxes, $submenu, $current_screen;
		$wp_settings_errors = array();
		$wp_settings_fields = array();
		$wp_meta_boxes      = null;
		$submenu            = array();
		$current_screen     = null;

		parent::tear_down();
	}

	/**
	 * Asserts that a text printed as it is by WordPress holds the escaped translation, never markup.
	 *
	 * @param mixed  $printed Text given to WordPress.
	 * @param string $what    What the text is.
	 * @return void
	 */
	private function assert_escaped( $printed, string $what ): void {
		$this->assertIsString( $printed, $what );
		$this->assertStringNotContainsString( '<', $printed, $what );
		$this->assertStringContainsString( esc_html( self::MARKUP ), $printed, $what . ': the translation is kept, as text.' );
	}

	/**
	 * The error of an invalid setting, printed by settings_errors().
	 */
	public function test_settings_errors_are_escaped() {
		Settings::sanitize_option( array_merge( Settings::defaults(), array( 'max_per_page' => 'x' ) ) );

		$errors = get_settings_errors( Settings::OPTION );
		$this->assertNotEmpty( $errors );
		foreach ( $errors as $error ) {
			$this->assert_escaped( $error['message'], 'Settings error' );
		}
	}

	/**
	 * The titles of the fields of the settings page, printed by do_settings_fields().
	 */
	public function test_settings_field_titles_are_escaped() {
		Settings_Page::register_settings();

		$fields = $GLOBALS['wp_settings_fields'][ Settings_Page::MENU_SLUG ] ?? array();
		$this->assertNotEmpty( $fields );
		foreach ( $fields as $section ) {
			foreach ( $section as $id => $field ) {
				$this->assert_escaped( $field['title'], $id );
			}
		}
	}

	/**
	 * The titles of the two meta boxes of the feed editor.
	 */
	public function test_meta_box_titles_are_escaped() {
		set_current_screen( 'kkce_feed' );

		Feed_Editor::add_meta_box();
		Mapping_Box::add_meta_box();

		$boxes = $GLOBALS['wp_meta_boxes']['kkce_feed']['normal'];
		$this->assert_escaped( $boxes['high'][ Feed_Editor::META_BOX_ID ]['title'], 'Feed settings box' );
		$this->assert_escaped( $boxes['default'][ Mapping_Box::META_BOX_ID ]['title'], 'Mapping box' );
	}

	/**
	 * The headers of the columns of the list of the feeds; the columns of WordPress are kept as they are.
	 */
	public function test_list_column_headers_are_escaped() {
		$columns = Feed_List::columns( array( 'cb' => '<input type="checkbox" />', 'title' => 'Title' ) );

		$this->assertSame( '<input type="checkbox" />', $columns['cb'] );
		foreach ( array( Feed_List::COLUMN_ENDPOINT, Feed_List::COLUMN_SOURCE, Feed_List::COLUMN_ACCESS, Feed_List::COLUMN_STATUS ) as $key ) {
			$this->assert_escaped( $columns[ $key ], $key );
		}
	}

	/**
	 * The titles of the submenus of the settings and of the guide.
	 */
	public function test_submenu_titles_are_escaped() {
		Settings_Page::add_menu();
		Guide_Page::add_menu();

		$items = $GLOBALS['submenu']['edit.php?post_type=kkce_feed'] ?? array();
		$this->assertCount( 2, $items );
		foreach ( $items as $item ) {
			$this->assert_escaped( $item[0], (string) $item[2] );
		}
	}

	/**
	 * The labels of the feed post type that WordPress prints as they are: in the submenu, in the list table
	 * and in its search box.
	 */
	public function test_printed_post_type_labels_are_escaped() {
		Feed_Post_Type::register();
		$labels = get_post_type_object( Feed_Post_Type::POST_TYPE )->labels;

		// Registered again without the markup translation, so that the next tests see the usual labels.
		remove_all_filters( 'gettext' );
		Feed_Post_Type::register();

		foreach ( array( 'add_new_item', 'search_items', 'not_found', 'not_found_in_trash', 'all_items' ) as $label ) {
			$this->assert_escaped( $labels->$label, $label );
		}
	}
}
