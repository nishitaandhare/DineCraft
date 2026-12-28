<?php
/**
 * SureDashCreateEvent.
 * php version 5.6
 *
 * @category SureDashCreateEvent
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */

namespace SureTriggers\Integrations\SureDash\Actions;

use SureDashboard\Core\Routers\Backend as SureDashBackendRouter;
use SureTriggers\Integrations\AutomateAction;
use SureTriggers\Traits\SingletonLoader;
use WP_REST_Request;
use Exception;

/**
 * SureDashCreateEvent
 *
 * @category SureDashCreateEvent
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */
class SureDashCreateEvent extends AutomateAction {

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
	public $action = 'suredash_create_event';

	use SingletonLoader;

	/**
	 * Register a action.
	 *
	 * @param array $actions actions.
	 * @return array
	 */
	public function register( $actions ) {
		$actions[ $this->integration ][ $this->action ] = [
			'label'    => __( 'Create Event in Space', 'suretriggers' ),
			'action'   => 'suredash_create_event',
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

		$event_title = ! empty( $selected_options['post_title'] ) ? sanitize_text_field( $selected_options['post_title'] ) : '';
		$space_id    = ! empty( $selected_options['space_id'] ) ? absint( $selected_options['space_id'] ) : 0;

		if ( empty( $event_title ) ) {
			return [
				'status'  => 'error',
				'message' => __( 'Event title is required.', 'suretriggers' ),
			];
		}

		if ( empty( $space_id ) ) {
			return [
				'status'  => 'error',
				'message' => __( 'Event/Calendar space is required.', 'suretriggers' ),
			];
		}

		$space_post_type = defined( 'SUREDASHBOARD_POST_TYPE' ) ? SUREDASHBOARD_POST_TYPE : 'portal';
		$space           = get_post( $space_id );

		if ( ! $space || $space_post_type !== $space->post_type ) {
			return [
				'status'  => 'error',
				'message' => __( 'Selected space could not be found.', 'suretriggers' ),
			];
		}

		if ( 'events' !== get_post_meta( $space_id, 'integration', true ) ) {
			return [
				'status'  => 'error',
				'message' => __( 'Selected space is not an Event/Calendar space.', 'suretriggers' ),
			];
		}

		$post_status = ! empty( $selected_options['post_status'] ) && in_array( $selected_options['post_status'], [ 'publish', 'draft' ], true )
			? $selected_options['post_status']
			: 'publish';

		$post_data = [
			'post_title'  => $event_title,
			'post_status' => $post_status,
			'space_id'    => $space_id,
			'context'     => 'events',
			'space_type'  => 'events',
		];

		if ( ! empty( $selected_options['post_slug'] ) ) {
			$post_data['post_slug'] = sanitize_title( $selected_options['post_slug'] );
		}

		if ( ! empty( $selected_options['comment_status'] ) && in_array( $selected_options['comment_status'], [ 'open', 'closed' ], true ) ) {
			$post_data['comment_status'] = $selected_options['comment_status'];
		}

		$post_data = array_merge( $post_data, self::build_event_fields( $selected_options ) );

		if ( ! empty( $selected_options['visibility_scope'] ) ) {
			$visibility_scope = $selected_options['visibility_scope'];
			if ( ! is_array( $visibility_scope ) ) {
				$visibility_scope = explode( ',', $visibility_scope );
			}
			$post_data['visibility_scope'] = implode(
				',',
				array_values( array_filter( array_map( 'sanitize_text_field', $visibility_scope ) ) )
			);
		}

		if ( ! empty( $selected_options['custom_post_cover_image'] ) ) {
			$post_data['custom_post_cover_image'] = esc_url_raw( $selected_options['custom_post_cover_image'] );
		}

		if ( ! empty( $selected_options['custom_post_embed_media'] ) ) {
			$post_data['custom_post_embed_media'] = esc_url_raw( $selected_options['custom_post_embed_media'] );
		}

		// Set the current user context so the event is attributed to the automation's user.
		wp_set_current_user( $user_id );

		$request = new WP_REST_Request( 'POST' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );

		foreach ( $post_data as $key => $value ) {
			$_POST[ $key ] = $value; //phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified inside create_post_for_space().
		}

		try {
			$result = SureDashBackendRouter::get_instance()->create_post_for_space( $request );
		} finally {
			foreach ( array_keys( $post_data ) as $key ) {
				unset( $_POST[ $key ] ); //phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
		}

		if ( empty( $result['success'] ) ) {
			$this->set_error(
				[
					'post_data' => $post_data,
					'msg'       => ! empty( $result['data']['message'] ) ? $result['data']['message'] : __( 'Failed to create event.', 'suretriggers' ),
				]
			);
			return false;
		}

		$response_data            = $result['data'];
		$response_data['status']  = 'success';
		$response_data['message'] = __( 'Event created successfully.', 'suretriggers' );

		// The event description is the post content, which create_post_for_space() leaves empty.
		if ( ! empty( $response_data['id'] ) && ! empty( $selected_options['event_description'] ) && is_string( $selected_options['event_description'] ) ) {
			wp_update_post(
				[
					'ID'           => absint( $response_data['id'] ),
					'post_content' => wp_kses_post( $selected_options['event_description'] ),
				]
			);
		}

		// create_post_for_space() doesn't add the event to the space's 'event_ids' list,
		// so the Events tab won't show it unless we register it here too.
		$new_event_id = ! empty( $response_data['id'] ) ? absint( $response_data['id'] ) : 0;

		if ( $new_event_id ) {
			$event_ids = function_exists( 'sd_get_post_meta' )
				? sd_get_post_meta( $space_id, 'event_ids', true )
				: get_post_meta( $space_id, 'event_ids', true );

			if ( ! is_array( $event_ids ) ) {
				$event_ids = [];
			}

			if ( ! in_array( (string) $new_event_id, array_map( 'strval', $event_ids ), true ) ) {
				$old_event_ids = $event_ids;
				$event_ids[]   = $new_event_id;

				if ( function_exists( 'sd_update_post_meta' ) ) {
					sd_update_post_meta( $space_id, 'event_ids', $event_ids );
				} else {
					update_post_meta( $space_id, 'event_ids', $event_ids );
				}

				// Mirror the hooks SureDash's update_a_space() save flow fires.
				do_action(
					'suredash_space_data_updated',
					$space_id,
					[ 'event_ids' => $old_event_ids ],
					[ 'event_ids' => $event_ids ]
				);
				do_action( 'suredash_space_saved', $space_id, [ 'event_ids' => $event_ids ] );
			}
		}

		return $response_data;
	}

	/**
	 * Build the sanitized event meta fields shared by the create and update event actions.
	 *
	 * SureDash stores an explicit end date/time (no duration), so when only a duration is
	 * given the end is derived from the start date, start time and timezone.
	 *
	 * @param array<string, mixed> $options  Action options.
	 * @param array<string, mixed> $existing Existing event values (date, start time, timezone) used when updating.
	 * @return array<string, mixed>
	 */
	public static function build_event_fields( $options, $existing = [] ) {
		$fields = [];

		$current = [];
		foreach ( [ 'event_date', 'event_start_time', 'event_timezone' ] as $key ) {
			$current[ $key ] = isset( $existing[ $key ] ) && is_string( $existing[ $key ] ) ? $existing[ $key ] : '';
		}

		$text_keys = [ 'event_date', 'event_start_time', 'event_end_date', 'event_end_time', 'event_timezone', 'event_location_address' ];
		foreach ( $text_keys as $key ) {
			if ( isset( $options[ $key ] ) && is_scalar( $options[ $key ] ) && '' !== trim( (string) $options[ $key ] ) ) {
				$fields[ $key ] = sanitize_text_field( (string) $options[ $key ] );
			}
		}

		// SureDash expects times as H:i; convert values such as "3:00 PM" and leave anything unparseable as sent.
		foreach ( [ 'event_start_time', 'event_end_time' ] as $key ) {
			if ( isset( $fields[ $key ] ) && 1 !== preg_match( '/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $fields[ $key ] ) ) {
				$timestamp = strtotime( $fields[ $key ] );
				if ( false !== $timestamp ) {
					$fields[ $key ] = gmdate( 'H:i', $timestamp );
				}
			}
		}

		foreach ( [ 'rsvp_link', 'event_joining_link', 'recorded_video_link' ] as $key ) {
			if ( ! empty( $options[ $key ] ) && is_string( $options[ $key ] ) ) {
				$fields[ $key ] = esc_url_raw( $options[ $key ] );
			}
		}

		if ( ! empty( $options['event_host'] ) && is_numeric( $options['event_host'] ) ) {
			$fields['event_host'] = absint( $options['event_host'] );
		}

		// Location type: accept the stored value or its label.
		$location_map  = [
			'online'         => 'online',
			'online meeting' => 'online',
			'in_person'      => 'in_person',
			'in person'      => 'in_person',
			'in-person'      => 'in_person',
			'tbd'            => 'tbd',
		];
		$location_type = '';
		if ( ! empty( $options['event_location_type'] ) && is_string( $options['event_location_type'] ) ) {
			$key           = strtolower( trim( $options['event_location_type'] ) );
			$location_type = isset( $location_map[ $key ] ) ? $location_map[ $key ] : '';
		}
		if ( '' === $location_type ) {
			// SureDash shows "TBD" when no type is stored, so infer it from the other fields.
			if ( ! empty( $fields['event_joining_link'] ) ) {
				$location_type = 'online';
			} elseif ( ! empty( $fields['event_location_address'] ) ) {
				$location_type = 'in_person';
			}
		}
		if ( '' !== $location_type ) {
			$fields['event_location_type'] = $location_type;
		}

		// Derive the end date/time from the duration (minutes).
		$duration = isset( $options['event_duration'] ) && is_numeric( $options['event_duration'] ) ? (int) $options['event_duration'] : 0;
		if ( $duration > 0 && empty( $fields['event_end_time'] ) ) {
			$date = isset( $fields['event_date'] ) ? $fields['event_date'] : $current['event_date'];
			$time = isset( $fields['event_start_time'] ) ? $fields['event_start_time'] : $current['event_start_time'];
			$zone = isset( $fields['event_timezone'] ) ? $fields['event_timezone'] : $current['event_timezone'];

			if ( '' !== $date && '' !== $time ) {
				try {
					$timezone = '' !== $zone ? new \DateTimeZone( (string) $zone ) : wp_timezone();
					$end      = new \DateTime( $date . ' ' . $time, $timezone );
					$end->modify( '+' . $duration . ' minutes' );
					$fields['event_end_date'] = $end->format( 'Y-m-d' );
					$fields['event_end_time'] = $end->format( 'H:i' );
				} catch ( Exception $e ) {
					unset( $fields['event_end_date'], $fields['event_end_time'] );
				}
			}
		}

		// An end time without an end date ends on the start date.
		if ( ! empty( $fields['event_end_time'] ) && empty( $fields['event_end_date'] ) ) {
			$start_date = isset( $fields['event_date'] ) ? $fields['event_date'] : $current['event_date'];
			if ( '' !== $start_date ) {
				$fields['event_end_date'] = $start_date;
			}
		}

		return $fields;
	}
}

SureDashCreateEvent::get_instance();
