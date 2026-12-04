# Threat model for 2.0.0

What WP Updates Notifier trusts, where untrusted data crosses into it, what stops each threat, and the test or tool that
proves the control holds. The security audit for 2.0.0 (#228) checks the code against this document, and the
AI-assisted review (#230) reads it as context. When a change adds an entry point, a source of data or an outbound
channel, update this document in the same pull request.

Threats are grouped by [STRIDE](https://learn.microsoft.com/en-us/azure/security/develop/threat-modeling-tool-threats):
**S**poofing, **T**ampering, **R**epudiation, **I**nformation disclosure, **D**enial of service and
**E**levation of privilege. Tests are in `tests/wp/`. Tools are `make` targets, and CI runs each of them on every pull
request (`.github/workflows/`). The security tests are in `tests/wp/security/` (#220), and the OWASP ZAP scan is `make dast` (#222).

## Scope and assumptions

- **WordPress core is trusted.** That covers login, sessions, `current_user_can()`, security tokens (`wp_verify_nonce()`), `options.php`,
  `wp_mail()`/PHPMailer, the HTTP API's `wp_safe_remote_*` checks and the cron runner. A flaw in core is out of scope.
- **Administrators are trusted** with what an administrator can already do in WordPress. Here that means anyone with the
  settings capability: `manage_options` by default, or whatever the `sc_wpun_capability` filter returns. On multisite
  the default is `manage_network_options`, so only super admins hold it, as core keeps update information for super
  admins. A site administrator is not trusted with the settings unless the filter says so.
- **Code that runs in the same PHP process is trusted.** That covers other plugins, the theme, add-on channel modules,
  `wp-config.php` and anything hooked into the plugin's filters. Such code can already do anything the plugin can, so the
  public API does not try to sandbox it. What the plugin owes add-ons is a safe API when it is used as documented: secrets
  stay redacted, values are validated, and one broken module can't stop the others. See
  [Public hook and add-on API](#6-public-hook-and-add-on-api).
- **Untrusted:** every other user role, anyone not logged in, request parameters, plugin and theme headers written by
  third parties, data from api.wordpress.org, and responses from the services a channel sends to.

## Data flow

```mermaid
flowchart LR
    subgraph untrusted["Untrusted"]
        anon["Visitors and users without the capability"]
        hdr["Plugin and theme headers"]
        wporg["api.wordpress.org"]
        svc["Services that channels send to"]
    end
    subgraph admin["Administrators (settings capability)"]
        browser["Browser: settings screen"]
    end
    subgraph process["WordPress PHP process (trusted code)"]
        cfg["wp-config.php constants, env vars, add-on sources, sc_wpun_config_value"]
        addon["Add-on modules and hook callbacks"]
        handlers["admin-post handlers and options.php save"]
        checker["Update_Checker (cron or on demand)"]
        renderer["Notification_Renderer: HTML, plain text, Markdown"]
        dispatcher["Dispatcher and channel modules"]
        db[("Options: sc_wpun_settings, sc_wpun_channels, sc_wpun_state")]
    end
    mail["Mail (wp_mail)"]

    anon -- "admin-post.php, options.php" --> handlers
    browser -- "POST + security token" --> handlers
    handlers --> db
    hdr -- "get_plugins(), wp_get_themes()" --> checker
    wporg -- "update_* site transients" --> checker
    db --> checker
    cfg --> checker
    checker --> renderer --> dispatcher
    addon --> dispatcher
    dispatcher -- "wp_mail()" --> mail
    dispatcher -- "wp_safe_remote_*" --> svc
    svc -- "status, Retry-After" --> dispatcher
    dispatcher --> db
    db -- "settings screen, Site Health" --> browser
```

The trust boundaries are:

- the HTTP request into `admin-post.php` and `options.php`;
- third-party data read from headers and transients;
- outbound requests and the responses that come back;
- the settings screen, where stored data is rendered.

## Assets

| Asset | Where it lives | Why it matters |
| --- | --- | --- |
| Channel secrets (webhook URLs, tokens) | `sc_wpun_channels`, or constants and env vars | They let someone post into the site owner's chat or services. |
| Recipient lists, From and Reply-To | `sc_wpun_channels` | Changing them redirects or spoofs the site's mail. |
| Settings and schedule | `sc_wpun_settings`, cron event `sc_wpun_update_check` | Silencing them hides the updates a site needs. |
| Delivery state | `sc_wpun_state` | It holds what was already notified, `last_result`, `retry_at` and `last_reminder`. |
| The site's update inventory | Sent in notifications | It shows which outdated, possibly vulnerable, plugins a site runs. |
| The release zip | GitHub release, WordPress.org SVN | A tampered build reaches every site that updates. |

## Entry points

### 1. admin-post handlers

All are registered in `Plugin::register_admin_hooks()` (`includes/class-plugin.php`). There are no `admin_post_nopriv_*`, `wp_ajax_*` or REST routes.

| Action | Handler | Token action | Method |
| --- | --- | --- | --- |
| `sc_wpun_send_test` | `Channels_Tab::handle_test_send` | `sc_wpun_send_test_<id>` | POST |
| `sc_wpun_channel_toggle` | `Channels_Tab::handle_toggle` | `sc_wpun_channel_toggle_<id>` | POST |
| `sc_wpun_channel_duplicate` | `Channels_Tab::handle_duplicate` | `sc_wpun_channel_duplicate_<id>` | POST |
| `sc_wpun_channel_delete` | `Channels_Tab::handle_delete` | `sc_wpun_channel_delete_<id>` | POST |
| `sc_wpun_check_now` | `Check_Now::handle` | `sc_wpun_check_now` | POST |
| `sc_wpun_save_channel` | `Channel_Form::handle_save` | `sc_wpun_save_channel_<new\|edit>_<type\|id>` | POST |
| `sc_wpun_mute` | `Plugins_Screen_Mutes::handle_mute` | `sc_wpun_mute_plugin_<file>` | GET |
| `sc_wpun_unmute` | `Plugins_Screen_Mutes::handle_unmute` | `sc_wpun_unmute_plugin_<file>` | GET |
| `sc_wpun_skip` | `Plugins_Screen_Mutes::handle_skip` | `sc_wpun_skip_plugin_<file>_<version>` | GET |
| `sc_wpun_snooze` | `Plugins_Screen_Mutes::handle_snooze` | `sc_wpun_snooze_plugin_<file>_<seconds>` | GET |
| `sc_wpun_muted_add` | `Muted_Tab::handle_add` | `sc_wpun_muted_add` | POST |
| `sc_wpun_muted_remove` | `Muted_Tab::handle_remove` | `sc_wpun_muted_remove_<type>_<key>` | POST |

**Trust boundary:** any HTTP client can reach `admin-post.php`. Unauthenticated requests fire only `admin_post_nopriv_*`,
and the plugin registers none. The Semgrep rule `wpun-no-nopriv-hooks` (`make sast`, #216) fails the build if one is added.

| STRIDE | Threat | Control | Proof |
| --- | --- | --- | --- |
| E | A user without the capability changes channels, sends messages or runs the check. | Each handler checks `current_user_can( Settings_Page::capability() )` first, and refuses with a 403 and no change. | `test-channels-tab.php` (`test_nonce_and_capability_are_enforced_for_every_action`), `test-channel-form.php` (`test_nonce_and_capability_are_required`, `test_refusals_change_nothing`, `test_the_handler_answers_403_when_refused`), `test-check-now.php` (`test_a_refused_request_runs_nothing`), `test-test-send.php`, `test-mute-plugins-screen.php`, `test-muted-tab.php`. `security/test-capability-matrix.php` (#220): discovers every `admin_post_*`/`wp_ajax_*`/`network_admin_edit_*` hook the plugin registers (the network settings screen saves through the same `admin_post_*` handler as a single site), fails on one without a request builder, and sends each one ten refused requests (eleven on multisite): logged out, subscriber, editor, administrator without `manage_options`, on multisite a site administrator who is not a super admin, and administrator with no, empty, other-action, other-channel or other-user token, or the fields in the wrong method. Each must die with 403 and change nothing (options, user meta, mail, HTTP), with a positive control. The unauthenticated ZAP pass (`make dast`, #222). |
| S/T | CSRF: another site makes an administrator's browser post the action. | A security token per action. Row actions and the form bind it to the channel id (and the mode and type), so a token for one channel can't act on another. | The tests above. `security/test-capability-matrix.php` (#220) covers the wrong-action, other-channel and other-user tokens for every hook. |
| T | Tampered `id`, `mode` or `type` reaches the store. | `sanitize_key( wp_unslash() )` and `is_string` checks. Unknown ids and types are refused, and code-defined and externally set instances have no row actions. | `test-channels-tab.php`, `test-channel-form.php`. |
| T | Open redirect after the action. | Redirects use `wp_safe_redirect()` to the settings page. | WPCS `WordPress.Security.SafeRedirect` (`make lint`). #222 checks the redirect targets. |
| R | An administrator denies changing a channel. | Not addressed. WordPress has no audit log, and the plugin doesn't add one. Accepted for 2.0.0. | n/a |
| D | Repeated Check now or test sends flood a mail service. | Capability and security token limit this to administrators, who are trusted. | As above. |

The mute, unmute, skip and snooze actions on the Plugins screen are state-changing GET links, the one exception to the POST
rule. The plugin rows sit inside core's bulk-action form, and forms cannot be nested, so the links are like core's own
Activate and Deactivate links. A link carries a security token for the action and the plugin, and the skip link also
for the version it skips, so a token made for one plugin or version cannot act on another. The snooze link has the
length in seconds in its token, and the handler accepts only a length that the `sc_wpun_snooze_durations` filter lists
(never arbitrary seconds); it needs the same capability as mute. The handlers read `$_GET`
only (fields sent by POST are refused), accept the `plugin` type only, and act only on installed plugins. They need
the mute capability (`sc_wpun_mute_capability`, which defaults to the settings capability). The Plugins screen bulk
actions run through core's own bulk form, which checks its security token, and the handler checks the mute
capability. The Muted tab forms are POST and need both the settings capability and the mute capability. A mutation
is repeatable and reversible (unmute), and a mute only holds back this plugin's notifications. Redirects go back to
the referrer only if `wp_get_referer()` accepts it (same site), else to the Plugins screen.

### 2. The settings screen

Every tab with settings, General and the tabs of add-on settings groups, has one form that posts to `admin-post.php`
(`sc_wpun_save_settings`, `Settings_Page::process_save()`), in a site and in the network admin. It checks the capability,
a security token made for the tab, and network-activated, that the request is on the main site. Each settings group is
saved only by a user who also has the group's own capability; what others post for it is ignored. Everything on the tab
is validated before anything is written, and nothing is written when anything fails. `register_setting` with
`sc_wpun_settings_validate` still guards every write of the option, and `option_page_capability_sc_wpun_settings`
keeps `options.php` on the same capability. The Channels tab and the channel form use the
handlers above. Field types are in `includes/class-field-types.php`, `class-boolean-field.php` and
`class-enum-field.php`. They render through `includes/admin/class-field-renderer.php`.

**Trust boundary:** administrator input in, and stored, external and add-on data rendered back out.

| STRIDE | Threat | Control | Proof |
| --- | --- | --- | --- |
| E | Someone without the capability opens the page. | `Settings_Page::settings_page()` refuses with a 403. The save handler checks the filtered capability and the main site, and a group's own capability. | `test-settings-screen.php` (`test_the_page_refuses_users_without_the_capability`). |
| T | Invalid or hostile values are stored. | Each field type sanitises and validates. Text uses `sanitize_text_field`. URLs need an `http` or `https` scheme and pass `esc_url_raw`. Email lists go through `sanitize_email` and `is_email`. Numbers are bounded, enums are allowlisted, and only declared fields are kept. Unknown notify keys and frequencies are refused. | `test-field-types.php`, `test-settings-validation.php`, `test-boolean-field.php`, `test-enum-field.php`, `test-field-showcase.php`. `security/test-settings-input.php` (#220): hostile payloads through every field type, for the email schema and an add-on schema, and `javascript:`, `data:` and `file:` URLs. ZAP fuzzes the field showcase (`make dast`, #222). |
| I | Stored XSS through a field value, an error message or a channel's last result. | Late escaping (`esc_html`, `esc_attr`, `esc_url`) in the renderer and tabs, checked by WPCS's `WordPress.Security.EscapeOutput`. Psalm follows options and transients to `echo`. | `test-settings-markup.php`, `test-channel-form.php` (`test_an_error_without_a_field_is_plain_text`), `make lint`, `make taint` (#218). `security/test-stored-xss.php` (#220): payloads in every tab and form, the reflected `tab`, `action`, `id` and `type` parameters, and the channel list with its last result. |
| I | A secret is shown on the page. | Secret fields are never rendered: the renderer only learns whether a value is saved (`'1'`/`''`). An empty input keeps the stored value, and `<name>__clear` removes it. `secret => true` works on any type. Values set in code show as read-only and are never echoed unless the schema opts in with `show_external`, which email uses for its non-secret fields only. This holds for every type except `number`, `boolean` and `enum`, so a custom field type is not given an outside value by default (#325). | `test-field-types.php` (`test_render_secret_never_outputs_value`, `test_secret_keep_and_clear`, `test_secret_flag_on_other_types`), `test-channel-form.php` (`test_secrets_are_never_output_and_can_be_kept_or_cleared`, `test_secrets_are_not_kept_for_the_error_round_trip`), `test-channels-tab.php` (`test_duplicate_does_not_store_external_secrets`). `security/test-secrets.php` (#220): a secret set through the form, a constant and an env var never shows, apart from the placeholder or its source. |
| E | An add-on schema renders unescaped markup. | Add-on code is trusted (see Scope). Its custom `render` callbacks are its own responsibility. | `docs/developers/writing-a-module.md`. |

### 3. Update data

Plugin and theme names, versions, authors and URLs come from third-party headers (`get_plugins()`, `wp_get_themes()`)
and from api.wordpress.org through the `update_core`, `update_plugins` and `update_themes` site transients
(`includes/class-update-checker.php`). They become `Notification_Item` values and are rendered as HTML email, plain
text or Markdown (`includes/class-notification-renderer.php`), as well as in the update nag and Site Health.

**Trust boundary:** third-party strings in, and markup out.

| STRIDE | Threat | Control | Proof |
| --- | --- | --- | --- |
| T/I | A plugin name such as `<script>…` or `"><img onerror=…>` runs in HTML mail or an admin page. | `Notification_Item` collapses control characters so each value is a single line. The HTML renderer escapes every value with `esc_html` or `esc_url`. Markdown escapes its special characters and links only explicit `http(s)` URLs, and plain text lists only those too (#325). Plain text is not HTML, and it is sent as `text/plain`. The update check reads plugin and theme files only for plugins and themes that are installed, so a key such as `../../wp-config.php` in a transient or a filter is never opened (#325). The General tab escapes the titles it gives the Settings API (#325). | `test-notification.php` (`test_html_escapes_values`, `test_markdown_escapes_special_characters`, `test_markdown_drops_unsafe_link_targets`, `test_plain_text_is_not_escaped`), `test-message-snapshot.php`, `make taint` (sources `get_plugins`, `get_plugin_data`, `wp_get_themes`, `get_site_transient`). `security/test-stored-xss.php` (#220): the payloads through a mocked update check into the HTML and plain-text mail (no live markup, no double encoding), the nag, the channel list, Site Health and every tab. `security/test-hardening-*.php` (#325): the escaped titles, the installed-only reads and the plain-text links. |
| T | A `javascript:` link in a header reaches a notification. | `esc_url` in HTML, and the `http(s)`-only rule in Markdown. | `test-notification.php`. `security/test-stored-xss.php` (#220). |
| D | Huge or many items blow a channel's size limit. | Renderer limits truncate and summarise. | `test-renderer-limits.php`. |
| I | The update inventory leaks to someone who shouldn't see it. | It goes only to recipients and channels an administrator set up. The `hide_updates` setting removes the nag for users who can't `update_core`. | `test-update-nag.php`, `test-routing.php`. |

Two things the security tests found are out of scope or accepted:

- WordPress core's own update nag prints the `update_core` version without escaping. That is core's output, not the
  plugin's, and the plugin adds nothing to the nag.
- A right-to-left override (U+202E) in a plugin name survives into the mail and the admin. It can make a name display
  misleadingly, but it can't inject markup. Accepted.

### 4. Configuration sources

Any setting or channel field can come from a `wp-config.php` constant (`SC_WPUN_SETTING_<NAME>`,
`SC_WPUN_CHANNEL_<ID>__<FIELD>`) or from an environment variable. Environment variables are off unless
`SC_WPUN_LOAD_FROM_ENV` or the `sc_wpun_load_from_env` filter turns them on. Add-ons can register sources with
`sc_wpun_config_sources`, and the `sc_wpun_config_value` filter has the last word (`includes/class-config.php`).

**Trust boundary:** none to the outside. All of these are server-side and trusted. The risks are values that are
malformed or leak.

| STRIDE | Threat | Control | Proof |
| --- | --- | --- | --- |
| T | A malformed value breaks a channel or bypasses validation. | Every value is cast to the field's type and validated like form input. A rejected value is not used anywhere and is listed, without the value, in Site Health. A throwing or junk source is skipped. | `test-config.php` (`test_precedence_for_a_setting`, `test_a_throwing_source_is_skipped`, `test_a_junk_source_is_dropped`), `test-config-channels.php` (`test_a_rejected_value_is_not_used_anywhere`). |
| I | A secret from wp-config or the environment shows up in a page, a log, Site Health or debug output. | `Config_Value` hides secret values in debug output and string casts. `Channel_Instance::__debugInfo` and `__serialize` redact. Reports name only the source, never the value. External values are read-only on the form. | `test-config-channels.php` (`test_a_secret_never_leaks`, `test_a_valid_secret_is_used_and_not_logged`), `test-config.php` (`test_external_settings_render_read_only`). `security/test-secrets.php` (#220): Site Health debug data, `_doing_it_wrong` messages, notices, the debug log and `print_r`/`var_dump` of an instance. `security/test-hardening-instance-serialize.php` (#325): `serialize()` redacts too; `var_export()` and Reflection still bypass it. The plugin's section of the Site Health site info (#80), which people paste into public forums, shows a secret field only as set or not set, a configuration problem only by key and source, and replaces every email address, in values, labels and delivery messages: `test-site-health.php` (`test_debug_info_never_shows_a_secret`, `test_debug_info_masks_email_addresses`, `test_debug_info_shows_sources_and_config_problems`), `test-extension-api.php` (`test_debug_info_lists_the_add_on_instances_without_their_secret`). |
| E | An add-on uses the source API to override another plugin's values. | Add-ons are trusted (see Scope). The order of precedence is documented and fixed. | `docs/developers/configuration-sources.md`. |

### 5. Outbound requests

Email sends with `wp_mail()`. The built-in webhook channel (`modules/webhook/`, #99), the built-in Slack channel (`modules/slack/`, #442) and HTTP channels from add-ons send
with `wp_safe_remote_post()`. The example add-on (`examples/wpun-example-channel/`) shows the expected pattern: `wp_safe_remote_post()`, a timeout, and
`Delivery_Result` failures that leave out the address. `Retry-After` from a response is parsed by
`Delivery_Result::retry_after_from_response()`. It is capped at 7 days (`State::MAX_RETRY_AFTER`), and it defers only
that instance.

| STRIDE | Threat | Control | Proof |
| --- | --- | --- | --- |
| I/E | SSRF: a channel URL points at `127.0.0.1`, `169.254.169.254` or the LAN. | `wp_safe_remote_*` refuses private and loopback hosts unless the site allows them with core's `http_request_host_is_external` filter. URL fields accept only `http(s)`. The Semgrep rule `wpun-outbound-http-safe-only` refuses `wp_remote_*` and other HTTP clients in the plugin and the example. Psalm treats `wp_safe_remote_*` URLs as SSRF sinks. | `make sast` (#216), `make taint` (one baselined, reviewed finding in the example add-on), `test-example-channel.php`. `security/test-outbound-requests.php` (#220): every request of the example add-on carries `reject_unsafe_urls`. Loopback, link-local (metadata), private and IPv6 loopback addresses are refused, and only a host the site allows passes. The email module makes no HTTP request. |
| D | A service answers `Retry-After: 99999999` or garbage and silences the channel for good. | The header is parsed strictly, the wait is capped at a week, and the cap is per instance. | `test-retry-after.php`. |
| I | An error message or `last_result` leaks the webhook URL. | The example's failures leave out the address, and the [module guide](../developers/writing-a-module.md#secrets) tells add-ons never to put a secret in a result, notice or log, nor to pass on the HTTP API's error messages as they are. | `test-example-channel.php` (`test_a_wp_error_is_a_failure_without_the_address`). `security/test-secrets.php` (#220) checks `last_result` and the delivery state. |
| T | Mail header injection through the From name, the subject, the recipients or the payload filters. | Recipients and header lines with CR or LF are dropped after the payload filters (`Email_Channel::checked_payload`). The subject is built from `sanitize_text_field` values, and PHPMailer encodes it. From and Reply-To are validated email settings. | `test-hooks.php` (header lines with line breaks are dropped), `test-email-channel.php`. #228 re-checks this by hand. |

The outbound webhook (#99) has three secrets: the **address** (it often holds a token), the **signing secret** and the
**extra headers** (usually credentials such as `Authorization: Bearer ...`). All three are `secret` fields. The
signature follows Standard Webhooks ([ADR 0027](../decisions/0027-webhook-signing-follows-standard-webhooks.md)).

| STRIDE | Threat | Control | Proof |
| --- | --- | --- | --- |
| I/E | The webhook address is used to reach an internal service (SSRF), or to send a token in clear text. | `wp_safe_remote_post()` refuses private and loopback hosts and ports other than 80, 443 and 8080, except for the site's own host. It resolves the host before the request, so DNS rebinding between the check and the request is not covered. The address field is `https_only`, so `http://` is refused unless site code turns that off with `sc_wpun_channel_fields`. Redirects are off (`redirection => 0`), so a redirect cannot lead the request, with its signed body, to another host. | `test-webhook-channel.php` (`test_the_address_is_https_only_and_required`, `test_a_redirect_is_a_failure`). |
| I | The address, the signing secret or a header value appears in a message, notice, log, Site Health result or Site Info entry, or is echoed back by the receiver. | A `WP_Error` becomes a fixed message, never the HTTP API's text, which can hold the URL. A non-2xx answer adds an excerpt of the body to the failure context for the site owner: tags stripped, whitespace collapsed, 200 characters, and the address (with its path and query), the signing secret and every custom header value removed from it. Secret fields are never rendered. Validation errors name the line of a header, never its value. | `test-webhook-channel.php` (`test_no_secret_in_any_output`, `test_an_error_status_has_a_safe_excerpt`, `test_a_wp_error_is_a_failure_without_the_address`). |
| S/T | A forged or replayed message is accepted by the receiver. | Each message is signed over `{id}.{timestamp}.{body}` with HMAC-SHA256 and a random `webhook-id`; the secret must be a `whsec_` value of 24 to 64 bytes. The user guide tells receivers to compare in constant time and to reject a timestamp more than 5 minutes off. Without a secret the message is unsigned, and the user guide says to treat such an endpoint as public. | `test-webhook-channel.php` (the Standard Webhooks test vector, a round trip, no signature without a secret). |
| T | A header name or value injects headers or overrides the signature headers or `Content-Type`. | Names must be tokens of at most 64 characters, values may not hold CR or LF, at most 20 custom headers, and reserved names (`Content-Type`, `Content-Length`, `Host`, `User-Agent`), the signature header names and duplicates ignoring case are refused. | `test-webhook-channel.php`. |
| D | A slow receiver holds up the check, or `updates.resolved` fails and is lost. | The timeout is 1 to 10 seconds. 429 and `Retry-After` defer the instance. `updates.resolved` is best effort and is not retried (the check has forgotten the items); `sc_wpun_webhook_resolved_sent` lets site code log a failure. | `test-webhook-channel.php`, `test-retry-after.php`. |

The Slack channel ([ADR 0028](../decisions/0028-bring-back-slack-as-a-built-in-module.md)) posts to one outbound address, the
**incoming webhook address**, which carries the token and is a `secret` field: never shown again once saved. It is the same
address the 1.x migration stored, so it can also reach the channel without the form.

| STRIDE | Threat | Control | Proof |
| --- | --- | --- | --- |
| I/E | The webhook address is used to reach an internal service (SSRF), or to send a token in clear text. | The address must be `https` and its host must be on an allowlist: `hooks.slack.com` and `hooks.slack-gov.com`, changed only by site code through `sc_wpun_slack_allowed_hosts`. The list is checked when the settings are saved and again before every request, because the address can arrive from the 1.x migration, a constant, an environment variable or `sc_wpun_channels`. The request is made with `wp_safe_remote_post()`, a 10 second timeout, no redirects (`redirection => 0`) and a response limit of 64 KB. | `test-slack-channel.php` (`test_another_host_is_refused`, `test_an_address_that_is_not_allowed_is_not_requested`, `test_the_request`, the allowlist filter tests), `test-config-channels.php` (`test_a_slack_address_from_outside_must_be_on_the_allowlist`), `test-slack-upgrade.php`. |
| I | The webhook address appears in a result, notice, log or Site Health entry. | A `WP_Error` becomes a fixed message with only its code, kept when it looks like a code; the text of the HTTP API can hold the address. The body of an answer is never repeated: only one of the known error words is used, to choose a message. Validation errors name the field, never the value. | `test-slack-channel.php` (`test_a_wp_error_does_not_leak_the_address`, `test_no_result_has_the_address`, `test_the_address_reaches_no_surface`: the stored state, results, Channels tab, Site Health tests and site information). |
| T | Text typed into a plugin or site name pings people or breaks the message (`<!channel>`, `<@U123>`, links). | Only `&`, `<` and `>` are escaped, as Slack asks, so a name chosen by someone else cannot start a mention. Links are written only for http and https addresses, and an address that holds `|`, `<`, `>` or a space is encoded. Texts and the number of blocks stay inside Slack's limits. | `test-slack-message.php`. |
| D | A slow or limiting Slack holds up the check. | The timeout is 10 seconds and nothing is retried in the run. 429 and `Retry-After` defer the instance. | `test-slack-channel.php` (`test_rate_limited_with_retry_after`), `test-retry-after.php`. |

### 6. Public hook and add-on API

Add-ons register channel modules, item types and config sources, and they hook the documented actions and filters
(`docs/developers/hooks.md`). Modules declare the API version they need, and a module that needs a newer one is
refused, with a notice for administrators.

What an add-on is trusted to do: run any PHP, read and send its own channel's settings, change payloads through the
filters, and supply config values. What the plugin still guarantees when an add-on is used as documented:

- a module's secrets are never rendered or logged by the plugin;
- schema values are sanitised and validated before the module sees them;
- an exception in one module becomes a failed `Delivery_Result` and doesn't stop the other channels;
- payload filters can't inject mail headers (see 5);
- the capability for the screens comes from one filter, `sc_wpun_capability`, and a non-string or empty value falls back to the default, `manage_options`, or `manage_network_options` on multisite.

Proof: `test-extension-api.php`, `test-dispatcher.php`, `test-check-isolation.php` (the real update check with a module whose fields throw and with a routing callback that throws), `test-channel-api-constraint.php`, `test-api-version.php`,
`test-contract.php`, `make check-public-api` (modules use only the public API), and `make check-hooks` (every hook is
documented).

### 7. Cron and on-demand runs

`sc_wpun_update_check` (WP-Cron) and `sc_wpun_run_check` (on demand, for example from WP-CLI) both run
`Update_Checker`. Check now (1) calls the same code after its capability and security token checks.

| STRIDE | Threat | Control | Proof |
| --- | --- | --- | --- |
| D/T | Overlapping runs, such as cron and Check now together, deliver the same update twice. | **Accepted trade-off:** there is no lock. A duplicate message is harmless, and a lock adds failure modes, such as a stale lock that silences notifications. | n/a (recorded decision) |
| E | Anyone triggers a run. | Visitors can only trigger WP-Cron at its schedule, never on demand. `sc_wpun_run_check` is an action for trusted code only. | `test-run-check.php`, `test-scheduling.php`, `test-check-now.php`. |
| E/I | The WP-CLI commands (`wp updates-notifier`) run checks, send test messages and print the configuration. | WP-CLI needs shell access to the site, which is already full control of it. The commands only register under WP-CLI. `status` shows a secret field only as `set` or `not set`, in every format, and shows no fields of an instance whose module is not registered. `check --dry-run` and `status` send and save nothing. | `test-cli-commands.php`, `test-cli-check.php`, `tests/flows/specs/cli.spec.js`. |

### 8. Stored data

These options are stored per site: `sc_wpun_settings`, `sc_wpun_settings_ver`, `sc_wpun_channels` and `sc_wpun_state`.
There is also user meta for notices and form round trips. **Secrets are stored in plain text in the options table**,
like every WordPress plugin's. Anyone who can read the database or run code can read them. A site that wants them out
of the database sets them in `wp-config.php` constants or environment variables (4).

| STRIDE | Threat | Control | Proof |
| --- | --- | --- | --- |
| I | Secrets leak through `var_dump`, `print_r`, `serialize` or debug plugins. | `Channel_Instance::__debugInfo` and `__serialize`, and `Config_Value`, redact. `var_export()` and Reflection still bypass it. | `test-notification.php`, `test-config-channels.php`. |
| I | Data is left behind after uninstall. | `uninstall.php` deletes every option, transient, user meta key and cron event, on every site of a network. | `test-uninstall.php`, `make test-dist` (install, activate, deactivate, uninstall). |
| T | Options changed directly or by another plugin hold invalid data. | Values are checked again when read: the store skips invalid instances and missing settings get their defaults. | `test-channel-store.php` (`test_invalid_entries_are_skipped_on_read`), `test-settings-state.php` (`test_missing_settings_get_defaults`). |

### 9. Build and release

The release zip is built by `bin/build-dist.sh` from the files `.distignore` doesn't exclude, and the build is
reproducible with the same image. release-please opens the release PR with a GitHub App token and, when it is merged, makes a draft release
with no tag. The app's key is held in environments, not the repository: `release-please`, which is limited to `main`, and `release`. The `release` job then runs in the `release` environment, which is limited to `main` and needs the
maintainer's approval. It builds the zip and its SBOM, attests the zip's provenance and SBOM, creates a signed annotated tag at the release
commit, uploads the assets and publishes the release. The WordPress.org deploy (#57, not built yet) will run on the
published release in the `wordpress-org` environment, which needs a reviewer.

| STRIDE | Threat | Control | Proof |
| --- | --- | --- | --- |
| T | A malicious or compromised workflow, action or tool image. | Actions and tool images are pinned by digest. Workflows default to `permissions: {}` or read-only, and credentials aren't persisted. `CODEOWNERS` covers `.github/` and `bin/`. Dependabot waits 14 days before proposing a new release. | `make check-workflows` (actionlint, zizmor, #210), OpenSSF Scorecard (#224). |
| T | A vulnerable dependency. | Runtime code has no dependencies (`make dist-check` enforces it). Development dependencies are audited. | `make audit` (composer audit, OSV-Scanner), dependency review on PRs, `make audit-images` (Trivy), all #214. |
| I | A committed secret. | Secrets live outside the repo. gitleaks scans the history, the tree and the zip, and the release job scans the zip it attests. | `make secrets` (gitleaks, #212). |
| T | Unreviewed changes on `main`. | Branch protection: PRs, signed commits, linear history and the required checks. | Scorecard Branch-Protection (#224). The accepted gaps are in `SECURITY.md`. |
| S/T | A tampered zip on GitHub. | The zip is reproducible from the tag with the same image (`SECURITY.md`). The release job attests its build provenance and its SBOM, and checks the attestation before it publishes. | `make dist-repro` on every PR, `gh attestation verify` in the release job (#226). |
| S/T | A forged or moved release tag. | Tags are annotated and signed with a dedicated SSH key, held in the `release` environment. The `v*` ruleset forbids updating or deleting them. A re-run reuses the tag only if it points at the release commit and its signature checks out against `.github/release-signers`. | `make test-release` (`bin/sign-release-tag.sh`), the `release tags` ruleset (#224, #226). |
| S/T | A tampered zip on WordPress.org. | **Not yet.** Planned: the deploy runs only after the attestation of the zip it deploys checks out. | #57. |

## Follow-ups

- #57: the WordPress.org deploy, gated on the attestation.
- #228: the audit sign-off against this model.
- #230: the AI-assisted review, re-run with this document as context.
