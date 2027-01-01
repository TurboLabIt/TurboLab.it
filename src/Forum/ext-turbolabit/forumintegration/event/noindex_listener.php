<?php
/**
*
* @package phpBB Extension - TurboLab.it Forum Integration
* @copyright (c) 2026 TurboLab.it
* @license http://opensource.org/licenses/gpl-2.0.php GNU General Public License v2
*
*/

namespace turbolabit\forumintegration\event;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
* The forum's service pages never belong in a search engine's results: its topics, its forums and its index do.
* Every request under these paths answers X-Robots-Tag: noindex, whatever the page then is (a login form, a redirect,
* a feed's 401). The site's own paths: App\EventListener\NoindexListener
*/
class noindex_listener implements EventSubscriberInterface
{
	const array PATH_PREFIXES = [
		'/forum/ucp.php',			// login, registration, terms, privacy, the user's panel
		'/forum/memberlist.php',	// members, profiles, the team, contact forms
		'/forum/search.php',		// search results
		'/forum/viewonline.php',	// who is online
		'/forum/posting.php',		// the editor: a guest gets the login form
		'/forum/mcp.php',			// moderation: the same
		'/forum/report.php',		// reporting a post or a message: it redirects to these two
		'/forum/post/',
		'/forum/pm/',
		'/forum/faq.php',			// phpBB's own FAQ and BBCode guide, the same on every board
		'/forum/help/',
		'/forum/feed',				// the feeds: feed.php and /feed/…
		'/forum/user/',				// forgotten password, cookies
		'/forum/thankslist',		// thanksforposts' lists
		'/forum/toplist',
	];

	protected \phpbb\request\request_interface $request;

	public function __construct(\phpbb\request\request_interface $request)
	{
		$this->request = $request;
	}

	#[\Override]
	public static function getSubscribedEvents() : array
	{
		// every page of phpBB, the routes of app.php included, before any output
		return array('core.common' => 'send_noindex');
	}

	public function send_noindex() : void
	{
		$path = explode('?', (string)$this->request->server('REQUEST_URI', ''), 2)[0];
		$path = (string)preg_replace('#/{2,}#', '/', rawurldecode($path));
		// /forum/app.php/feed is /forum/feed
		$path = (string)preg_replace('#^/forum/app\.php(?=/|$)#', '/forum', $path);

		foreach(static::PATH_PREFIXES as $prefix)
		{
			if( str_starts_with($path, $prefix) )
			{
				header('X-Robots-Tag: noindex');
				return;
			}
		}
	}
}
