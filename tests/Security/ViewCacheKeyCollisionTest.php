<?php
namespace App\Tests\Security;

use App\Controller\AuthorContoller;
use App\Controller\BaseController;
use App\Tests\BaseT;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Contracts\Cache\ItemInterface;


/**
 * Anti-regression guard for docs/security-audit.md finding #31
 * ("Collisione di chiave nella cache HTML condivisa: username vs tag") — now RESOLVED.
 *
 * AuthorContoller and TagController share the one autowired cache pool. Their keys used to be built
 * straight from URL segments — "$usernameClean/$page" and "$tagSlugDashId/$page" — so an author
 * named "windows-10" and the "windows-10" tag (ID_WINDOWS=10) produced the SAME key "windows-10/1"
 * and poisoned each other's cached HTML. (Symfony's reserved-char check that would reject the "/"
 * ran inside an assert() up to Cache 8.1.11, compiled out in prod with zend.assertions=-1, so the
 * raw keys passed; since 8.1.12 it runs on every key.)
 *
 * Fix: the view controllers now build their key inline via BaseController::buildViewCacheKey(), which
 * namespaces per controller (author. / tag. / article.), drops the reserved "/" and percent-encodes
 * each URL segment, so that no reserved character reaches the key. These tests
 * exercise that shared builder; the negative control reproduces the original poisoning so the
 * assertions can't pass vacuously.
 *
 * NB: controllers bypass the cache entirely when isCachable() is false (dev/test), so the collision
 * lives purely in the key strings — hence this unit-level guard rather than an HTTP test.
 */
class ViewCacheKeyCollisionTest extends BaseT
{
    /** Invoke the shared BaseController::buildViewCacheKey() without booting a controller. */
    private function buildViewCacheKey(string $namespace, int|string ...$parts) : string
    {
        // BaseController is abstract; use a concrete subclass that inherits the method
        $instance = new ReflectionClass(AuthorContoller::class)->newInstanceWithoutConstructor();
        return new ReflectionMethod(BaseController::class, 'buildViewCacheKey')
            ->invokeArgs($instance, [$namespace, ...$parts]);
    }


    public function testAuthorAndTagPagesGetDistinctCacheKeysForSameUrlSegment() : void
    {
        // "windows-10" is both a valid username and the slug-id of the Windows tag.
        $authorKey = $this->buildViewCacheKey('author', 'windows-10', 1);
        $tagKey    = $this->buildViewCacheKey('tag', 'windows-10', 1);

        $this->assertNotSame($authorKey, $tagKey,
            'Author and tag pages must not share a cache key (#31).');

        // sharing one pool, distinct keys must mean no cross-poisoning
        $pool = new TagAwareAdapter(new ArrayAdapter());
        $this->assertSame('AUTHOR-HTML', $pool->get($authorKey, fn(ItemInterface $i) => 'AUTHOR-HTML'));
        $this->assertSame('TAG-HTML',    $pool->get($tagKey,    fn(ItemInterface $i) => 'TAG-HTML'),
            'The tag page served the author-page HTML — cache poisoning (#31).');
    }


    public function testViewCacheKeysContainNoReservedCharacters() : void
    {
        // {}()/\@: are reserved by Symfony's CacheItem::validateKey(), which Cache runs on every key since 8.1.12
        // (8.1.11 ran it inside an assert(), off in production): a URL segment can hold any of them but "/", a
        // username an "@"
        $arrSegments = ['windows-10', 'nome@utente', 'guida:windows-123', 'guida-(2026)-123', '{x}-10', 'a\\b-10'];

        foreach($arrSegments as $segment) {
            foreach(['author', 'tag', 'article'] as $namespace) {

                $key = $this->buildViewCacheKey($namespace, $segment, 2);
                $this->assertSame($key, CacheItem::validateKey($key), "The cache key of $namespace \"$segment\"");
            }
        }

        $this->assertSame('tag.windows-10.2', $this->buildViewCacheKey('tag', 'windows-10', 2), "A slug must keep its key");
        $this->assertNotSame(
            $this->buildViewCacheKey('author', 'a@b', 1), $this->buildViewCacheKey('author', 'a%40b', 1),
            "Two usernames must not share a cache key"
        );
    }


    public function testUnprefixedKeysWouldCollide() : void
    {
        // Negative control: the pre-fix pattern "$segment/$page" collides across controllers, which
        // is exactly what made the poisoning possible — proving the test above is not vacuous.
        $pool = new TagAwareAdapter(new ArrayAdapter());
        $authorOldKey = 'windows-10/1';   // old AuthorContoller pattern
        $tagOldKey    = 'windows-10/1';   // old TagController pattern

        $this->assertSame($authorOldKey, $tagOldKey);
        $pool->get($authorOldKey, fn(ItemInterface $i) => 'AUTHOR-HTML');
        $this->assertSame('AUTHOR-HTML', $pool->get($tagOldKey, fn(ItemInterface $i) => 'TAG-HTML'),
            'Sanity: the old unprefixed keys must collide (poisoning).');
    }
}
