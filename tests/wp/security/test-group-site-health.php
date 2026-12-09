<?php
/**
 * Settings groups in Site Health show no secret and no email address (#663).
 *
 * @package wp-updates-notifier
 */

use WPUN\Site_Health;

require_once __DIR__ . '/class-wpun-security-test-case.php';

/**
 * The fields of a group in its own section, in a section of an add-on and in the report helper.
 *
 * @group security
 */
class Test_Security_Group_Site_Health extends WPUN_Security_Test_Case {

	const SECRET = 'GROUP-SECRET-VALUE-4411';
	const EMAIL  = 'person@example.org';

	/**
	 * Register groups that hold a secret and an email address.
	 */
	public function set_up() {
		parent::set_up();

		add_action(
			'sc_wpun_register_settings',
			static function () {
				$fields = array(
					'token' => array(
						'type'   => 'secret',
						'secret' => true,
					),
					'owner' => array(
						'type'    => 'text',
						'default' => '',
					),
				);
				sc_wpun_register_settings_group( 'secdef', array( 'label' => 'Own for ' . self::EMAIL ), $fields );
				sc_wpun_register_settings_group(
					'secnew',
					array(
						'label'       => 'New',
						'site_health' => 'sec-new',
					),
					$fields
				);
				sc_wpun_register_settings_group(
					'secold',
					array(
						'label'       => 'Old',
						'site_health' => 'sec-old',
					),
					$fields
				);
				sc_wpun_register_settings_group(
					'secoff',
					array(
						'label'       => 'Off',
						'site_health' => false,
					),
					$fields
				);
			}
		);
		foreach ( array( 'secdef', 'secnew', 'secold', 'secoff' ) as $group ) {
			sc_wpun_settings_groups();
			sc_wpun()->settings_groups()->save(
				$group,
				array(
					'token' => self::SECRET,
					'owner' => self::EMAIL,
				)
			);
		}
	}

	/**
	 * Every place a group's values go.
	 */
	public function test_no_secret_and_no_address_reaches_the_site_info() {
		$health = sc_wpun()->site_health();
		$info   = $health->add_group_debug_info(
			array(
				'sec-old' => array(
					'label'  => 'Old add-on',
					'fields' => array(),
				),
			)
		);
		$all    = wp_json_encode( array( $info, sc_wpun_settings_group_report( 'secdef' ), sc_wpun_settings_group_report( 'secnew' ), sc_wpun_settings_group_report( 'secold' ), sc_wpun_settings_group_report( 'secoff' ) ) );

		$this->assertStringNotContainsString( self::SECRET, $all );
		$this->assertStringNotContainsString( self::EMAIL, $all );
		$this->assertStringContainsString( Site_Health::REDACTED, $all );
		$this->assertSame( 'set (database)', $info['sec-new']['fields']['secnew__token']['value'] );
		$this->assertSame( 'set (database)', $info['sec-old']['fields']['secold__token']['value'] );
		$this->assertSame( 'set', sc_wpun_settings_group_report( 'secoff' )['token']['value'] );
	}
}
