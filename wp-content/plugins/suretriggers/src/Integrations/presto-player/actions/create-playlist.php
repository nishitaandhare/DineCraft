<?php
/**
 * CreatePlaylist.
 * php version 5.6
 *
 * @category CreatePlaylist
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */

namespace SureTriggers\Integrations\PrestoPlayer\Actions;

use SureTriggers\Integrations\AutomateAction;
use SureTriggers\Traits\SingletonLoader;
use SureTriggers\Integrations\WordPress\WordPress;

/**
 * CreatePlaylist
 *
 * Presto Player playlists are a Pro block (presto-player/playlist) stored in
 * post content, so this action builds the block markup and saves it in a page.
 *
 * @category CreatePlaylist
 * @package  SureTriggers
 * @author   BSF <username@example.com>
 * @license  https://www.gnu.org/licenses/gpl-3.0.html GPLv3
 * @link     https://www.brainstormforce.com/
 * @since    1.0.0
 */
class CreatePlaylist extends AutomateAction {

	/**
	 * Integration type.
	 *
	 * @var string
	 */
	public $integration = 'PrestoPlayer';

	/**
	 * Action name.
	 *
	 * @var string
	 */
	public $action = 'pp_create_playlist';

	/**
	 * Upper bound on videos per playlist (guards against huge mapped input).
	 */
	const MAX_VIDEOS = 100;

	use SingletonLoader;

	/**
	 * Register a action.
	 *
	 * @param array $actions actions.
	 * @return array
	 */
	public function register( $actions ) {
		$actions[ $this->integration ][ $this->action ] = [
			'label'    => __( 'Create Playlist', 'suretriggers' ),
			'action'   => 'pp_create_playlist',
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
	 * @return bool|array
	 */
	public function _action_listener( $user_id, $automation_id, $fields, $selected_options ) {

		if ( ! class_exists( '\PrestoPlayer\Pro\Blocks\PlaylistBlock' ) ) {
			return [
				'status'  => 'error',
				'message' => 'Presto Player Pro (Playlist) is not active.',
			];
		}

		$title = isset( $selected_options['playlist_title'] ) && is_string( $selected_options['playlist_title'] ) ? sanitize_text_field( $selected_options['playlist_title'] ) : '';
		if ( '' === $title ) {
			return [
				'status'  => 'error',
				'message' => 'Playlist title is required.',
			];
		}

		$raw_videos = isset( $selected_options['playlist_videos'] ) ? $selected_options['playlist_videos'] : [];
		if ( is_string( $raw_videos ) ) {
			$raw_videos = explode( ',', $raw_videos );
		}
		if ( ! is_array( $raw_videos ) ) {
			$raw_videos = [];
		}

		if ( count( $raw_videos ) > self::MAX_VIDEOS ) {
			return [
				'status'  => 'error',
				'message' => 'A playlist can have at most ' . self::MAX_VIDEOS . ' videos.',
			];
		}

		$items = [];
		foreach ( $raw_videos as $video ) {
			if ( is_array( $video ) && isset( $video['value'] ) ) {
				$video = $video['value'];
			}
			if ( ! is_numeric( $video ) ) {
				continue;
			}
			$video_id = absint( $video );
			$post     = get_post( $video_id );
			// Only published Media Hub items: drafts, private and trashed items must not end up on a (possibly public) page.
			if ( ! $post || 'pp_video_block' !== $post->post_type || 'publish' !== $post->post_status ) {
				return [
					'status'  => 'error',
					'message' => 'Media Hub item ' . $video_id . ' does not exist.',
				];
			}
			$items[ $video_id ] = [
				'id'    => $video_id,
				'title' => $post->post_title,
			];
		}

		if ( empty( $items ) ) {
			return [
				'status'  => 'error',
				'message' => 'Select at least one Media Hub video.',
			];
		}

		$status = isset( $selected_options['playlist_status'] ) && is_string( $selected_options['playlist_status'] ) ? $selected_options['playlist_status'] : 'publish';
		if ( ! in_array( $status, [ 'publish', 'draft', 'private' ], true ) ) {
			$status = 'publish';
		}

		$author = isset( $selected_options['post_author'] ) && is_numeric( $selected_options['post_author'] ) ? absint( $selected_options['post_author'] ) : 0;
		if ( $author && ! get_userdata( $author ) ) {
			return [
				'status'  => 'error',
				'message' => 'Selected author does not exist.',
			];
		}

		$list_items = '';
		foreach ( array_values( $items ) as $item ) {
			$list_items .= get_comment_delimited_block_content( 'presto-player/playlist-list-item', $item, '' ) . "\n";
		}
		$list    = get_comment_delimited_block_content( 'presto-player/playlist-list', [], $list_items );
		$preview = get_comment_delimited_block_content( 'presto-player/playlist-preview', [], '' );

		$first   = reset( $items );
		$content = get_comment_delimited_block_content(
			'presto-player/playlist',
			[
				'heading'      => $title,
				'selectedItem' => $first['id'],
			],
			$preview . "\n" . $list
		);

		$post_data = [
			// wp_insert_post() unslashes its input, so slash values that may contain backslashes.
			'post_title'   => wp_slash( $title ),
			'post_content' => wp_slash( $content ),
			'post_status'  => $status,
			'post_type'    => 'page',
		];
		if ( $author ) {
			$post_data['post_author'] = $author;
		}

		$id = wp_insert_post( $post_data, true );

		if ( is_wp_error( $id ) ) {
			return [
				'status'  => 'error',
				'message' => $id->get_error_message(),
			];
		}

		$context                   = WordPress::get_post_context( $id );
		$context['playlist_items'] = array_keys( $items );
		return $context;
	}
}

CreatePlaylist::get_instance();
