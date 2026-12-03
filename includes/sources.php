<?php
/**
 * Data sources. Each returns plain arrays so the card never touches plugin APIs directly.
 *
 * @package MemberSnapshot
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether a MemberPress date means "never expires".
 *
 * @param string $date Date string from a transaction.
 * @return bool
 */
function member_snapshot_is_lifetime( $date ) {
	return empty( $date ) || 0 === strpos( (string) $date, '0000-00-00' );
}

/**
 * Title of a membership or course post, with a fallback for deleted or untitled posts.
 *
 * @param int    $post_id  Post ID.
 * @param string $fallback Text to use when the post has no title.
 * @return string
 */
function member_snapshot_post_title( $post_id, $fallback ) {
	$title = trim( wp_strip_all_tags( get_the_title( $post_id ) ) );
	return '' !== $title ? $title : $fallback;
}

/**
 * Active MemberPress memberships for a user.
 *
 * Each row: title, status (active|ending|lifetime), expires (timestamp|null),
 * renews (bool), progress (0-100, share of the term still left), url.
 *
 * @param int $user_id User ID.
 * @return array[]
 */
function member_snapshot_memberships( $user_id ) {
	$rows = array();

	if ( class_exists( 'MeprUser' ) ) {
		try {
			$member = new MeprUser( $user_id );
			$found  = method_exists( $member, 'active_product_subscriptions' )
				? $member->active_product_subscriptions( 'transactions', true )
				: array();

			$by_product = array();
			foreach ( (array) $found as $txn ) {
				if ( is_object( $txn ) && ! empty( $txn->product_id ) ) {
					$product_id = (int) $txn->product_id;
					$expires_at = isset( $txn->expires_at ) ? $txn->expires_at : '';
					$created_at = isset( $txn->created_at ) ? $txn->created_at : '';
					$renews     = false;
					if ( method_exists( $txn, 'subscription' ) ) {
						$sub    = $txn->subscription();
						$renews = $sub && isset( $sub->status ) && 'active' === $sub->status;
					}
				} elseif ( is_numeric( $txn ) ) {
					$product_id = (int) $txn;
					$expires_at = '';
					$created_at = '';
					$renews     = false;
				} else {
					continue;
				}

				$expires = member_snapshot_is_lifetime( $expires_at ) ? null : strtotime( $expires_at . ' UTC' );

				// Keep the transaction that runs longest when a product appears twice.
				if ( isset( $by_product[ $product_id ] ) ) {
					$current = $by_product[ $product_id ]['expires'];
					if ( null === $current || ( null !== $expires && $expires <= $current ) ) {
						continue;
					}
				}

				$started = $created_at ? strtotime( $created_at . ' UTC' ) : 0;

				$by_product[ $product_id ] = array(
					'title'   => member_snapshot_post_title( $product_id, __( 'Membership', 'member-snapshot' ) ),
					'expires' => $expires,
					'started' => $started,
					'renews'  => $renews,
					'url'     => get_permalink( $product_id ),
				);
			}

			foreach ( $by_product as $row ) {
				$rows[] = member_snapshot_shape_membership( $row );
			}
		} catch ( Throwable $e ) {
			$rows = array();
		}
	}

	/**
	 * Filter the memberships shown on the card. Use this to add rows from another membership plugin.
	 *
	 * @param array[] $rows    Membership rows.
	 * @param int     $user_id User ID.
	 */
	$rows = apply_filters( 'member_snapshot_memberships', $rows, $user_id );

	return member_snapshot_clean_rows(
		$rows,
		array(
			'title'    => '',
			'status'   => 'active',
			'expires'  => null,
			'renews'   => false,
			'days'     => 0,
			'progress' => 100,
			'url'      => '',
		)
	);
}

/**
 * Make rows returned by a filter safe to render: drop anything that is not an array and
 * fill in missing keys, so a callback that omits a field cannot cause PHP warnings.
 *
 * @param mixed $rows     Value returned by the filter.
 * @param array $defaults Default value for each expected key.
 * @return array[]
 */
function member_snapshot_clean_rows( $rows, $defaults ) {
	if ( ! is_array( $rows ) ) {
		return array();
	}

	$clean = array();
	foreach ( $rows as $row ) {
		if ( is_array( $row ) ) {
			$clean[] = wp_parse_args( $row, $defaults );
		}
	}

	return $clean;
}

/**
 * Add status and progress to a raw membership row.
 *
 * @param array $row title, expires, started, renews, url.
 * @return array
 */
function member_snapshot_shape_membership( $row ) {
	$now     = time();
	$expires = $row['expires'];

	if ( null === $expires ) {
		$row['status']   = 'lifetime';
		$row['progress'] = 100;
		return $row;
	}

	/**
	 * Filter how many days before a non-renewing plan ends it is flagged "ending soon" (amber pill).
	 *
	 * @param int   $days Number of days. Default 14.
	 * @param array $row  Membership row.
	 */
	$ending_days = max( 0, (int) apply_filters( 'member_snapshot_ending_soon_days', 14, $row ) );

	$days_left       = (int) floor( ( $expires - $now ) / DAY_IN_SECONDS );
	$row['days']     = max( 0, $days_left );
	$row['status']   = ( ! $row['renews'] && $days_left <= $ending_days ) ? 'ending' : 'active';
	$span            = $row['started'] ? max( 1, $expires - $row['started'] ) : 0;
	$row['progress'] = $span ? (int) round( max( 0, min( 1, ( $expires - $now ) / $span ) ) * 100 ) : 100;

	return $row;
}

/**
 * Enrolled LearnDash courses for a user, unfinished courses first.
 *
 * Each row: title, url, percent, completed, total.
 *
 * @param int $user_id User ID.
 * @return array[]
 */
function member_snapshot_courses( $user_id ) {
	$rows = array();

	if ( function_exists( 'learndash_user_get_enrolled_courses' ) && function_exists( 'learndash_course_progress' ) ) {
		$course_ids = (array) learndash_user_get_enrolled_courses( $user_id, array(), true );
		foreach ( $course_ids as $course_id ) {
			$progress = learndash_course_progress(
				array(
					'user_id'   => $user_id,
					'course_id' => $course_id,
					'array'     => true,
				)
			);
			$rows[]   = array(
				'title'     => member_snapshot_post_title( $course_id, __( 'Course', 'member-snapshot' ) ),
				'url'       => get_permalink( $course_id ),
				'percent'   => isset( $progress['percentage'] ) ? (int) $progress['percentage'] : 0,
				'completed' => isset( $progress['completed'] ) ? (int) $progress['completed'] : 0,
				'total'     => isset( $progress['total'] ) ? (int) $progress['total'] : 0,
			);
		}

		usort(
			$rows,
			function ( $a, $b ) {
				$a_done = $a['percent'] >= 100;
				$b_done = $b['percent'] >= 100;
				if ( $a_done !== $b_done ) {
					return $a_done ? 1 : -1;
				}
				return $b['percent'] - $a['percent'];
			}
		);
	}

	/**
	 * Filter the courses shown on the card.
	 *
	 * @param array[] $rows    Course rows.
	 * @param int     $user_id User ID.
	 */
	$rows = apply_filters( 'member_snapshot_courses', $rows, $user_id );

	return member_snapshot_clean_rows(
		$rows,
		array(
			'title'     => '',
			'url'       => '',
			'percent'   => 0,
			'completed' => 0,
			'total'     => 0,
		)
	);
}

/**
 * Sample data for previews, so the card can be styled before anyone has joined.
 *
 * @return array
 */
function member_snapshot_demo_data() {
	$now = time();
	return array(
		'memberships' => array(
			member_snapshot_shape_membership(
				array(
					'title'   => __( 'Pro Membership', 'member-snapshot' ),
					'expires' => $now + 23 * DAY_IN_SECONDS,
					'started' => $now - 7 * DAY_IN_SECONDS,
					'renews'  => true,
					'url'     => '#',
				)
			),
			member_snapshot_shape_membership(
				array(
					'title'   => __( 'Workshop Pass', 'member-snapshot' ),
					'expires' => $now + 6 * DAY_IN_SECONDS,
					'started' => $now - 84 * DAY_IN_SECONDS,
					'renews'  => false,
					'url'     => '#',
				)
			),
			member_snapshot_shape_membership(
				array(
					'title'   => __( 'Founding Member', 'member-snapshot' ),
					'expires' => null,
					'started' => 0,
					'renews'  => false,
					'url'     => '#',
				)
			),
		),
		'courses'     => array(
			array(
				'title'     => __( 'Getting Started', 'member-snapshot' ),
				'url'       => '#',
				'percent'   => 60,
				'completed' => 6,
				'total'     => 10,
			),
			array(
				'title'     => __( 'Advanced Techniques', 'member-snapshot' ),
				'url'       => '#',
				'percent'   => 15,
				'completed' => 2,
				'total'     => 13,
			),
			array(
				'title'     => __( 'Welcome Course', 'member-snapshot' ),
				'url'       => '#',
				'percent'   => 100,
				'completed' => 4,
				'total'     => 4,
			),
		),
	);
}

/**
 * Where "Manage account" should point.
 *
 * @return string
 */
function member_snapshot_account_url() {
	$url = '';
	if ( class_exists( 'MeprOptions' ) ) {
		try {
			$options = MeprOptions::fetch();
			if ( method_exists( $options, 'account_page_url' ) ) {
				$url = $options->account_page_url();
			}
		} catch ( Throwable $e ) {
			$url = '';
		}
	}
	/**
	 * Filter the "Manage account" link. Return an empty string to hide the button.
	 *
	 * @param string $url Account page URL.
	 */
	return apply_filters( 'member_snapshot_account_url', $url ? $url : admin_url( 'profile.php' ) );
}
