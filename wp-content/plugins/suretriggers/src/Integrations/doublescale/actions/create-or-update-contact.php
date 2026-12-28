<?php
/**
 * CreateOrUpdateContact.
 * php version 5.6
 *
 * @category CreateOrUpdateContact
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
 * CreateOrUpdateContact
 *
 * @category CreateOrUpdateContact
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */
class CreateOrUpdateContact extends AutomateAction {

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
	public $action = 'doublescale_create_or_update_contact';

	use SingletonLoader;

	/**
	 * Allow-listed contact fields. Anything else (e.g. owner_id, hash_id,
	 * statuses) is dropped so an automation cannot mass-assign internal columns.
	 *
	 * @var string[]
	 */
	protected $allowed_fields = [ 'email', 'first_name', 'last_name', 'company_name', 'phone', 'whatsapp_phone', 'address_1', 'address_2', 'city', 'state', 'country', 'zip', 'source' ];

	/**
	 * Collect allow-listed, sanitized contact data.
	 *
	 * @param array $options Selected options.
	 * @return array
	 */
	protected function collect_data( $options ) {
		$data = [];
		foreach ( $this->allowed_fields as $key ) {
			if ( ! isset( $options[ $key ] ) || ! is_scalar( $options[ $key ] ) || '' === (string) $options[ $key ] ) {
				continue;
			}
			$data[ $key ] = 'email' === $key ? sanitize_email( (string) $options[ $key ] ) : sanitize_text_field( (string) $options[ $key ] );
		}
		return $data;
	}

	/**
	 * Apply tags and lists given in the options to a contact.
	 *
	 * @param \DoubleScale\Modules\Contacts\Models\ContactModel $contact Contact.
	 * @param array                                             $options Selected options.
	 * @return void
	 */
	protected function apply_terms( $contact, $options ) {
		if ( ! empty( $options['tags'] ) ) {
			$contact->add_tags( DoubleScale::resolve_term_ids( 'tag', $options['tags'], true ) );
		}
		if ( ! empty( $options['lists'] ) ) {
			$contact->add_lists( DoubleScale::resolve_term_ids( 'list', $options['lists'], true ) );
		}
	}

	/**
	 * Register an action.
	 *
	 * @param array $actions actions.
	 * @return array
	 */
	public function register( $actions ) {
		$actions[ $this->integration ][ $this->action ] = [
			'label'    => __( 'Create or Update Contact', 'suretriggers' ),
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
			$data = $this->collect_data( $selected_options );
			if ( empty( $data['email'] ) && empty( $data['phone'] ) && empty( $data['whatsapp_phone'] ) ) {
				return [
					'status'  => 'error',
					'message' => 'Email, phone or WhatsApp number is required.',
				];
			}

			$contact = \DoubleScale\Modules\Contacts\Models\ContactModel::createOrUpdate( $data );
			$this->apply_terms( $contact, $selected_options );

			return DoubleScale::get_entity_context( $contact->fresh() );
		} catch ( Exception $e ) {
			return [
				'status'  => 'error',
				'message' => $e->getMessage(),
			];
		}
	}
}

CreateOrUpdateContact::get_instance();
