<?php
/**
 * The Channels tab of the settings screen.
 *
 * @package wp-updates-notifier
 */

namespace WPUN\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Not loaded by WordPress.
}

use WPUN\Channel;
use WPUN\Channel_Instance;
use WPUN\Channel_Registry;
use WPUN\Channel_Store;
use WPUN\Dispatcher;
use WPUN\Routing;
use WPUN\State;

/**
 * Lists the channel instances with their last delivery, and handles the row actions that need no form:
 * send a test message, switch on or off, duplicate and delete.
 *
 * An instance whose module is not registered is not listed and every action treats it as missing. If the module
 * was refused for needing a newer API, its instances are shown below the list, read-only, with the reason.
 *
 * @internal
 */
class Channels_Tab {
	const TEST_ACTION      = 'sc_wpun_send_test';
	const TOGGLE_ACTION    = 'sc_wpun_channel_toggle';
	const DUPLICATE_ACTION = 'sc_wpun_channel_duplicate';
	const DELETE_ACTION    = 'sc_wpun_channel_delete';

	/**
	 * Channel instance storage.
	 *
	 * @var Channel_Store
	 */
	private $store;

	/**
	 * Registered channels.
	 *
	 * @var Channel_Registry
	 */
	private $registry;

	/**
	 * Dispatcher, for the test message.
	 *
	 * @var Dispatcher
	 */
	private $dispatcher;

	/**
	 * Run state, where the last delivery of each instance is kept.
	 *
	 * @var State
	 */
	private $state;

	/**
	 * Notices shown after an action.
	 *
	 * @var Notices
	 */
	private $notices;

	/**
	 * The add and edit forms.
	 *
	 * @var Channel_Form
	 */
	private $form;

	/**
	 * Constructor.
	 *
	 * @param Channel_Store    $store      Channel instance storage.
	 * @param Channel_Registry $registry   Registered channels.
	 * @param Dispatcher       $dispatcher Dispatcher.
	 * @param State            $state      Run state.
	 * @param Notices          $notices    Notices shown after an action.
	 * @param Channel_Form     $form       The add and edit forms.
	 */
	public function __construct( Channel_Store $store, Channel_Registry $registry, Dispatcher $dispatcher, State $state, Notices $notices, Channel_Form $form ) {
		$this->store      = $store;
		$this->registry   = $registry;
		$this->dispatcher = $dispatcher;
		$this->state      = $state;
		$this->notices    = $notices;
		$this->form       = $form;
	}

	/**
	 * The stored or code-defined instances of modules the registry refused, with the reason.
	 *
	 * @return array<string, array{instance: Channel_Instance, label: string, reason: string}>
	 */
	private function unavailable(): array {
		$rejected = $this->registry->get_rejected();
		$found    = array();
		foreach ( $this->store->all() as $id => $instance ) {
			// A type that works (a refused replacement over a working original) is not unavailable.
			if ( isset( $rejected[ $instance->get_type() ] ) && ! $this->registry->has( $instance->get_type() ) ) {
				$found[ $id ] = array(
					'instance' => $instance,
					'label'    => $rejected[ $instance->get_type() ]['label'],
					'reason'   => $rejected[ $instance->get_type() ]['reason'],
				);
			}
		}

		return $found;
	}

	/**
	 * Output the tab: the list, the form to add or edit a channel, or the confirmation of a delete.
	 *
	 * @return void
	 */
	public function render(): void {
		$request = $this->requested();
		$problem = null;

		if ( 'add' === $request['action'] ) {
			$this->form->render_picker();
			return;
		}

		if ( 'new' === $request['action'] ) {
			$problem = $this->form->render_new( $request['key'] );
			if ( null === $problem ) {
				return;
			}
		} elseif ( 'edit' === $request['action'] ) {
			$problem = $this->form->render_edit( $request['key'] );
			if ( null === $problem ) {
				return;
			}
		} elseif ( 'delete' === $request['action'] ) {
			$editable = $this->form->editable( $request['key'] );
			if ( is_array( $editable ) ) {
				$this->render_confirm_delete( $editable[0] );
				return;
			}
			$problem = Channel_Form::no_such_channel();
		}

		if ( null !== $problem ) {
			echo '<div class="notice notice-error inline sc-wpun-inline-notice"><p>' . esc_html( $problem ) . '</p></div>';
		}

		$this->render_list();
		$this->render_unavailable();
	}

	/**
	 * What the view is called and whether it shows errors, for the page title.
	 *
	 * @return array{name: string, errors: bool}|null Null for the list, and when the route shows the list in its place.
	 */
	public function view(): ?array {
		$request = $this->requested();

		if ( 'add' === $request['action'] ) {
			return array(
				'name'   => Channel_Form::picker_heading(),
				'errors' => false,
			);
		}
		if ( 'new' === $request['action'] || 'edit' === $request['action'] ) {
			return $this->form->view( $request['action'], $request['key'] );
		}
		if ( 'delete' === $request['action'] ) {
			$editable = $this->form->editable( $request['key'] );
			if ( is_array( $editable ) ) {
				return array(
					'name'   => $this->delete_heading( $editable[0] ),
					'errors' => false,
				);
			}
		}

		return null;
	}

	/**
	 * The title of the delete confirmation: also its h2.
	 *
	 * @param Channel_Instance $instance The instance.
	 *
	 * @return string
	 */
	private function delete_heading( Channel_Instance $instance ): string {
		// translators: %s: Label of the channel.
		return sprintf( __( 'Delete %s?', 'wp-updates-notifier' ), $instance->get_label() );
	}

	/**
	 * The route in the request.
	 *
	 * @return array{action: string, key: string} The action (`add`, `new`, `edit`, `delete`; empty for the list) and the type or id it is about.
	 */
	private function requested(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Choosing what to display, nothing is changed.
		$action = isset( $_GET['action'] ) && is_string( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$name   = 'new' === $action ? 'type' : 'id';
		$key    = isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? sanitize_key( wp_unslash( $_GET[ $name ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( in_array( $action, array( 'add', 'new', 'edit', 'delete' ), true ) ) {
			return array(
				'action' => $action,
				'key'    => $key,
			);
		}

		return array(
			'action' => '',
			'key'    => '',
		);
	}

	/**
	 * Output the link to the module picker, styled as a button.
	 *
	 * @return void
	 */
	private function render_add_link(): void {
		?>
		<p><a class="button sc-wpun-add-channel" href="<?php echo esc_url( $this->form->tab_url( array( 'action' => 'add' ) ) ); ?>"><?php esc_html_e( 'Add channel', 'wp-updates-notifier' ); ?></a></p>
		<?php
	}

	/**
	 * Output the list of instances.
	 *
	 * @return void
	 */
	private function render_list(): void {
		$instances = $this->form->listed();
		?>
		<h2><?php esc_html_e( 'Channels', 'wp-updates-notifier' ); ?></h2>
		<?php
		$this->render_add_link();
		if ( array() === $instances ) {
			echo '<p class="sc-wpun-no-channels">' . esc_html__( 'No channels are set up yet. A channel is where the update notifications are sent, for example an email address.', 'wp-updates-notifier' ) . '</p>';
			return;
		}

		$channels = $this->state->get()['channels'];
		?>
		<table class="wp-list-table widefat fixed striped table-view-list sc-wpun-channels">
			<caption class="screen-reader-text"><?php esc_html_e( 'Channels', 'wp-updates-notifier' ); ?></caption>
			<thead>
				<tr>
					<th scope="col" class="manage-column column-primary"><?php esc_html_e( 'Label', 'wp-updates-notifier' ); ?></th>
					<th scope="col" class="manage-column"><?php esc_html_e( 'Module', 'wp-updates-notifier' ); ?></th>
					<th scope="col" class="manage-column"><?php esc_html_e( 'Enabled', 'wp-updates-notifier' ); ?></th>
					<th scope="col" class="manage-column"><?php esc_html_e( 'Routing', 'wp-updates-notifier' ); ?></th>
					<th scope="col" class="manage-column"><?php esc_html_e( 'Last delivery', 'wp-updates-notifier' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $instances as $id => $instance ) : ?>
					<?php $this->render_row( $instance, $channels[ $id ]['last_result'] ?? null, $channels[ $id ]['retry_at'] ?? null, $channels[ $id ]['held_until'] ?? null ); ?>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Output the read-only table of instances whose module was refused, if there are any.
	 *
	 * @return void
	 */
	private function render_unavailable(): void {
		$unavailable = $this->unavailable();
		if ( array() === $unavailable ) {
			return;
		}
		?>
		<h3><?php esc_html_e( 'Unavailable channels', 'wp-updates-notifier' ); ?></h3>
		<p><?php esc_html_e( 'These channels belong to modules that need a newer version of WP Updates Notifier. Nothing is sent through them and their settings are kept.', 'wp-updates-notifier' ); ?></p>
		<table class="widefat striped sc-wpun-unavailable-channels">
			<caption class="screen-reader-text"><?php esc_html_e( 'Unavailable channels', 'wp-updates-notifier' ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Label', 'wp-updates-notifier' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Module', 'wp-updates-notifier' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'wp-updates-notifier' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $unavailable as $item ) : ?>
					<tr>
						<td><?php echo esc_html( $item['instance']->get_label() ); ?></td>
						<td><?php echo esc_html( $item['label'] ); ?></td>
						<td>
							<?php
							echo esc_html(
								sprintf(
									// translators: %s: Why the module is not available.
									__( 'Unavailable: %s', 'wp-updates-notifier' ),
									$item['reason']
								)
							);
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Output a row of the list.
	 *
	 * @param Channel_Instance                                      $instance    The instance.
	 * @param array{success: bool, message: string, time: int}|null $last_result Its last delivery, if any.
	 * @param int|null                                              $retry_at    When it may be tried again, if it was asked to wait.
	 * @param int|null                                              $held_until  When it is held until, if a delivery was deferred.
	 *
	 * @return void
	 */
	private function render_row( Channel_Instance $instance, ?array $last_result, ?int $retry_at = null, ?int $held_until = null ): void {
		$id           = $instance->get_id();
		$label        = $instance->get_label();
		$channel      = $this->registry->get( $instance->get_type() );
		$code_defined = $this->store->is_code_defined( $id );
		$external     = $this->store->external_source( $id, 'enabled' );
		?>
		<tr class="sc-wpun-channel" data-id="<?php echo esc_attr( $id ); ?>">
			<td class="column-primary has-row-actions sc-wpun-channel-label" data-colname="<?php esc_attr_e( 'Label', 'wp-updates-notifier' ); ?>">
				<strong><?php echo esc_html( $label ); ?></strong>
				<?php if ( $code_defined ) : ?>
					<span class="sc-wpun-code-defined description"><?php esc_html_e( 'Defined in code', 'wp-updates-notifier' ); ?></span>
				<?php endif; ?>
				<?php
				if ( null !== $channel ) {
					$this->render_row_actions( $instance, $channel, $code_defined, null !== $external );
				}
				?>
				<button type="button" class="toggle-row"><span class="screen-reader-text"><?php esc_html_e( 'Show more details', 'wp-updates-notifier' ); ?></span></button>
			</td>
			<td class="sc-wpun-channel-module" data-colname="<?php esc_attr_e( 'Module', 'wp-updates-notifier' ); ?>"><?php echo esc_html( null === $channel ? $instance->get_type() : $channel->get_label() ); ?></td>
			<td class="sc-wpun-channel-enabled" data-colname="<?php esc_attr_e( 'Enabled', 'wp-updates-notifier' ); ?>">
				<span class="sc-wpun-state"><?php echo esc_html( $instance->is_enabled() ? __( 'On', 'wp-updates-notifier' ) : __( 'Off', 'wp-updates-notifier' ) ); ?></span>
				<?php
				if ( ! $code_defined && null !== $external ) {
					echo Form_Parts::external_note( $external ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in Form_Parts.
				}
				?>
			</td>
			<td class="sc-wpun-channel-routing" data-colname="<?php esc_attr_e( 'Routing', 'wp-updates-notifier' ); ?>"><?php echo esc_html( self::routing_summary( $instance->get_routing() ) ); ?></td>
			<td class="sc-wpun-channel-last" data-colname="<?php esc_attr_e( 'Last delivery', 'wp-updates-notifier' ); ?>"><?php echo esc_html( self::last_delivery_text( $last_result, $retry_at, $held_until ) ); ?></td>
		</tr>
		<?php
	}

	/**
	 * Output the actions under the label, in the style of the core list tables.
	 *
	 * Nothing is output when no action applies. A code-defined instance can only be tested, and the
	 * enable switch is left out when something outside the database sets it.
	 *
	 * @param Channel_Instance $instance      The instance.
	 * @param Channel          $channel       Its module.
	 * @param bool             $code_defined  Whether the instance is defined in code.
	 * @param bool             $external_flag Whether an external source sets `enabled`.
	 *
	 * @return void
	 */
	private function render_row_actions( Channel_Instance $instance, Channel $channel, bool $code_defined, bool $external_flag ): void {
		$id    = $instance->get_id();
		$label = $instance->get_label();
		$items = array();

		if ( ! $code_defined ) {
			// translators: %s: Label of the channel.
			$edit_name     = sprintf( __( 'Edit %s', 'wp-updates-notifier' ), $label );
			$items['edit'] = '<a class="sc-wpun-edit" href="' . esc_url( $this->form->tab_url( array( 'action' => 'edit', 'id' => $id ) ) ) . '" aria-label="' . esc_attr( $edit_name ) . '">' . esc_html__( 'Edit', 'wp-updates-notifier' ) . '</a>'; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}
		if ( $channel->supports( 'test_message' ) ) {
			// translators: %s: Label of the channel.
			$action_name           = sprintf( __( 'Send test to %s', 'wp-updates-notifier' ), $label );
			$items['sc-wpun-test'] = self::action_form( self::TEST_ACTION, $id, __( 'Send test', 'wp-updates-notifier' ), $action_name );
		}
		if ( ! $code_defined ) {
			// translators: %s: Label of the channel.
			$action_name                = sprintf( __( 'Duplicate %s', 'wp-updates-notifier' ), $label );
			$items['sc-wpun-duplicate'] = self::action_form( self::DUPLICATE_ACTION, $id, __( 'Duplicate', 'wp-updates-notifier' ), $action_name );
			if ( ! $external_flag ) {
				if ( $instance->is_enabled() ) {
					// translators: %s: Label of the channel.
					$action_name             = sprintf( __( 'Disable %s', 'wp-updates-notifier' ), $label );
					$items['sc-wpun-toggle'] = self::action_form( self::TOGGLE_ACTION, $id, __( 'Disable', 'wp-updates-notifier' ), $action_name );
				} else {
					// translators: %s: Label of the channel.
					$action_name             = sprintf( __( 'Enable %s', 'wp-updates-notifier' ), $label );
					$items['sc-wpun-toggle'] = self::action_form( self::TOGGLE_ACTION, $id, __( 'Enable', 'wp-updates-notifier' ), $action_name );
				}
			}
			// translators: %s: Label of the channel.
			$delete_name    = sprintf( __( 'Delete %s', 'wp-updates-notifier' ), $label );
			$items['trash'] = '<a class="submitdelete sc-wpun-delete" href="' . esc_url( $this->form->tab_url( array( 'action' => 'delete', 'id' => $id ) ) ) . '" aria-label="' . esc_attr( $delete_name ) . '">' . esc_html__( 'Delete', 'wp-updates-notifier' ) . '</a>'; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		}

		/**
		 * Filters the actions of a row of the Channels tab.
		 *
		 * Each value is markup, escaped by whoever adds it. An action that changes something must be a form
		 * that posts with a security token, built with sc_wpun_channel_action_form(), never a plain link.
		 * The array order is the display order. A key becomes the class of the item, after
		 * sanitize_html_class(). A non-string value, or a key that is empty after that, is dropped.
		 *
		 * Example:
		 *
		 *     add_filter(
		 *         'sc_wpun_channel_row_actions',
		 *         function ( $actions, $instance, $channel, $row ) {
		 *             if ( ! $row['code_defined'] ) {
		 *                 $actions['myaddon-reset'] = sc_wpun_channel_action_form(
		 *                     'myaddon_reset',
		 *                     $instance->get_id(),
		 *                     __( 'Reset log', 'myaddon' ),
		 *                     sprintf( __( 'Reset the log of %s', 'myaddon' ), $instance->get_label() )
		 *                 );
		 *             }
		 *             return $actions;
		 *         },
		 *         10,
		 *         4
		 *     );
		 *
		 * @since 3.0.0
		 *
		 * @param array<string, string>                     $actions  Markup of each action, keyed by a class name. Free's keys, in order:
		 *                                                            edit, sc-wpun-test, sc-wpun-duplicate, sc-wpun-toggle, trash.
		 * @param Channel_Instance                          $instance The instance of the row.
		 * @param Channel                                   $channel  Its module.
		 * @param array{code_defined: bool, external: bool} $row      Whether the instance is defined in code, and whether an external source sets `enabled`.
		 */
		$filtered = apply_filters( 'sc_wpun_channel_row_actions', $items, $instance, $channel, array( 'code_defined' => $code_defined, 'external' => $external_flag ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		if ( is_array( $filtered ) ) {
			$items = array();
			foreach ( $filtered as $key => $item ) {
				$class = sanitize_html_class( (string) $key );
				if ( is_string( $item ) && '' !== $class ) {
					$items[ $class ] = $item;
				}
			}
		}
		if ( array() === $items ) {
			return;
		}

		// As core does: the separator sits inside every item but the last.
		$last = array_key_last( $items );
		$html = '';
		foreach ( $items as $class => $item ) {
			$html .= '<span class="' . esc_attr( (string) $class ) . '">' . $item . ( $class === $last ? '' : ' | ' ) . '</span>';
		}
		echo '<div class="row-actions">' . $html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Free's items are escaped where they are built; filtered items are escaped by whoever adds them.
	}

	/**
	 * A button in a small form posting to admin-post.php, styled as a link.
	 *
	 * The security token is tied to the action and the instance, and has no id attribute, so rows do not
	 * repeat one. Add-ons reach it through sc_wpun_channel_action_form().
	 *
	 * @internal
	 *
	 * @param string $action The admin-post action.
	 * @param string $id     Instance id.
	 * @param string $text   Button text.
	 * @param string $name   Accessible name of the button, including the label of the instance.
	 *
	 * @return string The escaped markup.
	 */
	public static function action_form( string $action, string $id, string $text, string $name ): string {
		ob_start();
		?>
		<form class="sc-wpun-row-action" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>" />
			<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>" />
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( $action . '_' . $id ) ); ?>" />
			<button type="submit" class="button-link" aria-label="<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $text ); ?></button>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Output the question before a delete.
	 *
	 * @param Channel_Instance $instance The instance.
	 *
	 * @return void
	 */
	private function render_confirm_delete( Channel_Instance $instance ): void {
		$id = $instance->get_id();
		?>
		<div class="sc-wpun-confirm-delete">
			<h2><?php echo esc_html( $this->delete_heading( $instance ) ); ?></h2>
			<p>
				<?php
				// translators: %s: Label of the channel.
				echo esc_html( sprintf( __( 'Delete the channel %s? Its settings and delivery history are removed. This cannot be undone.', 'wp-updates-notifier' ), $instance->get_label() ) );
				?>
			</p>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::DELETE_ACTION ); ?>" />
				<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>" />
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::DELETE_ACTION . '_' . $id ) ); ?>" />
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Delete', 'wp-updates-notifier' ); ?></button>
				<a class="button" href="<?php echo esc_url( $this->form->tab_url() ); ?>"><?php esc_html_e( 'Cancel', 'wp-updates-notifier' ); ?></a>
			</form>
		</div>
		<?php
	}

	/**
	 * One line telling which updates an instance receives, from the labels of the routing fields.
	 *
	 * @internal
	 *
	 * @param array<mixed> $routing Routing rules of the instance.
	 *
	 * @return string
	 */
	public static function routing_summary( array $routing ): string {
		$fields  = Routing::fields();
		$routing = Routing::normalise( $routing );
		$types   = is_array( $routing['types'] ) ? $routing['types'] : array();
		$parts   = array();

		if ( array() !== $types ) {
			$labels = array();
			foreach ( $types as $type ) {
				if ( is_string( $type ) && isset( $fields['types']['options'][ $type ] ) && is_string( $fields['types']['options'][ $type ] ) ) {
					$labels[] = $fields['types']['options'][ $type ];
				}
			}
			$parts[] = array() === $labels ? __( 'No known item types', 'wp-updates-notifier' ) : implode( ', ', $labels );
		}

		$routed = static fn( string ...$wanted ): bool => array() === $types || array() !== array_intersect( $wanted, $types );

		if ( 'major' === $routing['core'] && $routed( 'core' ) && isset( $fields['core']['options']['major'] ) ) {
			$parts[] = $fields['core']['label'] . ': ' . $fields['core']['options']['major'];
		}
		if ( 'active' === $routing['scope'] && $routed( 'plugin', 'theme' ) && isset( $fields['scope']['options']['active'] ) ) {
			$parts[] = $fields['scope']['label'] . ': ' . $fields['scope']['options']['active'];
		}

		$summary = array() === $parts ? __( 'All updates', 'wp-updates-notifier' ) : implode( ' · ', $parts );

		if ( 'never' !== $routing['remind'] && isset( $fields['remind']['options'][ $routing['remind'] ] ) ) {
			$summary .= ' · ' . $fields['remind']['label'] . ': ' . $fields['remind']['options'][ $routing['remind'] ];
		}

		return $summary;
	}

	/**
	 * The text of the last delivery column.
	 *
	 * @internal
	 *
	 * @param array{success: bool, message: string, time: int}|null $last_result The stored result.
	 * @param int|null                                              $retry_at    When the instance may be tried again, if it was asked to wait.
	 * @param int|null                                              $held_until  When the instance is held until, if a delivery was deferred. Shown while it lasts, not as an error.
	 *
	 * @return string
	 */
	public static function last_delivery_text( ?array $last_result, ?int $retry_at = null, ?int $held_until = null ): string {
		$text = self::last_result_text( $last_result, $retry_at );
		if ( null !== $held_until && $held_until > time() ) {
			// translators: %s: Date and time the channel is held until.
			$text .= '; ' . sprintf( __( 'Held until %s', 'wp-updates-notifier' ), Settings_Page::format_site_time( $held_until ) );
		}

		return $text;
	}

	/**
	 * The last result of an instance as text, with the Retry-After note of a failure.
	 *
	 * @param array{success: bool, message: string, time: int}|null $last_result The stored result.
	 * @param int|null                                              $retry_at    When the instance may be tried again, if it was asked to wait.
	 *
	 * @return string
	 */
	private static function last_result_text( ?array $last_result, ?int $retry_at ): string {
		if ( null === $last_result ) {
			return __( 'Never', 'wp-updates-notifier' );
		}

		$time = Settings_Page::format_site_time( $last_result['time'] );
		if ( $last_result['success'] ) {
			// translators: %s: Date and time of the delivery.
			return sprintf( __( 'Sent %s', 'wp-updates-notifier' ), $time );
		}

		// translators: 1: Date and time of the delivery. 2: Why it failed.
		$text = sprintf( __( 'Failed %1$s: %2$s', 'wp-updates-notifier' ), $time, $last_result['message'] );
		if ( null !== $retry_at && $retry_at > time() ) {
			// translators: %s: Date and time the channel will be tried again.
			$text .= ' ' . sprintf( __( 'Rate limited, next try after %s', 'wp-updates-notifier' ), Settings_Page::format_site_time( $retry_at ) );
		}

		return $text;
	}

	/**
	 * Check the capability, the posted id and the security token of a row action.
	 *
	 * It does not look the instance up. Free's handlers say so with a notice when it is gone; verify_listed(),
	 * behind sc_wpun_verify_channel_action(), also checks that.
	 *
	 * @param string $action The admin-post action, which is also the first part of the token action.
	 *
	 * @return string|null The posted id; null if the user may not do this, no id was posted or the token is not valid.
	 */
	private function authorise( string $action ): ?string {
		if ( ! current_user_can( Settings_Page::capability() ) || ! isset( $_POST['id'] ) || ! is_string( $_POST['id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only used to find the nonce action.
			return null;
		}

		$id = Form_Parts::posted_key( 'id' );
		if ( '' === $id || ! Settings_Page::posted_token_valid( $action . '_' . $id ) ) {
			return null;
		}

		return $id;
	}

	/**
	 * Check a posted row action as authorise() does, and that the id names a listed instance.
	 *
	 * @internal
	 *
	 * @param string $action The admin-post action, which is also the first part of the token action.
	 *
	 * @return string|null The instance id; null if the request is not allowed or the instance is not listed.
	 */
	public function verify_listed( string $action ): ?string {
		$id = $this->authorise( $action );

		return null !== $id && isset( $this->form->listed()[ $id ] ) ? $id : null;
	}

	/**
	 * Check a test send request, send the test and remember the result for the current user.
	 *
	 * @return bool False if the user may not manage the plugin or the nonce is not valid.
	 */
	public function process_test_send(): bool {
		$id = $this->authorise( self::TEST_ACTION );
		if ( null === $id ) {
			return false;
		}

		$instance = $this->form->listed()[ $id ] ?? null;
		if ( null === $instance ) {
			$this->notices->add( false, Channel_Form::no_such_channel() );
			return true;
		}

		$result = $this->dispatcher->send_test( $instance );

		if ( 'unsupported' === $result->get_code() ) {
			// translators: %s: Label of the channel.
			$this->notices->add( false, sprintf( __( '%s cannot send a test message.', 'wp-updates-notifier' ), $instance->get_label() ) );
		} elseif ( $result->is_success() ) {
			// translators: %s: Name of the channel.
			$this->notices->add( true, sprintf( __( 'Test message sent through %s.', 'wp-updates-notifier' ), $instance->get_label() ) );
		} else {
			// translators: 1: Name of the channel. 2: Why it failed.
			$this->notices->add( false, sprintf( __( 'The test message could not be sent through %1$s: %2$s', 'wp-updates-notifier' ), $instance->get_label(), $result->get_message() ) );
		}

		return true;
	}

	/**
	 * Check a request to switch an instance on or off and do it.
	 *
	 * @return bool False if the user may not manage the plugin or the nonce is not valid.
	 */
	public function process_toggle(): bool {
		$id = $this->authorise( self::TOGGLE_ACTION );
		if ( null === $id ) {
			return false;
		}

		$editable = $this->form->editable( $id );
		if ( is_string( $editable ) ) {
			$this->notices->add( false, $editable );
			return true;
		}

		$result = $this->form->switch_enabled( $id, ! $editable[0]->is_enabled() );
		if ( is_string( $result ) ) {
			$this->notices->add( false, $result );
			return true;
		}

		$this->notices->add(
			true,
			$result->is_enabled()
				// translators: %s: Label of the channel.
				? sprintf( __( '%s enabled.', 'wp-updates-notifier' ), $result->get_label() )
				// translators: %s: Label of the channel.
				: sprintf( __( '%s disabled.', 'wp-updates-notifier' ), $result->get_label() )
		);

		return true;
	}

	/**
	 * Check a request to duplicate an instance and do it. The copy starts switched off.
	 *
	 * @return bool False if the user may not manage the plugin or the nonce is not valid.
	 */
	public function process_duplicate(): bool {
		$id = $this->authorise( self::DUPLICATE_ACTION );
		if ( null === $id ) {
			return false;
		}

		$changeable = $this->changeable( $id );
		if ( null === $changeable ) {
			return true;
		}

		// From the stored instance: saving the effective one under a new id would write outside values, such as wp-config secrets, to the database.
		$stored = $changeable[1];
		$new_id = Channel_Form::generate_id( $id . '_copy', $stored->get_type(), $this->form->taken_ids() );

		$copy = new Channel_Instance(
			$new_id,
			$stored->get_type(),
			/* translators: %s: Label of the channel that is copied. */
			sprintf( __( '%s (copy)', 'wp-updates-notifier' ), $stored->get_label() ),
			false,
			$stored->get_settings(),
			$stored->get_routing()
		);
		$this->store->save( $copy );
		// translators: %s: Label of the new channel.
		$this->notices->add( true, sprintf( __( 'Channel duplicated as %s.', 'wp-updates-notifier' ), $copy->get_label() ) );

		return true;
	}

	/**
	 * Check a request to delete an instance and do it.
	 *
	 * @return bool False if the user may not manage the plugin or the nonce is not valid.
	 */
	public function process_delete(): bool {
		$id = $this->authorise( self::DELETE_ACTION );
		if ( null === $id ) {
			return false;
		}

		$changeable = $this->changeable( $id );
		if ( null === $changeable ) {
			return true;
		}
		$instance = $changeable[0];

		if ( $this->store->delete( $id ) ) { // Fires sc_wpun_channel_deleted, which makes State forget it.
			// translators: %s: Label of the channel.
			$this->notices->add( true, sprintf( __( '%s deleted.', 'wp-updates-notifier' ), $instance->get_label() ) );
		} else {
			$this->notices->add( false, Channel_Form::no_such_channel() );
		}

		return true;
	}

	/**
	 * The instance an action that changes it may work on; says why not, with a notice, if there is none.
	 *
	 * @param string $id Instance id.
	 *
	 * @return array{0: Channel_Instance, 1: Channel_Instance}|null The effective and the stored instance; null if it is not listed, or defined in code.
	 */
	private function changeable( string $id ): ?array {
		$editable = $this->form->editable( $id );
		if ( is_string( $editable ) ) {
			$this->notices->add( false, $editable );
			return null;
		}

		return array( $editable[0], $editable[2] );
	}

	/**
	 * Handle the send test form (admin-post.php), then go back to the tab.
	 *
	 * @return void
	 */
	public function handle_test_send(): void {
		$this->finish( $this->process_test_send() );
	}

	/**
	 * Handle the enable/disable form (admin-post.php), then go back to the tab.
	 *
	 * @return void
	 */
	public function handle_toggle(): void {
		$this->finish( $this->process_toggle() );
	}

	/**
	 * Handle the duplicate form (admin-post.php), then go back to the tab.
	 *
	 * @return void
	 */
	public function handle_duplicate(): void {
		$this->finish( $this->process_duplicate() );
	}

	/**
	 * Handle the delete form (admin-post.php), then go back to the tab.
	 *
	 * @return void
	 */
	public function handle_delete(): void {
		$this->finish( $this->process_delete() );
	}

	/**
	 * Answer 403 if the request was refused, else go back to the tab.
	 *
	 * @param bool $allowed What the process method returned.
	 *
	 * @return void
	 */
	private function finish( bool $allowed ): void {
		Settings_Page::finish( $allowed ? $this->form->tab_url() : null );
	}
}
