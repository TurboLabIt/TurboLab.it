<?php
namespace App\Tests\Smoke;

use App\Tests\BaseT;


/**
 * The paginator's labels are its bundle's English message ids, translated by the `trans` filter through the bundle's
 * messages.it.yaml: they read Italian only while the default locale is `it` (framework.default_locale, in
 * config/packages/translation.yaml). Symfony 8.2's translation recipe no longer sets a default locale, so a recipe
 * update taken as it is would turn them English (the default becomes `en`), and nothing else on the site shows it.
 */
class PaginationLabelsTest extends BaseT
{
    public function testThePaginatorIsInItalian() : void
    {
        $paginator = $this->fetchDomNode('/news', 'body')->filter('nav.tli-pagination');
        $this->assertCount(1, $paginator, "Precondition: /news has a paginator");

        $this->assertSame('Paginazione', $paginator->attr('aria-label'));
        $this->assertSame('Sei già alla prima pagina', $paginator->filter('li.tli-pagination-first')->attr('title'));
        $this->assertSame('Successivo', $paginator->filter('li.tli-pagination-next a')->attr('aria-label'));
    }
}
