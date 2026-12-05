<?php
/**
 * The schedule of the update check in network mode, kept on the main site.
 *
 * A single-site run cannot be a network: the tests give the scheduler a context that says it is one. Only what does not
 * switch sites is reached this way; the switching itself needs a multisite.
 *
 * @package wp-updates-notifier
 */

/**
 * Scheduler on a network's sites other than the main one.
 */
class Test_Scheduling_Network extends WPUN_Test_Case {

	/**
	 * Single site only: a multisite run has the real functions, and the network itself.
	 */
	public function set_up() {
		parent::set_up();

		$this->require_single_site();
		wp_clear_scheduled_hook( 'sc_wpun_update_check' );
	}

	/**
	 * A scheduler that is told whether the plugin runs for a network and which site is the main one.
	 *
	 * Single-site tests cannot be a network, so the context answers for it.
	 *
	 * @param bool $network   Whether it is network mode.
	 * @param int  $main_site The main site's id.
	 * @return \WPUN\Scheduler
	 */
	private function scheduler_for( bool $network, int $main_site ) {
		$context = new class( $network, $main_site ) extends \WPUN\Network_Context {
			/**
			 * Whether it is network mode.
			 *
			 * @var bool
			 */
			private $network;

			/**
			 * The main site.
			 *
			 * @var int
			 */
			private $main_site;

			/**
			 * Set the answers.
			 *
			 * @param bool $network   Network mode.
			 * @param int  $main_site Main site.
			 */
			public function __construct( bool $network, int $main_site ) {
				$this->network   = $network;
				$this->main_site = $main_site;
			}

			/**
			 * Whether it is network mode.
			 *
			 * @return bool
			 */
			public function is_network(): bool {
				return $this->network;
			}

			/**
			 * The main site.
			 *
			 * @return int
			 */
			public function main_site_id(): int {
				return $this->main_site;
			}
		};

		return new \WPUN\Scheduler( sc_wpun()->settings(), $context );
	}

	/**
	 * A request on the main site of a network, or on a single site, schedules where it is.
	 */
	public function test_the_main_site_and_a_single_site_schedule_here() {
		$here = get_current_blog_id();

		$this->scheduler_for( true, $here )->enable_cron( 'daily' );
		$this->assertSame( 'daily', wp_get_schedule( 'sc_wpun_update_check' ) );

		$this->scheduler_for( false, $here + 1 )->enable_cron( 'hourly' );
		$this->assertSame( 'hourly', wp_get_schedule( 'sc_wpun_update_check' ) );

		$this->scheduler_for( true, $here )->disable_cron();
		$this->assertFalse( wp_next_scheduled( 'sc_wpun_update_check' ) );

		$this->scheduler_for( false, $here + 1 )->enable_cron( 'daily' );
		$this->scheduler_for( false, $here + 1 )->disable_cron();
		$this->assertFalse( wp_next_scheduled( 'sc_wpun_update_check' ) );
	}

	/**
	 * A request on another site of a network does not put the check on the schedule, and the main site does.
	 */
	public function test_another_site_of_a_network_does_not_repair_the_schedule() {
		$here = get_current_blog_id();

		$this->scheduler_for( true, $here + 1 )->maybe_schedule();
		$this->assertFalse( wp_next_scheduled( 'sc_wpun_update_check' ) );

		$this->scheduler_for( true, $here )->maybe_schedule();
		$this->assertNotFalse( wp_next_scheduled( 'sc_wpun_update_check' ) );
	}

	/**
	 * The leftover event of a site from before network activation is cleared, and nothing else is done.
	 */
	public function test_the_leftover_event_is_cleared() {
		wp_schedule_event( time() + 60, 'hourly', 'sc_wpun_update_check' );

		$this->scheduler_for( true, get_current_blog_id() + 1 )->clear_leftover_event();

		$this->assertFalse( wp_next_scheduled( 'sc_wpun_update_check' ) );
	}
}
