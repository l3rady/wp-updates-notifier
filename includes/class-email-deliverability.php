<?php
/**
 * The "Make sure update emails arrive" panel of the email channel.
 *
 * @package wp-updates-notifier
 */

namespace WPUN;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // coverage-ignore -- Not loaded by WordPress; the tests always load it inside WordPress.
}

/**
 * Builds the panel that tells the admin how to make update emails arrive.
 *
 * Use sc_wpun_email_deliverability_panel(), which returns this panel.
 *
 * @internal
 */
final class Email_Deliverability {

	/**
	 * The panel, in the shape of `Channel::get_form_panels()`.
	 *
	 * @return array{label: string, icon: string, content: string, collapsed: bool} The content is escaped markup.
	 */
	public static function panel(): array {
		$intro = sprintf(
			/* translators: 1: FluentSMTP (link), 2: WP Mail SMTP (link), 3: Post SMTP (link). "Send test" is the button on the Channels tab. */
			esc_html__( 'Emails are sent with the mail of WordPress. On many hosts that mail lands in spam, or nowhere. A free SMTP plugin from WordPress.org, such as %1$s, %2$s or %3$s, sends it through a mail service instead. Use "Send test" to check.', 'wp-updates-notifier' ),
			self::link( 'https://wordpress.org/plugins/fluent-smtp/', 'FluentSMTP' ),
			self::link( 'https://wordpress.org/plugins/wp-mail-smtp/', 'WP Mail SMTP' ),
			self::link( 'https://wordpress.org/plugins/post-smtp/', 'Post SMTP' )
		);
		$read_how = self::link( Plugin::SITE_URL . 'users/troubleshooting/#why-does-the-email-not-arrive', __( 'Read how', 'wp-updates-notifier' ) );

		return array(
			'label'     => __( 'Make sure update emails arrive', 'wp-updates-notifier' ),
			'icon'      => 'dashicons-yes-alt',
			'content'   => '<p>' . implode( '</p><p>', array( $intro, $read_how ) ) . '</p>',
			'collapsed' => true,
		);
	}

	/**
	 * A link that opens in a new tab, and says so to screen readers.
	 *
	 * @param string $url  The address.
	 * @param string $text The text of the link, not escaped.
	 *
	 * @return string Escaped markup.
	 */
	private static function link( string $url, string $text ): string {
		return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text )
			. '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'wp-updates-notifier' ) . '</span></a>';
	}
}
