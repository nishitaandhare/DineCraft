<?php
/**
 * RemoveUserFromCourses.
 * php version 5.6
 *
 * @category RemoveUserFromCourses
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.1.21
 */

namespace SureTriggers\Integrations\FluentCommunity\Actions;

use Exception;
use SureTriggers\Integrations\AutomateAction;
use SureTriggers\Traits\SingletonLoader;
use FluentCommunity\Modules\Course\Services\CourseHelper;

/**
 * RemoveUserFromCourses
 *
 * Removes a user from several courses (or every course, optionally except some)
 * in a single action run, so it is counted as one task.
 *
 * @category RemoveUserFromCourses
 * @package  SureTriggers
 * @since    1.1.21
 */
class RemoveUserFromCourses extends AutomateAction {

	/**
	 * Integration type.
	 *
	 * @var string
	 */
	public $integration = 'FluentCommunity';

	/**
	 * Action name.
	 *
	 * @var string
	 */
	public $action = 'fc_remove_user_from_courses';

	use SingletonLoader;

	/**
	 * Register a action.
	 *
	 * @param array $actions actions.
	 * @return array
	 */
	public function register( $actions ) {
		$actions[ $this->integration ][ $this->action ] = [
			'label'    => __( 'Remove User From Courses', 'suretriggers' ),
			'action'   => $this->action,
			'function' => [ $this, 'action_listener' ],
		];

		return $actions;
	}

	/**
	 * Action listener.
	 *
	 * Fields: user_email, course_ids (list or "all"), all_courses (toggle),
	 * exclude_course_ids (list of courses to keep when removing from all).
	 *
	 * @param int   $user_id         User ID.
	 * @param int   $automation_id   Automation ID.
	 * @param array $fields          Fields.
	 * @param array $selected_options Selected options.
	 *
	 * @return array|void
	 */
	public function _action_listener( $user_id, $automation_id, $fields, $selected_options ) {
		$user_email = isset( $selected_options['user_email'] ) && is_string( $selected_options['user_email'] ) ? sanitize_email( $selected_options['user_email'] ) : '';
		$raw        = isset( $selected_options['course_ids'] ) ? $selected_options['course_ids'] : [];
		$raw_exc    = isset( $selected_options['exclude_course_ids'] ) ? $selected_options['exclude_course_ids'] : [];

		if ( ! class_exists( 'FluentCommunity\Modules\Course\Services\CourseHelper' ) ) {
			return [
				'status'  => 'error',
				'message' => 'CourseHelper class not found.',
			];
		}

		$user = get_user_by( 'email', $user_email );

		if ( ! $user ) {
			return [
				'status'  => 'error',
				'message' => 'User not found with the provided email.',
			];
		}

		$all_course_ids = $this->get_course_ids();
		$requested      = $this->normalize_course_ids( $raw );
		$all_toggle     = ! empty( $selected_options['all_courses'] ) && 'false' !== $selected_options['all_courses'];
		$remove_all     = $all_toggle || in_array( 'all', $requested, true );

		if ( $remove_all ) {
			$course_ids = $all_course_ids;
		} else {
			$course_ids = array_values( array_intersect( array_map( 'intval', $requested ), $all_course_ids ) );
		}

		// Courses to keep. Applied in every mode so a course can never be both selected and excluded.
		$invalid_keep = [];
		$excluded     = array_map( 'intval', array_diff( $this->normalize_course_ids( $raw_exc, $invalid_keep ), [ 'all' ] ) );

		// Fail safe: a keep list with entries that are not valid course IDs (typo, failed lookup)
		// must never silently shrink to nothing and remove the member from every course.
		$unknown_keep = array_values( array_diff( $excluded, $all_course_ids ) );
		if ( ! empty( $invalid_keep ) || ! empty( $unknown_keep ) ) {
			return [
				'status'          => 'error',
				'message'         => 'The "Keep These Courses" list contains values that do not match any course. No courses were removed.',
				'invalid_values'  => $invalid_keep,
				'unknown_courses' => $unknown_keep,
				'user_id'         => $user->ID,
			];
		}
		if ( ! empty( $excluded ) ) {
			$course_ids = array_values( array_diff( $course_ids, $excluded ) );
		}

		if ( empty( $course_ids ) ) {
			return [
				'status'  => 'error',
				'message' => 'No valid courses selected.',
			];
		}

		// Only touch courses the user is enrolled in as a student; instructors/moderators are left alone.
		$enrolled_ids = array_map( 'intval', (array) CourseHelper::getEnrolledCourseIds( $user->ID ) );

		$removed = [];
		$skipped = [];
		$failed  = [];

		foreach ( $course_ids as $course_id ) {
			if ( ! in_array( $course_id, $enrolled_ids, true ) ) {
				$skipped[] = $course_id;
				continue;
			}

			try {
				if ( CourseHelper::leaveCourse( $course_id, $user->ID ) ) {
					$removed[] = $course_id;
				} else {
					$failed[] = $course_id;
				}
			} catch ( Exception $e ) {
				$failed[] = $course_id;
			}
		}

		if ( empty( $removed ) && ! empty( $failed ) ) {
			return [
				'status'          => 'error',
				'message'         => 'Could not remove the user from any of the selected courses.',
				'failed_courses'  => $failed,
				'skipped_courses' => $skipped,
				'user_id'         => $user->ID,
			];
		}

		return [
			'status'          => 'success',
			'message'         => empty( $failed ) ? 'User removed from courses successfully' : 'User removed from some courses; a few could not be processed',
			'user_id'         => $user->ID,
			'removed_courses' => $removed,
			'skipped_courses' => $skipped,
			'failed_courses'  => $failed,
		];
	}

	/**
	 * Turn the submitted value (array, JSON, comma list, "all") into a flat list.
	 * Numeric entries become ints; the "all" keyword is returned as 'all'.
	 *
	 * @param mixed             $raw     Raw course_ids value.
	 * @param array<int, mixed> $invalid Receives entries that were dropped because they are not valid course IDs.
	 * @return array<int, int|string>
	 */
	private function normalize_course_ids( $raw, &$invalid = [] ) {
		if ( is_string( $raw ) ) {
			$trimmed = trim( $raw );
			$decoded = json_decode( $trimmed, true );
			$raw     = is_array( $decoded ) ? $decoded : explode( ',', $trimmed );
		}

		if ( ! is_array( $raw ) ) {
			$raw = [ $raw ];
		}

		$result = [];
		foreach ( $raw as $item ) {
			if ( is_array( $item ) && isset( $item['value'] ) ) {
				$item = $item['value'];
			}
			if ( is_string( $item ) ) {
				$item = trim( $item );
				if ( 'all' === strtolower( $item ) ) {
					$result[] = 'all';
					continue;
				}
			}
			if ( ( is_int( $item ) || ( is_string( $item ) && ctype_digit( $item ) ) ) && (int) $item > 0 ) {
				$result[] = (int) $item;
			} elseif ( '' !== $item && null !== $item ) {
				// Anything else (text, decimals, zero, nested arrays) is reported, never silently dropped.
				$invalid[] = is_scalar( $item ) ? $item : wp_json_encode( $item );
			}
		}

		return array_values( array_unique( $result ) );
	}

	/**
	 * Get the IDs of every FluentCommunity course.
	 *
	 * @return array<int, int>
	 */
	private function get_course_ids() {
		global $wpdb;
		$ids = $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}fcom_spaces WHERE type = 'course'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( 'intval', (array) $ids );
	}
}

RemoveUserFromCourses::get_instance();
