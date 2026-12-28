<?php
/**
 * AddContactNote.
 * php version 5.6
 *
 * @category AddContactNote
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
 * AddContactNote
 *
 * @category AddContactNote
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */
class AddContactNote extends AutomateAction {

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
	public $action = 'doublescale_add_contact_note';

	use SingletonLoader;

	/**
	 * Register an action.
	 *
	 * @param array $actions actions.
	 * @return array
	 */
	public function register( $actions ) {
		$actions[ $this->integration ][ $this->action ] = [
			'label'    => __( 'Add Contact Note', 'suretriggers' ),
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

			$title   = isset( $selected_options['title'] ) && is_scalar( $selected_options['title'] ) ? sanitize_text_field( (string) $selected_options['title'] ) : '';
			$content = isset( $selected_options['content'] ) && is_scalar( $selected_options['content'] ) ? wp_kses_post( (string) $selected_options['content'] ) : '';

			if ( '' === $title && '' === $content ) {
				return [
					'status'  => 'error',
					'message' => 'Note title or content is required.',
				];
			}

			if ( ! class_exists( '\DoubleScale\Modules\Activities\Services\ActivityManager' ) ) {
				return [
					'status'  => 'error',
					'message' => 'DoubleScale activities module is unavailable.',
				];
			}

			$activity = \DoubleScale\Modules\Activities\Services\ActivityManager::instance()->add_note(
				[
					'contact_id' => (int) $contact->id,
					'title'      => $title,
					'content'    => $content,
				],
				$user_id ? $user_id : null
			);

			if ( ! $activity ) {
				return [
					'status'  => 'error',
					'message' => 'Could not add the note.',
				];
			}

			return DoubleScale::get_entity_context( $activity );
		} catch ( Exception $e ) {
			return [
				'status'  => 'error',
				'message' => $e->getMessage(),
			];
		}
	}
}

AddContactNote::get_instance();
