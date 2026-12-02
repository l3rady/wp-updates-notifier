# Admin screens

An add-on can add its own actions to the rows of the **Channels** tab, such as **Preview** or **View log**. This page is for API 1.1.0 and later. Check it with `sc_wpun_api_supports( '1.1.0' )`.

## Add a row action

The `sc_wpun_channel_row_actions` filter gets the actions of a row, as an array of markup keyed by a class name. Free's keys, in order, are `edit`, `sc-wpun-test`, `sc-wpun-duplicate`, `sc-wpun-toggle` and `trash`. The filter also gets the instance, its module, and a `$row` array:

- `$row['code_defined']`: the instance is defined in code. Such a row has only Send test, or nothing.
- `$row['external']`: an external source sets `enabled`. Such a row has no enable switch.

Rules for the result:

- The order of the array is the display order. You can remove or reorder free's actions.
- The key becomes the class of the item, after `sanitize_html_class()`. A key that is empty after that is dropped.
- A value that is not a string is dropped. A result that is not an array leaves free's actions.
- The markup is yours to escape. Free does not filter it.
- A row with no actions left draws no actions list.
- Instances whose module is unavailable are not run through the filter.

## Link or form

An action that only shows something can be a link. An action that changes something must be a form that posts with a security token, never a link. Build it with `sc_wpun_channel_action_form()`:

```php
sc_wpun_channel_action_form( string $action, string $instance_id, string $text, string $accessible_name ): string
```

It returns a small form that posts to `admin-post.php` with the action, the instance id and a security token for `{$action}_{$instance_id}`. Use the prefix of your own add-on for `$action`. Actions that start with `sc_wpun_` belong to the plugin, and WordPress shows a developer notice for them.

## Accessible names

The visible word repeats on every row, so give each action a name that includes the label of the channel, for example "Preview Ops mail". For a link, use `aria-label`. For a form, pass it as `$accessible_name`.

## The handler

Hook `admin_post_{action}`. Call `sc_wpun_verify_channel_action()` first. It returns the instance id when the user has the plugin's capability, an id was posted, the security token for `{$action}_{$id}` is valid and the id names a listed instance. Otherwise it returns `null`, and you decide what to do. Free answers with a 403.

To tell the user what happened, call `sc_wpun_admin_notice()`, then redirect back to the tab with `sc_wpun_settings_url( 'channels' )`.

- The message is plain text. It is escaped when shown.
- One notice is kept per user. It is shown once, on the next load of the settings screen, on any tab.
- A second call before it is shown replaces the first.
- It is not shown on another site of a network, and it is dropped after 5 minutes.

## Example

```php
add_filter(
	'sc_wpun_channel_row_actions',
	function ( $actions, $instance, $channel, $row ) {
		// A link: it only shows something, so a link is fine.
		$actions['myaddon-preview'] = sprintf(
			'<a href="%s" aria-label="%s">%s</a>',
			esc_url( add_query_arg( array( 'page' => 'myaddon-preview', 'id' => $instance->get_id() ), admin_url( 'admin.php' ) ) ),
			esc_attr( sprintf( __( 'Preview %s', 'myaddon' ), $instance->get_label() ) ),
			esc_html__( 'Preview', 'myaddon' )
		);

		// An action that changes something: a form with a security token.
		if ( ! $row['code_defined'] ) {
			$actions['myaddon-reset'] = sc_wpun_channel_action_form(
				'myaddon_reset',
				$instance->get_id(),
				__( 'Reset log', 'myaddon' ),
				sprintf( __( 'Reset the log of %s', 'myaddon' ), $instance->get_label() )
			);
		}

		return $actions;
	},
	10,
	4
);

add_action(
	'admin_post_myaddon_reset',
	function () {
		$id = sc_wpun_verify_channel_action( 'myaddon_reset' );
		if ( null === $id ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'myaddon' ), '', array( 'response' => 403 ) );
		}
		myaddon_reset_log( $id );
		sc_wpun_admin_notice( __( 'Log reset.', 'myaddon' ) );
		wp_safe_redirect( sc_wpun_settings_url( 'channels' ) );
		exit;
	}
);
```

## On a network

On a network the plugin's screens are in the network admin. Hook `admin_post_{action}` and nothing more. Free's own handlers hook only `admin_post_{action}`, and the forms post to `admin_url( 'admin-post.php' )`, which works from the network admin too. The notice is kept for the current site, and `sc_wpun_settings_url()` gives the right address on both kinds of site.
