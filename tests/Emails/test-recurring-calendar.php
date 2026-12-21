<?php
require_once dirname( __DIR__ ) . '/includes/class-regression-test-case.php';

use Hizzle\Noptin\Emails\Types\Recurring;
use Hizzle\Noptin\Automation_Rules\Triggers\Date;
use Hizzle\Noptin\Emails\Email;
use Hizzle\Noptin\Tasks\Main as Tasks;

/** Isolate the scheduling predicate from unrelated licensing and delivery checks. */
class Noptin_Recurring_Calendar_Email extends Email {
	public $sendable = true;

	/**
	 * Supply the scheduler's already-tested sendability predicate.
	 *
	 * @param bool $return_wp_error Whether callers request an error.
	 * @return bool Sendable state.
	 */
	public function can_send( $return_wp_error = false ) { return $this->sendable; }
}

/** Calendar schedules must retain the selected day and convert local time exactly once. */
class Test_Recurring_Calendar extends Noptin_Regression_Test_Case {
	/**
	 * Fixed calendar anchors for both periodic campaigns and Date triggers.
	 *
	 * @return array Frequency settings, anchor, retry count, and expected wall time.
	 */
	public static function calendar_cases() {
		return array(
			'daily-year-rollover' => array( array( 'frequency' => 'daily' ), '2031-12-31 12:00:00', 0, '2032-01-01 07:00:00' ),
			'daily-leap-day' => array( array( 'frequency' => 'daily' ), '2032-02-28 12:00:00', 0, '2032-02-29 07:00:00' ),
			'daily-non-leap-day' => array( array( 'frequency' => 'daily' ), '2031-02-28 12:00:00', 0, '2031-03-01 07:00:00' ),
			'daily-skip-weekend' => array( array( 'frequency' => 'daily', 'skip_days' => array( 0, 6 ) ), '2032-01-02 12:00:00', 0, '2032-01-05 07:00:00' ),
			'all-days-skipped' => array( array( 'frequency' => 'daily', 'skip_days' => range( 0, 6 ) ), '2032-01-01 12:00:00', 0, false ),
			'weekly-monday' => array( array( 'frequency' => 'weekly', 'day' => 1 ), '2032-01-01 12:00:00', 0, '2032-01-05 07:00:00' ),
			'weekly-selected-day-skipped' => array( array( 'frequency' => 'weekly', 'day' => 1, 'skip_days' => array( 1 ) ), '2032-01-01 12:00:00', 0, false ),
			'monthly-leap-clamp' => array( array( 'frequency' => 'monthly', 'date' => 31 ), '2032-01-15 12:00:00', 0, '2032-02-29 07:00:00' ),
			'monthly-normal-clamp' => array( array( 'frequency' => 'monthly', 'date' => 29 ), '2031-01-15 12:00:00', 0, '2031-02-28 07:00:00' ),
			'monthly-restore-selected-day' => array( array( 'frequency' => 'monthly', 'date' => 29 ), '2031-02-15 12:00:00', 0, '2031-03-29 07:00:00' ),
			'monthly-short-to-long' => array( array( 'frequency' => 'monthly', 'date' => 31 ), '2032-04-15 12:00:00', 0, '2032-05-31 07:00:00' ),
			'monthly-year-rollover' => array( array( 'frequency' => 'monthly', 'date' => 15 ), '2031-12-20 12:00:00', 0, '2032-01-15 07:00:00' ),
			'yearly-leap-day-number' => array( array( 'frequency' => 'yearly', 'year_day' => 60 ), '2031-01-01 12:00:00', 1, '2032-02-29 07:00:00' ),
			'yearly-non-leap-last-day' => array( array( 'frequency' => 'yearly', 'year_day' => 366 ), '2032-01-01 12:00:00', 1, '2033-12-31 07:00:00' ),
			'yearly-default-first-day' => array( array( 'frequency' => 'yearly' ), '2031-01-01 12:00:00', 1, '2032-01-01 07:00:00' ),
			'manual' => array( array( 'frequency' => 'manual' ), '2032-01-01 12:00:00', 0, false ),
			'unknown-frequency' => array( array( 'frequency' => 'unknown' ), '2032-01-01 12:00:00', 0, false ),
			'invalid-time' => array( array( 'frequency' => 'daily', 'time' => '25:99' ), '2032-01-01 12:00:00', 0, false ),
		);
	}

	/**
	 * Verify the same calendar contract through both supported scheduling features.
	 *
	 * @dataProvider calendar_cases
	 * @param array        $settings Timing options.
	 * @param string       $anchor Reference wall time.
	 * @param int          $tries Prior scheduling attempts.
	 * @param string|false $expected Expected local wall time.
	 */
	public function test_calendar_boundaries( $settings, $anchor, $tries, $expected ) {
		update_option( 'timezone_string', 'UTC' );
		$settings = array_merge( array( 'time' => '07:00', 'skip_days' => array() ), $settings );
		$email = new Email( array( 'options' => $settings ) );
		$rule = noptin_get_automation_rule( 0 );
		$rule->set_trigger_settings( $settings );
		$timestamp = strtotime( $anchor . ' UTC' );
		foreach ( array(
			array( new Recurring(), 'calculate_next_send_date', $email ),
			array( new Date(), 'calculate_next_run_date', $rule ),
		) as list( $scheduler, $method_name, $subject ) ) {
			$method = new ReflectionMethod( $scheduler, $method_name );
			$method->setAccessible( true );
			$result = $method->invoke( $scheduler, $subject, false, $timestamp, $tries );
			$this->assertSame( false === $expected ? false : strtotime( $expected . ' UTC' ), $result, get_class( $scheduler ) );
		}
	}

	/**
	 * Site zones with fractional offsets and different summer/winter offsets.
	 *
	 * @return array Timezone and local future date.
	 */
	public static function timezone_cases() {
		return array(
			'utc' => array( 'UTC', '2032-07-15 07:00:00' ),
			'fractional-east' => array( 'Asia/Kathmandu', '2032-07-15 07:00:00' ),
			'new-york-summer' => array( 'America/New_York', '2032-07-15 07:00:00' ),
			'new-york-winter' => array( 'America/New_York', '2032-01-15 07:00:00' ),
			'auckland-summer' => array( 'Pacific/Auckland', '2032-01-15 07:00:00' ),
			'auckland-winter' => array( 'Pacific/Auckland', '2032-07-15 07:00:00' ),
		);
	}

	/**
	 * Public scheduling stores exactly one task at the configured local instant.
	 *
	 * @dataProvider timezone_cases
	 * @param string $zone Site timezone.
	 * @param string $local Configured next-send date.
	 */
	public function test_public_schedule_converts_local_time_once( $zone, $local ) {
		update_option( 'timezone_string', $zone );
		$id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft' ) );
		$email = new Noptin_Recurring_Calendar_Email( array(
			'id' => $id, 'options' => array( 'frequency' => 'x_days', 'x_days' => 2, 'time' => '07:00', 'next_send' => $local, 'skip_days' => array() ),
		) );
		$scheduler = new Recurring();
		$scheduler->schedule_campaign( $email );
		$scheduler->schedule_campaign( $email );
		$expected = ( new DateTimeImmutable( $local, new DateTimeZone( $zone ) ) )->getTimestamp() + MINUTE_IN_SECONDS;
		$this->assertSame( $expected, (int) next_scheduled_noptin_background_action( 'noptin_send_periodic_email', $id ) );
		$this->assertSame( $expected, (int) get_post_meta( $id, '_noptin_next_send', true ) );
		$tasks = Tasks::query( array( 'hook' => 'noptin_send_periodic_email', 'status' => 'pending' ) );
		$mine = array_filter( $tasks, static function ( $task ) use ( $id ) { return array( $id ) === json_decode( $task->get_args(), true ); } );
		$this->assertCount( 1, $mine );
		$email->sendable = false;
		$scheduler->schedule_campaign( $email );
		$this->assertFalse( next_scheduled_noptin_background_action( 'noptin_send_periodic_email', $id ) );
		$this->assertSame( '', get_post_meta( $id, '_noptin_next_send', true ) );
	}

	/**
	 * Existing positive intervals must survive rescheduling in each site timezone.
	 *
	 * @return array Site timezone and saved day interval.
	 */
	public static function recorded_send_cases() {
		$cases = array();
		foreach ( array( 'UTC', 'Asia/Kathmandu', 'America/New_York', 'Pacific/Auckland' ) as $zone ) {
			foreach ( array( 2, 730 ) as $days ) {
				$cases[ $zone . '-' . $days ] = array( $zone, $days );
			}
		}
		return $cases;
	}

	/**
	 * Rescheduling honors saved intervals, including values longer than the UI maximum.
	 *
	 * @dataProvider recorded_send_cases
	 * @param string $zone Site timezone.
	 * @param int    $days Saved interval.
	 */
	public function test_rescheduling_preserves_recorded_send_and_saved_interval( $zone, $days ) {
		update_option( 'timezone_string', $zone );
		$id = self::factory()->post->create( array( 'post_type' => 'noptin-campaign', 'post_status' => 'draft' ) );
		$last_send = time() - DAY_IN_SECONDS;
		update_post_meta( $id, '_noptin_last_send', $last_send );
		$email = new Noptin_Recurring_Calendar_Email( array(
			'id' => $id,
			'options' => array( 'frequency' => 'x_days', 'x_days' => $days, 'time' => '07:00', 'next_send' => '', 'skip_days' => array() ),
		) );
		$anchor = ( new DateTimeImmutable( '@' . $last_send ) )->setTimezone( new DateTimeZone( $zone ) );
		$expected = $anchor->modify( '+' . $days . ' days' )->setTime( 7, 0 )->getTimestamp() + MINUTE_IN_SECONDS;
		( new Recurring() )->schedule_campaign( $email, true );
		$this->assertSame( $expected, (int) next_scheduled_noptin_background_action( 'noptin_send_periodic_email', $id ) );
		$this->assertSame( $expected, (int) get_post_meta( $id, '_noptin_next_send', true ) );
	}

}
