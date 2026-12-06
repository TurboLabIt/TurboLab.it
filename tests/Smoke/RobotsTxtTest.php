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
            $this->generateUrl('app_file_need-fixing')
        ];

        foreach($arrUrls as $url) {
            $this->assertFalse( $this->isDisallowedByRobotsTxt($url), "Blocked by robots.txt: $url" );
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
