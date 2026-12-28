<?php
/**
 * CreateMembership.
 * php version 5.6
 *
 * @category CreateMembership
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */

namespace SureTriggers\Integrations\SureMembers\Actions;

use Exception;
use SureTriggers\Integrations\AutomateAction;
use SureTriggers\Integrations\WordPress\WordPress;
use SureTriggers\Traits\SingletonLoader;

/**
 * CreateMembership
 *
 * @category CreateMembership
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */
class CreateMembership extends AutomateAction {

	/**
	 * Integration type.
	 *
	 * @var string
	 */
	public $integration = 'SureMembers';

	/**
	 * Action name.
	 *
	 * @var string
	 */
	public $action = 'create_membership';

	use SingletonLoader;

	/**
	 * Register a action.
	 *
	 * @param array $actions actions.
	 * @return array
	 */
	public function register( $actions ) {
		$actions[ $this->integration ][ $this->action ] = [
			'label'    => __( 'Create Membership', 'suretriggers' ),
			'action'   => $this->action,
			'function' => [ $this, 'action_listener' ],
		];
		return $actions;
	}

	/**
	 * Action listener.
	 *
	 * @param int   $user_id user_id.
	 * @param int   $automation_id automation_id.
	 * @param array $fields fields.
	 * @param array $selected_options selectedOptions.
	 * @throws Exception Throws exception when validation fails.
	 *
	 * @return array
	 */
	public function _action_listener( $user_id, $automation_id, $fields, $selected_options ) {
		if ( ! defined( 'SUREMEMBERS_POST_TYPE' ) ) {
			throw new Exception( esc_html__( 'SureMembers plugin is not active.', 'suretriggers' ) );
		}

		$title = isset( $selected_options['membership_title'] ) && is_scalar( $selected_options['membership_title'] ) ? sanitize_text_field( (string) $selected_options['membership_title'] ) : '';
		if ( '' === $title ) {
			throw new Exception( esc_html__( 'Membership title is required.', 'suretriggers' ) );
		}

		$status = isset( $selected_options['membership_status'] ) && is_scalar( $selected_options['membership_status'] ) ? strtolower( trim( (string) $selected_options['membership_status'] ) ) : '';
		if ( '' === $status ) {
			$status = 'publish';
		}
		if ( ! in_array( $status, [ 'publish', 'draft' ], true ) ) {
			throw new Exception( esc_html__( 'Invalid membership status. Use publish or draft.', 'suretriggers' ) );
		}

		$copy_from = isset( $selected_options['copy_from_membership'] ) && is_numeric( $selected_options['copy_from_membership'] ) ? absint( $selected_options['copy_from_membership'] ) : 0;

		$membership_id = 0;

		if ( $copy_from > 0 ) {
			if ( SUREMEMBERS_POST_TYPE !== get_post_type( $copy_from ) ) {
				throw new Exception( esc_html__( 'Selected membership to copy from was not found.', 'suretriggers' ) );
			}
			if ( ! class_exists( '\SureMembersCore\Inc\Access_Group_Config' ) || ! is_callable( [ '\SureMembersCore\Inc\Access_Group_Config', 'duplicate' ] ) ) {
				throw new Exception( esc_html__( 'Copying a membership requires a newer version of SureMembers.', 'suretriggers' ) );
			}
			$result = \SureMembersCore\Inc\Access_Group_Config::duplicate( $copy_from, $title, $status );
			if ( is_wp_error( $result ) ) {
				throw new Exception( esc_html( $result->get_error_message() ) );
			}
			$membership_id = (int) $result;
		} else {
			$result = wp_insert_post(
				[
					'post_type'   => SUREMEMBERS_POST_TYPE,
					'post_title'  => $title,
					'post_status' => $status,
				],
				true
			);
			if ( is_wp_error( $result ) ) {
				throw new Exception( esc_html( $result->get_error_message() ) );
			}
			$membership_id = (int) $result;
		}

		if ( $membership_id <= 0 ) {
			throw new Exception( esc_html__( 'Failed to create membership.', 'suretriggers' ) );
		}

		return [
			'membership_id' => $membership_id,
			'group'         => WordPress::get_post_context( $membership_id ),
		];
	}

}

CreateMembership::get_instance();
