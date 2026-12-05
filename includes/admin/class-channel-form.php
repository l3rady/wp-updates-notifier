<?php
/**
 * The forms to add and edit a channel instance.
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
use WPUN\Field_Types;
use WPUN\Network_Context;
use WPUN\Routing;
use WPUN\Settings;
use WPUN\State;

/**
 * Draws the module picker and the add and edit forms of the Channels tab, and saves the forms.
 *
 * Nothing needs JavaScript. A form that fails validation is stored for the current user, and drawn again with
 * the submitted values (a secret is never kept) and an error on each field at fault.
 *
 * @internal
 */
class Channel_Form {
	const SAVE_ACTION = 'sc_wpun_save_channel';
	const META_KEY    = 'sc_wpun_channel_form';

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
	 * Dispatcher, to know which instances are available.
	 *
	 * @var Dispatcher
	 */
	private $dispatcher;

	/**
	 * Run state, where "skip what is pending" is recorded.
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
	 * Global settings, whose notify values the routing section points out.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Where the plugin runs.
	 *
	 * @var Network_Context
	 */
	private $network_context;

	/**
	 * Constructor.
	 *
	 * @param Channel_Store        $store      Channel instance storage.
	 * @param Channel_Registry     $registry   Registered channels.
	 * @param Dispatcher           $dispatcher Dispatcher.
	 * @param State                $state      Run state.
	 * @param Notices              $notices    Notices shown after an action.
	 * @param Settings             $settings   Global settings.
	 * @param Network_Context|null $network_context Where the plugin runs.
	 */
	public function __construct( Channel_Store $store, Channel_Registry $registry, Dispatcher $dispatcher, State $state, Notices $notices, Settings $settings, ?Network_Context $network_context = null ) {
		$this->store           = $store;
		$this->registry        = $registry;
		$this->dispatcher      = $dispatcher;
		$this->state           = $state;
		$this->notices         = $notices;
		$this->settings        = $settings;
		$this->network_context = $network_context ?? new Network_Context();
	}

	/**
	 * The address of the tab.
	 *
	 * @param array<string, string> $args Extra query arguments.
	 *
	 * @return string
	 */
	public function tab_url( array $args = array() ): string {
		return add_query_arg( $args, $this->network_context->settings_url( 'channels' ) );
	}

	/**
	 * The address of the add form of a module.
	 *
	 * @param string $type Channel type.
	 *
	 * @return string
	 */
	private function new_url( string $type ): string {
		return $this->tab_url(
			array(
				'action' => 'new',
				'type'   => $type,
			)
		);
	}

	/**
	 * The address of the edit form of an instance.
	 *
	 * @param string $id Instance id.
	 *
	 * @return string
	 */
	private function edit_url( string $id ): string {
		return $this->tab_url(
			array(
				'action' => 'edit',
				'id'     => $id,
			)
		);
	}

	/**
	 * The instances that can be worked on: every stored or code-defined one whose module is registered.
	 *
	 * @return array<string, Channel_Instance>
	 */
	public function listed(): array {
		return array_filter( $this->store->all(), array( $this->dispatcher, 'is_available' ) );
	}

	/**
	 * The text for an id that is not listed.
	 *
	 * @return string
	 */
	public static function no_such_channel(): string {
		return __( 'There is no such channel.', 'wp-updates-notifier' );
	}

	/**
	 * The instance, with its module, that an edit, save, switch, duplicate or delete of an id may change.
	 *
	 * @param string $id Instance id.
	 *
	 * @return array{0: Channel_Instance, 1: Channel, 2: Channel_Instance}|string The effective instance, its module and the stored instance; else why not, as text for a notice.
	 */
	public function editable( string $id ) {
		// A listed instance has its module registered, so get() finds it; one check covers both.
		$instance = $this->listed()[ $id ] ?? null;
		$channel  = null === $instance ? null : $this->registry->get( $instance->get_type() );
		if ( null === $instance || null === $channel ) {
			return self::no_such_channel();
		}
		if ( $this->store->is_code_defined( $id ) ) {
			// translators: %s: Label of the channel.
			return sprintf( __( '%s is defined in code and cannot be changed here.', 'wp-updates-notifier' ), $instance->get_label() );
		}

		// The stored instance: the effective one has outside values, secrets included, laid over it. It is gone if another request deleted it.
		$stored = $this->store->stored_all()[ $id ] ?? null;
		if ( null === $stored ) {
			return self::no_such_channel();
		}

		return array( $instance, $channel, $stored );
	}

	/**
	 * Switch an instance on or off, or say why not. The Channels tab and the CLI share this rule.
	 *
	 * @internal
	 *
	 * @param string $id      Instance id.
	 * @param bool   $enabled Whether the instance should be on.
	 *
	 * @return Channel_Instance|string The effective instance after saving; else why it was refused, as translated text.
	 */
	public function switch_enabled( string $id, bool $enabled ) {
		$editable = $this->editable( $id );
		if ( is_string( $editable ) ) {
			return $editable;
		}
		[$instance, , $stored] = $editable;

		$source = $this->store->external_source( $id, 'enabled' );
		if ( null !== $source ) {
			// translators: 1: Label of the channel. 2: Where the value comes from, for example "constant SC_WPUN_CHANNEL_EMAIL__ENABLED".
			return sprintf( __( '%1$s cannot be switched here: set by %2$s.', 'wp-updates-notifier' ), $instance->get_label(), $source );
		}

		// From the stored instance: the effective one has outside values, secrets included, laid over it.
		$this->store->save( $stored->with_enabled( $enabled ) );

		return $this->store->get( $id ) ?? $instance;
	}

	/**
	 * The key of a form, under which a failed save is remembered.
	 *
	 * @param string $mode `new` or `edit`.
	 * @param string $key  Channel type for `new`, instance id for `edit`.
	 *
	 * @return string `new:<type>` or `edit:<id>`.
	 */
	private function form_key( string $mode, string $key ): string {
		return 'new' === $mode ? 'new:' . $key : 'edit:' . $key;
	}

	/**
	 * The action of the security token of the save form.
	 *
	 * @param string $mode `new` or `edit`.
	 * @param string $key  Channel type for `new`, instance id for `edit`.
	 *
	 * @return string
	 */
	private function token_action( string $mode, string $key ): string {
		return self::SAVE_ACTION . '_' . $mode . '_' . $key;
	}

	/**
	 * Output markup that its builder has escaped.
	 *
	 * @param string $html The markup.
	 *
	 * @return void
	 */
	private function put( string $html ): void {
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built.
	}

	/**
	 * Output the list of modules to choose from.
	 *
	 * @return void
	 */
	public function render_picker(): void {
		$channels = $this->registry->all();
		?>
		<div class="sc-wpun-module-picker">
			<h2><?php echo esc_html( self::picker_heading() ); ?></h2>
			<?php if ( array() === $channels ) : ?>
				<p><?php esc_html_e( 'No channel modules are available.', 'wp-updates-notifier' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Choose where the update notifications are to be sent.', 'wp-updates-notifier' ); ?></p>
				<ul class="sc-wpun-modules">
					<?php foreach ( $channels as $type => $channel ) : ?>
						<li data-type="<?php echo esc_attr( (string) $type ); ?>">
							<a href="<?php echo esc_url( $this->new_url( (string) $type ) ); ?>"><?php echo esc_html( $channel->get_label() ); ?></a>
							<?php if ( '' !== $channel->get_description() ) : ?>
								<span class="description"> &ndash; <?php echo esc_html( $channel->get_description() ); ?></span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<p><a class="button" href="<?php echo esc_url( $this->tab_url() ); ?>"><?php esc_html_e( 'Cancel', 'wp-updates-notifier' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * The title of the module picker.
	 *
	 * @return string
	 */
	public static function picker_heading(): string {
		return __( 'Add channel', 'wp-updates-notifier' );
	}

	/**
	 * What a new or edit form is called and whether it would show errors, for the page title.
	 *
	 * Does not use up the errors of a failed save: the form still shows them.
	 *
	 * @param string $mode `new` or `edit`.
	 * @param string $key  Channel type for `new`, instance id for `edit`.
	 *
	 * @return array{name: string, errors: bool}|null Null if no form would be drawn for it.
	 */
	public function view( string $mode, string $key ): ?array {
		if ( 'new' === $mode ) {
			$channel = $this->registry->get( $key );
			if ( null === $channel ) {
				return null;
			}

			return array(
				'name'   => $this->heading( $channel, null ),
				'errors' => $this->has_errors( $this->form_key( 'new', $key ) ),
			);
		}

		$editable = $this->editable( $key );
		if ( is_string( $editable ) ) {
			return null;
		}
		[$instance, $channel] = $editable;

		return array(
			'name'   => $this->heading( $channel, $instance ),
			'errors' => $this->has_errors( $this->form_key( 'edit', $key ) ),
		);
	}

	/**
	 * The title of a form: also its h2.
	 *
	 * @param Channel               $channel  The module.
	 * @param Channel_Instance|null $instance The instance being edited; null for a new one.
	 *
	 * @return string
	 */
	private function heading( Channel $channel, ?Channel_Instance $instance ): string {
		if ( null === $instance ) {
			// translators: %s: Name of the channel module, for example "Email".
			return sprintf( __( 'Add %s channel', 'wp-updates-notifier' ), $channel->get_label() );
		}

		// translators: %s: Label of the channel.
		return sprintf( __( 'Edit %s', 'wp-updates-notifier' ), $instance->get_label() );
	}

	/**
	 * Whether the last failed save was for this form and left errors.
	 *
	 * @param string $form `edit:<id>` or `new:<type>`.
	 *
	 * @return bool
	 */
	private function has_errors( string $form ): bool {
		$round = Form_Parts::round_trip( self::META_KEY, $form, false );

		return null !== $round && array() !== $round['errors'];
	}

	/**
	 * Output the form to add an instance of a module.
	 *
	 * @param string $type Channel type.
	 *
	 * @return string|null Why nothing was drawn: null if the form is drawn.
	 */
	public function render_new( string $type ): ?string {
		$channel = $this->registry->get( $type );
		if ( null === $channel ) {
			return __( 'There is no such channel module.', 'wp-updates-notifier' );
		}

		$settings = array();
		foreach ( $channel->get_form_fields() as $name => $schema ) {
			if ( is_array( $schema ) && array_key_exists( 'default', $schema ) ) {
				$settings[ (string) $name ] = $schema['default'];
			}
		}
		$label       = $channel->get_label();
		$provisional = new Channel_Instance( self::generate_id( $label, $type, $this->taken_ids() ), $type, $label, false, $settings, array() );

		$this->render_form( 'new', $channel, $provisional );

		return null;
	}

	/**
	 * Output the form to edit an instance.
	 *
	 * @param string $id Instance id.
	 *
	 * @return string|null Why nothing was drawn: null if the form is drawn.
	 */
	public function render_edit( string $id ): ?string {
		$editable = $this->editable( $id );
		if ( is_string( $editable ) ) {
			return $editable;
		}
		[$instance, $channel] = $editable;

		$this->render_form( 'edit', $channel, $instance );

		return null;
	}

	/**
	 * Output a form.
	 *
	 * @param string           $mode     `new` or `edit`.
	 * @param Channel          $channel  The module.
	 * @param Channel_Instance $instance The effective instance, or the provisional one of a new channel.
	 *
	 * @return void
	 */
	private function render_form( string $mode, Channel $channel, Channel_Instance $instance ): void {
		$is_new   = 'new' === $mode;
		$id       = $instance->get_id();
		$type     = $instance->get_type();
		$form_key = $this->form_key( $mode, $is_new ? $type : $id );
		$fields   = $channel->get_form_fields();
		$round    = Form_Parts::round_trip( self::META_KEY, $form_key, true );
		$errors   = null === $round ? array() : $round['errors'];

		$was_enabled = $instance->is_enabled();
		$label       = $instance->get_label();
		$enabled     = $was_enabled;
		$skip        = false;
		$routing     = Routing::normalise( $instance->get_routing() );
		$form_inst   = $instance;
		if ( null !== $round ) {
			$values   = $round['values'];
			$label    = isset( $values['label'] ) && is_string( $values['label'] ) ? $values['label'] : $label;
			$enabled  = ! empty( $values['enabled'] );
			$skip     = ! empty( $values['skip_pending'] );
			$routing  = Routing::normalise( array_merge( $routing, isset( $values['routing'] ) && is_array( $values['routing'] ) ? $values['routing'] : array() ) );
			$settings = array_merge( $instance->get_settings(), isset( $values['settings'] ) && is_array( $values['settings'] ) ? $values['settings'] : array() );

			if ( ! $is_new && null !== $this->store->external_source( $id, 'enabled' ) ) {
				$enabled = $was_enabled;
			}
			$form_inst = $instance->with_label( $label )->with_enabled( $enabled )->with_settings( $settings )->with_routing( $routing );
		}
		$settings = $form_inst->get_settings();
		$custom   = $channel->render_settings( $form_inst );
		// The panels of a new channel get a draft with no id, as there is nothing stored to show yet.
		$panel_inst = $is_new ? Channel_Instance::draft( $form_inst->get_type(), $form_inst->get_label(), $form_inst->is_enabled(), $form_inst->get_settings(), $form_inst->get_routing() ) : $form_inst;
		// A module that draws its own fields has no field ids of ours to link its errors to.
		$linkable = is_string( $custom ) ? array() : $fields;

		$heading = $this->heading( $channel, $is_new ? null : $instance );
		?>
		<div class="sc-wpun-channel-form-wrap">
			<h2><?php echo esc_html( $heading ); ?></h2>
			<?php
			Form_Parts::error_summary(
				$errors,
				fn( string $key ): string => $this->field_id( $key, $linkable ),
				__( 'The channel was not saved. Please correct the following.', 'wp-updates-notifier' )
			);
			?>
			<form class="sc-wpun-channel-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>" />
				<input type="hidden" name="mode" value="<?php echo esc_attr( $mode ); ?>" />
				<input type="hidden" name="<?php echo esc_attr( $is_new ? 'type' : 'id' ); ?>" value="<?php echo esc_attr( $is_new ? $type : $id ); ?>" />
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( $this->token_action( $mode, $is_new ? $type : $id ) ) ); ?>" />
				<?php
				/**
				 * Fires inside the add and edit form of a channel, before its first section.
				 *
				 * Output extra markup here. The plugin does not save extra inputs. On the form of a new channel
				 * the instance is a provisional, unsaved one: the id it would get from the prefilled label, the type,
				 * the label of the module, switched off, with the default settings.
				 *
				 * Example, add a note:
				 *
				 *     add_action(
				 *         'sc_wpun_before_channel_form',
				 *         function ( $instance, $channel ) {
				 *             echo '<p>' . esc_html( $channel->get_label() ) . '</p>';
				 *         },
				 *         10,
				 *         2
				 *     );
				 *
				 * `$instance` holds the resolved settings, secrets included: don't log or dump its settings.
				 *
				 * @since 2.0.0
				 *
				 * @param Channel_Instance $instance The instance being edited, or the provisional one of a new channel.
				 * @param Channel          $channel  The module of the instance.
				 */
				do_action( 'sc_wpun_before_channel_form', $form_inst, $channel );

				$this->render_general_section( $is_new, $instance, $label, $enabled, $skip, $was_enabled, $errors );
				$this->render_routing_section( $routing, $errors );
				$this->render_settings_section( $custom, $form_inst, $fields, is_string( $custom ) ? array() : $channel->get_form_field_groups(), $settings, $is_new, $errors );
				$this->render_panels( $channel, $panel_inst );

				/**
				 * Fires inside the add and edit form of a channel, after its last section and before the buttons.
				 *
				 * On the form of a new channel the instance is a provisional, unsaved one: the id it would get from the
				 * prefilled label, the type, the label of the module, switched off, with the default settings.
				 *
				 * Example, add a note:
				 *
				 *     add_action(
				 *         'sc_wpun_after_channel_form',
				 *         function ( $instance, $channel ) {
				 *             echo '<p>' . esc_html( $instance->get_id() ) . '</p>';
				 *         },
				 *         10,
				 *         2
				 *     );
				 *
				 * `$instance` holds the resolved settings, secrets included: don't log or dump its settings.
				 *
				 * @since 2.0.0
				 *
				 * @param Channel_Instance $instance The instance being edited, or the provisional one of a new channel.
				 * @param Channel          $channel  The module of the instance.
				 */
				do_action( 'sc_wpun_after_channel_form', $form_inst, $channel );
				?>
				<p class="submit">
					<button type="submit" class="button button-primary"><?php echo esc_html( $is_new ? __( 'Add channel', 'wp-updates-notifier' ) : __( 'Save channel', 'wp-updates-notifier' ) ); ?></button>
					<a class="button" href="<?php echo esc_url( $this->tab_url() ); ?>"><?php esc_html_e( 'Cancel', 'wp-updates-notifier' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * The id of the control an error key links to: the control itself, or the first input of a group of radio buttons or checkboxes.
	 *
	 * @param string                              $key    `label`, `enabled`, `routing.<name>` or `settings.<name>`.
	 * @param array<string, array<string, mixed>> $fields The fields of the module.
	 *
	 * @return string Empty for an error that names no field.
	 */
	private function field_id( string $key, array $fields ): string {
		if ( 'label' === $key ) {
			return 'sc_wpun_channel_label';
		}
		if ( 'enabled' === $key ) {
			return Form_Parts::first_control_id( Channel::enabled_field(), 'sc_wpun_channel_enabled' );
		}
		if ( 0 === strpos( $key, 'routing.' ) ) {
			$name = substr( $key, 8 );

			return Form_Parts::first_control_id( Routing::fields()[ $name ] ?? array(), 'sc_wpun_channel_routing_' . $name );
		}
		if ( 0 === strpos( $key, 'settings.' ) && isset( $fields[ substr( $key, 9 ) ] ) ) {
			$name = substr( $key, 9 );

			return Form_Parts::first_control_id( $fields[ $name ], 'sc_wpun_channel_settings_' . $name );
		}

		return '';
	}

	/**
	 * Output the id, label, enabled and skip pending rows.
	 *
	 * @param bool                 $is_new      Whether the channel is new.
	 * @param Channel_Instance     $instance    The effective or provisional instance, before the submitted values.
	 * @param string               $label       Label to show.
	 * @param bool                 $enabled     Enabled switch to show.
	 * @param bool                 $skip        Whether "skip pending" is ticked.
	 * @param bool                 $was_enabled Whether the instance is enabled now.
	 * @param array<string,string> $errors      Messages by field key.
	 *
	 * @return void
	 */
	private function render_general_section( bool $is_new, Channel_Instance $instance, string $label, bool $enabled, bool $skip, bool $was_enabled, array $errors ): void {
		$id       = $instance->get_id();
		$external = $is_new ? null : $this->store->external_source( $id, 'enabled' );
		?>
		<fieldset class="sc-wpun-form-section">
		<legend><h3><?php echo Form_Parts::icon( 'dashicons-megaphone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built. ?><?php esc_html_e( 'Channel', 'wp-updates-notifier' ); ?></h3></legend>
		<table class="form-table" role="presentation">
			<tbody>
				<?php
				if ( $is_new ) {
					$this->put( Form_Parts::row( esc_html__( 'ID', 'wp-updates-notifier' ), '', '<p class="description">' . esc_html__( 'The id is made from the label when the channel is saved and cannot be changed afterwards.', 'wp-updates-notifier' ) . '</p>' ) );
				} else {
					$this->put(
						Form_Parts::row(
							esc_html__( 'ID', 'wp-updates-notifier' ),
							'',
							'<code class="sc-wpun-channel-id">' . esc_html( $id ) . '</code><p class="description">'
							// translators: %s: Start of the names of the constants, for example "SC_WPUN_CHANNEL_EMAIL__".
							. sprintf( esc_html__( 'Constants for this channel start with %s', 'wp-updates-notifier' ), '<code>' . esc_html( 'SC_WPUN_CHANNEL_' . strtoupper( $id ) . '__' ) . '</code>' ) . '</p>'
						)
					);
				}

				$label_schema = $this->label_schema();
				$this->put( Form_Parts::row( esc_html( (string) $label_schema['label'] ), 'sc_wpun_channel_label', Form_Parts::control( $label_schema, 'label', 'sc_wpun_channel_label', $label, $errors['label'] ?? '' ), Field_Renderer::is_required( $label_schema ) ) );

				$enabled_schema = Channel::enabled_field();
				$this->put( Form_Parts::row( esc_html( (string) $enabled_schema['label'] ), '', Form_Parts::control( $enabled_schema, 'enabled', 'sc_wpun_channel_enabled', $enabled, $errors['enabled'] ?? '', $external ) ) );

				if ( null === $external && ( $is_new || ! $was_enabled ) ) {
					$this->put(
						Form_Parts::row(
							esc_html__( 'Updates already waiting', 'wp-updates-notifier' ),
							'',
							'<label for="sc_wpun_channel_skip_pending"><input type="checkbox" id="sc_wpun_channel_skip_pending" name="skip_pending" value="1" aria-describedby="sc_wpun_channel_skip_pending-description"' . checked( $skip, true, false ) . ' /> '
							. esc_html__( 'Don\'t send the updates that are already waiting', 'wp-updates-notifier' ) . '</label>'
							. '<p class="description" id="sc_wpun_channel_skip_pending-description">' . esc_html__( 'Only updates that appear after the channel is switched on are sent. Applies when the channel is saved switched on.', 'wp-updates-notifier' ) . '</p>'
						)
					);
				}
				?>
			</tbody>
		</table>
		</fieldset>
		<?php
	}

	/**
	 * Output the routing rows.
	 *
	 * @param array<mixed>         $routing Normalised routing to show.
	 * @param array<string,string> $errors  Messages by field key.
	 *
	 * @return void
	 */
	private function render_routing_section( array $routing, array $errors ): void {
		$notes = $this->global_notes();
		?>
		<fieldset class="sc-wpun-form-section">
		<legend><h3><?php echo Form_Parts::icon( 'dashicons-randomize' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built. ?><?php esc_html_e( 'Routing', 'wp-updates-notifier' ); ?></h3></legend>
		<table class="form-table" role="presentation">
			<tbody>
				<?php
				foreach ( Routing::fields() as $name => $schema ) {
					$id = 'sc_wpun_channel_routing_' . $name;
					if ( isset( $notes[ $name ] ) ) {
						$schema['description'] = trim( ( isset( $schema['description'] ) && is_string( $schema['description'] ) ? $schema['description'] : '' ) . ' ' . $notes[ $name ] );
					}
					$this->put( Form_Parts::field_row( $name, $schema, $id, Form_Parts::control( $schema, 'routing[' . $name . ']', $id, $routing[ $name ] ?? '', $errors[ 'routing.' . $name ] ?? '' ) ) );
				}
				?>
			</tbody>
		</table>
		</fieldset>
		<?php
	}

	/**
	 * Notes on what the global notify settings already limit, by routing field.
	 *
	 * @return array<string, string> Text by `scope` and `core`; a field with nothing to say is missing.
	 */
	private function global_notes(): array {
		$settings = $this->settings->get();
		$scope    = array();
		$notes    = array();

		if ( 'none' === $settings['notify_plugins'] ) {
			$scope[] = __( 'On the General tab, plugins are not checked.', 'wp-updates-notifier' );
		} elseif ( 'active' === $settings['notify_plugins'] ) {
			// translators: "All" and "Only active ones" are routing choices on this form: use the same translations as for those choices.
			$scope[] = __( 'On the General tab, only active plugins are checked, so "All" here acts like "Only active ones" for plugins.', 'wp-updates-notifier' );
		}
		if ( 'none' === $settings['notify_themes'] ) {
			$scope[] = __( 'On the General tab, themes are not checked.', 'wp-updates-notifier' );
		} elseif ( 'active' === $settings['notify_themes'] ) {
			// translators: "All" and "Only active ones" are routing choices on this form: use the same translations as for those choices.
			$scope[] = __( 'On the General tab, only active themes are checked, so "All" here acts like "Only active ones" for themes.', 'wp-updates-notifier' );
		}
		if ( array() !== $scope ) {
			$notes['scope'] = implode( ' ', $scope );
		}

		if ( 'none' === $settings['notify_core'] ) {
			$notes['core'] = __( 'On the General tab, WordPress updates are not checked.', 'wp-updates-notifier' );
		} elseif ( 'major' === $settings['notify_core'] ) {
			$notes['core'] = __( 'On the General tab, only major releases are checked.', 'wp-updates-notifier' );
		}

		return $notes;
	}

	/**
	 * Output the settings of the module: its own markup, or a row for each of its fields.
	 *
	 * @param string|null                         $custom   What the module's render_settings() returned.
	 * @param Channel_Instance                    $form_inst The instance with the submitted values.
	 * @param array<string, array<string, mixed>> $fields   The fields of the module.
	 * @param array<string, array<string, mixed>> $groups   The field groups of the module.
	 * @param array<string, mixed>                $settings Values to show.
	 * @param bool                                $is_new   Whether the channel is new.
	 * @param array<string,string>                $errors   Messages by field key.
	 *
	 * @return void
	 */
	private function render_settings_section( ?string $custom, Channel_Instance $form_inst, array $fields, array $groups, array $settings, bool $is_new, array $errors ): void {
		if ( is_string( $custom ) ) {
			?>
			<fieldset class="sc-wpun-form-section">
			<legend><h3><?php echo Form_Parts::icon( 'dashicons-admin-settings' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is built. ?><?php esc_html_e( 'Settings', 'wp-updates-notifier' ); ?></h3></legend>
			<div class="sc-wpun-custom-settings">
				<?php echo $custom; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup of the channel module. ?>
			</div>
			</fieldset>
			<?php
			return;
		}
		$buckets = array();
		foreach ( $fields as $name => $schema ) {
			$name = (string) $name;
			if ( ! is_array( $schema ) ) {
				continue;
			}
			if ( null === Field_Types::get( $schema['type'] ?? null ) ) {
				Field_Types::unknown( $schema['type'] ?? null );
				continue;
			}

			$group = '';
			if ( isset( $schema['group'] ) ) {
				if ( is_string( $schema['group'] ) && isset( $groups[ $schema['group'] ] ) ) {
					$group = $schema['group'];
				} else {
					Field_Types::unknown_group( $schema['group'] );
				}
			}

			$id       = 'sc_wpun_channel_settings_' . $name;
			$external = $is_new ? null : $this->store->external_source( $form_inst->get_id(), $name );
			$value    = array_key_exists( $name, $settings ) ? $settings[ $name ] : ( $schema['default'] ?? '' );
			$applies  = Form_Parts::applies_note( $name, $schema, $fields );

			$buckets[ $group ][ $name ] = Form_Parts::field_row( $name, $schema, $id, Form_Parts::control( $schema, 'settings[' . $name . ']', $id, $value, $errors[ 'settings.' . $name ] ?? '', $external, $applies ) );
		}

		// Fields without a group first, under "Settings"; then each group that has fields, in the order declared, as a section of its own.
		if ( array() !== ( $buckets[''] ?? array() ) ) {
			$this->put( '<fieldset class="sc-wpun-form-section"><legend><h3>' . Form_Parts::icon( 'dashicons-admin-settings' ) . esc_html__( 'Settings', 'wp-updates-notifier' ) . '</h3></legend>' );
			$this->put( Form_Parts::table( $buckets[''] ) );
			$this->put( '</fieldset>' );
		}
		$error_names = array();
		foreach ( array_keys( $errors ) as $key ) {
			if ( 0 === strpos( (string) $key, 'settings.' ) ) {
				$error_names[] = substr( (string) $key, strlen( 'settings.' ) );
			}
		}
		$this->put( Form_Parts::field_group_frames( 'sc_wpun_channel_group_', $groups, $buckets, $error_names ) );
	}

	/**
	 * Output the panels of a module: read-only boxes drawn after the field groups, like them.
	 *
	 * @param Channel          $channel The module.
	 * @param Channel_Instance $panel_inst The instance for the panels: the stored one, or a draft with no id on the form of a new channel.
	 *
	 * @return void
	 */
	private function render_panels( Channel $channel, Channel_Instance $panel_inst ): void {
		foreach ( $channel->get_form_panels_filtered( $panel_inst ) as $panel_id => $panel ) {
			$dom_id    = 'sc_wpun_channel_panel_' . preg_replace( '/[^A-Za-z0-9_-]/', '_', (string) $panel_id );
			$collapsed = $panel['collapsed'];

			$this->put( Form_Parts::frame_open( $dom_id, $panel['label'], $panel['description'], $collapsed, false, true, $panel['icon'] ) );
			echo '<div class="sc-wpun-form-panel-content">' . $panel['content'] . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup of the channel module, escaped by it like a custom field.
			$this->put( Form_Parts::frame_close( $collapsed ) );
		}
	}

	/**
	 * The schema of the label of an instance.
	 *
	 * @return array<string, mixed>
	 */
	private function label_schema(): array {
		return array(
			'type'     => 'text',
			'label'    => __( 'Label', 'wp-updates-notifier' ),
			'required' => true,
		);
	}

	/**
	 * The fields of the head of the form: the label, and the enabled switch unless it is supplied from outside the database.
	 *
	 * @param bool $with_enabled Whether the switch can be posted.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function head_fields( bool $with_enabled ): array {
		$head = array( 'label' => $this->label_schema() );
		if ( $with_enabled ) {
			$head['enabled'] = Channel::enabled_field();
		}

		return $head;
	}

	/**
	 * The ids no new instance may take: every stored or code-defined one, and `new`, which is the word of the add route.
	 *
	 * @internal
	 *
	 * @return string[]
	 */
	public function taken_ids(): array {
		return array_map( 'strval', array_merge( array_keys( $this->store->stored_all() ), array_keys( $this->store->all() ), array( 'new' ) ) );
	}

	/**
	 * An id made from a label: lower case words joined with single underscores.
	 *
	 * @param string $text Label or type.
	 *
	 * @return string May be empty or not a valid id (a label without Latin letters or digits).
	 */
	private static function slug( string $text ): string {
		$text = (string) preg_replace( '/\s+/', '-', strtolower( $text ) );
		$text = str_replace( '-', '_', sanitize_key( $text ) );

		return trim( (string) preg_replace( '/_+/', '_', $text ), '_' );
	}

	/**
	 * The id of a new instance, from its label and not taken by another.
	 *
	 * @internal
	 *
	 * @param string   $label Label.
	 * @param string   $type  Channel type, used when the label gives no id.
	 * @param string[] $taken Ids that are taken.
	 *
	 * @return string `ops_team` for "Ops Team!", then `ops_team_2` and so on.
	 */
	public static function generate_id( string $label, string $type, array $taken ): string {
		$base = self::slug( $label );
		if ( 1 !== preg_match( Channel_Instance::ID_PATTERN, $base ) ) {
			$base = self::slug( $type );
		}
		if ( 1 !== preg_match( Channel_Instance::ID_PATTERN, $base ) ) {
			$base = 'channel';
		}

		$id = $base;
		$n  = 2;
		while ( in_array( $id, $taken, true ) ) {
			$id = $base . '_' . $n;
			++$n;
		}

		return $id;
	}

	/**
	 * Check a submitted form and save the channel, or remember what was wrong.
	 *
	 * @return string|null The address to go to; null if the user may not do this or the nonce is not valid.
	 */
	public function process_save(): ?string {
		if ( ! current_user_can( Settings_Page::capability() ) ) {
			return null;
		}

		$mode = Form_Parts::posted_key( 'mode' );
		if ( 'new' !== $mode && 'edit' !== $mode ) {
			return null;
		}
		$key = Form_Parts::posted_key( 'new' === $mode ? 'type' : 'id' );
		if ( ! Settings_Page::posted_token_valid( $this->token_action( $mode, $key ) ) ) {
			return null;
		}

		$stored    = null;
		$effective = null;
		if ( 'new' === $mode ) {
			$channel = $this->registry->get( $key );
			if ( null === $channel ) {
				$this->notices->add( false, __( 'There is no such channel module.', 'wp-updates-notifier' ) );
				return $this->tab_url();
			}
		} else {
			$editable = $this->editable( $key );
			if ( is_string( $editable ) ) {
				$this->notices->add( false, $editable );
				return $this->tab_url();
			}
			[$effective, $channel, $stored] = $editable;
		}

		$fields          = $channel->get_form_fields();
		$errors          = array();
		$posted_settings = Form_Parts::posted_list( 'settings' );

		// Label and enabled, each checked on its own, as a check stops at its first error: a missing enabled is off; one supplied from outside the database wins.
		$external_enabled = null !== $effective && null !== $this->store->external_source( $key, 'enabled' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked above; the field types clean them.
		$posted_head = array(
			'label'   => isset( $_POST['label'] ) ? wp_unslash( $_POST['label'] ) : '',
			'enabled' => isset( $_POST['enabled'] ) ? wp_unslash( $_POST['enabled'] ) : '0',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$head = array();
		foreach ( $this->head_fields( ! $external_enabled ) as $name => $schema ) {
			$checked       = Field_Types::validate( array( $name => $schema ), array( $name => $posted_head[ $name ] ), array() );
			$head[ $name ] = is_array( $checked ) ? ( $checked[ $name ] ?? null ) : null;
			Form_Parts::collect_errors( $errors, $checked, '', array( $name => $schema ) );
		}
		$posted_label = $posted_head['label'];
		$label        = isset( $head['label'] ) && is_string( $head['label'] ) ? $head['label'] : '';
		$enabled      = null !== $effective && $external_enabled ? $effective->is_enabled() : true === ( $head['enabled'] ?? false );

		// Routing: unknown keys of the stored routing are kept.
		$posted_routing = Form_Parts::posted_list( 'routing' );
		$checked        = Field_Types::validate( Routing::fields(), $posted_routing, array() );
		$routing        = array_merge( null === $stored ? array() : $stored->get_routing(), is_array( $checked ) ? $checked : array() );
		Form_Parts::collect_errors( $errors, $checked, 'routing', Routing::fields() );

		// Settings: a value from outside the database is not submitted, so the channel is given the one in effect.
		$stored_settings = null === $stored ? array() : $stored->get_settings();
		$for_validation  = $posted_settings;
		if ( null !== $effective ) {
			foreach ( array_keys( $fields ) as $name ) {
				$name = (string) $name;
				if ( null !== $this->store->external_source( $key, $name ) ) {
					$for_validation[ $name ] = $effective->get_setting( $name );
				}
			}
		}
		$clean = $channel->validate_settings( $for_validation, $stored_settings );
		if ( $clean instanceof \WP_Error ) {
			Form_Parts::collect_errors( $errors, $clean, 'settings', $fields );
			$clean = array();
		} elseif ( ! is_array( $clean ) ) {
			$errors[''] ??= __( 'The settings are not valid.', 'wp-updates-notifier' );
			$clean        = array();
		}

		if ( array() !== $errors ) {
			Form_Parts::remember(
				self::META_KEY,
				$this->form_key( $mode, $key ),
				array(
					'label'        => is_string( $posted_label ) ? $posted_label : '',
					'enabled'      => $enabled,
					'skip_pending' => ! empty( $_POST['skip_pending'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
					'routing'      => $posted_routing,
					'settings'     => Form_Parts::without_secrets( $posted_settings, $fields ),
				),
				$errors
			);

			return 'new' === $mode ? $this->new_url( $key ) : $this->edit_url( $key );
		}

		$settings = array_merge( $stored_settings, $clean );
		if ( null === $stored ) {
			$id       = self::generate_id( $label, $key, $this->taken_ids() );
			$instance = new Channel_Instance( $id, $key, $label, $enabled, $settings, $routing );
		} else {
			$id       = $key;
			$instance = $stored->with_label( $label )->with_enabled( $enabled )->with_settings( $settings )->with_routing( $routing );
		}

		$was_enabled = null !== $effective && $effective->is_enabled();
		$this->store->save( $instance );

		$saved = $this->store->get( $id );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
		if ( ! empty( $_POST['skip_pending'] ) && ! $was_enabled && null !== $saved && $saved->is_enabled() && null === $this->store->external_source( $id, 'enabled' ) ) {
			$this->state->skip_pending( $id );
		}

		$this->notices->add(
			true,
			null === $stored
				// translators: %s: Label of the channel.
				? sprintf( __( '%s added.', 'wp-updates-notifier' ), $label )
				// translators: %s: Label of the channel.
				: sprintf( __( '%s saved.', 'wp-updates-notifier' ), $label )
		);

		return $this->tab_url();
	}

	/**
	 * Handle the add and edit form (admin-post.php), then go to the next page.
	 *
	 * @return void
	 */
	public function handle_save(): void {
		Settings_Page::finish( $this->process_save() );
	}
}
