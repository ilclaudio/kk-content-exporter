<?php
/**
 * Pure processing of the values submitted in the feed editor.
 *
 * @package KKCE
 */

namespace KKCE;

defined( 'ABSPATH' ) || exit;

/**
 * Decides, for every field of the feed editor, which value is saved and which error is reported.
 *
 * Pure logic: it calls no WordPress function. The editor reads the request, builds the context
 * (allowed post types, current values, a callback that tells whether a slug is used by another feed)
 * and saves the result.
 *
 * Rules:
 * - a field with an invalid value keeps its current value and reports an error; the other fields are
 *   still saved;
 * - the slug and at least one source post type are required: an empty slug is an error, never taken
 *   from the title, because the slug is the public address of the feed and must be chosen explicitly;
 * - the access is never guessed: an unknown value keeps the current access;
 * - the source post types are a list: duplicates are saved once; a list with one post type that is
 *   not selectable is refused as a whole and the current list is kept;
 * - a feed can be active only if it has a usable slug and at least one source post type, otherwise it
 *   is saved disabled. When the submitted slug is refused, the stored slug is kept (never renamed) but
 *   it is checked with the same rules: a stored slug that is malformed, reserved or used by another
 *   feed cannot serve an active feed;
 * - a feed can be active only with at least one row of mapping (`require_rows()`, applied by the editor once
 *   the mapping of the request is checked).
 *
 * @phpstan-type FormInput array{slug: string, post_types: mixed, access: string, active: bool|null, per_page: string}
 * @phpstan-type FormValues array{slug: string, post_types: list<string>, access: string, active: bool, per_page: int}
 * @phpstan-type FormContext array{slug_is_taken: callable(string): bool, allowed_post_types: list<string>, max_per_page: int, current: FormValues}
 */
final class Feed_Form {

	/**
	 * Error: the feed was left disabled because it has no slug or no source post type.
	 */
	public const ERROR_INCOMPLETE = 'incomplete';

	/**
	 * Error: the feed was left disabled because its mapping has no row.
	 */
	public const ERROR_NO_ROWS = 'no_rows';

	/**
	 * Processes the submitted values.
	 *
	 * @param array<string, mixed> $input   Submitted values.
	 * @param array<string, mixed> $context A callback that tells whether a slug is used by another feed,
	 *                                      the selectable post types, the global maximum of items per
	 *                                      page and the current values.
	 * @return array<string, mixed> Values to save (`values`), and the error code of every refused field (`errors`).
	 *
	 * @phpstan-param FormInput   $input
	 * @phpstan-param FormContext $context
	 * @phpstan-return array{values: FormValues, errors: array<string, string>}
	 */
	public static function process( array $input, array $context ): array {
		$current = $context['current'];
		$values  = $current;
		$errors  = array();

		$slug = trim( $input['slug'] );
		$code = Feed_Validator::validate_slug( $slug, array() );
		if ( Feed_Validator::VALID === $code && $context['slug_is_taken']( $slug ) ) {
			$code = Feed_Validator::ERROR_TAKEN;
		}
		if ( Feed_Validator::VALID === $code ) {
			$values['slug'] = $slug;
			$slug_usable    = true;
		} else {
			$errors['slug'] = $code;
			$slug_usable    = self::is_usable_slug( $current['slug'], $context['slug_is_taken'] );
		}

		$code = Feed_Validator::validate_post_types( $input['post_types'], $context['allowed_post_types'] );
		if ( Feed_Validator::VALID === $code && is_array( $input['post_types'] ) ) {
			$values['post_types'] = array_values( array_unique( $input['post_types'] ) );
		} else {
			$errors['post_types'] = $code;
		}

		$code = Feed_Validator::validate_access( $input['access'] );
		if ( Feed_Validator::VALID === $code ) {
			$values['access'] = $input['access'];
		} else {
			$errors['access'] = $code;
		}

		$code = Feed_Validator::validate_per_page( $input['per_page'], $context['max_per_page'] );
		if ( Feed_Validator::VALID === $code ) {
			$values['per_page'] = (int) $input['per_page'];
		} else {
			$errors['per_page'] = $code;
		}

		// The status is a checkbox: true when checked, false when not sent. Null means it was sent with another value:
		// refused, never read as on or off, so the current status is kept (and checked again below). When the feed
		// cannot stay enabled, the error says why it was disabled instead of saying that the status was kept.
		$active = $input['active'];
		if ( null === $active ) {
			$errors['active'] = Feed_Validator::ERROR_NOT_ALLOWED;
			$active           = $current['active'];
		}

		$values['active'] = false;
		if ( $active ) {
			if ( $slug_usable && array() !== $values['post_types'] ) {
				$values['active'] = true;
			} else {
				$errors['active'] = self::ERROR_INCOMPLETE;
			}
		}

		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * Applies the rule "an active feed has at least one row of mapping" to the result of `process()`.
	 *
	 * @param array<string, mixed> $result   Result of `process()`.
	 * @param bool                 $has_rows Whether the mapping the feed will have after the save has rows.
	 * @return array<string, mixed> The result, with the feed disabled and the error `no_rows` when it was
	 *                              going to be active without rows.
	 *
	 * @phpstan-param array{values: FormValues, errors: array<string, string>} $result
	 * @phpstan-return array{values: FormValues, errors: array<string, string>}
	 */
	public static function require_rows( array $result, bool $has_rows ): array {
		if ( $has_rows || ! $result['values']['active'] ) {
			return $result;
		}

		$result['values']['active'] = false;
		$result['errors']['active'] = self::ERROR_NO_ROWS;

		return $result;
	}

	/**
	 * Mark that WordPress adds to the slug of a post in the trash, and removes on restore.
	 */
	private const TRASHED_SUFFIX = '__trashed';

	/**
	 * The slug a feed keeps when it is written outside its editor (Quick Edit, code, another plugin), where only
	 * the editor may change the public address of a feed (decision of 2026-11-09).
	 *
	 * - Moving to the trash: what WordPress proposes (the slug moved aside with `__trashed`).
	 * - Restoring from the trash: the slug before the trash, never a renamed one (`news-2`); none when another
	 *   feed uses it meanwhile, so two feeds never share an address (decision of 2026-11-25). WordPress itself
	 *   does not check drafts for duplicates.
	 * - Any other write: the saved slug, also when it is empty (never one from the title).
	 *
	 * @param string                 $stored          Slug saved before this write.
	 * @param string                 $proposed        Slug that WordPress is about to save.
	 * @param string                 $previous_status Status before this write.
	 * @param string                 $new_status      Status after this write.
	 * @param callable(string): bool $slug_is_taken   Whether another feed uses a slug.
	 * @return string The slug to save.
	 */
	public static function kept_slug( string $stored, string $proposed, string $previous_status, string $new_status, callable $slug_is_taken ): string {
		if ( 'trash' === $new_status ) {
			return 'trash' === $previous_status ? $stored : $proposed;
		}

		if ( 'trash' !== $previous_status ) {
			return $stored;
		}

		$restored = str_ends_with( $stored, self::TRASHED_SUFFIX ) ? substr( $stored, 0, -strlen( self::TRASHED_SUFFIX ) ) : $stored;

		return '' !== $restored && $slug_is_taken( $restored ) ? '' : $restored;
	}

	/**
	 * Whether a stored slug can still serve an active feed: well formed, not reserved and not used by
	 * another feed.
	 *
	 * The stored slug is not always one that the editor accepted: WordPress gives the old slug back
	 * when a feed is restored from the trash (without checking drafts for duplicates), and generates
	 * one from the title when a published post has none.
	 *
	 * @param string                 $slug          Stored slug.
	 * @param callable(string): bool $slug_is_taken Whether another feed uses a slug.
	 * @return bool
	 */
	private static function is_usable_slug( string $slug, callable $slug_is_taken ): bool {
		return Feed_Validator::VALID === Feed_Validator::validate_slug( $slug, array() ) && ! $slug_is_taken( $slug );
	}
}
