<?php
/**
 * UserUnfollowsMember.
 * php version 5.6
 *
 * @category UserUnfollowsMember
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */

namespace SureTriggers\Integrations\PeepSo\Triggers;

use SureTriggers\Integrations\PeepSo\PeepSo;
use SureTriggers\Integrations\WordPress\WordPress;
use SureTriggers\Traits\SingletonLoader;

/**
 * UserUnfollowsMember
 *
 * @category UserUnfollowsMember
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */
class UserUnfollowsMember {


	/**
	 * Integration type.
	 *
	 * @var string
	 */
	public $integration = 'PeepSo';

	/**
	 * Trigger name.
	 *
	 * @var string
	 */
	public $trigger = 'peepso_user_unfollows_member';

	use SingletonLoader;

	/**
	 * Constructor
	 *
	 * @since  1.0.0
	 */
	public function __construct() {
		add_filter( 'sure_trigger_register_trigger', [ $this, 'register' ] );
	}

	/**
	 * Register action.
	 *
	 * @param array $triggers trigger data.
	 * @return array
	 */
	public function register( $triggers ) {

		$triggers[ $this->integration ][ $this->trigger ] = [
			'label'         => __( 'User Unfollows PeppSo Member', 'suretriggers' ),
			'action'        => $this->trigger,
			'common_action' => 'peepso_ajax_start',
			'function'      => [ $this, 'trigger_listener' ],
			'priority'      => 10,
			'accepted_args' => 1,
		];

		return $triggers;
	}

	/**
	 * Trigger listener
	 *
	 * @param array $data Data.
	 *
	 * @return void
	 */
	public function trigger_listener( $data ) {
		if ( 'followerajax.set_follow_status' !== $data ) {
			return;
		}

		$ids = PeepSo::get_follow_request_ids();
		if ( null === $ids ) {
			return;
		}
		list( $follower_id, $user_id ) = $ids;

		$follow_status = PeepSo::get_follow_request_status();

		if ( 0 !== $follow_status ) {
			return;
		}

		$context['follower_user']  = WordPress::get_user_context( $user_id );
		$context['following_user'] = WordPress::get_user_context( $follower_id );
		$context['follow_user_id'] = $follower_id;

		// Fire only once PeepSo has checked and completed the request.
		PeepSo::fire_when_request_succeeds( $this->trigger, $context );
	}

}

UserUnfollowsMember::get_instance();
