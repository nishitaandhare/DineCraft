<?php
/**
 * PeepSo core integrations file
 *
 * @since 1.0.0
 * @package SureTrigger
 */

namespace SureTriggers\Integrations\PeepSo;

use SureTriggers\Controllers\AutomationController;
use SureTriggers\Controllers\IntegrationsController;
use SureTriggers\Integrations\Integrations;
use SureTriggers\Traits\SingletonLoader;

/**
 * Class SureTrigger
 *
 * @package SureTriggers\Integrations\PeepSo
 */
class PeepSo extends Integrations {


	use SingletonLoader;

	/**
	 * ID
	 *
	 * @var string
	 */
	protected $id = 'PeepSo';

	/**
	 * SureTrigger constructor.
	 */
	public function __construct() {
		$this->name        = __( 'PeepSo', 'suretriggers' );
		$this->description = __( 'PeepSo is a social network plugin for WordPress that allows you to quickly add a social network.', 'suretriggers' );
		$this->icon_url    = SURE_TRIGGERS_URL . 'assets/icons/peepso.svg';

		parent::__construct();
	}

	/**
	 * Get customer context data.
	 *
	 * @param int $post_id post details.
	 * @param int $activity_id activity id.
	 *
	 * @return array
	 */
	public static function get_pp_activity_context( $post_id, $activity_id ) {

		$pp_post = get_post( $post_id );
		if ( ! $pp_post instanceof \WP_Post ) {
			return [];
		}
		$context['post_id']      = $pp_post->ID;
		$context['activity_id']  = $activity_id;
		$context['post_author']  = $pp_post->post_author;
		$context['post_content'] = $pp_post->post_content;
		$context['post_title']   = $pp_post->post_title;
		$context['post_excerpt'] = $pp_post->post_excerpt;
		$context['post_status']  = $pp_post->post_status;
		$context['post_type']    = $pp_post->post_type;

		return $context;
	}

	/**
	 * Read a raw parameter of a PeepSo AJAX request the same way PeepSo does.
	 *
	 * PeepSoInput::value() and PeepSoInput::int() read $_GET first and only
	 * fall back to $_POST, so a query-string value wins over a POST value.
	 * Reading $_POST alone would let a request validate one value here while
	 * PeepSo acts on another.
	 *
	 * @param string $name Parameter name.
	 *
	 * @return string|null The unslashed value, or null if missing or not a string.
	 */
	public static function get_request_value( $name ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PeepSo verifies its own AJAX request; callers validate the value.
		if ( isset( $_GET[ $name ] ) ) {
			$value = wp_unslash( $_GET[ $name ] );
		} elseif ( isset( $_POST[ $name ] ) ) {
			$value = wp_unslash( $_POST[ $name ] );
		} else {
			return null;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		return is_string( $value ) ? $value : null;
	}

	/**
	 * Read a whole-number parameter of a PeepSo AJAX request, with PeepSo's
	 * precedence (see get_request_value()).
	 *
	 * Only plain digits without leading zeros are accepted, so a value such as
	 * "5abc" (which PeepSo reads as 0) or "01" can't be validated here as a
	 * different number than the one PeepSo acts on.
	 *
	 * @param string $name Parameter name.
	 *
	 * @return int|null The number, or null if missing or not plain digits.
	 */
	public static function get_request_int( $name ) {
		$value = self::get_request_value( $name );

		if ( null === $value || ! ctype_digit( $value ) || (string) (int) $value !== $value ) {
			return null;
		}

		return (int) $value;
	}

	/**
	 * Read the user IDs of a PeepSo follow/unfollow AJAX request, only if
	 * the request was made by the logged-in user for their own account.
	 *
	 * The follow triggers run on `peepso_ajax_start`, before PeepSo checks
	 * the request, so the IDs in the request cannot be trusted on their own.
	 *
	 * @return array|null [ follower_id (the current user), user_id (the member followed) ] or null.
	 */
	public static function get_follow_request_ids() {
		if ( ! is_user_logged_in() ) {
			return null;
		}

		$follower_id = self::get_request_int( 'uid' );
		$user_id     = self::get_request_int( 'user_id' );

		if ( null === $follower_id || null === $user_id || get_current_user_id() !== $follower_id ) {
			return null;
		}

		if ( 0 === $user_id || $user_id === $follower_id || ! get_userdata( $user_id ) ) {
			return null;
		}

		return [ $follower_id, $user_id ];
	}

	/**
	 * Read the "follow" flag of a PeepSo follow/unfollow AJAX request.
	 *
	 * Only an exact "1" or "0" counts, so junk values can't fire a trigger.
	 *
	 * @return int 1 for follow, 0 for unfollow, -1 if missing or not valid.
	 */
	public static function get_follow_request_status() {
		$follow = self::get_request_int( 'follow' );

		if ( 1 === $follow ) {
			return 1;
		}

		if ( 0 === $follow ) {
			return 0;
		}

		return -1;
	}

	/**
	 * Run a trigger only after PeepSo has handled the AJAX request successfully.
	 *
	 * The triggers listen on `peepso_ajax_start`, which runs before PeepSo checks
	 * its nonce and permissions and before it saves anything. PeepSo fires
	 * `peepso_ajax_before_send` with the response once the request was handled
	 * (a failed nonce check stops the request before that), so the trigger is
	 * held until then and dropped if PeepSo reports a failure.
	 *
	 * @param string $trigger Trigger name.
	 * @param array  $context Trigger context.
	 *
	 * @return void
	 */
	public static function fire_when_request_succeeds( $trigger, $context ) {
		add_action(
			'peepso_ajax_before_send',
			function ( $resp ) use ( $trigger, $context ) {
				if ( ! is_object( $resp ) || ! method_exists( $resp, 'is_success' ) || ! $resp->is_success()
					|| ( method_exists( $resp, 'has_errors' ) && $resp->has_errors() ) ) {
					return;
				}

				AutomationController::sure_trigger_handle_trigger(
					[
						'trigger' => $trigger,
						'context' => $context,
					]
				);
			}
		);
	}

	/**
	 * Read the profile owner of a PeepSo profile-field AJAX request, only if
	 * the logged-in user is that user or is allowed to edit them.
	 *
	 * @return int|null The profile owner's user ID, or null.
	 */
	public static function get_profile_request_user_id() {
		if ( ! is_user_logged_in() ) {
			return null;
		}

		$user_id = self::get_request_int( 'view_user_id' );

		if ( null === $user_id || 0 === $user_id || ! get_userdata( $user_id ) ) {
			return null;
		}

		if ( get_current_user_id() !== $user_id && ! current_user_can( 'edit_user', $user_id ) ) {
			return null;
		}

		return $user_id;
	}

	/**
	 * Is Plugin depended on plugin is installed or not.
	 *
	 * @return bool
	 */
	public function is_plugin_installed() {
		return class_exists( 'PeepSo' );
	}

}

IntegrationsController::register( PeepSo::class );
