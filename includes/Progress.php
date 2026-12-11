<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Progress screen: the browser-driven translate loop and its review surface.
 * A run always writes into WordPress as it goes; this screen just shows what
 * happened and lets you retry a failed post or open the editor.
 */
class Progress {

	const NONCE = Admin::NONCE;

	/*
	---------------------------------------------------------------------
	 * Render
	 * ------------------------------------------------------------------- */

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$admin = Plugin::instance()->admin();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only nav param.
		$run_id = isset( $_GET['run_id'] ) ? absint( wp_unslash( $_GET['run_id'] ) ) : 0;
		$run    = $run_id ? Runs::get( $run_id ) : null;

		if ( ! $run ) {
			$admin->screen(
				Admin::PAGE_DASHBOARD,
				__( 'Translation run', 'perxel-ai-translate' ),
				'notice',
				array(
					'type' => 'warning',
					'text' => sprintf(
						/* translators: %s: link to History. */
						__( 'That run was not found. See %s.', 'perxel-ai-translate' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=' . Admin::PAGE_HISTORY ) ) . '">' . esc_html__( 'History', 'perxel-ai-translate' ) . '</a>'
					),
				)
			);
			return;
		}

		$state     = Runs::state( $run_id );
		$counts    = $state['counts'];
		$phase     = $state['phase'];
		$is_done   = 'complete' === $phase;
		$languages = Wpml::get_active_languages();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only nav param, mirrors localize().
		$autostart = isset( $_GET['pxat_autostart'] );

		$actions = '';
		if ( ! $is_done ) {
			// A run is created + started only from the Confirm screen, which
			// lands here with ?pxat_autostart. This screen's own button is
			// always "Resume". With the flag, progress.js starts the loop at
			// once, so render "Stop" up front to avoid a button flash.
			$actions  = '<button type="button" class="button button-primary" id="pxat-start"' . ( $autostart ? ' hidden' : '' ) . '>' . esc_html__( 'Resume translating', 'perxel-ai-translate' ) . '</button> ';
			$actions .= '<button type="button" class="button" id="pxat-stop"' . ( $autostart ? '' : ' hidden' ) . '>' . esc_html__( 'Stop', 'perxel-ai-translate' ) . '</button> ';
			$actions .= '<a class="button button-link-delete" href="' . esc_url(
				wp_nonce_url(
					add_query_arg(
						array(
							'action' => 'pxat_cancel_run',
							'run_id' => $run_id,
						),
						admin_url( 'admin-post.php' )
					),
					'pxat_cancel_run_' . $run_id
				)
			) . '" data-pxui-confirm="' . esc_attr__( 'Cancel this run? The posts still waiting will be skipped.', 'perxel-ai-translate' ) . '">' . esc_html__( 'Cancel run', 'perxel-ai-translate' ) . '</a>';
		} else {
			$actions = '<a class="button" href="' . esc_url(
				wp_nonce_url(
					add_query_arg(
						array(
							'action' => 'pxat_rerun',
							'run_id' => $run_id,
						),
						admin_url( 'admin-post.php' )
					),
					'pxat_rerun_' . $run_id
				)
			) . '">' . esc_html__( 'Re-translate these posts', 'perxel-ai-translate' ) . '</a>';
		}

		$admin->screen(
			Admin::PAGE_DASHBOARD,
			__( 'Translation run', 'perxel-ai-translate' ),
			'progress',
			array(
				'run'         => $run,
				'counts'      => $counts,
				'is_done'     => $is_done,
				'phase'       => $phase,
				'items'       => array_map( array( __CLASS__, 'with_snapshots' ), Runs::items( $run_id ) ),
				'log_text'    => self::log_text( $run_id ),
				'languages'   => $languages,
				'model_label' => '' !== $run['model_label'] ? $run['model_label'] : $run['model'],
				'elapsed'     => Runs::duration_seconds( $run_id ),
			),
			array( 'actions' => $actions )
		);
	}

	public static function localize() {
		$run_id = isset( $_GET['run_id'] ) ? absint( wp_unslash( $_GET['run_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation param, sanitised on use.
		$run    = $run_id ? Runs::get( $run_id ) : null;

		// The one-shot "go" flag: only the Confirm screen's "Translate and apply"
		// redirect carries it. A plain reload of this URL does not, so the loop
		// starts once and never on a refresh / bookmark / toolbar link.
		$autostart = isset( $_GET['pxat_autostart'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation param, sanitised on use.

		wp_localize_script(
			'pxat-progress',
			'PXAT_Progress',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( self::NONCE ),
				'runId'       => $run_id,
				'phase'       => $run ? Runs::state( $run_id )['phase'] : 'idle',
				'autostart'   => $run && $autostart,
				'batched'     => $run ? (bool) $run['batched'] : false,
				'workerCount' => $run ? Translator::worker_count( $run ) : 1,
				'rerunUrl'    => $run ? wp_nonce_url(
					add_query_arg(
						array(
							'action' => 'pxat_rerun',
							'run_id' => $run_id,
						),
						admin_url( 'admin-post.php' )
					),
					'pxat_rerun_' . $run_id
				) : '',
				'currency'    => Format::currency(),
				'usdToVnd'    => Format::USD_TO_VND,
			)
		);
	}

	/*
	---------------------------------------------------------------------
	 * Item rendering (server-side; JS swaps the returned HTML in place)
	 * ------------------------------------------------------------------- */

	public static function post_snapshot( $post_id ) {
		$post_id = (int) $post_id;
		if ( ! $post_id ) {
			return null;
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			return null;
		}
		return array(
			'id'       => $post_id,
			'title'    => $post->post_title,
			'status'   => $post->post_status,
			'edit_url' => Wpml::edit_link( $post_id ),
		);
	}

	/**
	 * The source or destination of an item: a post, or a term for a term item.
	 *
	 * @param array  $item Item.
	 * @param string $side 'source' or 'dest'.
	 * @return array|null
	 */
	public static function item_snapshot( array $item, $side ) {
		$id = (int) ( 'dest' === $side ? $item['dest_post_id'] : $item['source_post_id'] );
		return Terms::is_item( $item ) ? Terms::snapshot( $id, Terms::taxonomy_of( $item['post_type'] ) ) : self::post_snapshot( $id );
	}

	public static function render_post_cell( $post_id, $snap = false ) {
		$snap = false === $snap ? self::post_snapshot( $post_id ) : $snap;
		if ( ! $snap ) {
			return '&mdash;';
		}
		$title = '' !== $snap['title'] ? $snap['title'] : sprintf( '(#%d, no title)', $snap['id'] );
		$html  = $snap['edit_url']
			? '<a href="' . esc_url( $snap['edit_url'] ) . '" target="_blank" rel="noopener">' . esc_html( $title ) . '</a>'
			: esc_html( $title );
		return $html . ' <span class="pxat-muted">(' . esc_html( $snap['status'] ) . ')</span>';
	}

	public static function status_label( $status ) {
		$labels = array(
			'pending'     => __( 'Pending', 'perxel-ai-translate' ),
			'translating' => __( 'Translating', 'perxel-ai-translate' ),
			'done'        => __( 'Done', 'perxel-ai-translate' ),
			'error'       => __( 'Error', 'perxel-ai-translate' ),
			'skipped'     => __( 'Skipped', 'perxel-ai-translate' ),
			// Run statuses.
			'running'     => __( 'Running', 'perxel-ai-translate' ),
			'stopped'     => __( 'Stopped', 'perxel-ai-translate' ),
			'paused'      => __( 'Paused', 'perxel-ai-translate' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * Why a run stopped or paused, in words ('' when it didn't).
	 *
	 * @param array $run Run row.
	 * @return string
	 */
	public static function stop_label( array $run ) {
		$reasons = array(
			'max_cost' => __( 'stopped at its cost limit', 'perxel-ai-translate' ),
			'errors'   => __( 'paused after 3 failed posts in a row', 'perxel-ai-translate' ),
			'user'     => __( 'paused: the user who started it can no longer run translations', 'perxel-ai-translate' ),
		);
		$reason  = (string) ( $run['stop_reason'] ?? '' );
		if ( isset( $reasons[ $reason ] ) ) {
			return $reasons[ $reason ];
		}
		return 'paused' === ( $run['status'] ?? '' ) ? __( 'paused', 'perxel-ai-translate' ) : '';
	}

	public static function render_status_cell( array $item ) {
		$spin = 'translating' === $item['status'] ? '<span class="pxat-spin"></span> ' : '';
		return '<span class="pxat-badge pxat-badge--' . esc_attr( $item['status'] ) . '">' . $spin . esc_html( self::status_label( $item['status'] ) ) . '</span>';
	}

	public static function render_note_cell( array $item ) {
		if ( 'error' === $item['status'] && $item['error_message'] ) {
			return '<span class="pxat-inline-error">' . esc_html( $item['error_message'] ) . '</span>';
		}

		$notes = array();
		foreach ( (array) $item['results'] as $type => $result ) {
			if ( empty( $result['message'] ) ) {
				continue;
			}
			$class   = empty( $result['success'] ) ? 'pxat-inline-error' : 'pxat-inline-warning';
			$notes[] = '<span class="' . $class . '">' . esc_html( Translator::type_label( $type ) . ': ' . $result['message'] ) . '</span>';
		}
		return implode( '<br>', $notes );
	}

	public static function render_action_cell( array $item ) {
		$out = '';

		if ( 'error' === $item['status'] ) {
			$out .= '<button type="button" class="button button-small pxat-retry" data-item-id="' . esc_attr( $item['id'] ) . '">' . esc_html__( 'Retry', 'perxel-ai-translate' ) . '</button> ';
		}

		if ( ! empty( $item['preview'] ) || ! empty( $item['before'] ) ) {
			$out .= '<button type="button" class="button button-small pxat-view" data-item-id="' . esc_attr( $item['id'] ) . '">' . esc_html__( 'View', 'perxel-ai-translate' ) . '</button> ';
		}

		$dest = self::item_snapshot( $item, 'dest' );
		if ( $dest && $dest['edit_url'] ) {
			$out .= '<a class="button button-small" href="' . esc_url( $dest['edit_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Edit', 'perxel-ai-translate' ) . '</a>';
		}

		return '' !== $out ? $out : '&mdash;';
	}

	/**
	 * Attach post snapshots and pre-rendered cell HTML so the browser can swap
	 * a row in place with no client-side templating.
	 *
	 * @param array $item Hydrated item.
	 * @return array
	 */
	public static function with_snapshots( array $item ) {
		$item['source_post'] = self::item_snapshot( $item, 'source' );
		$item['dest_post']   = self::item_snapshot( $item, 'dest' );
		$item['html']        = array(
			'source' => self::render_post_cell( $item['source_post_id'], $item['source_post'] ),
			'dest'   => self::render_post_cell( $item['dest_post_id'], $item['dest_post'] ),
			'status' => self::render_status_cell( $item ),
			'note'   => self::render_note_cell( $item ),
			'action' => self::render_action_cell( $item ),
		);
		return $item;
	}

	/**
	 * The activity log as one plain-text block, "[time] message" per line.
	 * Shared by the initial view and every AJAX payload so the browser loop
	 * can stream it into the same <pre> the view rendered.
	 *
	 * @param int $run_id Run id.
	 * @return string
	 */
	public static function log_text( $run_id ) {
		$out  = array();
		$last = null;
		foreach ( Runs::log_lines( $run_id ) as $line ) {
			$rendered = '[' . $line['logged_at'] . '] ' . $line['message'];
			// Collapse a line identical to the one just before it (parallel
			// batch workers can emit the same breadcrumb at the same second).
			if ( $rendered === $last ) {
				continue;
			}
			$out[] = $rendered;
			$last  = $rendered;
		}
		return $out ? implode( "\n", $out ) . "\n" : '';
	}

	/*
	---------------------------------------------------------------------
	 * AJAX
	 * ------------------------------------------------------------------- */

	protected static function guard() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Forbidden' ), 403 );
		}
	}

	protected static function run_from_request() {
		$run_id = isset( $_POST['run_id'] ) ? absint( wp_unslash( $_POST['run_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() ran.
		$run    = $run_id ? Runs::get( $run_id ) : null;
		if ( ! $run ) {
			wp_send_json_error( array( 'message' => 'Run not found' ) );
		}
		return $run;
	}

	protected static function payload( $run_id, $items = null ) {
		$state = Runs::state( $run_id );

		$out = array(
			'phase'           => $state['phase'],
			'claimable'       => $state['claimable'],
			'inFlight'        => $state['in_flight'],
			'counts'          => $state['counts'],
			'durationSeconds' => Runs::duration_seconds( $run_id ),
			'log'             => self::log_text( $run_id ),
		);
		if ( null !== $items ) {
			$out['items'] = array_map( array( __CLASS__, 'with_snapshots' ), $items );
		}
		return $out;
	}

	public static function ajax_process() {
		self::guard();

		// The model call runs inside this request; give it room and let it
		// finish writing even if the browser hangs up mid-flight.
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- guarded, best-effort headroom for the in-request model call; a no-op where the host disables it.
			set_time_limit( 180 );
		}
		ignore_user_abort( true );

		$run    = self::run_from_request();
		$run_id = $run['id'];
		$worker = wp_generate_uuid4();

		// The background runner yields to this screen while it drives the run.
		Background::browser_seen( $run_id );

		if ( $run['batched'] ) {
			$pending_ids   = Runs::peek_pending_ids( $run_id, Provider::MAX_BATCH_JOBS );
			$pending_items = array_filter( array_map( array( 'Perxel_Ai_Translate\Runs', 'item' ), $pending_ids ) );
			$group_ids     = Translator::select_batch_ids( $pending_items, $run );
		} else {
			$group_ids = Runs::peek_pending_ids( $run_id, 1 );
		}

		// A run with a cost cap (started by an AI client) stops at it here too.
		if ( $group_ids && Background::over_cap( $run, $group_ids ) ) {
			Background::stop_capped( $run );
			wp_send_json_success( self::payload( $run_id ) );
		}

		$claimed = Runs::claim_ids( $run_id, $worker, $group_ids );

		if ( empty( $claimed ) ) {
			// Nothing to claim. The payload's phase says why - 'complete' when
			// the run is genuinely done, 'blocked' when only orphaned rows are
			// left (the browser will Resume), 'running' when another worker or
			// tab still holds the remaining rows.
			Runs::maybe_finish( $run_id );
			wp_send_json_success( self::payload( $run_id ) );
		}

		$t0      = microtime( true );
		$updated = $run['batched']
			? Translator::process_items( $run, $claimed )
			: array( Translator::process_item( $run, $claimed[0] ) );
		Runs::add_active_seconds( $run_id, microtime( true ) - $t0 );

		Runs::maybe_finish( $run_id );

		wp_send_json_success( self::payload( $run_id, $updated ) );
	}

	/**
	 * Explicit Resume: requeue this run's interrupted (orphaned) rows now,
	 * without waiting out the stale window, then hand back a fresh snapshot so
	 * the browser can pick the loop straight back up.
	 */
	public static function ajax_resume() {
		self::guard();
		$run      = self::run_from_request();
		$requeued = Runs::reclaim_stale( $run['id'], Runs::RESUME_GRACE_SECONDS );
		if ( $requeued > 0 ) {
			Runs::log( $run['id'], 0, sprintf( 'Resume: requeued %d interrupted post(s).', $requeued ) );
		}
		wp_send_json_success( self::payload( $run['id'], Runs::items( $run['id'] ) ) );
	}

	public static function ajax_retry() {
		self::guard();
		$run     = self::run_from_request();
		$item_id = isset( $_POST['item_id'] ) ? absint( wp_unslash( $_POST['item_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() ran.

		$item = $item_id ? Runs::item( $item_id ) : null;
		if ( ! $item || (int) $item['run_id'] !== (int) $run['id'] ) {
			wp_send_json_error( array( 'message' => 'Item not found' ) );
		}

		$item = Runs::update_item(
			$item_id,
			array(
				'status'          => 'translating',
				'error_message'   => null,
				'has_warning'     => 0,
				'has_apply_error' => 0,
				'results'         => array(),
			)
		);

		$t0      = microtime( true );
		$updated = Translator::process_item( $run, $item );
		Runs::add_active_seconds( $run['id'], microtime( true ) - $t0 );
		Runs::maybe_finish( $run['id'] );

		wp_send_json_success( self::payload( $run['id'], array( $updated ) ) );
	}

	public static function ajax_status() {
		self::guard();
		$run = self::run_from_request();
		wp_send_json_success( self::payload( $run['id'], Runs::items( $run['id'] ) ) );
	}

	/*
	---------------------------------------------------------------------
	 * Re-run
	 * ------------------------------------------------------------------- */

	public static function handle_rerun() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'perxel-ai-translate' ) );
		}

		$run_id = isset( $_GET['run_id'] ) ? absint( wp_unslash( $_GET['run_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked below.
		check_admin_referer( 'pxat_rerun_' . $run_id );

		$run = $run_id ? Runs::get( $run_id ) : null;
		if ( ! $run ) {
			wp_die( esc_html__( 'Run not found.', 'perxel-ai-translate' ) );
		}

		$post_ids  = array();
		$post_type = '';
		foreach ( Runs::items( $run_id ) as $item ) {
			if ( Terms::is_item( $item ) ) {
				continue; // Terms come back with their posts.
			}
			if ( $item['source_post_id'] && ! in_array( $item['source_post_id'], $post_ids, true ) ) {
				$post_ids[] = $item['source_post_id'];
				$post_type  = $item['post_type'];
			}
		}

		if ( empty( $post_ids ) ) {
			wp_die( esc_html__( 'No posts to re-translate.', 'perxel-ai-translate' ) );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'             => Admin::PAGE_CONFIRM,
					'ids'              => implode( ',', $post_ids ),
					'post_type'        => $post_type,
					'pxat_save_config' => '1',
					'dest_lang'        => $run['dest_lang'],
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
