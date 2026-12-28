<?php
/**
 * RemoveTagFromContact.
 * php version 5.6
 *
 * @category RemoveTagFromContact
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
 * RemoveTagFromContact
 *
 * @category RemoveTagFromContact
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */
class RemoveTagFromContact extends AutomateAction {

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
	public $action = 'doublescale_remove_tag_from_contact';

	use SingletonLoader;

	/**
	 * Register an action.
	 *
	 * @param array $actions actions.
	 * @return array
	 */
	public function register( $actions ) {
		$actions[ $this->integration ][ $this->action ] = [
			'label'    => __( 'Remove Tag from Contact', 'suretriggers' ),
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

			$ids = DoubleScale::resolve_term_ids( 'tag', isset( $selected_options['tags'] ) ? $selected_options['tags'] : '', false );
			if ( empty( $ids ) ) {
				return [
					'status'  => 'error',
					'message' => 'No valid tags provided.',
				];
			}
			$contact->tags()->detach( $ids );
			do_action( 'doublescale_contact_tag_remove', $contact, $ids );
			$contact = $contact->fresh();
			return DoubleScale::get_contact_terms_context( $contact, $ids, 'tag' );
		} catch ( Exception $e ) {
			return [
				'status'  => 'error',
				'message' => $e->getMessage(),
			];
		}
	}
}

RemoveTagFromContact::get_instance();
