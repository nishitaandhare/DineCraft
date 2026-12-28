<?php
/**
 * SureDashUpdateEvent.
 * php version 5.6
 *
 * @category SureDashUpdateEvent
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.1.48
 */

namespace SureTriggers\Integrations\SureDash\Actions;

use SureDashboard\Core\Routers\Backend as SureDashBackendRouter;
use SureTriggers\Integrations\AutomateAction;
use SureTriggers\Traits\SingletonLoader;
use Exception;

/**
 * SureDashUpdateEvent
 *
 * @category SureDashUpdateEvent
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.1.48
 */
class SureDashUpdateEvent extends AutomateAction {

	/**
	 * Integration type.
	 *
	 * @var string
	 */
	public $integration = 'SureDash';

	/**
	 * Action name.
	 *
	 * @var string
	 */
	public $action = 'suredash_update_event';

	use SingletonLoader;

	/**
	 * Register a action.
	 *
	 * @param array $actions actions.
	 * @return array
	 */
	public function register( $actions ) {
		$actions[ $this->integration ][ $this->action ] = [
			'label'    => __( 'Update Event', 'suretriggers' ),
			'action'   => 'suredash_update_event',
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
	 * @return array|bool
	 * @throws Exception Error.
	 */
	public function _action_listener( $user_id, $automation_id, $fields, $selected_options ) {
		if ( ! defined( 'SUREDASHBOARD_VER' ) || ! defined( 'SUREDASHBOARD_SUB_CONTENT_POST_TYPE' ) || ! class_exists( SureDashBackendRouter::class ) ) {
			return [
				'status'  => 'error',
				'message' => __( 'SureDash plugin is not active or properly configured.', 'suretriggers' ),
			];
		}

		// save_content_meta_fields() is only public in newer SureDash versions.
		if ( ! is_callable( [ SureDashBackendRouter::get_instance(), 'save_content_meta_fields' ] ) ) {
			return [
				'status'  => 'error',
				'message' => __( 'Please update SureDash to the latest version to use this action.', 'suretriggers' ),
			];
		}

		$event_id = ! empty( $selected_options['event_id'] ) ? absint( $selected_options['event_id'] ) : 0;
		$event    = $event_id ? get_post( $event_id ) : null;

		if ( ! $event || SUREDASHBOARD_SUB_CONTENT_POST_TYPE !== $event->post_type || 'event' !== get_post_meta( $event_id, 'content_type', true ) ) {
			return [
				'status'  => 'error',
				'message' => __( 'Event not found. Please provide a valid event ID.', 'suretriggers' ),
			];
		}

		$existing = [
			'event_date'       => get_post_meta( $event_id, 'event_date', true ),
			'event_start_time' => get_post_meta( $event_id, 'event_start_time', true ),
			'event_timezone'   => get_post_meta( $event_id, 'event_timezone', true ),
		];

		// Moving the start without a new end keeps the event's current length, so the end never ends up before the start.
		$moves_start = ! empty( $selected_options['event_date'] ) || ! empty( $selected_options['event_start_time'] ) || ! empty( $selected_options['event_timezone'] );
		$sets_end    = ! empty( $selected_options['event_duration'] ) || ! empty( $selected_options['event_end_date'] ) || ! empty( $selected_options['event_end_time'] );
		if ( $moves_start && ! $sets_end ) {
			$length = $this->get_event_length_in_minutes( $event_id, $existing );
			if ( $length > 0 ) {
				$selected_options['event_duration'] = $length;
			}
		}

		// Only the fields that were mapped are changed.
		$meta = SureDashCreateEvent::build_event_fields( $selected_options, $existing );

		// Do not let the inferred location type overwrite an existing one when it was not asked for.
		if ( empty( $selected_options['event_location_type'] ) ) {
			unset( $meta['event_location_type'] );
		}

		if ( ! empty( $selected_options['visibility_scope'] ) ) {
			$meta['visibility_scope'] = is_array( $selected_options['visibility_scope'] )
				? implode( ',', array_map( 'sanitize_text_field', $selected_options['visibility_scope'] ) )
				: sanitize_text_field( $selected_options['visibility_scope'] );
		}

		foreach ( [ 'custom_post_cover_image', 'custom_post_embed_media' ] as $key ) {
			if ( ! empty( $selected_options[ $key ] ) && is_string( $selected_options[ $key ] ) ) {
				$meta[ $key ] = esc_url_raw( $selected_options[ $key ] );
			}
		}

		$update_data = [ 'ID' => $event_id ];

		if ( ! empty( $selected_options['post_title'] ) && is_string( $selected_options['post_title'] ) ) {
			$update_data['post_title'] = sanitize_text_field( $selected_options['post_title'] );
		}
		if ( ! empty( $selected_options['post_status'] ) && in_array( $selected_options['post_status'], [ 'publish', 'draft' ], true ) ) {
			$update_data['post_status'] = $selected_options['post_status'];
		}
		if ( ! empty( $selected_options['post_slug'] ) && is_string( $selected_options['post_slug'] ) ) {
			$update_data['post_name'] = sanitize_title( $selected_options['post_slug'] );
		}
		if ( ! empty( $selected_options['comment_status'] ) && in_array( $selected_options['comment_status'], [ 'open', 'closed' ], true ) ) {
			$update_data['comment_status'] = $selected_options['comment_status'];
		}
		if ( isset( $selected_options['event_description'] ) && is_string( $selected_options['event_description'] ) && '' !== trim( $selected_options['event_description'] ) ) {
			$update_data['post_content'] = wp_kses_post( $selected_options['event_description'] );
		}

		if ( empty( $meta ) && count( $update_data ) < 2 ) {
			return [
				'status'  => 'error',
				'message' => __( 'No event fields were provided to update.', 'suretriggers' ),
			];
		}

		wp_set_current_user( $user_id );

		// Meta first, so publishing a draft sees the final values.
		SureDashBackendRouter::get_instance()->save_content_meta_fields( $event_id, $meta );

		if ( count( $update_data ) > 1 ) {
			$updated = wp_update_post( $update_data, true );
			if ( is_wp_error( $updated ) ) {
				$this->set_error(
					[
						'event_id' => $event_id,
						'msg'      => $updated->get_error_message(),
					]
				);
				return false;
			}
		}

		return [
			'status'   => 'success',
			'message'  => __( 'Event updated successfully.', 'suretriggers' ),
			'id'       => $event_id,
			'post_id'  => $event_id,
			'edit_url' => admin_url( "post.php?post={$event_id}&action=edit" ),
		];
	}

	/**
	 * Current length of an event in minutes, from its stored start and end.
	 *
	 * @param int                  $event_id Event post ID.
	 * @param array<string, mixed> $existing Stored date, start time and timezone.
	 * @return int Minutes, or 0 when it cannot be worked out.
	 */
	private function get_event_length_in_minutes( $event_id, $existing ) {
		$start_date = is_string( $existing['event_date'] ) ? $existing['event_date'] : '';
		$start_time = is_string( $existing['event_start_time'] ) ? $existing['event_start_time'] : '';
		$end_date   = get_post_meta( $event_id, 'event_end_date', true );
		$end_time   = get_post_meta( $event_id, 'event_end_time', true );
		$zone       = is_string( $existing['event_timezone'] ) ? $existing['event_timezone'] : '';

		if ( '' === $start_date || '' === $start_time || ! is_string( $end_date ) || ! is_string( $end_time ) || '' === $end_date || '' === $end_time ) {
			return 0;
		}

		try {
			$timezone = '' !== $zone ? new \DateTimeZone( $zone ) : wp_timezone();
			$start    = new \DateTime( $start_date . ' ' . $start_time, $timezone );
			$end      = new \DateTime( $end_date . ' ' . $end_time, $timezone );
		} catch ( Exception $e ) {
			return 0;
		}

		$minutes = (int) floor( ( $end->getTimestamp() - $start->getTimestamp() ) / 60 );
		return $minutes > 0 ? $minutes : 0;
	}
}

SureDashUpdateEvent::get_instance();
