<?php
namespace App\Tests\Security;

use App\Controller\AuthorContoller;
use App\Controller\BaseController;
use App\Tests\BaseT;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Contracts\Cache\ItemInterface;


/**
 * Anti-regression guard for docs/security-audit.md finding #31
 * ("Collisione di chiave nella cache HTML condivisa: username vs tag") — now RESOLVED.
 *
 * AuthorContoller and TagController share the one autowired cache pool. Their keys used to be built
 * straight from URL segments — "$usernameClean/$page" and "$tagSlugDashId/$page" — so an author
 * named "windows-10" and the "windows-10" tag (ID_WINDOWS=10) produced the SAME key "windows-10/1"
 * and poisoned each other's cached HTML. (Symfony's reserved-char check that would reject the "/"
 * runs inside an assert(), compiled out in prod with zend.assertions=-1, so the raw keys passed.)
 *
 * Fix: the view controllers now build their key inline via BaseController::buildViewCacheKey(), which
 * namespaces per controller (author. / tag. / article.) and drops the reserved "/". These tests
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
        // {}()/\@: are reserved by Symfony's CacheItem::validateKey(); the old "/" only slipped
        // through because that check runs inside an assert().
        $keys = [
            $this->buildViewCacheKey('author',  'windows-10', 2),
            $this->buildViewCacheKey('tag',     'windows-10', 2),
            $this->buildViewCacheKey('article', 'windows-10', 'guida-123'),
        ];

        foreach ($keys as $key) {
            $this->assertDoesNotMatchRegularExpression('#[{}()/\\\\@:]#', $key, "Reserved char in cache key: $key");
        }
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
