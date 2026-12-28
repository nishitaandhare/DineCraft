<?php
/**
 * ContactUnsubscribedDoubleScale.
 * php version 5.6
 *
 * @category ContactUnsubscribedDoubleScale
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */

namespace SureTriggers\Integrations\DoubleScale\Triggers;

use SureTriggers\Controllers\AutomationController;
use SureTriggers\Integrations\DoubleScale\DoubleScale;
use SureTriggers\Traits\SingletonLoader;

if ( ! class_exists( 'ContactUnsubscribedDoubleScale' ) ) :

	/**
	 * ContactUnsubscribedDoubleScale
	 *
	 * @category ContactUnsubscribedDoubleScale
	 * @package  SureTriggers
	 * @author   BSF <username@example.com>
	 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
	 * @link     https://www.brainstormforce.com/
	 * @since    1.0.0
	 *
	 * @psalm-suppress UndefinedTrait
	 */
	class ContactUnsubscribedDoubleScale {

		/**
		 * Integration type.
		 *
		 * @var string
		 */
		public $integration = 'DoubleScale';

		/**
		 * Trigger name.
		 *
		 * @var string
		 */
		public $trigger = 'contact_unsubscribed_doublescale';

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
				'label'         => __( 'Contact Unsubscribed', 'suretriggers' ),
				'action'        => 'contact_unsubscribed_doublescale',
				'common_action' => 'doublescale_contact_unsubscribe',
				'function'      => [ $this, 'trigger_listener' ],
				'priority'      => 10,
				'accepted_args' => 1,
			];

			return $triggers;
		}

		/**
		 * Trigger listener
		 *
		 * @param mixed $entity Contact model.
		 *
		 * @return void
		 */
		public function trigger_listener( $entity ) {
			if ( empty( $entity ) ) {
				return;
			}

			$context = DoubleScale::get_entity_context( $entity );

			AutomationController::sure_trigger_handle_trigger(
				[
					'trigger' => $this->trigger,
					'context' => $context,
				]
			);
		}
	}

	/**
	 * Ignore false positive
	 *
	 * @psalm-suppress UndefinedMethod
	 */
	ContactUnsubscribedDoubleScale::get_instance();

endif;
