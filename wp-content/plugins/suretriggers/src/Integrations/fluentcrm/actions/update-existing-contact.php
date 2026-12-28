<?php
/**
 * UpdateExistingContact.
 * php version 5.6
 *
 * @category UpdateExistingContact
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */

namespace SureTriggers\Integrations\FluentCRM\Actions;

use DateTime;
use Exception;
use SureTriggers\Integrations\AutomateAction;
use SureTriggers\Traits\SingletonLoader;

/**
 * UpdateExistingContact
 *
 * Updates an existing FluentCRM contact only. Never creates a contact and never
 * touches subscription status, tags or lists. Empty fields are left unchanged.
 *
 * @category UpdateExistingContact
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */
class UpdateExistingContact extends AutomateAction {

	/**
	 * Integration type.
	 *
	 * @var string
	 */
	public $integration = 'FluentCRM';

	/**
	 * Action name.
	 *
	 * @var string
	 */
	public $action = 'fluentcrm_update_existing_contact';

	use SingletonLoader;

	/**
	 * Register a action.
	 *
	 * @param array $actions actions.
	 * @return array
	 */
	public function register( $actions ) {
		$actions[ $this->integration ][ $this->action ] = [
			'label'    => __( 'Update Existing Contact', 'suretriggers' ),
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
	 *
	 * @return array
	 *
	 * @throws Exception Exception.
	 */
	public function _action_listener( $user_id, $automation_id, $fields, $selected_options ) {
		if ( ! function_exists( 'FluentCrmApi' ) || ! function_exists( 'fluentcrm_get_custom_contact_fields' ) ) {
			return [
				'status'  => 'error',
				'message' => __( 'FluentCRM functions not found.', 'suretriggers' ),
			];
		}

		$email = isset( $selected_options['contact_email'] ) && is_string( $selected_options['contact_email'] ) ? trim( $selected_options['contact_email'] ) : '';
		if ( '' === $email || ! is_email( $email ) ) {
			return [
				'status'  => 'error',
				'message' => __( 'Email address is invalid.', 'suretriggers' ),
			];
		}

		$contact = FluentCrmApi( 'contacts' )->getContact( $email );
		if ( is_null( $contact ) || ! $contact ) {
			return [
				'status'  => 'error',
				'message' => __( 'Contact not found. No new contact was created.', 'suretriggers' ),
			];
		}

		// Standard fields: only overwrite when a value is supplied.
		$data = [];
		foreach ( [ 'prefix', 'first_name', 'last_name', 'address_line_1', 'address_line_2', 'city', 'state', 'postal_code', 'country', 'phone' ] as $key ) {
			if ( isset( $selected_options[ $key ] ) && is_scalar( $selected_options[ $key ] ) && '' !== trim( (string) $selected_options[ $key ] ) ) {
				$data[ $key ] = sanitize_text_field( (string) $selected_options[ $key ] );
			}
		}

		if ( ! empty( $selected_options['date_of_birth'] ) && is_string( $selected_options['date_of_birth'] ) ) {
			$dob = DateTime::createFromFormat( 'Y-m-d', $selected_options['date_of_birth'] );
			if ( ! $dob ) {
				return [
					'status'  => 'error',
					'message' => __( "The date format does not conform to the 'yyyy-mm-dd' format in Date of Birth field.", 'suretriggers' ),
				];
			}
			$data['date_of_birth'] = $selected_options['date_of_birth'];
		}

		// Custom fields.
		$custom_values = [];
		if ( isset( $selected_options['show_custom_fields'] )
			&& in_array( $selected_options['show_custom_fields'], [ true, 1, 'true', '1' ], true )
			&& isset( $selected_options['field_row_repeater'] ) && is_array( $selected_options['field_row_repeater'] ) ) {
			$definitions = [];
			$all_fields  = fluentcrm_get_custom_contact_fields();
			if ( is_array( $all_fields ) ) {
				foreach ( $all_fields as $definition ) {
					if ( isset( $definition['slug'] ) ) {
						$definitions[ $definition['slug'] ] = $definition;
					}
				}
			}

			foreach ( $selected_options['field_row_repeater'] as $key => $field ) {
				$name = ( isset( $field['value']['name'] ) && is_string( $field['value']['name'] ) ) ? $field['value']['name'] : '';
				if ( '' === $name || ! isset( $definitions[ $name ] ) ) {
					continue;
				}

				$type  = isset( $definitions[ $name ]['type'] ) ? $definitions[ $name ]['type'] : '';
				$label = isset( $definitions[ $name ]['label'] ) ? $definitions[ $name ]['label'] : $name;
				$raw   = isset( $selected_options['field_row'][ $key ][ $name ] ) ? $selected_options['field_row'][ $key ][ $name ] : '';
				$value = is_scalar( $raw ) ? trim( (string) $raw ) : '';

				if ( '' === $value ) {
					continue;
				}

				$options = isset( $definitions[ $name ]['options'] ) && is_array( $definitions[ $name ]['options'] ) ? $definitions[ $name ]['options'] : [];

				if ( in_array( $type, [ 'select-one', 'radio' ], true ) ) {
					$match = $this->match_option( $value, $options );
					if ( null === $match ) {
						return $this->invalid_option( $value, $label );
					}
					$custom_values[ $name ] = $match;
				} elseif ( in_array( $type, [ 'select-multi', 'checkbox' ], true ) ) {
					$matched = [];
					foreach ( array_map( 'trim', explode( ',', $value ) ) as $part ) {
						$match = $this->match_option( $part, $options );
						if ( null === $match ) {
							return $this->invalid_option( $part, $label );
						}
						$matched[] = $match;
					}
					$custom_values[ $name ] = $matched;
				} elseif ( 'date' === $type ) {
					if ( ! DateTime::createFromFormat( 'Y-m-d', $value ) ) {
						return [
							'status'  => 'error',
							'message' => sprintf( __( "The date format does not conform to the 'yyyy-mm-dd' format in %s field.", 'suretriggers' ), $label ),
						];
					}
					$custom_values[ $name ] = $value;
				} elseif ( 'date_time' === $type ) {
					if ( ! DateTime::createFromFormat( 'Y-m-d H:i:s', $value ) ) {
						return [
							'status'  => 'error',
							'message' => sprintf( __( "The datetime format does not conform to the 'yyyy-mm-dd hh:mm:ss' format in %s field.", 'suretriggers' ), $label ),
						];
					}
					$custom_values[ $name ] = $value;
				} else {
					$custom_values[ $name ] = $value;
				}
			}
		}

		if ( empty( $data ) && empty( $custom_values ) ) {
			return [
				'status'  => 'error',
				'message' => __( 'No fields provided to update.', 'suretriggers' ),
			];
		}

		if ( ! empty( $data ) ) {
			$contact->fill( $data );
			$contact->save();
		}

		if ( ! empty( $custom_values ) ) {
			// Second argument false: never delete other custom values.
			$contact->syncCustomFieldValues( $custom_values, false );
		}

		do_action( 'fluentcrm_contact_updated', $contact, array_merge( $data, [ 'custom_values' => $custom_values ] ) );

		$context = [
			'contact_id'     => $contact->id,
			'full_name'      => $contact->full_name,
			'first_name'     => $contact->first_name,
			'last_name'      => $contact->last_name,
			'email'          => $contact->email,
			'address_line_1' => $contact->address_line_1,
			'address_line_2' => $contact->address_line_2,
			'postal_code'    => $contact->postal_code,
			'city'           => $contact->city,
			'state'          => $contact->state,
			'country'        => $contact->country,
			'phone'          => $contact->phone,
			'status'         => $contact->status,
			'date_of_birth'  => $contact->date_of_birth,
		];

		$custom_data = $contact->custom_fields();
		if ( ! empty( $custom_data ) && is_array( $custom_data ) ) {
			foreach ( $custom_data as $key => $field ) {
				$context[ $key ] = is_array( $field ) ? implode( ',', $field ) : $field;
			}
		}
		return $context;
	}

	/**
	 * Case-insensitive option match.
	 *
	 * @param string $value   Value.
	 * @param array  $options Options.
	 * @return string|null
	 */
	private function match_option( $value, $options ) {
		foreach ( $options as $option ) {
			if ( is_string( $option ) && strtolower( $value ) === strtolower( $option ) ) {
				return $option;
			}
		}
		return null;
	}

	/**
	 * Invalid option error.
	 *
	 * @param string $value Value.
	 * @param string $label Field label.
	 * @return array
	 */
	private function invalid_option( $value, $label ) {
		return [
			'status'  => 'error',
			'message' => sprintf( __( "The value '%1\$s' is not a valid option in the %2\$s field in FluentCRM.", 'suretriggers' ), $value, $label ),
		];
	}
}

UpdateExistingContact::get_instance();
