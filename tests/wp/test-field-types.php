<?php
/**
 * The text, textarea, url, email_list, secret and number field types, and the field type registry (#164).
 *
 * @package wp-updates-notifier
 */

use WPUN\Admin\Field_Renderer;
use WPUN\Field_Types;

/**
 * Drawing, sanitising and validating the built-in value types, and adding or replacing types with a filter.
 */
class Test_Field_Types extends WPUN_Test_Case {

	/**
	 * A channel with these fields.
	 *
	 * @param array $fields Fields.
	 * @return Test_Fields_Channel
	 */
	private function channel( array $fields ) {
		return new Test_Fields_Channel( 'test_types', $fields );
	}

	/**
	 * Validate one field with the default rules.
	 *
	 * @param array $field    Schema.
	 * @param mixed $value    Submitted value.
	 * @param array $stored   Stored settings.
	 * @param array $extra    More submitted settings.
	 * @return array|WP_Error
	 */
	private function check( array $field, $value, array $stored = array(), array $extra = array() ) {
		return $this->channel( array( 'f' => $field ) )->validate_settings( array( 'f' => $value ) + $extra, $stored );
	}

	/**
	 * Text and textarea.
	 */
	public function test_text_and_textarea() {
		$this->assertSame( array( 'f' => 'a b' ), $this->check( array( 'type' => 'text' ), " <b>a</b>\n b " ) );
		$this->assertSame( array( 'f' => "a\nb" ), $this->check( array( 'type' => 'textarea' ), "a\nb" ) );
		$this->assertSame( array( 'f' => '5' ), $this->check( array( 'type' => 'text' ), 5 ) );
		foreach ( array( 'text', 'textarea', 'url', 'email_list', 'secret' ) as $type ) {
			$error = $this->check( array( 'type' => $type ), array( 'x' ) );
			$this->assertInstanceOf( WP_Error::class, $error, $type );
			$this->assertSame( 'f', $error->get_error_data()['field'] );
		}
		$this->assertInstanceOf( WP_Error::class, $this->check( array( 'type' => 'text' ), true ) );
	}

	/**
	 * Urls.
	 */
	public function test_url() {
		$field = array( 'type' => 'url' );
		$this->assertSame( array( 'f' => 'https://example.com/path?q=1' ), $this->check( $field, ' https://example.com/path?q=1 ' ) );
		$this->assertSame( array( 'f' => 'http://example.com' ), $this->check( $field, 'HTTP://example.com' ) );
		$this->assertSame( array( 'f' => '' ), $this->check( $field, '' ) );
		foreach ( array( 'javascript:alert(1)', '/relative', '//example.com', 'ftp://x', 'example.com', 'https://', 'http:///x' ) as $bad ) {
			$error = $this->check( $field, $bad );
			$this->assertInstanceOf( WP_Error::class, $error, $bad );
			$this->assertSame( array( 'field' => 'f' ), $error->get_error_data() );
		}
	}

	/**
	 * `https_only` refuses http with its own message, and changes nothing else (API 1.1.0).
	 */
	public function test_url_https_only() {
		$field = array(
			'type'       => 'url',
			'https_only' => true,
		);
		$this->assertSame( array( 'f' => 'https://example.com/path?q=1' ), $this->check( $field, 'https://example.com/path?q=1' ) );
		$this->assertSame( array( 'f' => 'https://example.com' ), $this->check( $field, 'HTTPS://example.com' ) );
		$this->assertSame( array( 'f' => '' ), $this->check( $field, '' ), 'Empty is still allowed; `required` is a separate key.' );

		foreach ( array( 'http://example.com', 'HTTP://example.com/x' ) as $http ) {
			$error = $this->check( $field, $http );
			$this->assertInstanceOf( WP_Error::class, $error, $http );
			$this->assertSame( array( 'field' => 'f' ), $error->get_error_data() );
			$this->assertSame( 'Enter a web address that starts with https://.', $error->get_error_message() );
		}
		foreach ( array( 'ftp://x', 'javascript:alert(1)', 'example.com' ) as $bad ) {
			$this->assertStringContainsString( 'http:// or https://', $this->check( $field, $bad )->get_error_message(), 'Other mistakes keep their message.' );
		}

		foreach ( array( false, 0, '1', null ) as $off ) {
			$this->assertSame( array( 'f' => 'http://example.com' ), $this->check( array( 'type' => 'url', 'https_only' => $off ), 'http://example.com' ), 'Only true turns it on.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}
	}

	/**
	 * A secret textarea keeps credentials as typed (no % or tag removal), with its line breaks, and is drawn as an empty textarea.
	 */
	public function test_secret_textarea() {
		$field = array(
			'type'   => 'textarea',
			'secret' => true,
		);
		$this->assertSame( array( 'f' => "X-Api-Key: a%2Fb\nAuthorization: Bearer abc<def" ), $this->check( $field, "  X-Api-Key: a%2Fb\r\nAuthorization: Bearer abc<def\x00\x07\r\n" ) );
		$this->assertSame( array( 'f' => "a\n\nb" ), $this->check( $field, "a\r\rb" ), 'Old Mac line breaks too.' );
		$this->assertSame( array( 'f' => 'ab' ), $this->check( $field, "a\tb" ), 'Control characters go, a tab included.' );
		$this->assertSame( array( 'f' => 'ab' ), $this->check( array( 'type' => 'textarea' ), 'a%2Fb' ), 'A plain textarea is still cleaned by core.' );

		$html = Field_Renderer::field( $field, 'n', 'i', 'SECRET' );
		$this->assertStringContainsString( '<textarea', $html );
		$this->assertStringContainsString( '></textarea>', $html );
		$this->assertStringNotContainsString( 'SECRET', $html );
		$this->assertStringNotContainsString( 'type="password"', $html );
		$this->assertStringContainsString( 'name="n__clear"', $html );
		$this->assertStringContainsString( 'aria-describedby="i-saved"', $html );
		$this->assertStringNotContainsString( '__clear', Field_Renderer::field( $field, 'n', 'i', '' ) );
		$this->assertStringContainsString( 'disabled="disabled"', Field_Renderer::field( $field, 'n', 'i', 'SECRET', true ) );
		$this->assertStringContainsString( 'aria-invalid="true"', Field_Renderer::field( array( 'required' => true ) + $field, 'n', 'i', '', false, '', array(), 'Bad' ) );
		$this->assertStringContainsString( 'aria-required="true"', Field_Renderer::field( array( 'required' => true ) + $field, 'n', 'i', '' ) );
	}

	/**
	 * Email lists.
	 */
	public function test_email_list() {
		$field = array( 'type' => 'email_list' );
		$this->assertSame( array( 'f' => 'a@example.com,b@example.org' ), $this->check( $field, ' a@example.com , b@example.org ' ) );
		$this->assertSame( array( 'f' => 'a@example.com,b@example.org' ), $this->check( $field, 'a@example.com,,b@example.org,' ) );
		$this->assertSame( array( 'f' => 'a@example.com,b@example.org' ), $this->check( $field, array( 'a@example.com', 'b@example.org' ) ) );
		$this->assertSame( array( 'f' => '' ), $this->check( $field, ' , ' ) );
		$this->assertInstanceOf( WP_Error::class, $this->check( $field, 'a@example.com, nope' ) );
		$this->assertInstanceOf( WP_Error::class, $this->check( $field, array( 'a@example.com', 5 ) ) );
	}

	/**
	 * Numbers.
	 */
	public function test_number() {
		$field = array(
			'type' => 'number',
			'min'  => 1,
			'max'  => 10,
		);
		$this->assertSame( array( 'f' => 5 ), $this->check( $field, '5' ) );
		$this->assertSame( array( 'f' => 5 ), $this->check( $field, ' 5 ' ) );
		$this->assertSame( array( 'f' => 10 ), $this->check( $field, 10 ) );
		foreach ( array( '0', 11, '1.5', 'abc', true, array( 5 ), 1.5 ) as $bad ) {
			$error = $this->check( $field, $bad );
			$this->assertInstanceOf( WP_Error::class, $error, var_export( $bad, true ) );
			$this->assertSame( array( 'field' => 'f' ), $error->get_error_data() );
		}

		$this->assertSame( array(), $this->check( $field, '' ), 'An empty number is left out.' );
		$this->assertSame( array(), $this->check( $field, null ) );
		$this->assertSame( array( 'f' => -3 ), $this->check( array( 'type' => 'number' ), '-3' ) );
	}

	/**
	 * Required.
	 */
	public function test_required() {
		foreach ( array( 'text', 'textarea', 'url', 'email_list', 'number', 'secret', 'enum', 'select' ) as $type ) {
			$field = array(
				'type'     => $type,
				'label'    => 'Thing',
				'required' => true,
				'options'  => array( 'a' => 'A' ),
				'multiple' => 'enum' === $type,
			);
			$error = $this->check( $field, '' );
			$this->assertInstanceOf( WP_Error::class, $error, $type );
			$this->assertSame( 'invalid_field', $error->get_error_code() );
			$this->assertSame( 'Thing is required.', $error->get_error_message(), $type );
			$this->assertSame( array( 'field' => 'f' ), $error->get_error_data() );
		}

		// A required field missing from the submission.
		$channel = $this->channel(
			array(
				'f' => array(
					'type'     => 'text',
					'required' => true,
				),
			)
		);
		$error   = $channel->validate_settings( array() );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'f is required.', $error->get_error_message() );
		$this->assertSame( array(), $channel->validate_settings( array(), array( 'f' => 'saved' ) ), 'Stored, so it can stay missing.' );

		// False and 0 are values.
		$this->assertSame(
			array( 'f' => false ),
			$this->check(
				array(
					'type'     => 'boolean',
					'required' => true,
				),
				'0'
			)
		);
		$this->assertSame(
			array( 'f' => 0 ),
			$this->check(
				array(
					'type'     => 'number',
					'required' => true,
				),
				'0'
			)
		);
	}

	/**
	 * Validate callbacks.
	 */
	public function test_validate_callback() {
		$seen  = array();
		$field = array(
			'type'              => 'text',
			'sanitize_callback' => 'strtoupper',
			'validate_callback' => function ( $value ) use ( &$seen ) {
				$seen[] = $value;
				return 'BAD' === $value ? new WP_Error( 'nope', 'Not that one.' ) : ( 'NO' === $value ? false : true );
			},
		);

		$this->assertSame( array( 'f' => 'OK' ), $this->check( $field, 'ok' ) );
		$this->assertSame( array( 'OK' ), $seen, 'It gets the clean value.' );

		$error = $this->check( $field, 'bad' );
		$this->assertSame( 'nope', $error->get_error_code() );
		$this->assertSame( 'Not that one.', $error->get_error_message() );
		$this->assertSame( array( 'field' => 'f' ), $error->get_error_data() );

		$error = $this->check( $field, 'no' );
		$this->assertSame( 'invalid_field', $error->get_error_code() );
		$this->assertSame( array( 'field' => 'f' ), $error->get_error_data() );

		$field['validate_callback'] = function () {
			return new WP_Error( 'x', 'Msg', array( 'other' => 1 ) );
		};
		$this->assertSame(
			array(
				'other' => 1,
				'field' => 'f',
			),
			$this->check( $field, 'a' )->get_error_data()
		);
	}

	/**
	 * Keeping, clearing and replacing a secret.
	 */
	public function test_secret_keep_and_clear() {
		foreach ( array(
			array( 'type' => 'secret' ),
			array(
				'type'   => 'text',
				'secret' => true,
			),
			array(
				'type'   => 'url',
				'secret' => true,
			),
		) as $field ) {
			$url = 'url' === $field['type'];
			$old = $url ? 'https://old.example.com' : 'old';
			$new = $url ? 'https://new.example.com' : 'new';
			$msg = $field['type'];

			$this->assertSame( array( 'f' => $new ), $this->check( $field, $new, array( 'f' => $old ) ), $msg );
			$this->assertSame( array( 'f' => $old ), $this->check( $field, '', array( 'f' => $old ) ), $msg );
			$this->assertSame( array( 'f' => $old ), $this->channel( array( 'f' => $field ) )->validate_settings( array(), array( 'f' => $old ) ), $msg );
			$this->assertSame( array(), $this->check( $field, '', array() ), $msg );
			$this->assertSame( array( 'f' => '' ), $this->check( $field, '', array( 'f' => $old ), array( 'f__clear' => '1' ) ), $msg );
			$this->assertSame( array( 'f' => '' ), $this->check( $field, $new, array( 'f' => $old ), array( 'f__clear' => true ) ), $msg );
			$this->assertSame( array( 'f' => $old ), $this->check( $field, '', array( 'f' => $old ), array( 'f__clear' => '0' ) ), $msg );

			$required = $field + array( 'required' => true );
			$this->assertSame( array( 'f' => $old ), $this->check( $required, '', array( 'f' => $old ) ), $msg );
			$this->assertInstanceOf( WP_Error::class, $this->check( $required, '', array( 'f' => $old ), array( 'f__clear' => '1' ) ), $msg );
			$this->assertInstanceOf( WP_Error::class, $this->check( $required, '', array() ), $msg );
			$this->assertSame( array( 'f' => $new ), $this->check( $required, $new, array() ), $msg );

			$error = $this->check( $field, $url ? 'javascript:x' : array( 'x' ), array( 'f' => $old ) );
			$this->assertSame( array( 'field' => 'f' ), $error->get_error_data(), $msg );
		}

		// A secret keeps characters a text field would strip, and loses only control characters and outer spaces.
		$this->assertSame( array( 'f' => 'a<b>%41 c&d' ), $this->check( array( 'type' => 'secret' ), " a<b>%41 c&d\n\t" ) );
		$this->assertSame( array( 'f' => 'ab' ), $this->check( array( 'type' => 'secret' ), "a\x00b" ) );

		$result = $this->check( array( 'type' => 'secret' ), 'x', array(), array( 'f__clear' => '1' ) );
		$this->assertArrayNotHasKey( 'f__clear', $result );
	}

	/**
	 * The secret flag works on every type, built in or added.
	 */
	public function test_secret_flag_on_other_types() {
		$this->assertFalse( Field_Types::is_secret( array( 'type' => 'text' ) ) );
		$this->assertFalse( Field_Types::is_secret( array( 'type' => 'text', 'secret' => 'yes' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertTrue( Field_Types::is_secret( array( 'type' => 'secret' ) ) );
		foreach ( array( 'textarea', 'number', 'boolean', 'enum', 'whatever' ) as $type ) {
			$this->assertTrue( Field_Types::is_secret( array( 'type' => $type, 'secret' => true ) ), $type ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}
	}

	/**
	 * Only declared fields are kept, and each error names its field.
	 */
	public function test_declared_fields_only_and_field_in_errors() {
		$channel = $this->channel(
			array(
				'a' => array( 'type' => 'text' ),
				'b' => array( 'type' => 'number' ),
			)
		);
		$this->assertSame(
			array(
				'a' => 'x',
				'b' => 2,
			),
			$channel->validate_settings(
				array(
					'a'     => 'x',
					'b'     => '2',
					'other' => 'y',
				)
			)
		);
		$this->assertSame( array( 'field' => 'b' ), $channel->validate_settings( array( 'b' => 'no' ) )->get_error_data() );
	}

	/**
	 * Markup of the plain inputs.
	 */
	public function test_render_inputs() {
		$value = '"><script>alert(1)</script>';
		$cases = array(
			'text'       => array( 'input', 'text', 'regular-text' ),
			'url'        => array( 'input', 'url', 'regular-text' ),
			'email_list' => array( 'input', 'text', 'regular-text' ),
			'number'     => array( 'input', 'number', 'small-text' ),
		);
		foreach ( $cases as $type => $expect ) {
			$html = Field_Renderer::field( array( 'type' => $type ), 'opt[x]', 'opt-x', $value, true, 'opt-x-desc' );
			$xp   = $this->dom( $html );
			$node = $xp->query( '//input[@id="opt-x"]' );
			$this->assertSame( 1, $node->length, $type );
			$input = $node->item( 0 );
			$this->assertSame( $expect[1], $input->getAttribute( 'type' ), $type );
			$this->assertSame( $expect[2], $input->getAttribute( 'class' ), $type );
			$this->assertSame( 'opt[x]', $input->getAttribute( 'name' ), $type );
			$this->assertSame( $value, $input->getAttribute( 'value' ), $type );
			$this->assertSame( 'disabled', $input->getAttribute( 'disabled' ), $type );
			$this->assertSame( 'opt-x-desc', $input->getAttribute( 'aria-describedby' ), $type );
			$this->assertStringNotContainsString( '<script>', $html, $type );
			$this->assertSame( 0, $xp->query( '//script' )->length );
		}

		$html = Field_Renderer::field( array( 'type' => 'text' ), 'n', 'i', 'v' );
		$this->assertStringNotContainsString( 'disabled', $html );
		$this->assertStringNotContainsString( 'aria-describedby', $html );
		$this->assertStringNotContainsString( 'aria-invalid', $html );
	}

	/**
	 * Number bounds are attributes.
	 */
	public function test_render_number_bounds() {
		$input = $this->dom(
			Field_Renderer::field(
				array(
					'type' => 'number',
					'min'  => 1,
					'max'  => '10',
				),
				'n',
				'i',
				3
			)
		)->query( '//input' )->item( 0 );
		$this->assertSame( '1', $input->getAttribute( 'min' ) );
		$this->assertSame( '10', $input->getAttribute( 'max' ) );
		$this->assertSame( '3', $input->getAttribute( 'value' ) );

		$input = $this->dom( Field_Renderer::field( array( 'type' => 'number' ), 'n', 'i', '' ) )->query( '//input' )->item( 0 );
		$this->assertFalse( $input->hasAttribute( 'min' ) );
		$this->assertFalse( $input->hasAttribute( 'max' ) );
	}

	/**
	 * Textarea markup is escaped.
	 */
	public function test_render_textarea() {
		$html = Field_Renderer::field( array( 'type' => 'textarea' ), 'n', 'i', "</textarea><b>x</b>\nline" );
		$area = $this->dom( $html )->query( '//textarea[@id="i"]' )->item( 0 );
		$this->assertSame( 'large-text', $area->getAttribute( 'class' ) );
		$this->assertSame( '5', $area->getAttribute( 'rows' ) );
		$this->assertSame( "</textarea><b>x</b>\nline", $area->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->assertSame( 0, $this->dom( $html )->query( '//b' )->length );
	}

	/**
	 * A secret never outputs its value, whatever the state.
	 */
	public function test_render_secret_never_outputs_value() {
		$secret = 'S3cr3t-"value"';
		foreach ( array(
			array( 'type' => 'secret' ),
			array(
				'type'   => 'text',
				'secret' => true,
			),
			array(
				'type'   => 'url',
				'secret' => true,
			),
			array(
				'type'   => 'email_list',
				'secret' => true,
			),
			array(
				'type'   => 'textarea',
				'secret' => true,
			),
		) as $field ) {
			foreach ( array( array( false, '' ), array( true, '' ), array( false, 'Went wrong' ), array( true, 'Went wrong' ) ) as $state ) {
				$html = Field_Renderer::field( $field, 'n', 'i', $secret, $state[0], 'd', array(), $state[1] );
				$this->assertStringNotContainsString( $secret, $html );
				$this->assertStringNotContainsString( 'S3cr3t', $html );
				if ( 'textarea' === $field['type'] ) {
					// A list of secrets needs several lines, so it is an empty textarea.
					$area = $this->dom( $html )->query( '//textarea[@id="i"]' )->item( 0 );
					$this->assertSame( 'large-text', $area->getAttribute( 'class' ) );
					$this->assertSame( '', $this->dom( $html )->evaluate( 'string(//textarea[@id="i"])' ) );
					continue;
				}
				$input = $this->dom( $html )->query( '//input[@id="i"]' )->item( 0 );
				$this->assertSame( 'password', $input->getAttribute( 'type' ) );
				$this->assertSame( 'new-password', $input->getAttribute( 'autocomplete' ) );
				$this->assertSame( 'regular-text', $input->getAttribute( 'class' ) );
				$this->assertSame( '', $input->getAttribute( 'value' ) );
			}
		}
	}

	/**
	 * The Clear checkbox appears only for a saved value in an enabled field.
	 */
	public function test_render_secret_clear_checkbox() {
		$field = array( 'type' => 'secret' );

		$xp = $this->dom( Field_Renderer::field( $field, 'token', 'tok', 'saved' ) );
		$this->assertSame( 1, $xp->query( '//input[@type="checkbox"][@name="token__clear"][@id="tok__clear"][@value="1"]' )->length );
		$this->assertSame( 1, $xp->query( '//label[@for="tok__clear"]' )->length );

		$xp = $this->dom( Field_Renderer::field( $field, 'opt[token]', 'tok', 'saved' ) );
		$this->assertSame( 1, $xp->query( '//input[@type="checkbox"][@name="opt[token__clear]"]' )->length );

		$this->assertSame( 0, $this->dom( Field_Renderer::field( $field, 'token', 'tok', '' ) )->query( '//input[@type="checkbox"]' )->length, 'Nothing saved.' );
		$this->assertSame( 0, $this->dom( Field_Renderer::field( $field, 'token', 'tok', null ) )->query( '//input[@type="checkbox"]' )->length );
		$this->assertSame( 0, $this->dom( Field_Renderer::field( $field, 'token', 'tok', 'saved', true ) )->query( '//input[@type="checkbox"]' )->length, 'Disabled.' );
	}

	/**
	 * A required field is marked with the text and `aria-required`; an optional one is not.
	 */
	public function test_required_fields_are_marked() {
		$options = array(
			'a' => 'A',
			'b' => 'B',
		);
		foreach (
			array(
				'text'     => array( array( 'type' => 'text' ), '//input' ),
				'url'      => array( array( 'type' => 'url' ), '//input' ),
				'email'    => array( array( 'type' => 'email_list' ), '//input' ),
				'number'   => array( array( 'type' => 'number' ), '//input' ),
				'textarea' => array( array( 'type' => 'textarea' ), '//textarea' ),
				'select'   => array(
					array(
						'type'    => 'enum',
						'options' => $options,
						'display' => 'select',
					),
					'//select',
				),
			) as $name => $case
		) {
			$optional = $this->dom( Field_Renderer::field( $case[0], 'n', 'i', '' ) );
			$required = $this->dom( Field_Renderer::field( $case[0] + array( 'required' => true ), 'n', 'i', '' ) );
			$this->assertSame( 'true', $required->query( $case[1] )->item( 0 )->getAttribute( 'aria-required' ), $name );
			$this->assertFalse( $optional->query( $case[1] )->item( 0 )->hasAttribute( 'aria-required' ), $name );
			$this->assertSame( 0, $required->query( '//*[@required]' )->length, $name . ': no HTML required attribute.' );
		}

		$radio = array(
			'type'     => 'enum',
			'label'    => 'Pick',
			'options'  => $options,
			'display'  => 'radio',
			'required' => true,
		);
		$xp    = $this->dom( Field_Renderer::field( $radio, 'n', 'i', 'a' ) );
		$group = $xp->query( '//fieldset[@id="i"]' )->item( 0 );
		$this->assertSame( 'radiogroup', $group->getAttribute( 'role' ) );
		$this->assertSame( 'true', $group->getAttribute( 'aria-required' ) );
		$this->assertSame( 'Pick (required)', trim( $xp->query( '//legend' )->item( 0 )->textContent ) );
		$this->assertSame( 1, $xp->query( '//legend//span[@class="description"][.="(required)"]' )->length );
		$xp = $this->dom( Field_Renderer::field( array_diff_key( $radio, array( 'required' => 1 ) ), 'n', 'i', 'a' ) );
		$this->assertFalse( $xp->query( '//fieldset' )->item( 0 )->hasAttribute( 'role' ) );
		$this->assertFalse( $xp->query( '//fieldset' )->item( 0 )->hasAttribute( 'aria-required' ) );
		$this->assertSame( 'Pick', trim( $xp->query( '//legend' )->item( 0 )->textContent ) );

		$checks = array(
			'multiple' => true,
			'display'  => 'checkboxes',
		) + $radio;
		$xp     = $this->dom( Field_Renderer::field( $checks, 'n', 'i', array( 'a' ) ) );
		$group  = $xp->query( '//fieldset[@id="i"]' )->item( 0 );
		$this->assertFalse( $group->hasAttribute( 'aria-required' ), 'No role supports it on a checkbox group.' );
		$this->assertFalse( $group->hasAttribute( 'role' ) );
		$this->assertSame( 'Pick (required)', trim( $xp->query( '//legend' )->item( 0 )->textContent ) );

		foreach ( array( 'checkbox', 'radio', 'select' ) as $display ) {
			$html = Field_Renderer::field(
				array(
					'type'     => 'boolean',
					'label'    => 'Flag',
					'display'  => $display,
					'required' => true,
				),
				'n',
				'i',
				true
			);
			$this->assertStringNotContainsString( 'required', $html, 'A boolean is always valid: ' . $display );
		}
	}

	/**
	 * A required secret that already has a value keeps the text but not `aria-required`: leaving it empty is valid.
	 */
	public function test_a_required_secret_with_a_saved_value() {
		$field = array(
			'type'     => 'secret',
			'required' => true,
		);

		$this->assertSame( 'true', $this->dom( Field_Renderer::field( $field, 'n', 'i', '' ) )->query( '//input[@type="password"]' )->item( 0 )->getAttribute( 'aria-required' ) );
		$this->assertFalse( $this->dom( Field_Renderer::field( $field, 'n', 'i', 'saved' ) )->query( '//input[@type="password"]' )->item( 0 )->hasAttribute( 'aria-required' ) );
		$this->assertTrue( Field_Renderer::is_required( $field ) );
	}

	/**
	 * Errors are drawn after the control and linked to it.
	 */
	public function test_render_error() {
		$field = array(
			'type'     => 'enum',
			'options'  => array(
				'a' => 'A',
				'b' => 'B',
			),
			'display'  => 'select',
			'multiple' => false,
		);
		$types = array(
			array( array( 'type' => 'text' ), '//input[@id="i"]' ),
			array( array( 'type' => 'textarea' ), '//textarea[@id="i"]' ),
			array( array( 'type' => 'number' ), '//input[@id="i"]' ),
			array( array( 'type' => 'secret' ), '//input[@id="i"]' ),
			array( $field, '//select[@id="i"]' ),
			array( array( 'type' => 'boolean' ), '//input[@id="i"][@type="checkbox"]' ),
			array( array_merge( $field, array( 'display' => 'radio' ) ), '//fieldset[@id="i"]' ),
			array(
				array(
					'type'    => 'boolean',
					'display' => 'radio',
				),
				'//fieldset[@id="i"]',
			),
		);
		foreach ( $types as $case ) {
			$html = Field_Renderer::field( $case[0], 'n', 'i', 'a', false, 'i-desc', array(), 'Needs <b>fixing</b>' );
			$xp   = $this->dom( $html );
			$node = $xp->query( $case[1] )->item( 0 );
			$this->assertNotNull( $node, $html );
			$this->assertSame( 'true', $node->getAttribute( 'aria-invalid' ), $html );
			$this->assertSame( 'secret' === $case[0]['type'] ? 'i-saved i-desc i-error' : 'i-desc i-error', $node->getAttribute( 'aria-describedby' ), $html ); // A saved secret is also described by its own note.
			$p = $xp->query( '//p[@class="sc-wpun-field-error"][@id="i-error"]' );
			$this->assertSame( 1, $p->length );
			$this->assertSame( 'Error: Needs <b>fixing</b>', $p->item( 0 )->textContent );
			$this->assertSame( 1, $xp->query( '//p[@id="i-error"]/strong[text()="Error:"]' )->length );
			$this->assertSame( 0, $xp->query( '//b' )->length );
		}

		$html = Field_Renderer::field( array( 'type' => 'text' ), 'n', 'i', 'a', false, '', array(), 'Bad' );
		$this->assertSame( 'i-error', $this->dom( $html )->query( '//input' )->item( 0 )->getAttribute( 'aria-describedby' ) );

		$html = Field_Renderer::field( array( 'type' => 'text' ), 'n', 'i', 'a' );
		$this->assertStringNotContainsString( 'sc-wpun-field-error', $html );
	}

	/**
	 * Enum extra options still pass through field().
	 */
	public function test_field_passes_extra_options_to_enum() {
		$field = array(
			'type'    => 'enum',
			'options' => array( 'a' => 'A' ),
		);
		$this->assertSame( Field_Renderer::enum( $field, 'n', 'i', 'old', false, '', array( 'old' => 'Old' ) ), Field_Renderer::field( $field, 'n', 'i', 'old', false, '', array( 'old' => 'Old' ) ) );
	}

	/**
	 * A type nothing handles complains once, in the renderer and in validation.
	 */
	public function test_unknown_type() {
		$this->setExpectedIncorrectUsage( 'WPUN\Field_Types::unknown' );

		$this->assertSame( '', Field_Renderer::field( array( 'type' => 'nope' ), 'n', 'i', 'x' ) );
		$this->assertSame( '', Field_Renderer::field( array( 'type' => 'nope' ), 'n', 'i', 'x' ) );
		$this->assertSame( array(), $this->channel( array( 'f' => array( 'type' => 'nope' ) ) )->validate_settings( array( 'f' => 'x' ) ), 'The field is dropped.' );
	}

	/**
	 * Unknown type in validate_settings alone.
	 */
	public function test_unknown_type_in_validation() {
		$this->setExpectedIncorrectUsage( 'WPUN\Field_Types::unknown' );

		$channel = $this->channel(
			array(
				'f' => array( 'type' => 'nope' ),
				'g' => array( 'type' => 'text' ),
			)
		);
		$this->assertSame(
			array( 'g' => 'y' ),
			$channel->validate_settings(
				array(
					'f' => 'x',
					'g' => 'y',
				)
			)
		);
	}

	/**
	 * A custom type renders and sanitises.
	 */
	public function test_filter_adds_a_type() {
		add_filter(
			'sc_wpun_field_types',
			function ( $types ) {
				$types['colour'] = array(
					'render'   => function ( $field, $name, $id, $value, $disabled, $described_by, $error ) {
						return '<input type="color" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" data-by="' . esc_attr( $described_by ) . '" data-error="' . esc_attr( $error ) . '" />';
					},
					'sanitize' => function ( $value, $field ) {
						$hex = sanitize_hex_color( $value );
						return $hex ? $hex : new WP_Error( 'colour', 'Not a colour.', array( 'name' => $field['name'] ) );
					},
				);
				return $types;
			}
		);

		$input = $this->dom( Field_Renderer::field( array( 'type' => 'colour' ), 'n', 'i', '#fff', false, 'd', array(), 'E' ) )->query( '//input' )->item( 0 );
		$this->assertSame( 'color', $input->getAttribute( 'type' ) );
		$this->assertSame( '#fff', $input->getAttribute( 'value' ) );
		$this->assertSame( 'd i-error', $input->getAttribute( 'data-by' ) );
		$this->assertSame( 'E', $input->getAttribute( 'data-error' ) );

		$channel = $this->channel( array( 'c' => array( 'type' => 'colour' ) ) );
		$this->assertSame( array( 'c' => '#ffffff' ), $channel->validate_settings( array( 'c' => '#ffffff' ) ) );

		$error = $channel->validate_settings( array( 'c' => 'red' ) );
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'colour', $error->get_error_code() );
		$this->assertSame( 'Not a colour.', $error->get_error_message() );
		$this->assertSame(
			array(
				'name'  => 'c',
				'field' => 'c',
			),
			$error->get_error_data(),
			'The error names the field and the schema had its name.'
		);
	}

	/**
	 * A built-in type can be replaced.
	 */
	public function test_filter_replaces_a_builtin() {
		add_filter(
			'sc_wpun_field_types',
			function ( $types ) {
				$types['text']['render']   = function ( $field, $name ) {
					return '<span>custom ' . esc_html( $name ) . '</span>';
				};
				$types['text']['sanitize'] = function ( $value ) {
					return strtoupper( $value );
				};
				return $types;
			}
		);

		$this->assertSame( '<span>custom n</span>', Field_Renderer::field( array( 'type' => 'text' ), 'n', 'i', 'x' ) );
		$this->assertSame( array( 'f' => 'ABC' ), $this->check( array( 'type' => 'text' ), 'abc' ) );
		$this->assertStringContainsString( 'type="url"', Field_Renderer::field( array( 'type' => 'url' ), 'n', 'i', 'x' ), 'Others stay.' );
	}

	/**
	 * Replacing boolean replaces its checkbox alias; the select alias still shows a select.
	 */
	public function test_aliases_resolve_before_lookup() {
		add_filter(
			'sc_wpun_field_types',
			function ( $types ) {
				$types['boolean']['render'] = function ( $field ) {
					return '<i>' . esc_html( $field['type'] ) . '</i>';
				};
				return $types;
			}
		);

		$this->assertSame( '<i>checkbox</i>', Field_Renderer::field( array( 'type' => 'checkbox' ), 'n', 'i', 1 ) );
		$this->assertSame( '<i>boolean</i>', Field_Renderer::field( array( 'type' => 'boolean' ), 'n', 'i', 1 ) );

		$html = Field_Renderer::field(
			array(
				'type'    => 'select',
				'options' => array(
					'a' => 'A',
					'b' => 'B',
				),
			),
			'n',
			'i',
			'a'
		);
		$this->assertSame( 1, $this->dom( $html )->query( '//select[@id="i"]' )->length );

		$this->assertSame( 'boolean', Field_Types::canonical( 'checkbox' ) );
		$this->assertSame( 'enum', Field_Types::canonical( 'select' ) );
		$this->assertSame( 'text', Field_Types::canonical( 'text' ) );
		$this->assertSame( '', Field_Types::canonical( array() ) );
	}

	/**
	 * Replacing enum is honoured by field().
	 */
	public function test_replaced_enum_render_is_called() {
		add_filter(
			'sc_wpun_field_types',
			function ( $types ) {
				$types['enum']['render'] = function () {
					return '<em>mine</em>';
				};
				return $types;
			}
		);

		$this->assertSame( '<em>mine</em>', Field_Renderer::field( array( 'type' => 'select' ), 'n', 'i', 'a' ) );
	}

	/**
	 * A filter that does not return a list leaves the built-in types.
	 */
	public function test_a_filter_that_returns_no_list_keeps_the_built_in_types() {
		add_filter( 'sc_wpun_field_types', '__return_false' );

		$types = Field_Types::all();

		$this->assertArrayHasKey( 'text', $types );
		$this->assertArrayHasKey( 'secret', $types );
		$this->assertArrayHasKey( 'enum', $types );
		$this->assertIsString( Field_Renderer::field( array( 'type' => 'text' ), 'n', 'i', 'v' ) );
	}

	/**
	 * A secret that is only spaces is nothing typed: the stored value stays, and when it is required but the stored one is empty the field is required.
	 */
	public function test_a_blank_required_secret_over_an_empty_stored_one_is_required() {
		$fields = array(
			'token' => array(
				'type'     => 'secret',
				'label'    => 'Token',
				'required' => true,
			),
		);

		$this->assertSame( array( 'token' => 'kept' ), Field_Types::validate( $fields, array( 'token' => '   ' ), array( 'token' => 'kept' ) ) );

		$result = Field_Types::validate( $fields, array( 'token' => '   ' ), array( 'token' => '' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'Token is required.', $result->get_error_message() );
	}

	/**
	 * The built-in enum drawing is public: it checks the current choice, and a value that is no choice checks nothing.
	 */
	public function test_render_enum_draws_the_choices() {
		$field = array(
			'type'    => 'enum',
			'options' => array(
				'a' => 'Option A',
				'b' => 'Option B',
			),
		);

		$html = Field_Types::render_enum( $field, 'n', 'i', 'b' );
		$this->assertMatchesRegularExpression( '/value="b" checked="checked"/', $html );
		$this->assertStringContainsString( 'Option A', $html );

		$html = Field_Types::render_enum( $field, 'n', 'i', array( 'junk' ), true );
		$this->assertStringNotContainsString( 'checked', $html );
		$this->assertStringContainsString( 'disabled', $html );
	}

	/**
	 * Malformed entries are dropped with one notice.
	 */
	public function test_malformed_entries() {
		$this->setExpectedIncorrectUsage( 'WPUN\Field_Types::all' );
		$this->setExpectedIncorrectUsage( 'WPUN\Field_Types::unknown' );

		add_filter(
			'sc_wpun_field_types',
			function ( $types ) {
				$types['bad']            = array(
					'render'   => 'not_a_function',
					'sanitize' => 'strtoupper',
				);
				$types['str']            = 'just a string';
				$types['text']['render'] = 'not_a_function';
				return $types;
			}
		);

		$types = Field_Types::all();
		$this->assertArrayNotHasKey( 'bad', $types );
		$this->assertArrayNotHasKey( 'str', $types );
		$this->assertArrayHasKey( 'text', $types, 'A malformed replacement leaves the built-in type.' );
		$this->assertTrue( is_callable( $types['text']['render'] ) );
		Field_Types::all();
		$this->assertSame( '', Field_Renderer::field( array( 'type' => 'bad' ), 'n', 'i', 'x' ) );
	}

	/**
	 * The filter result is not cached between lookups.
	 */
	public function test_filter_is_applied_on_every_lookup() {
		$this->assertNull( Field_Types::get( 'late' ) );
		add_filter(
			'sc_wpun_field_types',
			function ( $types ) {
				$types['late'] = array(
					'render'   => '__return_empty_string',
					'sanitize' => '__return_empty_string',
				);
				return $types;
			}
		);
		$this->assertNotNull( Field_Types::get( 'late' ) );
	}

	/**
	 * Notices to the developer that were told while a callable ran, as messages.
	 *
	 * @param callable $run What to run.
	 * @return string[]
	 */
	private function told( callable $run ) {
		$told     = array();
		$listener = static function ( $function_name, $message ) use ( &$told ) {
			$told[] = $message;
		};
		add_action( 'doing_it_wrong_run', $listener, 10, 2 );
		try {
			$run();
		} finally {
			remove_action( 'doing_it_wrong_run', $listener, 10 );
		}

		return $told;
	}

	/**
	 * A developer notice is told once for each type, group, field and controlling field it is about, and not for another.
	 */
	public function test_developer_notices_are_told_once_for_each_name() {
		$this->setExpectedIncorrectUsage( 'WPUN\Field_Types::all' );
		$this->setExpectedIncorrectUsage( 'WPUN\Field_Types::unknown' );
		$this->setExpectedIncorrectUsage( 'WPUN\Field_Types::conditions' );

		add_filter(
			'sc_wpun_field_types',
			static function ( $types ) {
				$types['x'] = 'malformed';
				$types['y'] = 'malformed';
				return $types;
			}
		);
		$told = $this->told(
			static function () {
				Field_Types::all();
				Field_Types::all();
			}
		);
		$this->assertCount( 2, $told, 'A malformed type for each name, once.' );

		$told = $this->told(
			static function () {
				Field_Types::unknown( 'x' );
				Field_Types::unknown( 'y' );
				Field_Types::unknown( 'x' );
			}
		);
		$this->assertCount( 2, $told, 'An unknown type for each name, once.' );

		$fields = array(
			'x'  => array(
				'type'         => 'text',
				'applies_when' => 'nonsense',
			),
			'y'  => array(
				'type'         => 'text',
				'applies_when' => 'nonsense',
			),
			'm1' => array(
				'type'         => 'text',
				'applies_when' => array(
					'm' => 1,
					'n' => 1,
				),
			),
			'm2' => array(
				'type'         => 'text',
				'applies_when' => array( 'm' => 1 ),
			),
			'a'  => array(
				'type'         => 'text',
				'applies_when' => array( 'bc' => 1 ),
			),
			'ab' => array(
				'type'         => 'text',
				'applies_when' => array( 'c' => 1 ),
			),
		);
		$told   = $this->told(
			static function () use ( $fields ) {
				foreach ( array_keys( $fields ) as $name ) {
					Field_Types::conditions( $name, $fields[ $name ], $fields );
					Field_Types::conditions( $name, $fields[ $name ], $fields );
				}
			}
		);
		$this->assertCount( 2 + 2 + 1 + 1 + 1, $told, 'One for each field that is not an array, and one for each field and missing field.' );
	}

	/**
	 * The conditions that can be checked are kept, as lists, when another one names a field that is not there.
	 */
	public function test_conditions_skip_a_missing_field_and_keep_the_rest() {
		$this->setExpectedIncorrectUsage( 'WPUN\Field_Types::conditions' );
		$fields = array(
			'ctrl'  => array( 'type' => 'text' ),
			'other' => array( 'type' => 'text' ),
			'dep'   => array(
				'type'         => 'text',
				'applies_when' => array(
					'missing' => 'a',
					'ctrl'    => array( 'k' => 'go' ),
					'other'   => 'one',
				),
			),
		);

		$this->assertSame(
			array(
				'ctrl'  => array( 'go' ),
				'other' => array( 'one' ),
			),
			Field_Types::conditions( 'dep', $fields['dep'], $fields )
		);
	}

	/**
	 * Whether a field applies, for the value of a controlling field.
	 *
	 * @param array $controller The schema of the controlling field.
	 * @param mixed $wanted     The `applies_when` value.
	 * @param mixed $value      The value of the controlling field.
	 * @return bool
	 */
	private function applies( array $controller, $wanted, $value ) {
		$fields = array(
			'ctrl' => $controller,
			'dep'  => array(
				'type'         => 'text',
				'applies_when' => array( 'ctrl' => $wanted ),
			),
		);

		return Field_Types::applies( 'dep', $fields['dep'], $fields, array( 'ctrl' => $value ) );
	}

	/**
	 * An on or off field matches true, 1 and '1' as on, and false, 0 and '0' as off, and nothing else.
	 */
	public function test_a_boolean_matches_its_on_and_off_forms() {
		$boolean = array( 'type' => 'boolean' );

		foreach ( array( true, 1, '1' ) as $wanted ) {
			$this->assertTrue( $this->applies( $boolean, $wanted, true ), 'on is ' . var_export( $wanted, true ) );
			$this->assertFalse( $this->applies( $boolean, $wanted, false ), 'off is not ' . var_export( $wanted, true ) );
		}
		foreach ( array( false, 0, '0' ) as $wanted ) {
			$this->assertTrue( $this->applies( $boolean, $wanted, false ), 'off is ' . var_export( $wanted, true ) );
			$this->assertFalse( $this->applies( $boolean, $wanted, true ), 'on is not ' . var_export( $wanted, true ) );
		}
		foreach ( array( 2, -1, 'yes', null ) as $wanted ) {
			$this->assertFalse( $this->applies( $boolean, $wanted, true ), 'on is not ' . var_export( $wanted, true ) );
			$this->assertFalse( $this->applies( $boolean, $wanted, false ), 'off is not ' . var_export( $wanted, true ) );
		}
	}

	/**
	 * Other values are compared as text, a wanted true or false is not text, and a wanted list is no value.
	 */
	public function test_a_text_value_matches_as_text() {
		$text = array( 'type' => 'text' );

		$this->assertTrue( $this->applies( $text, 'go', 'go' ) );
		$this->assertTrue( $this->applies( $text, 5, '5' ), 'A number is text.' );
		$this->assertFalse( $this->applies( $text, 'go', 'stop' ) );
		$this->assertFalse( $this->applies( $text, true, '1' ), 'True is not the text 1.' );
		$this->assertFalse( $this->applies( $text, false, '' ), 'False is not the empty text.' );
		$this->assertFalse( $this->applies( $text, array( array( 'go' ) ), 'go' ), 'A list inside the list is no value, and raises nothing.' );
	}

	/**
	 * A controlling field is cleaned by its own type with its name, and a field that does not apply is not given `required`.
	 */
	public function test_the_type_of_a_field_is_given_its_schema() {
		$seen = array();
		add_filter(
			'sc_wpun_field_types',
			static function ( $types ) use ( &$seen ) {
				$types['probe'] = array(
					'render'   => '__return_empty_string',
					'sanitize' => static function ( $value, $schema ) use ( &$seen ) {
						$seen[] = $schema;
						return $value;
					},
				);
				return $types;
			}
		);
		$fields = array(
			'gate' => array( 'type' => 'probe' ),
			'dep'  => array(
				'type'         => 'probe',
				'applies_when' => array( 'gate' => 'on' ),
			),
		);

		Field_Types::applies( 'dep', $fields['dep'], $fields, array() );
		$this->assertCount( 1, $seen );
		$this->assertSame( 'gate', $seen[0]['name'], 'The controlling field is cleaned as itself.' );

		$seen = array();
		Field_Types::validate(
			$fields,
			array(
				'gate' => 'off',
				'dep'  => 'v',
			),
			array()
		);
		$by_name = array_column( $seen, null, 'name' );
		$this->assertArrayNotHasKey( 'required', $by_name['dep'], 'Nothing was asked of it, so nothing is added.' );
	}

	/**
	 * A secret is cleared by 1, '1' or true and by nothing else, and the fields after it are still cleaned.
	 */
	public function test_a_clear_flag_clears_a_secret() {
		$channel = $this->channel(
			array(
				'tok'   => array( 'type' => 'secret' ),
				'after' => array( 'type' => 'text' ),
			)
		);
		$stored  = array( 'tok' => 'old' );

		foreach ( array( 1, '1', true ) as $flag ) {
			$this->assertSame(
				array(
					'tok'   => '',
					'after' => 'x',
				),
				$channel->validate_settings(
					array(
						'tok__clear' => $flag,
						'after'      => 'x',
					),
					$stored
				),
				var_export( $flag, true )
			);
		}
		foreach ( array( 0, 2, '0', 'yes' ) as $flag ) {
			$this->assertSame(
				array(
					'tok'   => 'old',
					'after' => 'x',
				),
				$channel->validate_settings(
					array(
						'tok__clear' => $flag,
						'after'      => 'x',
					),
					$stored
				),
				var_export( $flag, true )
			);
		}
	}

	/**
	 * An empty number is left out, and the fields after it are still cleaned.
	 */
	public function test_an_empty_number_does_not_stop_the_next_field() {
		$channel = $this->channel(
			array(
				'n'     => array( 'type' => 'number' ),
				'after' => array( 'type' => 'text' ),
			)
		);

		$this->assertSame(
			array( 'after' => 'x' ),
			$channel->validate_settings(
				array(
					'n'     => '',
					'after' => 'x',
				)
			)
		);
	}

	/**
	 * A field schema that is an object is read as an array.
	 */
	public function test_a_schema_that_is_an_object_is_read_as_an_array() {
		$result = Field_Types::validate( array( 'f' => (object) array( 'type' => 'text' ) ), array( 'f' => ' a ' ), array() );

		$this->assertSame( array( 'f' => 'a' ), $result );
	}

	/**
	 * A verdict whose data is not a list keeps it under `data`, with the field named.
	 */
	public function test_a_verdict_with_scalar_data_keeps_it() {
		$field = array(
			'type'              => 'text',
			'validate_callback' => static fn() => new WP_Error( 'x', 'Msg', 'scalar' ),
		);

		$this->assertSame(
			array(
				'data'  => 'scalar',
				'field' => 'f',
			),
			$this->check( $field, 'a' )->get_error_data()
		);
	}

	/**
	 * The cleaners of the built-in types can be called on their own, like text() and number().
	 */
	public function test_the_cleaners_can_be_called_on_their_own() {
		$this->assertSame( 'a', Field_Types::text( ' a ', array() )['value'] );
		$this->assertSame( 'ab', Field_Types::secret( " a\x01b ", array() )['value'] );
		$this->assertSame( "a\nb", Field_Types::textarea( "a\nb", array() )['value'] );
		$this->assertSame( 'https://example.org/', Field_Types::url( 'https://example.org/', array() )['value'] );
		$this->assertSame( 'a@example.org', Field_Types::email_list( 'a@example.org', array() )['value'] );
	}

	/**
	 * The enum value is text when it is a number, a list stays a list, and anything else is empty.
	 */
	public function test_the_enum_value_is_text_or_a_list() {
		$this->assertSame( '5', Field_Types::enum_value( 5 ) );
		$this->assertSame( '1.5', Field_Types::enum_value( 1.5 ) );
		$this->assertSame(
			array( 'a', 'b' ),
			Field_Types::enum_value(
				array(
					'x' => 'a',
					'y' => 'b',
				)
			)
		); // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment -- One line.
		$this->assertSame( '', Field_Types::enum_value( new stdClass() ) );
		$this->assertSame( '', Field_Types::enum_value( null ) );
	}

	/**
	 * The enum drawing is editable unless it is told otherwise.
	 */
	public function test_render_enum_is_not_disabled_by_default() {
		$field = array(
			'type'    => 'enum',
			'options' => array( 'a' => 'Option A' ),
		);

		$this->assertStringNotContainsString( 'disabled', Field_Types::render_enum( $field, 'n', 'i', 'a' ) );
	}

	/**
	 * A cleaner that refuses a value without saying why gets the field's own name or label in the message.
	 */
	public function test_a_refusal_without_a_message_names_the_field() {
		$sanitize = Field_Types::get( 'text' )['sanitize'];

		$error = $sanitize( array( 'x' ), array( 'name' => 'f' ) );
		$this->assertSame( 'The value for "f" is not valid.', $error->get_error_message() );
		$this->assertSame( array( 'field' => 'f' ), $error->get_error_data() );

		$error = $sanitize(
			array( 'x' ),
			array(
				'name'  => 'f',
				'label' => 'Nice name',
			)
		);
		$this->assertSame( 'The value for "Nice name" is not valid.', $error->get_error_message() );

		$error = Field_Types::get( 'boolean' )['sanitize']( array( 'x' ), array( 'name' => 'flag' ) );
		$this->assertSame( 'The value for "flag" is not valid.', $error->get_error_message() );
	}

	/**
	 * A type that has a render and no sanitize, or the other way, is ignored with a notice, and the others stay.
	 */
	public function test_a_type_with_one_half_is_ignored() {
		$this->setExpectedIncorrectUsage( 'WPUN\Field_Types::all' );
		add_filter(
			'sc_wpun_field_types',
			static function ( $types ) {
				$types['half_render']   = array( 'render' => '__return_empty_string' );
				$types['half_sanitize'] = array( 'sanitize' => '__return_empty_string' );
				return $types;
			}
		);

		$types = Field_Types::all();

		$this->assertArrayNotHasKey( 'half_render', $types );
		$this->assertArrayNotHasKey( 'half_sanitize', $types );
		$this->assertArrayHasKey( 'text', $types );
	}

	/**
	 * A secret that is only spaces keeps the stored one, and the fields after it are still cleaned.
	 */
	public function test_a_blank_secret_keeps_the_stored_one_and_the_next_field_is_cleaned() {
		$channel = $this->channel(
			array(
				'tok'   => array( 'type' => 'secret' ),
				'after' => array( 'type' => 'text' ),
			)
		);

		$this->assertSame(
			array(
				'tok'   => 'old',
				'after' => 'x',
			),
			$channel->validate_settings(
				array(
					'tok'   => '   ',
					'after' => 'x',
				),
				array( 'tok' => 'old' )
			)
		);
	}

	/**
	 * A choice that is not one of the options says so, with the name of the field.
	 */
	public function test_a_bad_choice_names_the_field() {
		$error = Field_Types::get( 'enum' )['sanitize'](
			'nope',
			array(
				'name'    => 'pick',
				'options' => array( 'a' => 'A' ),
			)
		);

		$this->assertSame( 'The choice for "pick" is not valid.', $error->get_error_message() );
	}

	// The exact markup of the controls (#640).

	/**
	 * A list of choices in a select: the hidden input, the attributes in order, every option closed.
	 */
	public function test_the_multiple_select_markup() {
		$field = array(
			'type'     => 'enum',
			'display'  => 'select',
			'multiple' => true,
			'required' => true,
			'options'  => array(
				'a' => 'A',
				'b' => 'B',
			),
		);

		$this->assertSame(
			'<input type="hidden" name="opt[x]" value="" disabled="disabled" />'
			. '<select id="opt-x" name="opt[x][]" multiple="multiple" disabled="disabled" aria-describedby="desc" aria-invalid="true" aria-required="true">'
			. '<option value="a">A</option><option value="b" selected="selected">B</option></select>',
			Field_Renderer::enum( $field, 'opt[x]', 'opt-x', array( 'b' ), true, 'desc', array(), 'Bad' )
		);
		$this->assertSame(
			'<select id="s" name="s"><option value="1">One</option></select>',
			Field_Renderer::enum(
				array(
					'type'    => 'select',
					'options' => array( 1 => 'One' ),
				),
				's',
				's',
				''
			)
		);
	}

	/**
	 * A radio group: the fieldset with its role and describing ids, the legend, and the labels apart by a line break.
	 */
	public function test_the_radio_group_markup() {
		$field = array(
			'type'     => 'enum',
			'display'  => 'radio',
			'label'    => 'Pick',
			'required' => true,
			'options'  => array(
				'a' => 'Option A',
				'b' => 'Option B',
			),
		);

		$this->assertSame(
			'<fieldset id="i" role="radiogroup" aria-required="true" aria-describedby="d" aria-invalid="true">'
			. '<legend class="screen-reader-text"><span>Pick <span class="description">(required)</span></span></legend>'
			. '<label for="i_0"><input type="radio" id="i_0" name="n" value="a" disabled="disabled" /> Option A</label><br />'
			. '<label for="i_1"><input type="radio" id="i_1" name="n" value="b" checked="checked" disabled="disabled" /> Option B</label></fieldset>',
			Field_Renderer::enum( $field, 'n', 'i', 'b', true, 'd', array(), 'E' )
		);
	}

	/**
	 * An error follows the control in a closed paragraph that the control points to.
	 */
	public function test_the_error_paragraph_is_closed_and_linked() {
		$this->assertSame(
			'<input type="text" class="regular-text" id="i" name="n" value="v" aria-describedby="d i-error" aria-invalid="true" />'
			. '<p class="sc-wpun-field-error" id="i-error"><strong>Error:</strong> Bad</p>',
			Field_Renderer::field( array( 'type' => 'text' ), 'n', 'i', 'v', false, 'd', array(), 'Bad' )
		);
	}

	/**
	 * The controls are enabled unless they are asked to be disabled, and keep their attributes in order.
	 */
	public function test_the_controls_markup_in_order() {
		$this->assertSame( '<input type="text" class="regular-text" id="i" name="n" value="v" />', Field_Renderer::email_list( array(), 'n', 'i', 'v' ) );
		$this->assertSame( '<input type="number" class="small-text" id="i" name="n" value="3" />', Field_Renderer::number( array(), 'n', 'i', 3 ) );
		$this->assertSame( '<textarea class="large-text" rows="5" id="i" name="n">v</textarea>', Field_Renderer::textarea( array(), 'n', 'i', 'v' ) );
		$this->assertSame( '<input type="password" class="regular-text" autocomplete="new-password" id="i" name="n" value="" />', Field_Renderer::secret( array(), 'n', 'i', '' ) );

		$this->assertSame(
			'<input type="number" class="small-text" id="i" name="n" value="3" min="1" max="10" disabled="disabled" aria-required="true" aria-describedby="d" aria-invalid="true" />',
			Field_Renderer::number(
				array(
					'min'      => 1,
					'max'      => 10,
					'required' => true,
				),
				'n',
				'i',
				3,
				true,
				'd',
				'Bad'
			)
		);
		$this->assertSame(
			'<textarea class="large-text" rows="5" id="i" name="n" disabled="disabled" aria-describedby="d">a &amp; b</textarea>',
			Field_Renderer::textarea( array(), 'n', 'i', 'a & b', true, 'd' )
		);
		$this->assertSame(
			'<textarea class="large-text" rows="5" autocomplete="off" spellcheck="false" id="i" name="n" disabled="disabled" aria-describedby="d"></textarea>',
			Field_Renderer::textarea( array( 'secret' => true ), 'n', 'i', 'saved', true, 'd' )
		);
	}

	/**
	 * A secret that is saved says so, and names the box that clears it; one that is not saved, or false, says nothing.
	 */
	public function test_the_saved_secret_markup() {
		$field = array(
			'type'  => 'secret',
			'label' => 'Token',
		);

		$this->assertSame(
			'<input type="password" class="regular-text" autocomplete="new-password" id="i" name="n" value="" aria-describedby="i-saved d" />'
			. '<p class="description" id="i-saved">A value is saved. Leave this empty to keep it, or type a new value to replace it.</p>'
			. '<label for="i__clear"><input type="checkbox" id="i__clear" name="n__clear" value="1" /> Clear the saved value of Token</label>',
			Field_Renderer::secret( $field, 'n', 'i', 'saved', false, 'd' )
		);

		$bare = '<input type="password" class="regular-text" autocomplete="new-password" id="i" name="n" value="" />';
		$this->assertSame( $bare, Field_Renderer::secret( $field, 'n', 'i', false ) );
		$this->assertSame( $bare, Field_Renderer::field( $field, 'n', 'i', false ) );
	}

	/**
	 * The checkbox of a boolean has its describing and disabled attributes in order, and the label closed.
	 */
	public function test_the_boolean_checkbox_markup() {
		$this->assertSame(
			'<input type="hidden" name="n" value="0" disabled="disabled" />'
			. '<label for="i"><input type="checkbox" id="i" name="n" value="1" checked="checked" disabled="disabled" aria-describedby="d" aria-invalid="true" /> Yes please</label>',
			Field_Renderer::boolean(
				array(
					'type'   => 'boolean',
					'labels' => array( 'on' => 'Yes please' ),
				),
				'n',
				'i',
				true,
				true,
				'd',
				'Bad'
			)
		);
	}

	/**
	 * A list of choices skips a value that is not text or a number, and the text and URL controls are enabled by default.
	 */
	public function test_nested_values_and_the_default_state_of_text_and_url() {
		$field = array(
			'type'    => 'enum',
			'display' => 'select',
			'options' => array(
				'a' => 'A',
				'b' => 'B',
			),
		);

		$this->assertStringContainsString( '<option value="a" selected="selected">A</option>', Field_Renderer::enum( $field, 'n', 'i', array( 'a', array( 'b' ) ) ) );
		$this->assertStringNotContainsString( 'selected="selected">B', Field_Renderer::enum( $field, 'n', 'i', array( 'a', array( 'b' ) ) ) );
		$this->assertSame( '<input type="text" class="regular-text" id="i" name="n" value="v" />', Field_Renderer::text( array(), 'n', 'i', 'v' ) );
		$this->assertSame( '<input type="url" class="regular-text" id="i" name="n" value="v" />', Field_Renderer::url( array(), 'n', 'i', 'v' ) );
	}
}
