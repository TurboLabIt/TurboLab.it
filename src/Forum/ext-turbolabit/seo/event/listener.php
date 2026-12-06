<?php
/**
*
* @package phpBB Extension - TurboLab.it Forum SEO
* @copyright (c) 2026 TurboLab.it
* @license http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
*
*/

namespace turbolabit\seo\event;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use turbolabit\seo\post_reader;

/**
* What the search engines and the social networks read of the forum's index, forums and topics: the description, the
* preview of a link and, on a topic, the discussion as structured data. The other pages have none: they say noindex
* (forumintegration's noindex_listener).
*
* 📚 https://developers.google.com/search/docs/appearance/structured-data/discussion-forum
*/
class listener implements EventSubscriberInterface
{
	const int FORUM_ID_COMMENTS		= 26;	// App\Entity\PhpBB\Forum::ID_COMMENTS
	const string DEFAULT_IMAGE		= '/immagini/max/1/t-turbolab.it-1.png';
	const int DESCRIPTION_LENGTH	= 155;
	const int TEXT_LENGTH			= 5000;	// 99.5% of the posts are shorter. The others are mostly logs, up to a million characters

	// the posts on the page of a topic, as schema.org describes them: post ID => properties
	protected array $posts = [];

	public function __construct(
		protected \phpbb\config\config $config, protected \phpbb\language\language $language,
		protected \phpbb\template\template $template
	) {}

	#[\Override]
	public static function getSubscribedEvents() : array
	{
		return [
			'core.index_modify_page_title'		=> 'describe_index',
			'core.viewforum_modify_page_title'	=> 'describe_forum',
			'core.viewtopic_modify_post_row'	=> 'collect_post',
			// after the last post
			'core.viewtopic_modify_page_title'	=> 'describe_topic',
		];
	}

	public function describe_index() : void
	{
		$this->describe('Forum ' . $this->decode($this->config['sitename']), $this->decode($this->config['site_desc']), generate_board_url() . '/');
	}

	public function describe_forum(\phpbb\event\data $event) : void
	{
		$forum			= $event['forum_data'];
		$start			= (int)$event['start'];
		$title			= $this->decode($event['page_title']);

		$description	= new post_reader(
			generate_text_for_display($forum['forum_desc'], $forum['forum_desc_uid'], $forum['forum_desc_bitfield'], $forum['forum_desc_options'])
		)->get_text() ?: $this->decode($this->config['site_desc']);

		// from the second page on, the title ends with the page: each has its own description
		$description	= $start > 0 ? "$title. $description" : $description;

		$this->describe($title, $description, $this->get_url('viewforum', "f={$event['forum_id']}", $start));
	}

	public function collect_post(\phpbb\event\data $event) : void
	{
		$row = $event['row'];

		// a moderator also gets the posts that await approval and the deleted ones
		if( $row['post_visibility'] != ITEM_APPROVED )
		{
			return;
		}

		$id		= (int)$row['post_id'];
		$reader	= new post_reader($event['post_row']['MESSAGE']);

		$this->posts[$id] = array_filter([
			'url'			=> generate_board_url() . "/viewtopic.php?p=$id#p$id",
			'author'		=> $this->get_person($event['post_row']['POST_AUTHOR'], $event['poster_id']),
			'datePublished'	=> $this->get_date($row['post_time']),
			'dateModified'	=> $row['post_edit_time'] > $row['post_time'] ? $this->get_date($row['post_edit_time']) : null,
			'text'			=> $this->shorten($reader->get_text(), static::TEXT_LENGTH),
			'image'			=> $reader->get_images(),
		]);
	}

	public function describe_topic(\phpbb\event\data $event) : void
	{
		$topic	= $event['topic_data'];
		$title	= $this->decode($topic['topic_title']);
		$texts	= array_filter( array_column($this->posts, 'text') );
		// social networks don't show AVIF, the format of the site's own images
		$images	= array_filter(
			array_first($this->posts)['image'] ?? [], fn(string $url) => !str_starts_with($url, 'https://turbolab.it/immagini/')
		);

		$this->describe(
			// the first post on the page: each page has its own description
			$title, array_first($texts) ?? $title, $this->get_url('viewtopic', "t={$topic['topic_id']}", (int)$event['start']),
			[
				'og:type'					=> 'article',
				'article:published_time'	=> $this->get_date($topic['topic_time']),
				'article:publisher'			=> 'https://www.facebook.com/TurboLab.it/',
			] + ( empty($images) ? [] : ['og:image' => array_first($images), 'twitter:card' => 'summary_large_image'] )
		);

		$discussion = $this->get_discussion($topic, $title, (int)$event['forum_id']);

		if( !empty($discussion) )
		{
			$this->template->assign_var('TLI_SEO_JSON_LD', json_encode(
				$discussion,
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE |
				// whatever a user writes, it can't end the <script> it's printed in
				JSON_HEX_TAG | JSON_HEX_AMP
			));
		}
	}

	protected function describe(string $title, string $description, string $url, array $more = []) : void
	{
		$description = $this->shorten((string)preg_replace('/\s+/u', ' ', $description), static::DESCRIPTION_LENGTH);

		$tags = array_replace([
			'description'		=> $description,
			'robots'			=> 'max-image-preview:large',
			'og:type'			=> 'website',
			'og:site_name'		=> 'TurboLab.it',
			'og:locale'			=> 'it_IT',
			'og:url'			=> $url,
			'og:title'			=> $title,
			'og:description'	=> $description,
			'og:image'			=> generate_board_url(true) . static::DEFAULT_IMAGE,
			'twitter:card'		=> 'summary',
			'twitter:site'		=> '@TurboLabIt',
		], $more);

		foreach($tags as $name => $content)
		{
			$this->template->assign_block_vars('tli_seo', ['NAME' => $name, 'CONTENT' => $content]);
		}
	}

	/** the topic and the replies on this page. Empty when there's nothing Google would accept */
	protected function get_discussion(array $topic, string $title, int $forum_id) : array
	{
		$opening_id	= (int)$topic['topic_first_post_id'];
		$opening	= $this->posts[$opening_id] ?? [];
		$replies	= (int)$topic['topic_posts_approved'] - 1;
		$url		= $this->get_url('viewtopic', "t={$topic['topic_id']}");
		$is_content	= fn(array $post) => isset($post['text']) || isset($post['image']);

		// Google wants the users' discussions, not the site's own articles: without replies, the comments to an article
		// are only the post that introduces it. And a post it can read: a text, or an image
		if( ($forum_id === static::FORUM_ID_COMMENTS && $replies < 1) || (!empty($opening) && !$is_content($opening)) )
		{
			return [];
		}

		return [
			'@context'			=> 'https://schema.org',
			'@type'				=> 'DiscussionForumPosting',
			'mainEntityOfPage'	=> $url,
			// the first page, on every page
			'url'				=> $url,
			'headline'			=> $title,
			'isPartOf'			=> [
				'@type'	=> 'WebPage',
				'name'	=> $this->decode($topic['forum_name']),
				'url'	=> $this->get_url('viewforum', "f=$forum_id"),
			],
		] + $opening + [
			// the pages after the first don't have the opening post
			'author'			=> $this->get_person($topic['topic_first_poster_name'], (int)$topic['topic_poster']),
			'datePublished'		=> $this->get_date($topic['topic_time']),
			'commentCount'		=> max($replies, 0),
			'comment'			=> array_values( array_map(
				fn(array $post) => ['@type' => 'Comment'] + $post,
				array_filter( array_diff_key($this->posts, [$opening_id => true]), $is_content )
			)),
		];
	}

	protected function get_person(string $name, int $user_id) : array
	{
		return array_filter([
			'@type'	=> 'Person',
			'name'	=> $this->decode($name) ?: $this->language->lang('GUEST'),
			'url'	=> $user_id === ANONYMOUS ? null : generate_board_url() . "/memberlist.php?mode=viewprofile&u=$user_id",
		]);
	}

	// the canonical address, as phpBB builds it
	protected function get_url(string $page, string $params, int $start = 0) : string
	{
		return generate_board_url() . "/$page.php?$params" . ($start > 0 ? "&start=$start" : '');
	}

	protected function get_date(int $timestamp) : string
	{
		return new \DateTimeImmutable("@$timestamp")->setTimezone(new \DateTimeZone('Europe/Rome'))->format(DATE_ATOM);
	}

	// phpBB keeps titles, usernames and settings HTML-encoded
	protected function decode(string $text) : string { return trim( html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8') ); }

	protected function shorten(string $text, int $length) : string
	{
		if( mb_strlen($text) <= $length )
		{
			return $text;
		}

		// not halfway through a word
		$text = (string)preg_replace('/\s+\S*$/u', '', mb_substr($text, 0, $length));
		return rtrim($text, ' .,;:-') . '…';
	}
}
