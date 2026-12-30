<?php
namespace App\Tests\Smoke;

use App\Service\User;
use App\Tests\BaseT;


class RobotsTxtTest extends BaseT
{
    public function testNoindexPagesStayOpenToCrawlers() : void
    {
        // a page leaves Google's results with its noindex, which Google reads only if robots.txt lets it in: blocked, a
        // page it knew stayed in its results without a description. Downloads did (linked from the articles), and so
        // could the newsletter preview (linked from the footer of every page)
        $arrUrls = [
            $this->generateUrl('app_newsletter_preview'),
            static::getFile(FileTest::ID_ACCENTED_NAME)->getUrl(),
            static::getFile()->getUrl(),
            $this->generateUrl('app_file_need-fixing'),
            // the forum's that Google listed while blocked (until December 2026): only they are open, for good
            '/forum/ucp.php?mode=register',
            '/forum/thankslist/givens/121/true',
            '/forum/feed/topic/14500',
            '/forum/feed/topic/14570',
            '/forum/feed/topic/14615'
        ];

        foreach($arrUrls as $url) {
            $this->assertFalse( $this->isDisallowedByRobotsTxt($url), "Blocked by robots.txt: $url" );
        }
    }


    public function testTheForumOpensNothingElse() : void
    {
        // the rest of those paths is thousands of phpBB pages (profiles, lists, a feed per topic), and phpBB gives a
        // crawler it doesn't know a session ID in every link, which makes them endless: their noindex isn't worth it
        $arrBlocked = [
            '/forum/ucp.php?mode=login',
            '/forum/ucp.php?mode=register&agreed=1',
            '/forum/memberlist.php?mode=viewprofile&u=2',
            '/forum/thankslist',
            '/forum/thankslist/givens/121/false',
            '/forum/thankslist/givens/121/true?sid=1',
            '/forum/feed/topic/145001'
        ];

        foreach($arrBlocked as $path) {
            $this->assertTrue( $this->isDisallowedByRobotsTxt($path), "Not blocked by robots.txt: $path" );
        }

        // topics and forums, and the service pages robots.txt never blocked, whose noindex Google reads (ForumNoindexTest)
        foreach(['/forum/', '/forum/viewtopic.php?t=1', '/forum/viewforum.php?f=6', '/forum/search.php', '/forum/help/faq'] as $path) {
            $this->assertFalse( $this->isDisallowedByRobotsTxt($path), "Blocked by robots.txt: $path" );
        }
    }


    public function testEndpointsStayBlocked() : void
    {
        // what the pages and the editor call, and TLI1's editor: never in Google's results (Search Console, 2026-12-06),
        // so nothing to drop first. They answer noindex as well (NoindexTest)
        foreach(['/ajax/userbar', '/ajax/commenti/1', '/ajax/editor/article/1/update/', '/editor/'] as $path) {
            $this->assertTrue( $this->isDisallowedByRobotsTxt($path), "Not blocked by robots.txt: $path" );
        }
    }


    public function testNewsletterOpenerLinksStayBlocked() : void
    {
        // the preview's article links go through the opener redirect with System's token. An opener link is
        // /newsletter/open?opener=…&url=…: "Disallow: /newsletter/open/" would miss it
        $openerUrl = static::getUser(User::ID_SYSTEM)->getNewsletterOpenerUrl('https://turbolab.it/');
        $this->assertTrue( $this->isDisallowedByRobotsTxt($openerUrl) );

        // /newsletter, the redirect to the guide, stays open
        $this->assertFalse( $this->isDisallowedByRobotsTxt( $this->generateUrl('app_newsletter') ) );
    }


    // RFC 9309, the "*" group: the longest rule that matches the path and query decides, and Allow wins a tie
    private function isDisallowedByRobotsTxt(string $url) : bool
    {
        $query  = parse_url($url, PHP_URL_QUERY);
        $target = parse_url($url, PHP_URL_PATH) . ( empty($query) ? '' : "?$query" );

        $robotsTxt = (string)file_get_contents( static::getProjectFilePath('public/misc/robots.txt') );

        // consecutive User-agent lines share the rules after them
        $groups  = [];
        $current = -1;
        foreach( explode("\n", $robotsTxt) as $line ) {

            if( !preg_match('/^\s*(user-agent|allow|disallow)\s*:\s*([^#\s]*)/i', $line, $match) ) {
                continue;
            }

            $field = strtolower($match[1]);
            if( $field === 'user-agent' ) {

                if( $current < 0 || !empty($groups[$current]['rules']) ) {
                    $groups[++$current] = ['agents' => [], 'rules' => []];
                }

                $groups[$current]['agents'][] = strtolower($match[2]);

            } elseif( $current >= 0 && $match[2] !== '' ) {

                $groups[$current]['rules'][] = ['field' => $field, 'pattern' => $match[2]];
            }
        }

        $decision = null;
        foreach($groups as $group) {

            if( !in_array('*', $group['agents'], true) ) {
                continue;
            }

            foreach($group['rules'] as $rule) {

                // "*" is any sequence, a final "$" the end of the address
                $pattern = $rule['pattern'];
                $regex =
                    '~^' . str_replace('\*', '.*', preg_quote(rtrim($pattern, '$'), '~')) .
                    ( str_ends_with($pattern, '$') ? '$' : '' ) . '~';

                $length = strlen($pattern);
                if(
                    preg_match($regex, $target) &&
                    ( $decision === null || $length > $decision['length'] || ($length === $decision['length'] && $rule['field'] === 'allow') )
                ) {
                    $decision = ['field' => $rule['field'], 'length' => $length];
                }
            }
        }

        return $decision !== null && $decision['field'] === 'disallow';
    }
}
