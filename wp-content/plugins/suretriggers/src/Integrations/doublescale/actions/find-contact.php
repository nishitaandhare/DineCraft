<?php
/**
 * FindContact.
 * php version 5.6
 *
 * @category FindContact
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
 * FindContact
 *
 * @category FindContact
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */
class FindContact extends AutomateAction {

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
	public $action = 'doublescale_find_contact';

	use SingletonLoader;

	/**
	 * Register an action.
	 *
	 * @param array $actions actions.
	 * @return array
	 */
	public function register( $actions ) {
		$actions[ $this->integration ][ $this->action ] = [
			'label'    => __( 'Find Contact by Email, Phone or ID', 'suretriggers' ),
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

			if ( ! $contact && ! empty( $selected_options['phone'] ) && is_scalar( $selected_options['phone'] ) ) {
				$contact = \DoubleScale\Modules\Contacts\Models\ContactModel::find_by_identifiers( [ 'phone' => sanitize_text_field( (string) $selected_options['phone'] ) ] );
			}

			if ( ! $contact ) {
				return [
					'status'  => 'error',
					'message' => 'Contact not found.',
				];
			}

			$context          = DoubleScale::get_entity_context( $contact );
			$context['tags']  = DoubleScale::get_entity_context( $contact->tags );
			$context['lists'] = DoubleScale::get_entity_context( $contact->lists );
			return $context;
		} catch ( Exception $e ) {
			return [
				'status'  => 'error',
				'message' => $e->getMessage(),
			];
		}
	}
}

FindContact::get_instance();
