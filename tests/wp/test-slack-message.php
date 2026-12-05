<?php
/**
 * The Slack message: layout, escaping and the limits of Slack.
 *
 * @package wp-updates-notifier
 */

use WPUN\Notification_Item;
use WPUN\Modules\Slack\Slack_Message;

/**
 * Slack_Message, and the same message as the channel sends it.
 */
class Test_Slack_Message extends WPUN_Slack_Test_Case {

	/**
	 * An item.
	 *
	 * @param array $data Values to replace.
	 * @return Notification_Item
	 */
	private function item( array $data = array() ) {
		return new Notification_Item(
			array_merge(
				array(
					'type'            => 'plugin',
					'key'             => 'akismet/akismet.php',
					'name'            => 'Akismet',
					'current_version' => '5.6',
					'new_version'     => '5.7.2',
				),
				$data
			)
		);
	}

	/**
	 * The texts of the section blocks.
	 *
	 * @param array $message A message.
	 * @return string[]
	 */
	private function section_texts( array $message ) {
		$texts = array();
		foreach ( $message['blocks'] as $block ) {
			if ( 'section' === $block['type'] ) {
				$texts[] = $block['text']['text'];
			}
		}

		return $texts;
	}

	/**
	 * Assert the limits of Slack on a message.
	 *
	 * @param array $message A message.
	 */
	private function assert_within_limits( array $message ) {
		$this->assertLessThanOrEqual( 50, count( $message['blocks'] ) );
		$this->assertLessThanOrEqual( 3000, mb_strlen( $message['text'] ) );
		$this->assertSame( 'header', $message['blocks'][0]['type'] );
		$this->assertLessThanOrEqual( 150, mb_strlen( $message['blocks'][0]['text']['text'] ) );
		foreach ( $message['blocks'] as $block ) {
			if ( 'section' === $block['type'] ) {
				$this->assertLessThanOrEqual( 3000, mb_strlen( $block['text']['text'] ) );
				$this->assertSame( 'mrkdwn', $block['text']['type'] );
			}
		}
		$this->assertSame( 'context', $message['blocks'][ count( $message['blocks'] ) - 1 ]['type'] );
		$this->assertIsString( wp_json_encode( $message ) );
	}

	// Shape.

	/**
	 * The message: a header, sections by type, a closing context block, a fallback text and no unfurling.
	 */
	public function test_the_shape() {
		$theme   = $this->item(
			array(
				'type' => 'theme',
				'key'  => 'twentytwenty',
				'name' => 'Twenty Twenty',
			)
		);
		$core    = $this->item(
			array(
				'type'            => 'core',
				'key'             => 'core',
				'name'            => 'WordPress',
				'current_version' => '6.7',
				'new_version'     => '6.8',
			)
		);
		$message = Slack_Message::build( $this->notification_of( array( $theme, $this->item(), $core ) ) );

		$this->assertSame( array( 'text', 'blocks', 'unfurl_links', 'unfurl_media' ), array_keys( $message ) );
		$this->assertFalse( $message['unfurl_links'] );
		$this->assertFalse( $message['unfurl_media'] );
		$this->assertSame( 'There are updates available for My Site: Twenty Twenty 5.7.2, Akismet 5.7.2, WordPress 6.8', $message['text'] );

		$blocks = $message['blocks'];
		$this->assertSame( array( 'header', 'section', 'section', 'section', 'context' ), wp_list_pluck( $blocks, 'type' ) );
		$this->assertSame( 'plain_text', $blocks[0]['text']['type'] );
		$this->assertSame( 'There are updates available for My Site', $blocks[0]['text']['text'] );

		// In the order of the types, whatever the order of the items.
		$this->assertSame( "*WordPress*\n\n*WordPress* from version 6.7 to 6.8 (important update)", $blocks[1]['text']['text'] );
		$this->assertSame( "*Plugins*\n\n*Akismet* from version 5.6 to 5.7.2", $blocks[2]['text']['text'] );
		$this->assertSame( "*Themes*\n\n*Twenty Twenty* from version 5.6 to 5.7.2", $blocks[3]['text']['text'] );

		$closing = $blocks[4]['elements'];
		$this->assertCount( 1, $closing );
		$this->assertSame( 'mrkdwn', $closing[0]['type'] );
		$this->assertSame( '<https://example.org/wp-admin/update-core.php|Open the Updates screen>  |  <https://example.org|My Site>', $closing[0]['text'] );
		$this->assert_within_limits( $message );
	}

	/**
	 * The title says whether it is a reminder or a test, as the other messages do.
	 */
	public function test_titles() {
		$normal   = Slack_Message::build( $this->notification() );
		$reminder = Slack_Message::build( $this->notification( 1, 'Plugin ', array( 'is_reminder' => true ) ) );
		$test     = Slack_Message::build( $this->notification_of( array(), array( 'is_test' => true ) ) );

		$this->assertSame( 'There are updates available for My Site', $normal['blocks'][0]['text']['text'] );
		$this->assertSame( 'Reminder: these updates are still waiting for My Site', $reminder['blocks'][0]['text']['text'] );
		$this->assertStringStartsWith( 'Reminder: these updates are still waiting for My Site: Plugin 1 2.0', $reminder['text'] );
		$this->assertSame( 'Test message from WP Updates Notifier', $test['blocks'][0]['text']['text'] );
		$this->assertSame( 'Test message from WP Updates Notifier', $test['text'] );
		$this->assertSame( array( 'header', 'section', 'context' ), wp_list_pluck( $test['blocks'], 'type' ) );
		$this->assertSame( 'This is a test message from WP Updates Notifier for My Site (https://example.org). Update notifications for this site will be posted here.', $test['blocks'][1]['text']['text'] );
		$this->assertSame( '<https://example.org|My Site>', $test['blocks'][2]['elements'][0]['text'], 'A test has nothing to update: only the site link.' );
		$this->assert_within_limits( $test );
	}

	/**
	 * The title in the header is cut to 150 characters with an ellipsis.
	 */
	public function test_a_long_site_name_is_cut_in_the_header() {
		$message = Slack_Message::build( $this->notification( 1, 'Plugin ', array(), str_repeat( 'Long site name ', 30 ) ) );

		$header = $message['blocks'][0]['text']['text'];
		$this->assertLessThanOrEqual( 150, mb_strlen( $header ) );
		$this->assertStringEndsWith( '…', $header );
		$this->assertStringStartsWith( 'There are updates available for Long site name', $header );
		$this->assert_within_limits( $message );
	}

	/**
	 * A type an add-on registered is listed after the built-in ones, under its label.
	 */
	public function test_a_custom_type_is_listed_after_the_others() {
		add_filter(
			'sc_wpun_item_types',
			static function ( $types ) {
				$types['php'] = 'PHP';
				return $types;
			}
		);
		$php     = $this->item(
			array(
				'type' => 'php',
				'key'  => 'php',
				'name' => 'PHP 8.1',
			)
		);
		$message = Slack_Message::build( $this->notification_of( array( $php, $this->item() ) ) );

		$this->assertSame( array( "*Plugins*\n\n*Akismet* from version 5.6 to 5.7.2", "*PHP*\n\n*PHP 8.1* from version 5.6 to 5.7.2" ), $this->section_texts( $message ) );
	}

	/**
	 * Links are named after the item, notes follow, and a link that is not a web address is not a link.
	 */
	public function test_links_and_notes() {
		$item    = $this->item(
			array(
				'links' => array(
					'details'   => 'https://wordpress.org/plugins/akismet/',
					'changelog' => 'https://example.org/changelog?a=1&b=2',
					'download'  => 'javascript:alert(1)',
					'extra_one' => 'ftp://example.org/file',
				),
				'notes' => array( 'Tested up to WordPress 6.8', 'Needs PHP 8.0 or newer' ),
			)
		);
		$message = Slack_Message::build( $this->notification_of( array( $item ) ) );

		$this->assertSame(
			"*Plugins*\n\n*Akismet* from version 5.6 to 5.7.2\n"
			. '<https://wordpress.org/plugins/akismet/|Akismet details> | <https://example.org/changelog?a=1&amp;b=2|Akismet changelog>'
			. "\nTested up to WordPress 6.8\nNeeds PHP 8.0 or newer",
			$this->section_texts( $message )[0]
		);
	}

	/**
	 * A mute link reads as it does in the email, not "Akismet Mute".
	 */
	public function test_a_mute_link_reads_like_the_email() {
		$item    = $this->item( array( 'links' => array( 'mute' => 'https://example.org/wp-admin/options-general.php?page=x' ) ) );
		$message = Slack_Message::build( $this->notification_of( array( $item ) ) );

		$this->assertStringContainsString( '|Mute Akismet in WordPress>', $this->section_texts( $message )[0] );
		$this->assertStringNotContainsString( 'Akismet Mute', $this->section_texts( $message )[0] );
	}

	// Escaping.

	/**
	 * Only `&`, `<` and `>` are replaced, the ampersand first.
	 */
	public function test_escape() {
		$this->assertSame( 'a &amp; b &lt;c&gt; d', Slack_Message::escape( 'a & b <c> d' ) );
		$this->assertSame( '&amp;lt;', Slack_Message::escape( '&lt;' ), 'Entities that were already in the text are escaped too.' );
		$this->assertSame( '&lt;!channel&gt; &lt;@U123|x&gt;', Slack_Message::escape( '<!channel> <@U123|x>' ) );
		$this->assertSame( 'back\\slash *bold* _it_ `code` "quote" \'q\'', Slack_Message::escape( 'back\\slash *bold* _it_ `code` "quote" \'q\'' ), 'Nothing else changes.' );
	}

	/**
	 * Links: `<url|label>` for web addresses, the label alone for anything else, and an address cannot end the link.
	 */
	public function test_link() {
		$this->assertSame( '<https://example.org/a|Label &amp; &lt;more&gt;>', Slack_Message::link( 'https://example.org/a', 'Label & <more>' ) );
		$this->assertSame( '<http://example.org/a|Label>', Slack_Message::link( 'http://example.org/a', 'Label' ) );
		$this->assertSame( 'Label', Slack_Message::link( 'javascript:alert(1)', 'Label' ) );
		$this->assertSame( 'Label', Slack_Message::link( 'ftp://example.org/a', 'Label' ) );
		$this->assertSame( 'Label', Slack_Message::link( '/relative', 'Label' ) );
		$this->assertSame( 'a &amp; b', Slack_Message::link( 'mailto:a@example.org', 'a & b' ) );

		$link = Slack_Message::link( 'https://example.org/a|b>c<d&e f', 'Label' );
		$this->assertSame( 1, preg_match( '/^<([^|<>]*)\|Label>$/', $link, $m ), $link );
		$this->assertStringNotContainsString( ' ', $m[1] );
		$this->assertStringContainsString( '%7C', $m[1] );
		$this->assertStringContainsString( '&amp;e', $m[1] );
	}

	/**
	 * Names, versions, notes and the site are escaped wherever they appear, and cannot make a mention or a link.
	 */
	public function test_values_are_escaped() {
		$item    = $this->item(
			array(
				'name'            => 'Tom & <Jerry> <!channel>',
				'current_version' => '1.0 <b>',
				'new_version'     => '2.0 & more',
				'links'           => array( 'details' => 'https://example.org/p|q' ),
				'notes'           => array( 'Needs <@U123|admin> & more' ),
			)
		);
		$message = Slack_Message::build( $this->notification_of( array( $item ), array(), 'Fish & <Chips>' ) );

		$this->assertSame( 'There are updates available for Fish &amp; &lt;Chips&gt;', $message['blocks'][0]['text']['text'] );
		$text = $this->section_texts( $message )[0];
		$this->assertStringContainsString( '*Tom &amp; &lt;Jerry&gt; &lt;!channel&gt;* from version 1.0 &lt;b&gt; to 2.0 &amp; more', $text );
		$this->assertStringContainsString( '<https://example.org/p%7Cq|Tom &amp; &lt;Jerry&gt; &lt;!channel&gt; details>', $text );
		$this->assertStringContainsString( 'Needs &lt;@U123|admin&gt; &amp; more', $text );
		$closing = end( $message['blocks'] );
		$this->assertStringEndsWith( '|Fish &amp; &lt;Chips&gt;>', $closing['elements'][0]['text'] );
		$this->assertStringContainsString( 'Fish &amp; &lt;Chips&gt;: Tom &amp; &lt;Jerry&gt; &lt;!channel&gt; 2.0 &amp; more', $message['text'] );

		// The only < and > of the section are those of our own link: none comes from the values.
		$this->assertSame( 1, substr_count( $text, '<' ) );
		$this->assertSame( 1, substr_count( $text, '>' ) );
	}

	/**
	 * A site name comes from WordPress with HTML entities, and is shown as the text it stands for.
	 */
	public function test_the_site_name_is_decoded() {
		$message = Slack_Message::build( $this->notification( 1, 'Plugin ', array(), 'Tom &amp; Jerry&#039;s' ) );

		$this->assertSame( 'There are updates available for Tom &amp; Jerry\'s', $message['blocks'][0]['text']['text'] );
	}

	// Limits.

	/**
	 * Sixty items: as many as the limit allows are listed, and the rest is counted.
	 */
	public function test_a_long_list_is_summarised() {
		$message = Slack_Message::build( $this->notification( 60 ) );

		$this->assert_within_limits( $message );
		$listed = substr_count( implode( "\n", $this->section_texts( $message ) ), ' from version 1.0 to 2.0' );
		$this->assertSame( Slack_Message::MAX_ITEMS, $listed );
		$more = $this->section_texts( $message );
		$more = end( $more );
		$this->assertStringStartsWith( '…and 10 more', $more );
		$this->assertStringContainsString( '<https://example.org/wp-admin/update-core.php|', $more );
		$this->assertStringContainsString( '*Plugin 50*', implode( "\n", $this->section_texts( $message ) ) );
		$this->assertStringNotContainsString( '*Plugin 51*', implode( "\n", $this->section_texts( $message ) ) );
	}

	/**
	 * Fifty items fit and are not summarised.
	 */
	public function test_a_list_at_the_limit_is_not_summarised() {
		$message = Slack_Message::build( $this->notification( Slack_Message::MAX_ITEMS ) );

		$this->assert_within_limits( $message );
		$this->assertStringNotContainsString( 'more', implode( "\n", $this->section_texts( $message ) ) );
	}

	/**
	 * Very long names, notes and addresses are cut, so no section is too long and the whole list is still there or counted.
	 */
	public function test_very_long_values_stay_within_the_limits() {
		$items = array();
		for ( $i = 1; $i <= 60; $i++ ) {
			$items[] = $this->item(
				array(
					'key'             => 'plugin-' . $i . '/plugin-' . $i . '.php',
					'name'            => $i . str_repeat( ' Long & <name>', 400 ),
					'current_version' => str_repeat( '1.', 300 ),
					'new_version'     => str_repeat( '2.', 300 ),
					'links'           => array(
						'details'   => 'https://example.org/' . str_repeat( 'a', 3000 ),
						'changelog' => 'https://example.org/changelog',
					),
					'notes'           => array_fill( 0, 20, str_repeat( 'Note & <text> ', 100 ) ),
				)
			);
		}
		$message = Slack_Message::build( $this->notification_of( $items, array(), str_repeat( 'Site & <name> ', 400 ) ) );

		$this->assert_within_limits( $message );
		$text = implode( "\n", $this->section_texts( $message ) );
		$this->assertStringNotContainsString( 'https://example.org/' . str_repeat( 'a', 1500 ), $text, 'An address that long is not made a link.' );
		$this->assertStringContainsString( '/changelog|', $text );
		preg_match( '/…and (\d+) more/', $text, $m );
		$this->assertSame( 60, substr_count( $text, ' from version ' ) + (int) $m[1], 'Every item is either listed or counted.' );
		$this->assertStringNotContainsString( '&amp;amp;', $text );
	}

	/**
	 * With many types, each section is one block: the blocks are the limit, and the count of what is left out is right.
	 */
	public function test_many_types_are_limited_by_the_blocks() {
		$types = array();
		$items = array();
		for ( $i = 1; $i <= 55; $i++ ) {
			$types[ 'kind_' . $i ] = 'Kind ' . $i;
			$items[]               = $this->item(
				array(
					'type' => 'kind_' . $i,
					'key'  => 'k' . $i,
					'name' => 'Item ' . $i,
				)
			);
		}
		add_filter(
			'sc_wpun_item_types',
			static function ( $registered ) use ( $types ) {
				return array_merge( $registered, $types );
			}
		);

		$message = Slack_Message::build( $this->notification_of( $items ) );

		$this->assertCount( 50, $message['blocks'], 'The header, 47 types, the line about the rest and the closing block.' );
		$this->assert_within_limits( $message );
		$texts = $this->section_texts( $message );
		$this->assertStringStartsWith( '…and 8 more', end( $texts ) );
		$this->assertStringContainsString( '*Kind 47*', implode( "\n", $texts ) );
		$this->assertStringNotContainsString( '*Kind 48*', implode( "\n", $texts ) );
	}

	/**
	 * Many items of one type continue in the next section.
	 */
	public function test_a_long_type_continues_in_the_next_section() {
		$message = Slack_Message::build( $this->notification( 40, str_repeat( 'Name ', 18 ) ) );

		$texts = $this->section_texts( $message );
		$this->assertGreaterThan( 1, count( $texts ) );
		$this->assertStringStartsWith( '*Plugins*', $texts[0] );
		$this->assertStringStartsWith( '*Name', $texts[1], 'No heading again.' );
		$this->assert_within_limits( $message );
		$this->assertStringNotContainsString( 'more', implode( "\n", $texts ) );
		$this->assertSame( 40, substr_count( implode( "\n", $texts ), ' from version 1.0 to 2.0' ) );
	}

	/**
	 * The filter `sc_wpun_more_items_text` changes the line about what was left out.
	 */
	public function test_the_more_line_filter() {
		add_filter(
			'sc_wpun_more_items_text',
			static function ( $text, $hidden ) {
				return sprintf( '(%d <not> shown)', $hidden );
			},
			10,
			2
		);

		$texts = $this->section_texts( Slack_Message::build( $this->notification( 53 ) ) );

		$this->assertStringStartsWith( '(3 &lt;not&gt; shown)', end( $texts ) );
	}

	/**
	 * Cutting never splits an entity and the result fits.
	 */
	public function test_escape_to_fit() {
		$this->assertSame( 'short &amp;', Slack_Message::escape_to_fit( 'short &', 20 ) );
		foreach ( array( 5, 6, 7, 8, 9, 10, 11 ) as $max ) {
			$fit = Slack_Message::escape_to_fit( '&&&&&&&&&&', $max );
			$this->assertLessThanOrEqual( $max, mb_strlen( $fit ), $max );
			$this->assertSame( 1, preg_match( '/^(&amp;)*…$/', $fit ), $fit );
		}
		$this->assertSame( '…', Slack_Message::escape_to_fit( '&&&&', 3 ) );
	}

	// Exact values: what the message holds, and where each limit cuts.

	/**
	 * The header is plain text: Slack does not turn :words: into emoji there.
	 */
	public function test_the_header_is_plain_text_without_emoji() {
		$text = Slack_Message::build( $this->notification() )['blocks'][0]['text'];

		$this->assertSame( 'plain_text', $text['type'] );
		$this->assertFalse( $text['emoji'] );
	}

	/**
	 * The line about what was left out is a section of its own, with the link to the updates screen on the next line.
	 */
	public function test_the_more_section_is_the_line_and_the_link() {
		$texts = $this->section_texts( Slack_Message::build( $this->notification( 53 ) ) );

		$this->assertSame( "…and 3 more\n<https://example.org/wp-admin/update-core.php|Open the Updates screen>", end( $texts ) );
	}

	/**
	 * A line about the rest that a filter made long is cut to 500 characters, with an ellipsis.
	 */
	public function test_the_more_line_is_cut_to_500_characters() {
		add_filter(
			'sc_wpun_more_items_text',
			static function () {
				return str_repeat( 'a', 700 );
			}
		);

		$texts = $this->section_texts( Slack_Message::build( $this->notification( 53 ) ) );
		$more  = explode( "\n", end( $texts ) );

		$this->assertSame( str_repeat( 'a', 499 ) . '…', $more[0] );
		$this->assertSame( 500, mb_strlen( $more[0] ) );
	}

	/**
	 * Without a label the link shows its address, trimmed; a label of spaces is no label.
	 */
	public function test_link_text_is_trimmed() {
		$this->assertSame( '<https://example.org/a|https://example.org/a>', Slack_Message::link( '  https://example.org/a  ', '' ) );
		$this->assertSame( '<https://example.org/a|https://example.org/a>', Slack_Message::link( 'https://example.org/a', "  \t " ) );
		$this->assertSame( '', Slack_Message::link( '', '' ) );
	}

	/**
	 * An address of 1000 characters is a link and one of 1001 is only its text; the characters are counted, not the bytes.
	 */
	public function test_the_longest_address_of_a_link() {
		$base = 'https://example.org/';

		$this->assertStringStartsWith( '<' . $base, Slack_Message::link( $base . str_repeat( 'a', 1000 - strlen( $base ) ), 'L' ) );
		$this->assertSame( 'L', Slack_Message::link( $base . str_repeat( 'a', 1001 - strlen( $base ) ), 'L' ) );
		$this->assertStringStartsWith( '<' . $base, Slack_Message::link( $base . str_repeat( 'é', 600 ), 'L' ), '600 characters are 1200 bytes.' );
	}

	/**
	 * Text that fits is returned as it is, also when it is exactly as long as the limit and when it has multibyte characters.
	 */
	public function test_escape_to_fit_keeps_text_that_fits() {
		$this->assertSame( 'abcde', Slack_Message::escape_to_fit( 'abcde', 5 ) );
		$this->assertSame( 'ééééé', Slack_Message::escape_to_fit( 'ééééé', 5 ), 'Ten bytes, five characters.' );
		$this->assertSame( '&amp;&amp;', Slack_Message::escape_to_fit( '&&', 10 ) );
	}

	/**
	 * Text that does not fit is cut where the escaped text, with the ellipsis, is as long as the limit allows.
	 */
	public function test_escape_to_fit_cuts_to_the_limit() {
		$this->assertSame( 'abcd…', Slack_Message::escape_to_fit( 'abcdefghij', 5 ) );
		$this->assertSame( 'abcd…', Slack_Message::escape_to_fit( 'abcd efgh', 6 ), 'A space before the cut is dropped.' );
		$this->assertSame( 'ééé…', Slack_Message::escape_to_fit( 'ééééééé', 4 ), 'The cut is in characters, not bytes.' );
		$this->assertSame( 'ab&amp;c…', Slack_Message::escape_to_fit( 'ab&cdefghi', 9 ) );
	}

	/**
	 * The first cut is the share of the text that the proportion gives, and it is only ever shortened: text whose
	 * entities come last is cut shorter than it could be.
	 */
	public function test_escape_to_fit_starts_from_the_proportion() {
		$this->assertSame( 'aaaaaaaa…', Slack_Message::escape_to_fit( 'aaaaaaaaaa&&', 15 ) );
		$this->assertSame( 'éééééaaa…', Slack_Message::escape_to_fit( 'éééééaaaaa&&', 15 ) );
		$this->assertSame( '…', Slack_Message::escape_to_fit( 'a' . str_repeat( '&', 20 ), 2 ), 'A proportion of less than one character gives the ellipsis.' );
		$this->assertSame( 'aaaaaaa…', Slack_Message::escape_to_fit( 'aaaaaaaaaa&&', 14 ), 'The proportion is cut down, not rounded.' );
	}

	/**
	 * The fallback text names an item without a new version by its name alone.
	 */
	public function test_the_fallback_has_no_space_after_a_name_without_version() {
		$bare    = $this->item( array( 'new_version' => '' ) );
		$message = Slack_Message::build( $this->notification_of( array( $bare, $this->item( array( 'name' => 'Hello' ) ) ) ) );

		$this->assertSame( 'There are updates available for My Site: Akismet, Hello 5.7.2', $message['text'] );
	}

	/**
	 * A type nobody registered is listed after the registered ones, once, under its name with the first letter in capitals.
	 */
	public function test_an_unregistered_type_is_listed_once_after_the_others() {
		$weird   = $this->item(
			array(
				'type' => 'weird_kind',
				'key'  => 'w',
				'name' => 'Odd one',
			)
		);
		$message = Slack_Message::build( $this->notification_of( array( $weird, $this->item() ) ) );

		$this->assertSame( array( "*Plugins*\n\n*Akismet* from version 5.6 to 5.7.2", "*Weird kind*\n\n*Odd one* from version 5.6 to 5.7.2" ), $this->section_texts( $message ) );
	}

	/**
	 * Every type keeps all its items when the types before it were short: the room left is the limit less what was listed.
	 */
	public function test_each_type_lists_the_room_that_is_left() {
		$core  = $this->item(
			array(
				'type' => 'core',
				'key'  => 'core',
				'name' => 'WordPress',
			)
		);
		$items = array( $core );
		for ( $i = 1; $i <= 3; $i++ ) {
			$items[] = $this->item(
				array(
					'key'  => 'p' . $i,
					'name' => 'Plugin ' . $i,
				)
			);
		}

		$texts = $this->section_texts( Slack_Message::build( $this->notification_of( $items ) ) );

		$this->assertCount( 2, $texts );
		$this->assertSame( 3, substr_count( $texts[1], ' from version ' ) );
		$this->assertStringNotContainsString( 'more', implode( "\n", $texts ) );
	}

	/**
	 * The name of a type is cut to 100 characters in its heading.
	 */
	public function test_a_long_type_label_is_cut_in_the_heading() {
		add_filter(
			'sc_wpun_item_types',
			static function ( $types ) {
				$types['long_one'] = str_repeat( 'L', 150 );
				return $types;
			}
		);
		$item  = $this->item(
			array(
				'type' => 'long_one',
				'key'  => 'l',
				'name' => 'X',
			)
		);
		$texts = $this->section_texts( Slack_Message::build( $this->notification_of( array( $item ) ) ) );

		$this->assertSame( '*' . str_repeat( 'L', 99 ) . '…*', explode( "\n", $texts[0] )[0] );
	}

	/**
	 * As many sections as there are blocks to spare are listed, and nothing is left out when they all fit.
	 */
	public function test_48_types_fit_in_the_blocks() {
		$types = array();
		$items = array();
		for ( $i = 1; $i <= 48; $i++ ) {
			$types[ 'kind_' . $i ] = 'Kind ' . $i;
			$items[]               = $this->item(
				array(
					'type' => 'kind_' . $i,
					'key'  => 'k' . $i,
					'name' => 'Item ' . $i,
				)
			);
		}
		add_filter(
			'sc_wpun_item_types',
			static function ( $registered ) use ( $types ) {
				return array_merge( $registered, $types );
			}
		);

		$message = Slack_Message::build( $this->notification_of( $items ) );

		$this->assertCount( 50, $message['blocks'] );
		$this->assertStringContainsString( '*Kind 48*', implode( "\n", $this->section_texts( $message ) ) );
		$this->assertStringNotContainsString( 'more', implode( "\n", $this->section_texts( $message ) ) );
	}

	/**
	 * Run Slack_Message::pack(), which lays entries out in sections.
	 *
	 * @param array $types  Types, each with a heading and entries.
	 * @param int   $limit  Most entries.
	 * @param int   $budget Most sections.
	 * @return array The sections and how many entries were listed.
	 */
	private function pack( array $types, $limit, $budget ) {
		$method = new ReflectionMethod( Slack_Message::class, 'pack' );
		$method->setAccessible( true );

		return $method->invoke( null, $types, $limit, $budget );
	}

	/**
	 * An entry joins the section of its heading when the two and the blank line are 3000 characters at most.
	 */
	public function test_an_entry_fills_a_section_up_to_3000_characters() {
		$fits = str_repeat( 'é', 2997 );
		$full = $this->pack(
			array(
				array(
					'heading' => 'H',
					'entries' => array( $fits ),
				),
			),
			5,
			5
		);
		$this->assertSame( array( "H\n\n" . $fits ), $full['sections'], '1 + 2 + 2997 characters, not bytes.' );
		$this->assertSame( 1, $full['listed'] );

		$over = str_repeat( 'é', 2998 );
		$next = $this->pack(
			array(
				array(
					'heading' => 'H',
					'entries' => array( $over ),
				),
			),
			5,
			5
		);
		$this->assertSame( array( 'H', $over ), $next['sections'] );
		$this->assertSame( 1, $next['listed'] );
	}

	/**
	 * The size of an entry is counted in characters.
	 */
	public function test_an_entry_in_bytes_is_not_the_size() {
		$entry  = str_repeat( 'é', 1000 );
		$packed = $this->pack(
			array(
				array(
					'heading' => 'H',
					'entries' => array( $entry, $entry ),
				),
			),
			5,
			5
		);

		$this->assertSame( array( "H\n\n" . $entry . "\n\n" . $entry ), $packed['sections'], '2005 characters, 4005 bytes.' );
	}

	/**
	 * The limit of entries is kept inside a type and between types, and the sections are kept to the budget.
	 */
	public function test_pack_stops_at_the_limit_and_the_budget() {
		$types = array(
			array(
				'heading' => 'A',
				'entries' => array( 'a1', 'a2' ),
			),
			array(
				'heading' => 'B',
				'entries' => array( 'b1' ),
			),
		);

		$this->assertSame( array( "A\n\na1\n\na2" ), $this->pack( $types, 2, 5 )['sections'], 'No heading for a type that has no room left.' );
		$this->assertSame( array( "A\n\na1" ), $this->pack( $types, 1, 5 )['sections'], 'The limit is reached inside a type.' );
		$this->assertSame( array( "A\n\na1\n\na2" ), $this->pack( $types, 3, 1 )['sections'], 'One section is all there is room for.' );
		$this->assertSame( 2, $this->pack( $types, 3, 1 )['listed'] );
	}

	/**
	 * An entry that needs a section of its own when the budget is spent ends the listing, also when a shorter one follows.
	 */
	public function test_pack_does_not_skip_an_entry_to_list_a_shorter_one() {
		$long   = str_repeat( 'x', 2999 );
		$packed = $this->pack(
			array(
				array(
					'heading' => 'H',
					'entries' => array( 'a', $long, 'b' ),
				),
			),
			5,
			1
		);

		$this->assertSame( array( "H\n\na" ), $packed['sections'] );
		$this->assertSame( 1, $packed['listed'] );
	}

	/**
	 * The text of the section of an item with three links, the last one as long as can be for the entry to be 2000
	 * characters, or one more. An entry counts the line, and 3 for each link.
	 *
	 * @param int $extra Characters the last link is over the limit.
	 * @return string The section.
	 */
	private function section_with_three_links( $extra ) {
		$name  = 'Akísmet';
		$line  = '*' . $name . '* from version 5.6 to 5.7.2';
		$long  = 'https://example.org/' . str_repeat( 'é', 900 );
		$first = Slack_Message::link( $long, $name . ' details' );
		$other = Slack_Message::link( $long, $name . ' changelog' );
		$bare  = Slack_Message::link( 'https://example.org/', $name . ' download' );
		$pad   = 2000 + $extra - mb_strlen( $line ) - 9 - mb_strlen( $first ) - mb_strlen( $other ) - mb_strlen( $bare );
		$item  = $this->item(
			array(
				'name'  => $name,
				'links' => array(
					'details'   => $long,
					'changelog' => $long,
					'download'  => 'https://example.org/' . str_repeat( 'é', $pad ),
				),
			)
		);

		return $this->section_texts( Slack_Message::build( $this->notification_of( array( $item ) ) ) )[0];
	}

	/**
	 * A link that makes the entry 2000 characters is listed; one that makes it 2001 is left out.
	 */
	public function test_a_link_is_listed_up_to_2000_characters_of_the_entry() {
		$this->assertSame( 2, substr_count( $this->section_with_three_links( 0 ), ' | ' ), 'All three links.' );
		$this->assertSame( 1, substr_count( $this->section_with_three_links( 1 ), ' | ' ), 'The third link does not fit.' );
	}

	/**
	 * The text of the section of an item with notes, the last one as long as can be for the entry to be 2000 characters,
	 * or one more, and a short one after it.
	 *
	 * @param int $extra Characters the last long note is over the limit.
	 * @return string The section.
	 */
	private function section_with_notes( $extra ) {
		$name  = 'Akísmet';
		$line  = '*' . $name . '* from version 5.6 to 5.7.2';
		$notes = array();
		for ( $i = 1; $i <= 9; $i++ ) {
			$notes[] = str_repeat( 'é', 199 ) . $i;
		}
		$notes[] = str_repeat( 'é', 2000 + $extra - mb_strlen( $line ) - 9 * 201 - 1 );
		$notes[] = 'tail';
		$item    = $this->item(
			array(
				'name'  => $name,
				'notes' => $notes,
			)
		);

		return $this->section_texts( Slack_Message::build( $this->notification_of( array( $item ) ) ) )[0];
	}

	/**
	 * A note that makes the entry 2000 characters is listed; one that makes it 2001 is left out, and a shorter one after it is listed.
	 */
	public function test_a_note_is_listed_up_to_2000_characters_of_the_entry() {
		$fits = explode( "\n", $this->section_with_notes( 0 ) );
		$this->assertCount( 3 + 10, $fits, 'The heading, a blank line, the line of the item and ten notes.' );
		$this->assertNotSame( 'tail', end( $fits ), 'Nothing fits after a note that fills the entry.' );

		$over = explode( "\n", $this->section_with_notes( 1 ) );
		$this->assertCount( 3 + 9 + 1, $over );
		$this->assertSame( 'tail', end( $over ), 'The note that did not fit is skipped and a shorter one is listed.' );
	}

	/**
	 * Cut a text as the message does.
	 *
	 * @param string $text Text.
	 * @param int    $max  Most characters.
	 * @return string
	 */
	private function cut( $text, $max ) {
		$method = new ReflectionMethod( Slack_Message::class, 'cut' );
		$method->setAccessible( true );

		return $method->invoke( null, $text, $max );
	}

	/**
	 * A text of the limit is kept; a longer one is cut to the limit with an ellipsis, in characters, without a space before it.
	 */
	public function test_cut() {
		$this->assertSame( 'abcde', $this->cut( 'abcde', 5 ) );
		$this->assertSame( 'abcd…', $this->cut( 'abcdef', 5 ) );
		$this->assertSame( 'abc…', $this->cut( 'abc def', 5 ), 'The space before the cut goes.' );
		$this->assertSame( 'éééé…', $this->cut( 'éééééé', 5 ), 'Characters, not bytes.' );
		$this->assertSame( 'ééééé', $this->cut( 'ééééé', 5 ) );
	}

	/**
	 * Names, versions and notes are cut at their limits in the message.
	 */
	public function test_names_versions_and_notes_are_cut() {
		$item = $this->item(
			array(
				'name'            => str_repeat( 'N', 150 ),
				'current_version' => str_repeat( '1', 60 ),
				'new_version'     => str_repeat( '2', 40 ),
				'notes'           => array( str_repeat( 'x', 350 ) ),
			)
		);

		$text = $this->section_texts( Slack_Message::build( $this->notification_of( array( $item ) ) ) )[0];
		$rows = explode( "\n", $text );

		$this->assertSame( '*' . str_repeat( 'N', 99 ) . '…* from version ' . str_repeat( '1', 39 ) . '… to ' . str_repeat( '2', 40 ), $rows[2] );
		$this->assertSame( str_repeat( 'x', 299 ) . '…', $rows[3] );
	}

	/**
	 * Line breaks and spaces around the site name are not in the title.
	 */
	public function test_the_site_name_is_one_trimmed_line() {
		$message = Slack_Message::build( $this->notification( 1, 'Plugin ', array(), "\n My\nSite \t" ) );

		$this->assertSame( 'There are updates available for My Site', $message['blocks'][0]['text']['text'] );
	}

	/**
	 * A high item gets the marker the email shows, after its versions; a lower one gets none, and the filter decides.
	 */
	public function test_the_severity_marker() {
		$major = $this->item(
			array(
				'current_version' => '5.6',
				'new_version'     => '6.0',
			)
		);
		$this->assertSame( "*Plugins*\n\n*Akismet* from version 5.6 to 6.0 (important update)", $this->section_texts( Slack_Message::build( $this->notification_of( array( $major ) ) ) )[0] );
		$this->assertStringNotContainsString( 'important update', $this->section_texts( Slack_Message::build( $this->notification_of( array( $this->item() ) ) ) )[0] );

		add_filter(
			'sc_wpun_item_severity',
			static function () {
				return 'high';
			}
		);
		$this->assertStringContainsString( '5.7.2 (important update)', $this->section_texts( Slack_Message::build( $this->notification_of( array( $this->item() ) ) ) )[0] );
	}
}
