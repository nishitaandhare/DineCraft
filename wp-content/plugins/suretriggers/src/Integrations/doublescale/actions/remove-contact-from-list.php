<?php
/**
 * RemoveContactFromList.
 * php version 5.6
 *
 * @category RemoveContactFromList
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */

namespace SureTriggers\Integrations\DoubleScale\Actions;

use Exception;
use SureTriggers\Integrations\AutomateAction;
use SureTriggers\Integrations\DoubleScale\DoubleScale;
use SureTriggers\Traits\SingletonLoader;

/**
 * RemoveContactFromList
 *
 * @category RemoveContactFromList
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */
class RemoveContactFromList extends AutomateAction {

	/**
	 * Integration type.
	 *
	 * @var string
	 */
	public $integration = 'DoubleScale';

	/**
	 * Action name.
	 *
	 * @var string
	 */
	public $action = 'doublescale_remove_contact_from_list';

	use SingletonLoader;

	/**
	 * Register an action.
	 *
	 * @param array $actions actions.
	 * @return array
	 */
	public function register( $actions ) {
		$actions[ $this->integration ][ $this->action ] = [
			'label'    => __( 'Remove Contact from List', 'suretriggers' ),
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
	 * @param array $selected_options selected_options.
	 *
	 * @return array
	 *
	 * @throws Exception Exception.
	 */
	public function _action_listener( $user_id, $automation_id, $fields, $selected_options ) {
		if ( ! class_exists( '\DoubleScale\Modules\Contacts\Models\ContactModel' ) ) {
			return [
				'status'  => 'error',
				'message' => 'DoubleScale CRM plugin is not installed or activated.',
			];
		}

		try {
			$contact = DoubleScale::find_contact( $selected_options );
			if ( ! $contact ) {
				return [
					'status'  => 'error',
					'message' => 'Contact not found.',
				];
			}

			$ids = DoubleScale::resolve_term_ids( 'list', isset( $selected_options['lists'] ) ? $selected_options['lists'] : '', false );
			if ( empty( $ids ) ) {
				return [
					'status'  => 'error',
					'message' => 'No valid lists provided.',
				];
			}
			$contact->lists()->detach( $ids );
			do_action( 'doublescale_contact_list_remove', $contact, $ids );
			$contact = $contact->fresh();
			return DoubleScale::get_contact_terms_context( $contact, $ids, 'list' );
		} catch ( Exception $e ) {
			return [
				'status'  => 'error',
				'message' => $e->getMessage(),
			];
		}
	}
}

RemoveContactFromList::get_instance();
