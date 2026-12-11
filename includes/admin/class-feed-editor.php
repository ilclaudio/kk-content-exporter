<?php
/**
 * Editor of a feed: the settings box and the saving of the form.
 *
 * @package KKCE
 */

namespace KKCE\Admin;

use KKCE\Arrays;
use KKCE\Feed_Form;
use KKCE\Feed_Meta;
use KKCE\Feed_Post_Type;
use KKCE\Feed_Validator;
use KKCE\Plugin;
use KKCE\Settings;
use KKCE\Sources\Catalog_Factory;
use KKCE\Sources\Exportable_Post_Types;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the "Feed settings" box to the editor of a `kkce_feed` and saves it.
 *
 * The name of the feed is the native title. Everything else is in one native meta box: slug, source
 * post types (one checkbox each), access, active flag and items per page. The post types are saved
 * as a multiple meta: when the list changes, its rows are deleted and written again.
 *
 * Saving works in two steps of the same request. `wp_insert_post_data` verifies the nonce and the
 * capability, processes the form with the pure `Feed_Form` and sets the slug (`post_name`) of the
 * feed; `save_post_kkce_feed` then writes the meta. Fields that are refused keep their previous value
 * and are listed in a notice shown once, after the redirect. The slug is never renamed silently: a
 * slug that is invalid, reserved or used by another feed is refused.
 *
 * @phpstan-import-type FormValues from Feed_Form
 */
final class Feed_Editor {

	/**
	 * Name of the array that holds the fields of the form.
	 */
	public const FIELD = 'kkce_feed';

	/**
	 * Name of the nonce field.
	 */
	public const NONCE_FIELD = 'kkce_feed_nonce';

	/**
	 * Identifier of the meta box.
	 */
	public const META_BOX_ID = 'kkce_feed_settings';

	/**
	 * Handle of the editor script and of its style.
	 */
	public const SCRIPT_HANDLE = 'kkce-feed-editor';

	/**
	 * Placeholder of the slug in the address template given to the editor script.
	 */
	public const SLUG_PLACEHOLDER = '__kkce_slug__';

	/**
	 * Above this number of post types, the box offers a filter of the checkboxes.
	 */
	public const FILTER_THRESHOLD = 10;

	/**
	 * Prefix of the nonce action; the ID of the feed is appended, so a nonce is valid for one feed.
	 */
	private const NONCE_ACTION = 'kkce_save_feed_';

	/**
	 * Seconds for which the errors of a save are kept to be shown after the redirect.
	 */
	private const NOTICE_LIFETIME = 60;

	/**
	 * Seconds the errors of a refused mapping are kept for the editor.
	 */
	private const REFUSED_LIFETIME = 600;

	/**
	 * ID of the feed processed by the current request, 0 when none.
	 *
	 * @var int
	 */
	private static int $pending_id = 0;

	/**
	 * Values to save for the feed processed by the current request.
	 *
	 * @var FormValues|null
	 */
	private static ?array $pending_values = null;

	/**
	 * Errors found in the current request, field => error code.
	 *
	 * @var array<string, string>
	 */
	private static array $pending_errors = array();

	/**
	 * Mapping sent with the request being saved: its text, its errors and its rows; null without the field.
	 *
	 * @var array{text: string, errors: list<array{row: int, field: string, code: string}>, rows: int}|null
	 */
	private static ?array $pending_mapping = null;

	/**
	 * Registers the settings box. Hooked on `add_meta_boxes_kkce_feed`.
	 *
	 * @return void
	 */
	public static function add_meta_box(): void {
		add_meta_box(
			self::META_BOX_ID,
			esc_html__( 'Feed settings', 'kk-content-exporter' ),
			array( self::class, 'render_meta_box' ),
			Feed_Post_Type::POST_TYPE,
			'normal',
			'high'
		);
	}

	/**
	 * Loads the editor script and its style on the screens that edit or create a feed, and nowhere else.
	 * Hooked on `admin_enqueue_scripts`.
	 *
	 * The script updates the address of the feed while the slug is typed and asks for confirmation
	 * before leaving the page with unsaved changes in the settings box. The box works without it. The style
	 * draws the status as an on/off switch.
	 *
	 * @param mixed $hook_suffix Admin page being loaded.
	 * @return void
	 */
	public static function enqueue_assets( $hook_suffix ): void {
		if ( ! self::is_feed_screen( $hook_suffix ) ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			plugins_url( 'assets/js/feed-editor.js', KKCE_PLUGIN_FILE ),
			array(),
			KKCE_VERSION,
			array( 'in_footer' => true )
		);
		wp_enqueue_style(
			self::SCRIPT_HANDLE,
			plugins_url( 'assets/css/feed-editor.css', KKCE_PLUGIN_FILE ),
			array(),
			KKCE_VERSION
		);
	}

	/**
	 * Whether the admin page being loaded edits or creates a feed: the only screens that load the
	 * scripts of the feed editor.
	 *
	 * @param mixed $hook_suffix Admin page being loaded (`admin_enqueue_scripts`).
	 * @return bool
	 */
	public static function is_feed_screen( $hook_suffix ): bool {
		if ( 'post.php' !== $hook_suffix && 'post-new.php' !== $hook_suffix ) {
			return false;
		}

		$screen = get_current_screen();

		return null !== $screen && Feed_Post_Type::POST_TYPE === $screen->post_type;
	}

	/**
	 * Post types shown as checkboxes: the selectable ones and, after them, the saved ones that are no
	 * longer selectable (their plugin deactivated, or no longer public).
	 *
	 * A saved post type that is not selectable stays checked and is kept on save until the administrator
	 * unchecks it, so a feed never loses a source without notice. A post type that is neither selectable
	 * nor saved is refused.
	 *
	 * @param string[] $saved Post types saved for the feed.
	 * @return array<string, string> Post type key => label.
	 *
	 * @phpstan-param list<string> $saved
	 */
	private static function source_choices( array $saved ): array {
		$choices = Exportable_Post_Types::selectable();

		foreach ( $saved as $name ) {
			if ( ! isset( $choices[ $name ] ) ) {
				/* translators: %s: key of a post type saved for the feed that no longer exists or is no longer public. */
				$choices[ $name ] = sprintf( __( '%s (not available)', 'kk-content-exporter' ), $name );
			}
		}

		return $choices;
	}

	/**
	 * Prints the settings box.
	 *
	 * @param mixed $post The feed being edited.
	 * @return void
	 */
	public static function render_meta_box( $post ): void {
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$values = self::current_values( $post->ID );

		wp_nonce_field( self::NONCE_ACTION . $post->ID, self::NONCE_FIELD );
		?>
		<p class="description kkce-box-intro"><?php esc_html_e( 'A feed is a read-only JSON address that an external program (for example an importer on another site) reads to copy your published content. Here you choose its address, the post types it exports, who can read it, how many items each page contains and whether it is enabled. What each item contains is chosen in the "Mapping" box below.', 'kk-content-exporter' ); ?></p>
		<table class="form-table" role="presentation">
			<tbody>
				<tr>
					<th scope="row"><label for="kkce-feed-slug"><?php esc_html_e( 'Slug', 'kk-content-exporter' ); ?> <?php self::print_required_marker(); ?></label></th>
					<td>
						<input type="text" id="kkce-feed-slug" name="<?php echo esc_attr( self::FIELD ); ?>[slug]" value="<?php echo esc_attr( $values['slug'] ); ?>" class="regular-text" maxlength="<?php echo esc_attr( (string) Feed_Validator::SLUG_MAX_LENGTH ); ?>" autocomplete="off" aria-required="true" aria-describedby="kkce-feed-slug-help kkce-feed-url-help">
						<p class="description" id="kkce-feed-slug-help"><?php esc_html_e( 'Last part of the address of the feed. Lowercase letters, digits and dashes.', 'kk-content-exporter' ); ?></p>
						<?php self::render_address( $values['slug'] ); ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Source', 'kk-content-exporter' ); ?> <?php self::print_required_marker(); ?></th>
					<td>
						<?php $choices = self::source_choices( $values['post_types'] ); ?>
						<?php if ( count( $choices ) > self::FILTER_THRESHOLD ) : ?>
							<?php // Shown by the editor script: without it, every checkbox stays visible. ?>
							<p class="kkce-post-type-filter" hidden>
								<label for="kkce-post-type-filter"><?php esc_html_e( 'Filter post types', 'kk-content-exporter' ); ?></label>
								<input type="search" id="kkce-post-type-filter" class="regular-text" autocomplete="off" aria-controls="kkce-feed-post-types" aria-describedby="kkce-post-type-filter-help">
								<span class="description" id="kkce-post-type-filter-help"><?php esc_html_e( 'Shows only the post types whose name contains the text. Checked post types are always shown.', 'kk-content-exporter' ); ?></span>
							</p>
						<?php endif; ?>
						<fieldset id="kkce-feed-post-types" aria-describedby="kkce-feed-post-types-help">
							<legend class="screen-reader-text"><span><?php esc_html_e( 'Source post types', 'kk-content-exporter' ); ?></span></legend>
							<?php foreach ( $choices as $name => $label ) : ?>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::FIELD ); ?>[post_types][]" value="<?php echo esc_attr( $name ); ?>"<?php checked( in_array( $name, $values['post_types'], true ) ); ?>>
									<?php echo esc_html( $label ); ?>
								</label><br>
							<?php endforeach; ?>
						</fieldset>
						<p class="description" id="kkce-feed-post-types-help"><?php esc_html_e( 'The post types whose published content the feed exports. Items of different types share the same response, order and pages.', 'kk-content-exporter' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Access', 'kk-content-exporter' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><span><?php esc_html_e( 'Access', 'kk-content-exporter' ); ?></span></legend>
							<label>
								<input type="radio" name="<?php echo esc_attr( self::FIELD ); ?>[access]" value="<?php echo esc_attr( Feed_Meta::ACCESS_PUBLIC ); ?>"<?php checked( $values['access'], Feed_Meta::ACCESS_PUBLIC ); ?>>
								<?php esc_html_e( 'Public: anyone can read the feed', 'kk-content-exporter' ); ?>
							</label><br>
							<label>
								<input type="radio" name="<?php echo esc_attr( self::FIELD ); ?>[access]" value="<?php echo esc_attr( Feed_Meta::ACCESS_AUTHENTICATED ); ?>"<?php checked( $values['access'], Feed_Meta::ACCESS_AUTHENTICATED ); ?>>
								<?php esc_html_e( 'Authenticated: only an authorized user can read the feed', 'kk-content-exporter' ); ?>
							</label>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="kkce-feed-per-page"><?php esc_html_e( 'Items per page', 'kk-content-exporter' ); ?></label></th>
					<td>
						<input type="number" id="kkce-feed-per-page" name="<?php echo esc_attr( self::FIELD ); ?>[per_page]" value="<?php echo esc_attr( (string) $values['per_page'] ); ?>" min="1" step="1" class="small-text">
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Status', 'kk-content-exporter' ); ?></th>
					<td>
						<?php // An on/off switch: a real checkbox, so it is saved as before and works without JavaScript. ?>
						<label for="kkce-feed-active" class="kkce-switch-label">
							<input type="checkbox" id="kkce-feed-active" class="kkce-switch" role="switch" name="<?php echo esc_attr( self::FIELD ); ?>[active]" value="1"<?php checked( $values['active'] ); ?> aria-describedby="kkce-feed-active-help">
							<?php esc_html_e( 'Enable the feed', 'kk-content-exporter' ); ?>
						</label>
						<p class="description" id="kkce-feed-active-help"><?php esc_html_e( 'A feed needs a slug and at least one source post type to be enabled.', 'kk-content-exporter' ); ?></p>
					</td>
				</tr>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Processes the form while the feed is being saved and sets its slug.
	 *
	 * Hooked on `wp_insert_post_data`, which runs for every post type: the function leaves everything
	 * else untouched, and also saves from other places (quick edit, trash, autosave, code) that do
	 * not carry a valid nonce of the feed editor.
	 *
	 * @param mixed $data    Slashed post data about to be saved.
	 * @param mixed $postarr Post data given to `wp_insert_post()`.
	 * @return mixed The post data, with the slug of the feed when the form is valid for this request.
	 */
	public static function filter_post_data( $data, $postarr ) {
		self::reset_pending();

		if ( ! is_array( $data ) || ! is_array( $postarr ) || Feed_Post_Type::POST_TYPE !== ( $data['post_type'] ?? null ) ) {
			return $data;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return $data;
		}

		$post_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		$nonce   = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';

		if ( $post_id < 1 || '' === $nonce || false === wp_verify_nonce( $nonce, self::NONCE_ACTION . $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return $data;
		}

		// The fields must arrive as a set of fields. Anything else (a tampered request) is refused as a whole and
		// reported: the feed keeps every saved value, instead of reading every field as absent and being disabled.
		// Unknown names inside the set are ignored, never stored (exception recorded in CODING_STANDARDS).
		if ( ! isset( $_POST[ self::FIELD ] ) || ! is_array( $_POST[ self::FIELD ] ) ) {
			$current              = self::current_values( $post_id );
			self::$pending_id     = $post_id;
			self::$pending_values = $current;
			self::$pending_errors = array( 'form' => Feed_Validator::ERROR_NOT_ALLOWED );
			$data['post_name']    = $current['slug'];

			return $data;
		}

		// Every value is validated as it arrives, never cleaned first: a text sanitizer would repair a wrong value into
		// an allowed one ('pub<b>lic' or 'pub%41lic' into 'public', 'po<i></i>st' into 'post', '5<b>0' into 50, '1<b>'
		// into on), which must instead be refused, keeping the saved value. filter_var() gives back the exact value
		// when it has the expected form and false otherwise (a list included); Feed_Form then compares it strictly
		// with the allowed values.

		// No checkbox checked sends nothing: an empty list. A value that is not a list (a tampered request: a
		// scalar or a map with keys) becomes null, which the validation refuses, keeping the saved list. An element
		// that is not a post type key becomes false, which refuses the whole list.
		$post_types = array();
		if ( isset( $_POST[ self::FIELD ]['post_types'] ) ) {
			// FILTER_REQUIRE_ARRAY keeps the keys, so the shape is checked on the filtered value.
			$filtered = is_array( $_POST[ self::FIELD ]['post_types'] )
				? filter_var(
					wp_unslash( $_POST[ self::FIELD ]['post_types'] ),
					FILTER_VALIDATE_REGEXP,
					array(
						'options' => array( 'regexp' => Feed_Validator::POST_TYPE_PATTERN ),
						'flags'   => FILTER_REQUIRE_ARRAY,
					)
				)
				: null;
			// sanitize_key() changes no valid key (the pattern allows only its characters); a refused element stays false.
			$post_types = is_array( $filtered ) && Arrays::is_list( $filtered )
				? array_map( static fn( $type ) => is_string( $type ) ? sanitize_key( $type ) : $type, $filtered )
				: null;
		}

		// Access: exactly one of the two values, otherwise '' (refused by Feed_Form).
		$access = '';
		if ( isset( $_POST[ self::FIELD ]['access'] ) ) {
			$valid  = filter_var(
				wp_unslash( $_POST[ self::FIELD ]['access'] ),
				FILTER_VALIDATE_REGEXP,
				array( 'options' => array( 'regexp' => '/\A(?:' . Feed_Meta::ACCESS_PUBLIC . '|' . Feed_Meta::ACCESS_AUTHENTICATED . ')\z/' ) )
			);
			$access = is_string( $valid ) ? sanitize_key( $valid ) : '';
		}

		// Status: a checkbox. Not sent means off; sent, it must be exactly '1', otherwise null (refused by Feed_Form,
		// which keeps the saved status).
		$active = false;
		if ( isset( $_POST[ self::FIELD ]['active'] ) ) {
			$valid  = filter_var( wp_unslash( $_POST[ self::FIELD ]['active'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A1\z/' ) ) );
			$active = '1' === $valid ? true : null;
		}

		// Items per page: a whole number, read by FILTER_VALIDATE_INT (spaces around it and a leading plus are
		// accepted, as documented); anything else gives '' (refused by Feed_Form).
		$per_page = '';
		if ( isset( $_POST[ self::FIELD ]['per_page'] ) ) {
			$valid    = filter_var( wp_unslash( $_POST[ self::FIELD ]['per_page'] ), FILTER_VALIDATE_INT );
			$per_page = is_int( $valid ) ? (string) intval( $valid ) : '';
		}

		// The submitted slug is validated, never repaired: filter_var() gives it back unchanged when it has the
		// format of a slug (spaces at the ends are trimmed by Feed_Form), and false otherwise (tags, encoded
		// octets, line breaks, a list), which becomes the format error and keeps the stored slug. Feed_Form then
		// checks length, reserved words and uniqueness.
		$slug = '';
		if ( isset( $_POST[ self::FIELD ]['slug'] ) ) {
			$valid = filter_var(
				wp_unslash( $_POST[ self::FIELD ]['slug'] ),
				FILTER_VALIDATE_REGEXP,
				array( 'options' => array( 'regexp' => '/\A\s*(?:' . Feed_Validator::SLUG_PATTERN . ')?\s*\z/' ) )
			);
			// sanitize_text_field() only trims the spaces the pattern allows at the ends, as Feed_Form does.
			$slug = is_string( $valid ) ? sanitize_text_field( $valid ) : '!';
		}

		$input = array(
			'slug'       => $slug,
			'post_types' => $post_types,
			'access'     => $access,
			'active'     => $active,
			'per_page'   => $per_page,
		);

		$current = self::current_values( $post_id );
		$result  = Feed_Form::process(
			$input,
			array(
				'slug_is_taken'      => static fn( string $slug ): bool => Feed_Post_Type::slug_is_taken( $slug, $post_id ),
				'allowed_post_types' => array_keys( self::source_choices( $current['post_types'] ) ),
				'max_per_page'       => Settings::get()['max_per_page'],
				'current'            => $current,
			)
		);

		// The mapping is a JSON document: a text sanitizer would break its syntax. sanitize_submitted_mapping() decodes
		// it, rebuilds a valid mapping from the known rules, sources and types, sanitizes its free texts field by field
		// (wp_kses_post() or plain text), and drops a refused one. Without the field (the editor works without
		// JavaScript) the saved mapping is not touched.
		$mapping = isset( $_POST[ self::FIELD ]['mapping'] )
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON document, sanitized field by field by the method it is passed to.
			? self::sanitize_submitted_mapping( wp_unslash( $_POST[ self::FIELD ]['mapping'] ), $result['values']['post_types'] )
			: null;

		$rows   = null !== $mapping && array() === $mapping['errors'] ? $mapping['rows'] : count( Feed_Meta::mapping( $post_id )['rows'] );
		$result = Feed_Form::require_rows( $result, $rows > 0 );
		if ( null !== $mapping && array() !== $mapping['errors'] ) {
			$result['errors']['mapping'] = 'not_saved';
		}

		self::$pending_id      = $post_id;
		self::$pending_values  = $result['values'];
		self::$pending_errors  = $result['errors'];
		self::$pending_mapping = $mapping;

		$data['post_name'] = $result['values']['slug'];

		return $data;
	}

	/**
	 * Writes the configuration meta of the feed processed by this request.
	 *
	 * Hooked on `save_post_kkce_feed`. It does nothing when `filter_post_data()` did not accept the
	 * request, so a save without a valid nonce or capability never touches the meta.
	 *
	 * @param mixed $post_id ID of the feed.
	 * @return void
	 */
	public static function save( $post_id ): void {
		$post_id = (int) $post_id;
		$values  = self::$pending_values;

		if ( $post_id < 1 || self::$pending_id !== $post_id || null === $values ) {
			return;
		}

		// Compares the stored rows, not the clean list: empty or duplicate rows are rewritten too.
		if ( get_post_meta( $post_id, Feed_Meta::META_POST_TYPE, false ) !== $values['post_types'] ) {
			delete_post_meta( $post_id, Feed_Meta::META_POST_TYPE );
			foreach ( $values['post_types'] as $post_type ) {
				add_post_meta( $post_id, Feed_Meta::META_POST_TYPE, $post_type );
			}
		}
		update_post_meta( $post_id, Feed_Meta::META_ACCESS, $values['access'] );
		update_post_meta( $post_id, Feed_Meta::META_ACTIVE, $values['active'] );
		update_post_meta( $post_id, Feed_Meta::META_PER_PAGE, $values['per_page'] );
		if ( '' !== $values['slug'] ) {
			// The feed has an address again: the warning of the slug lost on restore is no longer true.
			delete_post_meta( $post_id, Feed_Meta::META_TAKEN_SLUG );
		}

		$mapping = self::$pending_mapping;
		if ( null !== $mapping && array() === $mapping['errors'] ) {
			Feed_Meta::save_mapping( $post_id, $mapping['text'] );
			delete_transient( self::refused_key( $post_id ) );
		} elseif ( null !== $mapping ) {
			// Only the errors, never the refused text (WordPress.org review of 2026-12-02): the saved mapping stays,
			// and the editor lists what was wrong with the mapping that was sent.
			set_transient( self::refused_key( $post_id ), self::refused_errors( $mapping['errors'] ), self::REFUSED_LIFETIME );
		}

		if ( array() === self::$pending_errors ) {
			delete_transient( self::notice_key( $post_id ) );
		} else {
			set_transient( self::notice_key( $post_id ), self::$pending_errors, self::NOTICE_LIFETIME );
		}

		self::reset_pending();
	}

	/**
	 * Shows, on the screen of the editor, a warning while the feed is enabled but not published, and, once,
	 * the errors of the last save of the feed.
	 *
	 * Hooked on `admin_notices`.
	 *
	 * @return void
	 */
	public static function render_notices(): void {
		$screen = get_current_screen();

		if ( null === $screen || 'post' !== $screen->base || Feed_Post_Type::POST_TYPE !== $screen->post_type ) {
			return;
		}

		$post = get_post();
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		if ( Feed_Post_Type::is_enabled_but_unpublished( $post->ID ) ) {
			printf(
				'<div class="notice notice-warning kkce-not-published"><p>%s</p></div>',
				esc_html__( 'This feed is enabled but not published: its address answers with a "not found" error until the feed is published.', 'kk-content-exporter' )
			);
		}

		$taken = get_post_meta( $post->ID, Feed_Meta::META_TAKEN_SLUG, true );
		if ( '' === $post->post_name && is_string( $taken ) && '' !== $taken ) {
			printf(
				'<div class="notice notice-warning kkce-taken-slug"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: slug of the feed before it was moved to the trash. */
						__( 'This feed was restored from the trash without its address: another feed now uses the slug "%s". Choose another slug to enable it.', 'kk-content-exporter' ),
						$taken
					)
				)
			);
		}

		$key    = self::notice_key( $post->ID );
		$errors = get_transient( $key );
		if ( ! is_array( $errors ) ) {
			return;
		}

		delete_transient( $key );

		foreach ( $errors as $field => $code ) {
			$message = self::error_message( (string) $field, is_string( $code ) ? $code : '' );

			if ( '' !== $message ) {
				printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $message ) );
			}
		}
	}

	/**
	 * Values currently stored for a feed, read through the sanitizers so that a damaged value gives
	 * the safe default.
	 *
	 * @param int $post_id ID of the feed.
	 * @return FormValues
	 */
	private static function current_values( int $post_id ): array {
		$post = get_post( $post_id );

		return array(
			'slug'       => $post instanceof \WP_Post ? $post->post_name : '',
			'post_types' => Feed_Meta::post_types( $post_id ),
			'access'     => Feed_Meta::sanitize_access( get_post_meta( $post_id, Feed_Meta::META_ACCESS, true ) ),
			'active'     => Feed_Meta::sanitize_active( get_post_meta( $post_id, Feed_Meta::META_ACTIVE, true ) ),
			'per_page'   => Feed_Meta::sanitize_per_page( get_post_meta( $post_id, Feed_Meta::META_PER_PAGE, true ) ),
		);
	}

	/**
	 * Prints the address of the feed under the slug field, or the reason why there is none.
	 *
	 * The address comes from `Plugin::feed_url()`, so it follows the permalink settings of the site
	 * (`/wp-json/…` or `?rest_route=…`). The `<output>` element carries what the editor script needs to
	 * update it while the slug is typed: a template of the address with a placeholder for the slug (built
	 * by `rest_url()` too, so a query string added by another plugin stays at the end) and the slug rules
	 * of the validator. The
	 * messages are printed here, already translated, and the script only shows or hides them. The
	 * uniqueness of the slug is checked only when the feed is saved.
	 *
	 * @param string $slug Saved slug.
	 * @return void
	 */
	private static function render_address( string $slug ): void {
		$state = Feed_Validator::validate_slug( $slug, array() );
		$url   = Plugin::feed_url( $slug );
		?>
		<p class="description" id="kkce-feed-url-help">
			<?php esc_html_e( 'Address of the feed:', 'kk-content-exporter' ); ?>
			<output id="kkce-feed-url" for="kkce-feed-slug" data-template="<?php echo esc_attr( rest_url( Plugin::REST_NAMESPACE . '/' . self::SLUG_PLACEHOLDER ) ); ?>" data-placeholder="<?php echo esc_attr( self::SLUG_PLACEHOLDER ); ?>" data-pattern="<?php echo esc_attr( Feed_Validator::SLUG_PATTERN ); ?>" data-max-length="<?php echo esc_attr( (string) Feed_Validator::SLUG_MAX_LENGTH ); ?>" data-reserved="<?php echo esc_attr( implode( ',', Feed_Validator::RESERVED_SLUGS ) ); ?>">
				<code<?php echo '' === $url ? ' hidden' : ''; ?>><?php echo esc_html( $url ); ?></code>
				<?php foreach ( array( Feed_Validator::ERROR_EMPTY, Feed_Validator::ERROR_FORMAT, Feed_Validator::ERROR_TOO_LONG, Feed_Validator::ERROR_RESERVED ) as $code ) : ?>
					<span data-kkce-message="<?php echo esc_attr( $code ); ?>"<?php echo $code === $state ? '' : ' hidden'; ?>><?php echo esc_html( self::error_message( 'slug', $code ) ); ?></span>
				<?php endforeach; ?>
			</output>
		</p>
		<p class="description"><?php esc_html_e( 'The address answers only while the feed is published and enabled.', 'kk-content-exporter' ); ?></p>
		<?php
	}

	/**
	 * Prints the marker of a required field: visible text, so it does not depend on color or symbols.
	 *
	 * @return void
	 */
	private static function print_required_marker(): void {
		echo '<span class="kkce-required">' . esc_html__( '(required)', 'kk-content-exporter' ) . '</span>';
	}

	/**
	 * Clears what was prepared for the previous request.
	 *
	 * @return void
	 */
	private static function reset_pending(): void {
		self::$pending_id      = 0;
		self::$pending_values  = null;
		self::$pending_errors  = array();
		self::$pending_mapping = null;
	}

	/**
	 * Name of the transient that carries the errors of a save to the next screen of the same user.
	 *
	 * @param int $post_id ID of the feed.
	 * @return string
	 */
	private static function notice_key( int $post_id ): string {
		return 'kkce_feed_errors_' . get_current_user_id() . '_' . $post_id;
	}

	/**
	 * Mapping sent with the form, checked against the catalog of the post types the feed will have.
	 *
	 * The submitted text is never kept as it is. A valid mapping is replaced by its canonical form, built by
	 * `Catalog_Validator` from the known rules, sources and types; its free texts are then sanitized as the
	 * content of a post, or as plain text when they are not HTML (`Feed_Meta::sanitize_free_texts()`, for every
	 * user) and the result is checked again, so a mapping that the sanitizing makes invalid is
	 * refused with its errors instead of being lost (`Feed_Meta::check_submitted_mapping()`, the same check as
	 * the preview). Of a refused one only its errors are kept.
	 *
	 * The text is read by `filter_post_data()`, the only caller, after the nonce and the capability are checked.
	 *
	 * @param mixed    $raw        Unslashed value of the mapping field.
	 * @param string[] $post_types Post types of the feed after this save.
	 * @return array{text: string, errors: list<array{row: int, field: string, code: string}>, rows: int}
	 *         `text` is the canonical form of a valid mapping, empty for a refused one.
	 *
	 * @phpstan-param list<string> $post_types
	 */
	private static function sanitize_submitted_mapping( $raw, array $post_types ): array {
		$result = Feed_Meta::check_submitted_mapping( $raw, Catalog_Factory::for_post_types( $post_types ) );

		$text = '';
		if ( null !== $result['mapping'] ) {
			$canonical = wp_json_encode( $result['mapping'] );
			$text      = is_string( $canonical ) ? $canonical : '';
		}

		return array(
			'text'   => $text,
			'errors' => $result['errors'],
			'rows'   => null === $result['mapping'] ? 0 : count( $result['mapping']['rows'] ),
		);
	}

	/**
	 * Key of the errors of a refused mapping, for the current user and a feed.
	 *
	 * @param int $post_id ID of the feed.
	 * @return string
	 */
	public static function refused_key( int $post_id ): string {
		return 'kkce_mapping_refused_' . get_current_user_id() . '_' . $post_id;
	}

	/**
	 * Errors of a refused mapping as they are stored and shown: a row number, and a field and a code reduced to
	 * keys. The validator writes them, but the field of an unexpected setting (`unknown_field`) is the name that
	 * was sent: it is not kept at all, so nothing typed by the user is stored and a sanitized name can never look
	 * like a setting of the format (`Key` would become `key`).
	 *
	 * @param mixed $errors Errors of the validator, or the stored value.
	 * @return list<array{row: int, field: string, code: string}>
	 */
	public static function refused_errors( $errors ): array {
		$clean = array();
		foreach ( is_array( $errors ) ? $errors : array() as $error ) {
			if ( is_array( $error ) ) {
				$code    = sanitize_key( (string) ( $error['code'] ?? '' ) );
				$clean[] = array(
					'row'   => (int) ( $error['row'] ?? -1 ),
					'field' => 'unknown_field' === $code ? '' : sanitize_key( (string) ( $error['field'] ?? '' ) ),
					'code'  => $code,
				);
			}
		}
		return $clean;
	}

	/**
	 * Message for the error of a field.
	 *
	 * @param string $field Field name.
	 * @param string $code  Error code.
	 * @return string Empty for an unknown combination.
	 */
	private static function error_message( string $field, string $code ): string {
		return match ( $field . '.' . $code ) {
			'slug.empty'          => __( 'Enter a slug for the feed.', 'kk-content-exporter' ),
			'slug.format'         => __( 'The slug can contain only lowercase letters, digits and single dashes between them.', 'kk-content-exporter' ),
			'slug.too_long'       => sprintf(
				/* translators: %d: maximum number of characters of a slug. */
				__( 'The slug can have at most %d characters.', 'kk-content-exporter' ),
				Feed_Validator::SLUG_MAX_LENGTH
			),
			'slug.reserved'       => __( 'This slug is reserved. Choose another one.', 'kk-content-exporter' ),
			'slug.taken'          => __( 'Another feed already uses this slug.', 'kk-content-exporter' ),
			'post_types.empty'    => __( 'Choose at least one source post type.', 'kk-content-exporter' ),
			'post_types.not_allowed' => __( 'One of the source post types is not available. The previous sources were kept.', 'kk-content-exporter' ),
			'access.not_allowed'  => __( 'The access value is not valid. The previous access was kept.', 'kk-content-exporter' ),
			'active.not_allowed'  => __( 'The status value is not valid. The previous status was kept.', 'kk-content-exporter' ),
			'per_page.too_large'  => sprintf(
				/* translators: %d: maximum number of items per page set in the plugin settings. */
				__( 'Items per page cannot be higher than the maximum set in the plugin settings (%d). The previous value was kept.', 'kk-content-exporter' ),
				Settings::get()['max_per_page']
			),
			'per_page.not_integer', 'per_page.too_small' => __( 'Items per page must be a whole number of at least 1. The previous value was kept.', 'kk-content-exporter' ),
			'active.incomplete'   => __( 'The feed was saved disabled: set a valid slug and at least one source post type first.', 'kk-content-exporter' ),
			'active.no_rows'      => __( 'The feed was saved disabled: add at least one row to the mapping first.', 'kk-content-exporter' ),
			'form.not_allowed'    => __( 'The settings of the feed were not sent correctly and were not saved. The previous settings were kept.', 'kk-content-exporter' ),
			'mapping.not_saved'   => __( 'The mapping was not saved: see the errors in the Mapping box. The previous mapping is still in use.', 'kk-content-exporter' ),
			default               => '',
		};
	}
}
