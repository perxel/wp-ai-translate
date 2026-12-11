<?php

namespace Perxel_Ai_Translate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The background runner: a run advances with nobody's browser open.
 *
 * WP-Cron single events (`pxat_bg_tick`, the run id as the argument), each a
 * time-boxed chunk of the same claim / translate / write loop the Progress
 * screen drives, rescheduled while work is left. Nothing new is needed on the
 * host, only a working WP-Cron (a real server cron hitting wp-cron.php is best;
 * otherwise visits trigger it, and get_translation_run's nudge is a visit).
 *
 * Safety: a MySQL named lock per run (one tick at a time), Runs::claim_ids()
 * (an item is never taken twice, whoever asks), a yield to a browser on the
 * Progress screen (rate, not correctness), the run's cost cap checked before
 * every chunk (shared with the browser loop: over_cap()), and a pause after
 * 3 failed posts in a row.
 */
class Background {

	const HOOK = 'pxat_bg_tick';

	// run id => {tick: time of the last tick or nudge, errors: failed posts in a row}. Not autoloaded.
	const STATE_OPTION = 'pxat_bg_state';

	// Set by the Progress screen's loop for this many seconds; the runner yields to it.
	const BROWSER_TRANSIENT = 'pxat_browser_';
	const BROWSER_SECONDS   = 25;

	const NUDGE_AFTER     = 90;
	const ERRORS_IN_A_ROW = 3;
	const TIME_BOX        = 40;

	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'handle' ), 10, 1 );
	}

	/**
	 * The cron event's handler.
	 *
	 * @param int $run_id Run id.
	 */
	public static function handle( $run_id ) {
		self::tick( (int) $run_id );
	}

	/**
	 * Hand a run to the runner: first tick now, and poke WP-Cron.
	 *
	 * @param int $run_id Run id.
	 */
	public static function start( $run_id ) {
		self::remember( $run_id, array( 'tick' => time() ) );
		self::schedule( $run_id, 0 );
	}

	/**
	 * One chunk of work. Callable directly (tests, WP-CLI).
	 *
	 * @param int $run_id Run id.
	 * @return string done (nothing left, or the run ended) / yielded (a browser is
	 *                driving it) / locked (another tick has it) / capped (stopped at
	 *                its cost cap now) / paused / more (work left, rescheduled).
	 */
	public static function tick( $run_id ) {
		$run_id = (int) $run_id;
		$run    = $run_id ? Runs::get( $run_id ) : null;

		if ( ! $run || 'running' !== $run['status'] ) {
			self::unschedule( $run_id );
			return $run && 'paused' === $run['status'] ? 'paused' : 'done';
		}

		$counts = Runs::counts( $run_id );
		if ( 0 === $counts['pending'] && 0 === $counts['translating'] ) {
			Runs::maybe_finish( $run_id );
			self::finish( $run_id );
			return 'done';
		}

		$lock = 'pxat_bg_' . $run_id;
		if ( ! Runs::try_lock( $lock ) ) {
			return 'locked';
		}

		$previous_user = get_current_user_id();
		try {
			return self::work( $run );
		} finally {
			wp_set_current_user( $previous_user );
			Runs::release_lock( $lock );
		}
	}

	/**
	 * The tick's body, holding the run's lock.
	 *
	 * @param array $run Run row.
	 * @return string See tick().
	 */
	protected static function work( array $run ) {
		$run_id = $run['id'];
		self::remember( $run_id, array( 'tick' => time() ) );

		if ( get_transient( self::BROWSER_TRANSIENT . $run_id ) ) {
			self::schedule( $run_id, 30 );
			return 'yielded';
		}

		$user = get_userdata( (int) $run['created_by'] );
		if ( ! $user || ! user_can( $user, 'manage_options' ) ) {
			Runs::set_stop( $run_id, 'paused', 'user' );
			Runs::log( $run_id, 0, 'Background run paused: the user who started it is gone or can no longer manage options. An administrator can resume it.' );
			self::unschedule( $run_id );
			return 'paused';
		}
		wp_set_current_user( $user->ID );

		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- guarded, best-effort headroom for the in-request model call; a no-op where the host disables it.
			set_time_limit( 180 );
		}
		ignore_user_abort( true );
		Wpml::switch_language( $run['source_lang'] );

		Runs::reclaim_stale( $run_id );

		$box     = self::time_box();
		$started = microtime( true );
		$worker  = wp_generate_uuid4();
		$errors  = (int) self::state( $run_id )['errors'];

		while ( microtime( true ) - $started < $box ) {
			$run = Runs::get( $run_id );
			if ( ! $run || 'running' !== $run['status'] ) {
				self::unschedule( $run_id );
				return 'done';
			}

			$ids = self::next_chunk( $run );
			if ( ! $ids ) {
				break;
			}

			if ( self::over_cap( $run, $ids ) ) {
				self::stop_capped( $run );
				return 'capped';
			}

			$claimed = Runs::claim_ids( $run_id, $worker, $ids );
			if ( ! $claimed ) {
				break;
			}

			$t0      = microtime( true );
			$updated = $run['batched']
				? Translator::process_items( $run, $claimed )
				: array( Translator::process_item( $run, $claimed[0] ) );
			Runs::add_active_seconds( $run_id, microtime( true ) - $t0 );

			$last_error = '';
			foreach ( $updated as $item ) {
				if ( 'error' === $item['status'] ) {
					++$errors;
					$last_error = (string) $item['error_message'];
				} elseif ( 'done' === $item['status'] ) {
					$errors = 0;
				}
			}
			self::remember( $run_id, array( 'errors' => $errors ) );

			if ( $errors >= self::ERRORS_IN_A_ROW ) {
				Runs::set_stop( $run_id, 'paused', 'errors' );
				Runs::log( $run_id, 0, sprintf( 'Background run paused after %d failed posts in a row. Last error: %s', $errors, $last_error ) );
				self::unschedule( $run_id );
				return 'paused';
			}

			if ( Runs::maybe_finish( $run_id ) ) {
				self::finish( $run_id );
				return 'done';
			}
		}

		$counts = Runs::counts( $run_id );
		if ( 0 === $counts['pending'] && 0 === $counts['translating'] ) {
			Runs::maybe_finish( $run_id );
			self::finish( $run_id );
			return 'done';
		}

		// Work left (or held by another worker): come back shortly.
		self::schedule( $run_id, 2 );
		return 'more';
	}

	/**
	 * The item ids the next chunk would claim, chosen like the Progress loop.
	 *
	 * @param array $run Run row.
	 * @return int[]
	 */
	protected static function next_chunk( array $run ) {
		if ( $run['batched'] ) {
			$pending_ids   = Runs::peek_pending_ids( $run['id'], Provider::MAX_BATCH_JOBS );
			$pending_items = array_filter( array_map( array( Runs::class, 'item' ), $pending_ids ) );
			return Translator::select_batch_ids( $pending_items, $run );
		}
		return Runs::peek_pending_ids( $run['id'], 1 );
	}

	/**
	 * Would claiming these items take the run past its cost cap? What it has
	 * cost so far plus their stored estimate. The real cost can be above the
	 * estimate, so a run can end at most one chunk over its cap.
	 *
	 * @param array      $run      Run row.
	 * @param int[]|null $item_ids The chunk about to be claimed; null = the next pending item.
	 * @return bool
	 */
	public static function over_cap( array $run, $item_ids = null ) {
		$cap = (float) ( $run['max_cost'] ?? 0 );
		if ( $cap <= 0 ) {
			return false;
		}
		if ( null === $item_ids ) {
			$item_ids = Runs::peek_pending_ids( $run['id'], 1 );
		}
		$estimate = 0.0;
		foreach ( (array) $item_ids as $id ) {
			$item      = Runs::item( (int) $id );
			$estimate += $item ? (float) $item['est_cost'] : 0.0;
		}
		$spent = Runs::spent( $run['id'] );
		return $spent >= $cap || $spent + $estimate > $cap;
	}

	/**
	 * Stop a run at its cost cap: the posts still waiting are skipped with the
	 * figures, the run is 'stopped' with stop_reason max_cost.
	 *
	 * @param array $run Run row.
	 */
	public static function stop_capped( array $run ) {
		$spent   = Runs::spent( $run['id'] );
		$message = sprintf( 'Stopped: cost limit reached ($%s of $%s).', self::usd( $spent ), self::usd( $run['max_cost'] ) );
		Runs::cancel( $run['id'], $message );
		Runs::set_stop( $run['id'], 'stopped', 'max_cost' );
		Runs::log( $run['id'], 0, $message );
		self::finish( $run['id'] );
	}

	/**
	 * Cancel a run (the History / Progress "Cancel run" button and the
	 * cancel_translation_run tool): waiting posts skipped, status stopped,
	 * scheduled ticks removed. Already written translations stay.
	 *
	 * @param int $run_id Run id.
	 * @return int Items skipped.
	 */
	public static function cancel( $run_id ) {
		$skipped = Runs::cancel( $run_id, __( 'Run cancelled.', 'perxel-ai-translate' ) );
		self::finish( $run_id );
		return $skipped;
	}

	/**
	 * Continue a paused run: interrupted (and, with $retry_errors, failed)
	 * posts go back in the queue, the pause is cleared, the runner rescheduled.
	 *
	 * @param int  $run_id       Run id.
	 * @param bool $retry_errors Requeue failed posts too.
	 * @return int Items requeued.
	 */
	public static function resume( $run_id, $retry_errors ) {
		$requeued = Runs::reclaim_stale( $run_id, 0 );
		if ( $retry_errors ) {
			foreach ( Runs::items( $run_id ) as $item ) {
				if ( 'error' === $item['status'] ) {
					Runs::update_item(
						$item['id'],
						array(
							'status'          => 'pending',
							'error_message'   => null,
							'has_warning'     => 0,
							'has_apply_error' => 0,
						)
					);
					++$requeued;
				}
			}
		}
		Runs::set_stop( $run_id, 'running', '' );
		Runs::log( $run_id, 0, sprintf( 'Background run resumed (%d post(s) back in the queue).', $requeued ) );
		self::remember(
			$run_id,
			array(
				'tick'   => time(),
				'errors' => 0,
			)
		);
		self::schedule( $run_id, 0 );
		return $requeued;
	}

	/**
	 * Reschedule a running run whose runner looks idle (no tick for
	 * NUDGE_AFTER seconds) and poke WP-Cron. On a site whose cron only fires
	 * on traffic, the client polling get_translation_run is that traffic.
	 *
	 * @param array $run Run row.
	 * @return bool Whether it nudged.
	 */
	public static function nudge( array $run ) {
		if ( 'running' !== $run['status'] ) {
			return false;
		}
		$counts = Runs::counts( $run['id'] );
		if ( 0 === $counts['pending'] && 0 === $counts['translating'] ) {
			return false;
		}
		$last = (int) self::state( $run['id'] )['tick'];
		if ( $last && time() - $last < self::NUDGE_AFTER ) {
			return false;
		}
		self::remember( $run['id'], array( 'tick' => time() ) );
		self::schedule( $run['id'], 0 );
		Runs::log( $run['id'], 0, 'Background runner looked idle; rescheduled.' );
		return true;
	}

	/**
	 * @param array $run Run row.
	 * @return array {last_tick_seconds_ago, next_tick_in} (null when unknown / none scheduled).
	 */
	public static function runner( array $run ) {
		$last = (int) self::state( $run['id'] )['tick'];
		$next = wp_next_scheduled( self::HOOK, array( (int) $run['id'] ) );
		return array(
			'last_tick_seconds_ago' => $last ? max( 0, time() - $last ) : null,
			'next_tick_in'          => $next ? max( 0, $next - time() ) : null,
		);
	}

	/**
	 * Mark a run as driven by a browser on the Progress screen right now.
	 *
	 * @param int $run_id Run id.
	 */
	public static function browser_seen( $run_id ) {
		set_transient( self::BROWSER_TRANSIENT . (int) $run_id, time(), self::BROWSER_SECONDS );
	}

	/**
	 * Remove every scheduled tick (deactivation, uninstall).
	 */
	public static function clear_all() {
		wp_unschedule_hook( self::HOOK );
	}

	/*
	---------------------------------------------------------------------
	 * Internals
	 * ------------------------------------------------------------------- */

	/**
	 * @return int Seconds one tick may work: filter pxat_bg_time_box (default 40),
	 *             at most half of max_execution_time when that is set.
	 */
	protected static function time_box() {
		$box = (int) apply_filters( 'pxat_bg_time_box', self::TIME_BOX );
		$max = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 ) {
			$box = min( $box, (int) floor( $max / 2 ) );
		}
		return max( 1, $box );
	}

	/**
	 * Make sure a tick is due within $delay seconds, and poke WP-Cron.
	 *
	 * @param int $run_id Run id.
	 * @param int $delay  Seconds from now.
	 */
	protected static function schedule( $run_id, $delay ) {
		$args = array( (int) $run_id );
		$at   = time() + max( 0, (int) $delay );
		$next = wp_next_scheduled( self::HOOK, $args );
		if ( ! $next || $next > $at ) {
			if ( $next ) {
				wp_clear_scheduled_hook( self::HOOK, $args );
			}
			wp_schedule_single_event( $at, self::HOOK, $args );
		}
		/**
		 * Whether to poke WP-Cron (a loopback request) after scheduling a tick.
		 * Tests that drive ticks by hand turn it off.
		 *
		 * @param bool $spawn Default true.
		 */
		if ( apply_filters( 'pxat_bg_spawn_cron', true ) ) {
			spawn_cron();
		}
	}

	/**
	 * @param int $run_id Run id.
	 */
	protected static function unschedule( $run_id ) {
		wp_clear_scheduled_hook( self::HOOK, array( (int) $run_id ) );
	}

	/**
	 * The run is over for the runner: no event, no state.
	 *
	 * @param int $run_id Run id.
	 */
	protected static function finish( $run_id ) {
		self::unschedule( $run_id );
		$all = get_option( self::STATE_OPTION, array() );
		if ( is_array( $all ) && isset( $all[ $run_id ] ) ) {
			unset( $all[ $run_id ] );
			update_option( self::STATE_OPTION, $all, false );
		}
	}

	/**
	 * @param int $run_id Run id.
	 * @return array {tick, errors}.
	 */
	protected static function state( $run_id ) {
		$all = get_option( self::STATE_OPTION, array() );
		$row = is_array( $all ) && isset( $all[ $run_id ] ) && is_array( $all[ $run_id ] ) ? $all[ $run_id ] : array();
		return $row + array(
			'tick'   => 0,
			'errors' => 0,
		);
	}

	/**
	 * @param int   $run_id Run id.
	 * @param array $values Keys of state() to set.
	 */
	protected static function remember( $run_id, array $values ) {
		$all            = get_option( self::STATE_OPTION, array() );
		$all            = is_array( $all ) ? $all : array();
		$all[ $run_id ] = array_merge( self::state( $run_id ), $values );
		update_option( self::STATE_OPTION, $all, false );
	}

	/**
	 * @param float $usd Amount.
	 * @return string "0.25" / "0.0012".
	 */
	protected static function usd( $usd ) {
		$usd = (float) $usd;
		return $usd >= 0.01 || 0.0 === $usd ? number_format( $usd, 2, '.', '' ) : rtrim( number_format( $usd, 4, '.', '' ), '0' );
	}
}
