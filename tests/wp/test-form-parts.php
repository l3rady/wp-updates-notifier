<?php
/**
 * The pieces the settings forms share (#512).
 *
 * @package wp-updates-notifier
 */

use WPUN\Admin\Form_Parts;

/**
 * `Form_Parts::control()` and `Form_Parts::external_note()`.
 */
class Test_Form_Parts extends WPUN_Test_Case {

	/**
	 * The note says where the value comes from, and has an id only when asked for one.
	 */
	public function test_the_external_note_with_and_without_an_id() {
		$this->assertSame(
			' <span class="description sc-wpun-external" id="field-external">Set by constant X_Y</span>',
			Form_Parts::external_note( 'constant X_Y', 'field-external' )
		);
		$this->assertSame(
			' <span class="description sc-wpun-external">Set by constant X_Y</span>',
			Form_Parts::external_note( 'constant X_Y' )
		);
	}

	/**
	 * The source is escaped.
	 */
	public function test_the_external_note_is_escaped() {
		$html = Form_Parts::external_note( '<b>x</b>', '"id' );

		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringContainsString( 'Set by &lt;b&gt;x&lt;/b&gt;', $html );
		$this->assertStringContainsString( 'id="&quot;id"', $html );
	}

	/**
	 * A control draws the extra choices it is given, and the control uses the note of an external value.
	 */
	public function test_a_control_draws_extra_choices() {
		$schema = array(
			'type'    => 'enum',
			'options' => array(
				'a' => 'Option A',
				'b' => 'Option B',
			),
		);

		$plain = Form_Parts::control( $schema, 'f[x]', 'f_x', 'gone', '' );
		$extra = Form_Parts::control( $schema, 'f[x]', 'f_x', 'gone', '', null, '', false, array( 'gone' => 'gone (no longer available)' ) );

		$this->assertStringNotContainsString( 'no longer available', $plain );
		$this->assertStringContainsString( 'gone (no longer available)', $extra );
		$this->assertMatchesRegularExpression( '#value="gone"[^>]*checked|checked[^>]*value="gone"|value="gone" selected#', $extra, 'The extra choice is the current one.' );
		$this->assertStringContainsString( 'Option A', $extra );
	}

	/**
	 * The note of an external value is part of a control, with the id its control points to.
	 */
	public function test_a_control_has_the_external_note() {
		$schema = array(
			'type'    => 'enum',
			'options' => array( 'a' => 'Option A' ),
		);

		$html = Form_Parts::control( $schema, 'f[x]', 'f_x', 'a', '', 'constant X_Y' );

		$this->assertStringContainsString( Form_Parts::external_note( 'constant X_Y', 'f_x-external' ), $html );
		$this->assertStringContainsString( 'f_x-external', $html );
		$this->assertStringContainsString( 'disabled', $html );
	}

	/**
	 * A table wraps its rows, and no rows draw nothing.
	 */
	public function test_a_table_of_rows() {
		$this->assertSame( '', Form_Parts::table( array() ) );
		$this->assertSame( '<table class="form-table" role="presentation"><tbody><tr>a</tr><tr>b</tr></tbody></table>', Form_Parts::table( array( '<tr>a</tr>', '<tr>b</tr>' ) ) );
	}

	/**
	 * Only the field groups with rows are drawn, in the order declared, with a clean id; a collapsed one opens on an error.
	 */
	public function test_the_frames_of_field_groups() {
		$groups  = array(
			'empty'   => array( 'label' => 'Empty' ),
			'two'     => array(
				'label'     => 'Two',
				'collapsed' => true,
			),
			'one.dot' => array(
				'label'       => 'One',
				'description' => 'Help.',
			),
			'folded'  => array(
				'label'     => 'Folded',
				'collapsed' => true,
			),
		);
		$buckets = array(
			''        => array( 'loose' => '<tr>loose</tr>' ),
			'one.dot' => array( 'a' => '<tr>a</tr>' ),
			'two'     => array( 'b' => '<tr>b</tr>' ),
			'folded'  => array( 'c' => '<tr>c</tr>' ),
		);

		$html = Form_Parts::field_group_frames( 'p_', $groups, $buckets, array( 'b', 'loose' ) );

		$this->assertStringNotContainsString( 'Empty', $html );
		$this->assertStringNotContainsString( 'loose', $html, 'The rows without a group are not drawn here.' );
		$this->assertLessThan( strpos( $html, '<legend><h3>One' ), strpos( $html, '<summary>Two' ), 'In the order declared.' );
		$this->assertStringContainsString( 'id="p_one_dot-description"', $html );
		$this->assertStringContainsString( '<details class="sc-wpun-field-group-details" open><summary>Two</summary>', $html, 'Opened by the error of one of its fields.' );
		$this->assertStringContainsString( '<details class="sc-wpun-field-group-details"><summary>Folded</summary>', $html );
		$this->assertSame( 3, substr_count( $html, '<table class="form-table"' ) );
	}

	/**
	 * Values that are not an icon.
	 *
	 * @return array
	 */
	public function data_bad_icons() {
		return array(
			'empty'       => array( '' ),
			'bare prefix' => array( 'dashicons-' ),
			'upper case'  => array( 'Dashicons-Foo' ),
			'space'       => array( 'dashicons-foo bar' ),
			'markup'      => array( 'dashicons-foo"><script>' ),
			'newline'     => array( "dashicons-foo\n" ),
			'url'         => array( 'https://example.com/icon.png' ),
			'array'       => array( array( 'dashicons-foo' ) ),
			'integer'     => array( 5 ),
			'null'        => array( null ),
		);
	}

	/**
	 * A Dashicons class name gives a hidden span.
	 */
	public function test_icon_draws_a_hidden_span() {
		$this->assertSame( '<span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>', Form_Parts::icon( 'dashicons-admin-generic' ) );
		$this->assertTrue( Form_Parts::is_icon( 'dashicons-format-chat' ) );
		$this->assertTrue( Form_Parts::is_icon( 'dashicons-3d' ) );
	}

	/**
	 * Anything else gives nothing.
	 *
	 * @dataProvider data_bad_icons
	 *
	 * @param mixed $value The value.
	 */
	public function test_icon_ignores_a_bad_value( $value ) {
		$this->assertFalse( Form_Parts::is_icon( $value ) );
		$this->assertSame( '', Form_Parts::icon( $value ) );
	}

	/**
	 * A collapsed frame has the icon in the summary and none in the hidden legend.
	 */
	public function test_a_collapsed_frame_has_the_icon_in_the_summary_only() {
		$html = Form_Parts::frame_open( 'x', 'Label', '', true, false, false, 'dashicons-visibility' );

		$this->assertStringContainsString( '<summary><span class="dashicons dashicons-visibility" aria-hidden="true"></span>Label</summary>', $html );
		$this->assertStringContainsString( '<legend class="screen-reader-text">Label</legend>', $html );
		$this->assertSame( 1, substr_count( $html, 'aria-hidden' ) );
	}

	/**
	 * An open frame has the icon in the heading.
	 */
	public function test_an_open_frame_has_the_icon_in_the_heading() {
		$html = Form_Parts::frame_open( 'x', 'Label', '', false, false, true, 'dashicons-visibility' );

		$this->assertStringContainsString( '<legend><h3><span class="dashicons dashicons-visibility" aria-hidden="true"></span>Label</h3></legend>', $html );
	}

	/**
	 * Without an icon, or with a bad one, the markup is the old one.
	 *
	 * @dataProvider data_bad_icons
	 *
	 * @param mixed $value The value.
	 */
	public function test_a_frame_without_a_usable_icon_has_no_span( $value ) {
		$icon = is_string( $value ) ? $value : '';
		foreach ( array( true, false ) as $collapsed ) {
			$html = Form_Parts::frame_open( 'x', 'Label', '', $collapsed, false, false, $icon );

			$this->assertStringNotContainsString( 'dashicons', $html );
			$this->assertStringNotContainsString( '<script>', $html );
			$this->assertSame( $html, Form_Parts::frame_open( 'x', 'Label', '', $collapsed, false, false ) );
		}
	}

	// The exact markup and the edges (#640).

	/**
	 * A row has its header, its cell and both closed, and the header is a label only for a single control.
	 */
	public function test_a_row_and_its_header() {
		$this->assertSame(
			'<tr><th scope="row"><label for="tid">Title <span class="description">(required)</span></label></th><td><b>c</b></td></tr>',
			Form_Parts::row( 'Title', 'tid', '<b>c</b>', true )
		);
		$this->assertSame( '<tr><th scope="row">Title</th><td>c</td></tr>', Form_Parts::row( 'Title', '', 'c' ) );
		$this->assertSame( 'Title', Form_Parts::title_html( 'Title', '', false ) );
		$this->assertSame( '<label for="x">Title</label>', Form_Parts::title_html( 'Title', 'x', false ) );
	}

	/**
	 * The description and the condition note follow the control, closed, and the control points to both.
	 */
	public function test_a_control_has_its_description_and_its_condition_note() {
		$this->assertSame(
			'<input type="text" class="regular-text" id="i" name="n" value="v" aria-describedby="i-description i-applies-when" />'
			. '<p class="description" id="i-description">Desc</p>'
			. '<p class="description sc-wpun-applies-when" id="i-applies-when">Used only when X.</p>',
			Form_Parts::control(
				array(
					'type'        => 'text',
					'description' => 'Desc',
				),
				'n',
				'i',
				'v',
				'',
				null,
				'Used only when X.'
			)
		);
	}

	/**
	 * A collapsed frame is a details element, open on request, with the text of the frame in a closed paragraph.
	 */
	public function test_a_frame_opens_with_its_text() {
		$this->assertSame(
			'<details class="sc-wpun-field-group-details" open><summary><span class="dashicons dashicons-flag" aria-hidden="true"></span>Label</summary>'
			. '<fieldset class="sc-wpun-field-group" aria-describedby="d-description"><legend class="screen-reader-text">Label</legend>'
			. '<p class="description" id="d-description">Text</p>',
			Form_Parts::frame_open( 'd', 'Label', 'Text', true, true, false, 'dashicons-flag' )
		);
		$this->assertSame(
			'<details class="sc-wpun-field-group-details"><summary>Label</summary><fieldset class="sc-wpun-field-group"><legend class="screen-reader-text">Label</legend>',
			Form_Parts::frame_open( 'd', 'Label', '', true, false, false )
		);
	}

	/**
	 * An icon must be a whole class name: text before it is not one.
	 */
	public function test_an_icon_is_a_whole_class_name() {
		$this->assertTrue( Form_Parts::is_icon( 'dashicons-flag' ) );
		$this->assertFalse( Form_Parts::is_icon( 'x dashicons-flag' ) );
		$this->assertFalse( Form_Parts::is_icon( 'x-dashicons-flag' ) );
	}

	/**
	 * An error that points nowhere is plain text, even when the callback answers with nothing.
	 */
	public function test_an_error_that_links_nowhere_is_plain_text() {
		$html  = $this->render(
			static function () {
				Form_Parts::error_summary(
					array(
						'a' => 'Linked.',
						'b' => 'Not linked.',
					),
					static fn( $key ) => 'a' === $key ? 'field-a' : null,
					'Not saved.'
				);
			}
		);
		$xpath = $this->dom( $html );

		$this->assertSame( 1, $xpath->query( '//a' )->length );
		$this->assertSame( 'Linked.', trim( $xpath->query( '//a[@href="#field-a"]' )->item( 0 )->textContent ) );
		$this->assertSame( 2, $xpath->query( '//li' )->length );
		$this->assertSame( 'Not linked.', trim( $xpath->query( '//li' )->item( 1 )->textContent ) );
	}

	/**
	 * The words of a condition: a boolean's zero is No, one is Yes, and a false or true text value is a text.
	 */
	public function test_the_words_of_a_condition() {
		$boolean = array( 'type' => 'boolean' );

		$this->assertSame( 'No', Form_Parts::value_text( 0, $boolean ) );
		$this->assertSame( 'No', Form_Parts::value_text( '0', $boolean ) );
		$this->assertSame( 'No', Form_Parts::value_text( false, $boolean ) );
		$this->assertSame( 'Yes', Form_Parts::value_text( 1, $boolean ) );
		$this->assertSame( 'Yes', Form_Parts::value_text( true, $boolean ) );

		$enum = array(
			'type'    => 'enum',
			'options' => array(
				''  => 'Any',
				'0' => 'Zero',
			),
		);
		$this->assertSame( 'Any', Form_Parts::value_text( false, $enum ) );
		$this->assertSame( 'Zero', Form_Parts::value_text( 0, $enum ) );
		$this->assertSame( 'Any', Form_Parts::value_text( array( 'x' ), $enum ), 'A value that is no text is the empty text.' );
		$this->assertSame( '', Form_Parts::value_text( array( 'x' ), $boolean ) );
	}

	/**
	 * Texts are joined as a list.
	 */
	public function test_texts_are_joined_as_a_list() {
		$this->assertSame( 'A', Form_Parts::join_texts( array( 'A' ), 'or' ) );
		$this->assertSame( 'A or B', Form_Parts::join_texts( array( 'A', 'B' ), 'or' ) );
		$this->assertSame( 'A, B or C', Form_Parts::join_texts( array( 'A', 'B', 'C' ), 'or' ) );
		$this->assertSame( 'A, B and C', Form_Parts::join_texts( array( 'A', 'B', 'C' ), 'and' ) );
	}

	/**
	 * What a failed save left is given back when it is whole and fresh, and not when it is not.
	 */
	public function test_the_round_trip_is_given_back_only_when_whole_and_fresh() {
		$user = $this->become_admin();
		$key  = 'sc_wpun_test_form';
		$put  = static function ( array $meta ) use ( $user, $key ) {
			update_user_meta( $user, $key, $meta + array( 'site' => get_current_blog_id() ) );
		};

		$put(
			array(
				'time'   => time() - 270,
				'form'   => 'f',
				'values' => array( 'a' => 1 ),
				'errors' => array(
					'x' => 'Bad',
					'y' => 5,
				),
			)
		);
		$this->assertSame(
			array(
				'values' => array( 'a' => 1 ),
				'errors' => array( 'x' => 'Bad' ),
			),
			Form_Parts::round_trip( $key, 'f', false ),
			'Four and a half minutes old is fresh, and an error that is no text is dropped.'
		);

		$put(
			array(
				'time'   => time() - 10,
				'form'   => 'f',
				'values' => array(),
			)
		);
		$this->assertSame(
			array(
				'values' => array(),
				'errors' => array(),
			),
			Form_Parts::round_trip( $key, 'f', false ),
			'Without errors or values it is still whole.'
		);

		$put(
			array(
				'time'   => time() - 10,
				'form'   => 'f',
				'errors' => array( 'x' => 'Bad' ),
			)
		);
		$this->assertSame(
			array(
				'values' => array(),
				'errors' => array( 'x' => 'Bad' ),
			),
			Form_Parts::round_trip( $key, 'f', false ),
			'Without values it is still whole.'
		);

		$put(
			array(
				'time'   => time() - 301,
				'form'   => 'f',
				'values' => array(),
				'errors' => array(),
			)
		);
		$this->assertNull( Form_Parts::round_trip( $key, 'f', false ), 'Older than five minutes.' );

		$put(
			array(
				'time' => (string) time(),
				'form' => 'f',
			)
		);
		$this->assertNull( Form_Parts::round_trip( $key, 'f', false ), 'A time that is no number.' );

		$put( array( 'form' => 'f' ) );
		$this->assertNull( Form_Parts::round_trip( $key, 'f', false ), 'No time.' );

		$put(
			array(
				'time' => time(),
				'form' => 'other',
			)
		);
		$this->assertNull( Form_Parts::round_trip( $key, 'f', false ), 'Another form.' );

		update_user_meta(
			$user,
			$key,
			array(
				'time' => time(),
				'form' => 'f',
			)
		);
		$this->assertNull( Form_Parts::round_trip( $key, 'f', false ), 'No site.' );
	}

	/**
	 * A logged-out visitor has no round trip, and user 1, the first user, has theirs.
	 */
	public function test_a_logged_out_visitor_has_no_round_trip() {
		wp_set_current_user( 1 );
		Form_Parts::remember( 'sc_wpun_test_form', 'f', array( 'a' => 1 ), array() );
		$this->assertSame( array( 'a' => 1 ), Form_Parts::round_trip( 'sc_wpun_test_form', 'f', true )['values'] ?? null );

		wp_set_current_user( 0 );
		$this->assertNull( Form_Parts::round_trip( 'sc_wpun_test_form', 'f', true ) );
	}

	/**
	 * A form saved exactly five minutes ago is still fresh.
	 */
	public function test_the_round_trip_is_fresh_for_the_whole_five_minutes() {
		$user   = $this->become_admin();
		$before = time();
		update_user_meta(
			$user,
			'sc_wpun_test_form',
			array(
				'site'   => get_current_blog_id(),
				'time'   => $before - 5 * MINUTE_IN_SECONDS,
				'form'   => 'f',
				'values' => array(),
				'errors' => array(),
			)
		);
		$round = Form_Parts::round_trip( 'sc_wpun_test_form', 'f', false );

		if ( time() === $before ) {
			$this->assertNotNull( $round );
		} else {
			$this->assertNull( $round );
		}
	}

	/**
	 * The errors of a validation are keyed by field; one that names no known field has no key, and the first message of a key stays.
	 */
	public function test_collecting_errors() {
		$result = new WP_Error( 'one', 'First.', array( 'field' => 'name' ) );
		$result->add( 'two', 'Second.', array( 'field' => 'name' ) );
		$result->add( 'three', 'Stranger.', array( 'field' => 'unknown' ) );
		$result->add( 'four', 'Loose.' );
		$result->add( 'five', 'Odd.', 'not a list' );
		$errors = array();

		Form_Parts::collect_errors( $errors, $result, 'settings', array( 'name' => array() ) );

		$this->assertSame(
			array(
				'settings.name' => 'First.',
				''              => 'Stranger.',
			),
			$errors
		);

		$errors = array();
		Form_Parts::collect_errors( $errors, new WP_Error( 'one', 'First.', array( 'field' => 'name' ) ), '', array( 'name' => array() ) );
		$this->assertSame( array( 'name' => 'First.' ), $errors );
	}

	/**
	 * The posted settings lose the secrets and the clear boxes and keep the rest, declared or not.
	 */
	public function test_posted_settings_without_secrets() {
		$this->assertSame(
			array(
				'plain'      => 'a',
				'undeclared' => 'b',
			),
			Form_Parts::without_secrets(
				array(
					'plain'        => 'a',
					'token'        => 's',
					'token__clear' => '1',
					'undeclared'   => 'b',
				),
				array(
					'plain' => array( 'type' => 'text' ),
					'token' => array( 'type' => 'secret' ),
				)
			)
		);
	}

	/**
	 * A frame is closed with its fieldset, and inside its details element when it was collapsed; a group without a label has an empty title.
	 */
	public function test_frames_are_closed_and_may_have_no_label() {
		$this->assertSame( '</fieldset>', Form_Parts::frame_close( false ) );
		$this->assertSame( '</fieldset></details>', Form_Parts::frame_close( true ) );

		$html = Form_Parts::field_group_frames( 'p_', array( 'g' => array() ), array( 'g' => array( 'x' => '<tr></tr>' ) ), array() );

		$this->assertStringContainsString( '<legend><h3></h3></legend>', $html );
	}

	/**
	 * Only an enum draws the label of an option for a value; any list of texts, even an empty one, is joined.
	 */
	public function test_a_value_has_the_label_of_its_option_only_for_an_enum() {
		$options = array( 'a' => 'Label A' );

		$this->assertSame( 'a', Form_Parts::value_text( 'a', array( 'type' => 'text', 'options' => $options ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( 'Label A', Form_Parts::value_text( 'a', array( 'type' => 'enum', 'options' => $options ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( '', Form_Parts::join_texts( array(), 'or' ) );
	}
}
